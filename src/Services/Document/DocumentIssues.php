<?php

namespace Exceedone\Exment\Services\Document;

use Exceedone\Exment\Enums\FileType;
use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\DocumentIssue;
use Exceedone\Exment\Model\DocumentLayout;
use Exceedone\Exment\Model\File as ExmentFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Issuing a document (forms without templates, phase F4): the PDF of an active layout is kept as
 * an attachment of its record (the attachments of the data page, with their versions), and its
 * SHA-256 is written in document_issues, so that a copy can be checked later to be the one issued
 * (the Electronic Book Preservation Act asks that a change can be found).
 *
 * - Only a user who may change the record issues it (an attachment is a change of the record);
 *   to see the PDF without keeping it (the preview) is enough to read the record (DocumentPrinter).
 * - A document issued again is a new attachment and a new row: the ones before are kept.
 * - Nothing is issued while the feature document_layout is off, nor from a draft.
 */
class DocumentIssues
{
    /**
     * @throws DocumentRenderException
     */
    public static function issue(DocumentLayout $layout, CustomValue $value): DocumentIssue
    {
        if (!DocumentLayouts::enabled()) {
            throw new DocumentRenderException('feature_off');
        }
        if (!static::mayIssue($value)) {
            throw new DocumentRenderException('denied_issue');
        }
        // the checks of the printer: the layout active, the table, the record seen, the seal
        $pdf = DocumentPrinter::pdf($layout, $value);
        // what the PDF shows, kept with it: a mail that sends it shows the same (ISS02990, S5)
        $summary = DocumentPrinter::summary($layout, $value);
        $table = $value->custom_table;

        $file = null;
        try {
            return DB::transaction(function () use ($layout, $value, $table, $pdf, $summary, &$file): DocumentIssue {
                $file = ExmentFile::storeAs(FileType::CUSTOM_VALUE_DOCUMENT, $pdf->content, $table->table_name, $pdf->fileName)
                    ->saveCustomValue($value->id, null, $table);
                $file->saveDocumentModel($value, $pdf->fileName);
                $userId = \Exment::getUserId();
                return DocumentIssue::create([
                    'document_layout_id' => $layout->id,
                    'custom_table_id' => $table->id,
                    'custom_value_id' => $value->id,
                    'file_uuid' => $file->uuid,
                    'file_name' => $pdf->fileName,
                    'sha256' => $pdf->sha256(),
                    'size' => $pdf->size(),
                    'pages' => $pdf->pages,
                    'issued_user_id' => is_numeric($userId) ? (int)$userId : null,
                    'summary' => $summary,
                ]);
            });
        } catch (\Throwable $e) {
            // the rows went back: the PDF written on the disk goes too
            if ($file instanceof ExmentFile) {
                Storage::disk(config('admin.upload.disk'))->delete($file->path);
            }
            throw $e;
        }
    }

    /**
     * Whether the login user may issue a document of the record: change the record.
     */
    public static function mayIssue(CustomValue $value): bool
    {
        $table = $value->custom_table;
        return $table->hasPermission(Permission::AVAILABLE_EDIT_CUSTOM_VALUE)
            && !$value->trashed()
            && $value->enableEdit(true) === true;
    }

    /**
     * Whether the file kept is still the one issued: true, false (changed), null (no file).
     */
    public static function verify(DocumentIssue $issue): ?bool
    {
        $file = $issue->file();
        if (!$file instanceof ExmentFile) {
            return null;
        }
        $disk = Storage::disk(config('admin.upload.disk'));
        if (!$disk->exists($file->path)) {
            return null;
        }
        return hash_equals($issue->sha256, hash('sha256', strval($disk->get($file->path))));
    }

    /**
     * The documents issued from a record, the newest first.
     *
     * @return Collection<int, DocumentIssue>
     */
    public static function ofValue(CustomValue $value): Collection
    {
        return DocumentIssue::query()
            ->where('custom_table_id', $value->custom_table->id)
            ->where('custom_value_id', $value->id)
            ->orderByDesc('id')
            ->get();
    }

    /**
     * The active layouts of the table of a record: the buttons of its data page.
     *
     * @return Collection<int, DocumentLayout>
     */
    public static function buttonsOf(CustomValue $value): Collection
    {
        if (!DocumentLayouts::enabled() || $value->trashed()) {
            return collect();
        }
        return DocumentLayout::query()
            ->where('custom_table_id', $value->custom_table->id)
            ->where('status', DocumentLayout::STATUS_ACTIVE)
            ->orderBy('name')->orderBy('id')
            ->get();
    }
}
