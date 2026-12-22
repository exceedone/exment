<?php

namespace Exceedone\Exment\Services;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\CustomValueAuthoritable;
use Exceedone\Exment\Model\DocumentVersion;
use Exceedone\Exment\Model\File as ExmentFile;
use Exceedone\Exment\Revisionable\Revision;
use Exceedone\Exment\Services\Meili\FileTextDb;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What goes with a record deleted for good (CustomValue::deleteFile() and deleteRelationValues()):
 * its comments, its attachments with their older versions, and the files of its file columns.
 *
 * - The comments and attachments put in the trash before go too: nothing could bring them back
 *   once their record is gone.
 * - They are deleted together, with a few statements however many there are, without a model event
 *   for each one: the deleted event of the record (and CustomValueForceDeleted) tells of them all.
 * - A file another record still uses stays (keepShared()).
 * - The files leave the disk once the transaction of the delete has committed.
 *
 * The trash and the restore do not come here. The logs, the notifications and the records of the
 * documents issued stay as they are.
 */
class RecordPurge
{
    protected const CHUNK = 500;

    /**
     * The comments of the record.
     */
    public static function comments(CustomValue $value): void
    {
        static::deleteRows(SystemTableName::COMMENT, static::attached(SystemTableName::COMMENT, $value)->pluck('id'));
    }

    /**
     * The files of the file columns, the attachments with their older versions, and the text of the
     * files kept for the search.
     */
    public static function files(CustomValue $value): void
    {
        $columnFiles = static::columnFiles($value);

        $documents = static::attached(SystemTableName::DOCUMENT, $value)->get();
        $ids = $documents->pluck('id');
        $uuids = $documents->map(function ($document) {
            return strval(array_get($document->value, 'file_uuid'));
        });
        if (DocumentVersionService::available()) {
            foreach ($ids->chunk(static::CHUNK) as $chunk) {
                $uuids = $uuids->merge(DocumentVersion::query()->whereIn('document_id', $chunk->all())->pluck('file_uuid'));
            }
        }

        $files = $columnFiles->keyBy('uuid');
        foreach ($uuids->filter()->unique()->chunk(static::CHUNK) as $chunk) {
            foreach (ExmentFile::query()->whereIn('uuid', $chunk->all())->get() as $file) {
                $files[$file->uuid] = $file;
            }
        }
        $files = static::keepShared($value, $files, $columnFiles, $ids);

        if (DocumentVersionService::available()) {
            foreach ($ids->chunk(static::CHUNK) as $chunk) {
                DocumentVersion::query()->whereIn('document_id', $chunk->all())->delete();
            }
        }
        static::deleteRows(SystemTableName::DOCUMENT, $ids);

        if (FileTextDb::tableReady()) {
            DB::table(FileTextDb::TABLE)->where('parent_type', $value->custom_table->table_name)->where('parent_id', $value->id)->delete();
        }
        ExmentFile::deleteAfterCommit($files);
    }

    /**
     * The comments or the attachments of the record: every one, whoever the user is, those in the
     * trash too.
     *
     * @return \Illuminate\Database\Eloquent\Builder<CustomValue>
     */
    protected static function attached(string $tableName, CustomValue $value)
    {
        return getModelName($tableName)::query()->withoutGlobalScopes()
            ->where('parent_type', $value->custom_table->table_name)
            ->where('parent_id', $value->id);
    }

    /**
     * Delete rows of the comments or the attachments, with their revisions and shares.
     *
     * @param Collection<int, mixed> $ids
     */
    protected static function deleteRows(string $tableName, Collection $ids): void
    {
        foreach ($ids->chunk(static::CHUNK) as $chunk) {
            $chunk = $chunk->values()->all();
            Revision::query()->where('revisionable_type', $tableName)->whereIn('revisionable_id', $chunk)->delete();
            CustomValueAuthoritable::query()->where('parent_type', $tableName)->whereIn('parent_id', $chunk)->delete();
            // not through the model: its delete would only mark the rows as deleted
            DB::table(getDBTableName($tableName))->whereIn('id', $chunk)->delete();
        }
    }

    /**
     * The files in the file columns of the record.
     *
     * @return Collection<int, ExmentFile>
     */
    protected static function columnFiles(CustomValue $value): Collection
    {
        $files = collect();
        foreach ($value->custom_table->custom_columns_cache as $column) {
            if (!ColumnType::isAttachment($column)) {
                continue;
            }
            foreach (toArray(array_get($value->value, $column->column_name)) ?? [] as $path) {
                $file = ExmentFile::getData($path);
                if (isset($file)) {
                    $files->push($file);
                }
            }
        }
        return $files;
    }

    /**
     * Leave out the files another record still uses: a file of another record, a file attached to
     * another record too, and a file a data copy put in the record it made (SharedFiles). The last
     * two are given to that record, so that it can still be opened there, and goes with it later.
     *
     * @param Collection<string, ExmentFile> $files by uuid
     * @param Collection<int, ExmentFile> $columnFiles
     * @param Collection<int, mixed> $documentIds the attachments of the record
     * @return Collection<string, ExmentFile>
     */
    protected static function keepShared(CustomValue $value, Collection $files, Collection $columnFiles, Collection $documentIds): Collection
    {
        $tableName = $value->custom_table->table_name;
        $files = $files->reject(function (ExmentFile $file) use ($value, $tableName) {
            return !is_nullorempty($file->parent_type) && !is_nullorempty($file->parent_id)
                && !($file->parent_type === $tableName && isMatchString($file->parent_id, $value->id));
        });

        // a record made by a data copy may show the file of a column
        $columnUuids = $columnFiles->pluck('uuid')->all();
        $files = $files->reject(function (ExmentFile $file) use ($value, $columnUuids) {
            return in_array($file->uuid, $columnUuids, true) && SharedFiles::keep($file, $file->path, $value->custom_table, $value->id);
        });

        foreach (static::otherAttachments($files->keys(), $documentIds) as $uuid => $user) {
            $file = $files->pull($uuid);
            if (isset($file)) {
                $file->fill($user)->save();
            }
        }
        return $files;
    }

    /**
     * The records whose attachments (or older versions) are these files, other than the ones given.
     *
     * @param Collection<int, string> $uuids
     * @param Collection<int, mixed> $documentIds
     * @return array<string, array<string, mixed>> uuid => the columns of the file
     */
    protected static function otherAttachments(Collection $uuids, Collection $documentIds): array
    {
        $result = [];
        $own = $documentIds->flip();
        $model = getModelName(SystemTableName::DOCUMENT);
        $key = CustomColumn::getEloquent('file_uuid', SystemTableName::DOCUMENT)->getIndexQueryKey();
        $add = function ($document, string $uuid) use (&$result, $own) {
            if (!$own->has($document->id) && !is_nullorempty($document->parent_id)) {
                $result[$uuid] = ['parent_type' => $document->parent_type, 'parent_id' => $document->parent_id];
            }
        };
        foreach ($uuids->chunk(static::CHUNK) as $chunk) {
            foreach ($model::query()->withoutGlobalScopes()->whereNull('deleted_at')->whereIn($key, $chunk->values()->all())->get() as $document) {
                $add($document, strval(array_get($document->value, 'file_uuid')));
            }
            if (!DocumentVersionService::available()) {
                continue;
            }
            $versions = DocumentVersion::query()->whereIn('file_uuid', $chunk->values()->all())->get()->reject(function ($version) use ($own) {
                return $own->has($version->document_id);
            });
            if ($versions->isEmpty()) {
                continue;
            }
            $documents = $model::query()->withoutGlobalScopes()->whereNull('deleted_at')->whereIn('id', $versions->pluck('document_id')->all())->get()->keyBy('id');
            foreach ($versions as $version) {
                if ($documents->has($version->document_id)) {
                    $add($documents->get($version->document_id), $version->file_uuid);
                }
            }
        }
        return $result;
    }
}
