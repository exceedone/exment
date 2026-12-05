<?php

namespace Exceedone\Exment\Services\Meili;

use Exceedone\Exment\Enums\FormColumnType;
use Exceedone\Exment\Jobs\ExtractMeiliFileTextJob;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\File;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\FileServer\TextExtractor;
use Illuminate\Support\Facades\Cache;

/**
 * The full-text search of the contents of the files of a record (ISS00051, phase 2): the
 * attachments and the file columns.
 *
 * - Off at first (system setting meili_file_text). On, a document of a record carries the text of
 *   its files under the attribute "files": files.__attachments (the attachments) and
 *   files.__file_<column> (a file column).
 * - The text is never read in a request: map() reads it from the cache only, and a file whose text
 *   is not there yet is queued (ExtractMeiliFileTextJob). The job reads it in a child process with
 *   a time and a memory limit, keeps it in the cache and syncs the record again.
 * - Limits: at most MAX_FILES files of a record, MAX_FILE_BYTES a file, MAX_CHARS characters of
 *   text a record.
 * - A file column a viewer cannot see (hidden or internal in the form the viewer gets) is not
 *   searched for that viewer (readableKeys()); the attachments are seen by whoever sees the record.
 */
class FileText
{
    public const ATTRIBUTE = 'files';
    public const ATTACHMENTS = '__attachments';
    public const COLUMN_PREFIX = '__file_';

    public const MAX_FILES = 20;
    public const MAX_FILE_BYTES = 10 * 1024 * 1024;
    public const MAX_CHARS = 100000;

    /** How long the text of a file is kept in the cache (a file of Exment does not change). */
    public const CACHE_DAYS = 30;

    /** The words of an excerpt of the text of a file. */
    public const CROP_WORDS = 30;

    protected const CACHE_PREFIX = 'exment_meili_file_text_';

    public static function enabled(): bool
    {
        try {
            return boolval(System::meili_file_text());
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * The files of a record: [key => [File, ...]] (key: ATTACHMENTS or COLUMN_PREFIX . column).
     *
     * @return array<string, array<int, File>>
     */
    public static function filesOf(CustomValue $record): array
    {
        $files = File::query()
            ->where('parent_type', $record->custom_table->table_name)
            ->where('parent_id', $record->id)
            ->orderBy('created_at')
            ->limit(static::MAX_FILES)
            ->get();
        $columns = [];
        $out = [];
        foreach ($files as $file) {
            $key = static::ATTACHMENTS;
            if (!is_nullorempty($file->custom_column_id)) {
                $columns[$file->custom_column_id] = $columns[$file->custom_column_id] ?? CustomColumn::getEloquent($file->custom_column_id);
                $column = $columns[$file->custom_column_id];
                if (!isset($column)) {
                    continue;
                }
                $key = static::COLUMN_PREFIX . $column->column_name;
            }
            $out[$key][] = $file;
        }
        return $out;
    }

    /**
     * The attribute "files" of the document of a record, from the cache only. A file whose text is
     * not in the cache is queued (once) and its text comes with the next sync of the record.
     *
     * @return array<string, string>
     */
    public static function documentFiles(CustomValue $record): array
    {
        $out = [];
        $length = 0;
        foreach (static::filesOf($record) as $key => $files) {
            $parts = [];
            foreach ($files as $file) {
                if (TextExtractor::method(strval($file->filename)) === null) {
                    continue;
                }
                $cached = Cache::get(static::cacheKey($file));
                if (!is_array($cached)) {
                    static::queue($file, $record);
                    continue;
                }
                $text = strval($cached['text'] ?? '');
                if ($text === '') {
                    continue;
                }
                $text = mb_substr($text, 0, (int) max(0, static::MAX_CHARS - $length));
                $length += mb_strlen($text);
                $parts[] = $text;
                if ($length >= static::MAX_CHARS) {
                    break;
                }
            }
            if (count($parts) > 0) {
                $out[$key] = implode("\n", $parts);
            }
            if ($length >= static::MAX_CHARS) {
                break;
            }
        }
        return $out;
    }

    /** Keep the text of a file read by the job (an empty text for a file with none). */
    public static function remember(File $file, string $text, string $status): void
    {
        Cache::put(static::cacheKey($file), ['text' => mb_substr($text, 0, static::MAX_CHARS), 'status' => $status], now()->addDays(static::CACHE_DAYS));
        Cache::forget(static::cacheKey($file) . '_queued');
    }

    public static function cacheKey(File $file): string
    {
        return static::CACHE_PREFIX . $file->uuid;
    }

    protected static function queue(File $file, CustomValue $record): void
    {
        // once while it waits in the queue
        if (!Cache::add(static::cacheKey($file) . '_queued', 1, now()->addHour())) {
            return;
        }
        try {
            ExtractMeiliFileTextJob::dispatch(strval($file->uuid), $record->custom_table->table_name, $record->id);
        } catch (\Throwable $e) {
            Cache::forget(static::cacheKey($file) . '_queued');
            \Log::warning('[Meili] could not queue the text of a file: ' . $e->getMessage());
        }
    }

    /**
     * The keys of "files" the viewer may be matched on in a table: the attachments, and the file
     * columns shown to the viewer. Null: all (an administrator, or no file column hidden).
     *
     * @return array<int, string>|null
     */
    public static function readableKeys(CustomTable $table): ?array
    {
        $user = \Exment::user();
        if (!$user || $user->isAdministrator()) {
            return null;
        }
        $keys = [static::ATTACHMENTS];
        $hidden = false;
        foreach ($table->custom_columns as $column) {
            if ($column->column_type !== \Exceedone\Exment\Enums\ColumnType::FILE) {
                continue;
            }
            if (static::isHiddenColumn($table, $column)) {
                $hidden = true;
                continue;
            }
            $keys[] = static::COLUMN_PREFIX . $column->column_name;
        }
        return $hidden ? $keys : null;
    }

    /** The characters of an excerpt before and after the first highlight. */
    public const EXCERPT_BEFORE = 40;
    public const EXCERPT_AFTER = 80;

    /**
     * The words around the first highlight of a highlighted text, by characters (any language,
     * with or without spaces), with "…" where it was cut. A highlight is never cut in two: the
     * cut is outside the tags.
     */
    public static function excerpt(string $text, string $pre, string $post): string
    {
        $at = $pre !== '' ? mb_strpos($text, $pre) : false;
        if ($at === false) {
            return mb_strlen($text) > static::EXCERPT_BEFORE + static::EXCERPT_AFTER
                ? mb_substr($text, 0, static::EXCERPT_BEFORE + static::EXCERPT_AFTER) . '…'
                : $text;
        }
        $end = mb_strpos($text, $post, $at);
        $end = $end === false ? $at + mb_strlen($pre) : $end + mb_strlen($post);
        $from = (int) max(0, $at - static::EXCERPT_BEFORE);
        $to = (int) min(mb_strlen($text), $end + static::EXCERPT_AFTER);
        // not inside another highlight: back to its start, on to its end
        $openBefore = mb_strrpos(mb_substr($text, 0, $from), $pre);
        $closeBefore = mb_strrpos(mb_substr($text, 0, $from), $post);
        if ($openBefore !== false && ($closeBefore === false || $closeBefore < $openBefore)) {
            $from = $openBefore;
        }
        $nextOpen = mb_strpos($text, $pre, $end);
        if ($nextOpen !== false && $nextOpen < $to) {
            $nextClose = mb_strpos($text, $post, $nextOpen);
            if ($nextClose !== false && $nextClose + mb_strlen($post) > $to) {
                $to = $nextClose + mb_strlen($post);
            }
        }
        return ($from > 0 ? '…' : '') . mb_substr($text, $from, $to - $from) . ($to < mb_strlen($text) ? '…' : '');
    }

    /**
     * All the keys of "files" in a table: the attachments and every file column. Meilisearch matches
     * nested names in attributesToSearchOn ("files.__attachments"), but nothing for the parent
     * alone ("files"): a list of what to search on names each key.
     *
     * @return array<int, string>
     */
    public static function allKeys(CustomTable $table): array
    {
        $keys = [static::ATTACHMENTS];
        foreach ($table->custom_columns as $column) {
            if ($column->column_type === \Exceedone\Exment\Enums\ColumnType::FILE) {
                $keys[] = static::COLUMN_PREFIX . $column->column_name;
            }
        }
        return $keys;
    }

    /**
     * Whether a file column is hidden from the viewer: not in the form the viewer gets, or there
     * as hidden or internal. Fails closed (an error: hidden).
     */
    public static function isHiddenColumn(CustomTable $table, CustomColumn $column): bool
    {
        try {
            $form = $table->getPriorityForm();
            foreach ($form->custom_form_blocks as $block) {
                if (!boolval($block->available)) {
                    continue;
                }
                foreach ($block->custom_form_columns as $formColumn) {
                    if (intval($formColumn->form_column_type) !== FormColumnType::COLUMN || intval($formColumn->form_column_target_id) !== intval($column->id)) {
                        continue;
                    }
                    $options = (array) ($formColumn->options ?? []);
                    return boolval($options['hidden'] ?? false) || boolval($options['internal'] ?? false);
                }
            }
            return true;
        } catch (\Throwable $e) {
            return true;
        }
    }

    /** Whether a key of "files" may be shown to the viewer in a table. */
    public static function isReadableKey(CustomTable $table, string $key): bool
    {
        $keys = static::readableKeys($table);
        return $keys === null || in_array($key, $keys, true);
    }

    /**
     * The attributes Meilisearch crops in an excerpt: the texts of the files are long.
     *
     * @return array<int, string>
     */
    public static function cropAttributes(): array
    {
        return static::enabled() ? [static::ATTRIBUTE] : [];
    }
}
