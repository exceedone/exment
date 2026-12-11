<?php

namespace Exceedone\Exment\Services\AiAgent;

use Exceedone\Exment\Model\AiAgent;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\File;
use Exceedone\Exment\Services\Ai\AiDataFilter;
use Exceedone\Exment\Services\Ai\AiMasking;
use Exceedone\Exment\Services\Ai\AiSent;
use Exceedone\Exment\Services\Encryption\EncryptedColumns;
use Exceedone\Exment\Services\FileServer\TextExtractor;
use Exceedone\Exment\Services\Meili\FileText;
use Exceedone\Exment\Services\Meili\FileTextReader;

/**
 * The text of the attachments of the row of a work, for the AI worker (BYO AI, ISS03067, stage 3).
 *
 * - only when the AI worker reads attachments (AiAgent::read_attachments, off by default: an
 *   administrator turns it on), only the files of the row of the work: its attachments and its file
 *   and image columns, not a column "Not given to AI" (nor an encrypted one)
 * - the text is read as the full-text search reads it (Meili\FileTextReader: in a child process,
 *   with a time and a memory limit; no other reader), at most MAX_FILES files of a work and
 *   MAX_TEXT_BYTES of text a file (the rest cut, and said so)
 * - masked as the rest of the data (AiMasking); each file read is counted as a row given to AI
 *   (AiSent), so the daily limits count it too
 */
class AiAgentAttachments
{
    /** The most files whose text a work reads. */
    public const MAX_FILES = 5;

    /** The most text of one file given to the AI (bytes of UTF-8). */
    public const MAX_TEXT_BYTES = 200 * 1024;

    /** What the AI is told about a text cut. */
    public const CUT_MARK = ' [cut]';

    /**
     * Whether an AI worker reads the text of the attachments.
     */
    public static function enabledFor(?AiAgent $agent): bool
    {
        return isset($agent) && boolval($agent->read_attachments ?? false);
    }

    /**
     * The files of a row an AI may be given: the attachments, and the files of the columns not
     * "Not given to AI" and not encrypted. In their order (the oldest first).
     *
     * @return array<int, array{file: File, column: string|null}>
     */
    public static function filesOf(CustomValue $record): array
    {
        $table = $record->custom_table;
        $out = [];
        foreach (FileText::filesOf($record) as $key => $files) {
            $columnName = null;
            if ($key !== FileText::ATTACHMENTS) {
                $columnName = substr(strval($key), strlen(FileText::COLUMN_PREFIX));
                $column = CustomColumn::getEloquent($columnName, $table);
                if (!isset($column) || AiDataFilter::columnExcluded($column) || EncryptedColumns::isEncrypted($column)) {
                    continue;
                }
            }
            foreach ($files as $file) {
                $out[] = ['file' => $file, 'column' => $columnName];
            }
        }
        return $out;
    }

    /**
     * The files as the AI is told of them (the names masked): those whose text it may read (a kind
     * of file whose text is taken) and the others.
     *
     * @return array<int, array{file: string, name: string, column: string|null, text: bool}>
     */
    public static function listed(CustomValue $record): array
    {
        $out = [];
        foreach (static::filesOf($record) as $one) {
            $name = strval($one['file']->filename);
            $out[] = [
                'file' => strval($one['file']->uuid),
                'name' => AiMasking::mask($name),
                'column' => $one['column'],
                'text' => TextExtractor::method($name) !== null,
            ];
        }
        return $out;
    }

    /**
     * The text of the files of a row (the first MAX_FILES whose text is taken), masked, each cut at
     * MAX_TEXT_BYTES; the files not read, and why.
     *
     * @return array{files: array<int, array<string, mixed>>, not_read: array<int, array{name: string, reason: string}>}
     */
    public static function read(CustomValue $record): array
    {
        $files = [];
        $notRead = [];
        foreach (static::filesOf($record) as $one) {
            $file = $one['file'];
            $name = AiMasking::mask(strval($file->filename));
            if (TextExtractor::method(strval($file->filename)) === null) {
                $notRead[] = ['name' => $name, 'reason' => 'no_text'];
                continue;
            }
            if (count($files) >= static::MAX_FILES) {
                $notRead[] = ['name' => $name, 'reason' => 'limit'];
                continue;
            }
            [$text, $status] = FileTextReader::read($file);
            if ($status !== 'done') {
                $notRead[] = ['name' => $name, 'reason' => $status];
                continue;
            }
            $cut = strlen($text) > static::MAX_TEXT_BYTES;
            if ($cut) {
                $text = mb_strcut($text, 0, static::MAX_TEXT_BYTES, 'UTF-8');
            }
            $files[] = [
                'file' => strval($file->uuid),
                'name' => $name,
                'column' => $one['column'],
                'text' => AiMasking::mask($text) . ($cut ? static::CUT_MARK : ''),
                'cut' => $cut,
            ];
            // a file given to AI counts as a row (the daily limits too); its size is in the bytes of the answer
            AiSent::row(strval($record->custom_table_name), 1);
        }
        return ['files' => $files, 'not_read' => $notRead];
    }
}
