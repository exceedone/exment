<?php

namespace Exceedone\Exment\Services\Meili;

use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\File;
use Exceedone\Exment\Model\System;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The search of the attachments without Meilisearch (ISS02836): the text of each file read
 * (ExtractMeiliFileTextJob) is kept in the table file_texts too, and the search of Exment on the
 * database (CustomValue::getSearchQuery / setSearchQueryOrWhere) also finds the records whose
 * files hold the words, while the full-text search of Meilisearch is not used.
 * - MySQL: MATCH ... AGAINST on the FULLTEXT index with the ngram parser;
 * - MariaDB and the others: LIKE (no ngram parser): slow with much text, said on the settings page.
 * Only the keys of "files" the viewer may read (FileText::readableKeys), as with Meilisearch.
 */
class FileTextDb
{
    public const TABLE = 'file_texts';

    /** @var bool|null whether the table is there (an update not migrated yet: nothing) */
    protected static ?bool $ready = null;

    public static function tableReady(): bool
    {
        if (static::$ready === null) {
            try {
                static::$ready = Schema::hasTable(static::TABLE);
            } catch (\Throwable $e) {
                static::$ready = false;
            }
        }
        return static::$ready;
    }

    /** The text of the files is read, and the table is there. */
    public static function enabled(): bool
    {
        return FileText::enabled() && static::tableReady();
    }

    /** The search uses the table: enabled, and the full-text search of Meilisearch not used. */
    public static function searched(): bool
    {
        if (!static::enabled()) {
            return false;
        }
        try {
            return !boolval(System::meili_global_search());
        } catch (\Throwable $e) {
            return true;
        }
    }

    /** @var string|null for the tests: "like" (InnoDB's FULLTEXT sees no row before the commit) */
    public static $forceMode = null;

    /** "fulltext" on MySQL (the ngram index), "like" on MariaDB and the others. */
    public static function mode(): string
    {
        if (is_string(static::$forceMode)) {
            return static::$forceMode;
        }
        try {
            if (DB::connection()->getDriverName() !== 'mysql') {
                return 'like';
            }
            $version = strval(DB::selectOne('select version() as v')->v ?? '');
            return stripos($version, 'mariadb') === false ? 'fulltext' : 'like';
        } catch (\Throwable $e) {
            return 'like';
        }
    }

    /** The key of a file in the text of its record: __attachments, or __file_<column>. */
    public static function keyOf(File $file): string
    {
        if (!is_nullorempty($file->custom_column_id)) {
            $column = CustomColumn::getEloquent($file->custom_column_id);
            if (isset($column)) {
                return FileText::COLUMN_PREFIX . $column->column_name;
            }
        }
        return FileText::ATTACHMENTS;
    }

    /** Keep the text of a file (an empty text: the row removed). */
    public static function store(File $file, string $text): void
    {
        if (!static::enabled() || is_nullorempty($file->parent_type) || is_nullorempty($file->parent_id)) {
            return;
        }
        if (trim($text) === '') {
            static::forget(strval($file->uuid));
            return;
        }
        DB::table(static::TABLE)->updateOrInsert(['file_uuid' => strval($file->uuid)], [
            'parent_type' => strval($file->parent_type),
            'parent_id' => intval($file->parent_id),
            'file_key' => static::keyOf($file),
            'text' => mb_substr($text, 0, FileText::MAX_CHARS),
            'updated_at' => now(),
            'created_at' => now(),
        ]);
    }

    public static function forget(string $fileUuid): void
    {
        if (static::tableReady() && $fileUuid !== '') {
            DB::table(static::TABLE)->where('file_uuid', $fileUuid)->delete();
        }
    }

    /**
     * An attachment saved or removed (a record of the table document): its text read on the queue,
     * or its row removed. Without Meilisearch nothing else reads the text of the files.
     *
     * @param mixed $model
     */
    public static function handleAttachment($model, string $action): void
    {
        try {
            if (!static::enabled() || !($model instanceof CustomValue) || $model->custom_table->table_name !== SystemTableName::DOCUMENT) {
                return;
            }
            $uuid = strval($model->getValue('file_uuid'));
            if ($uuid === '') {
                return;
            }
            if ($action === 'delete') {
                static::forget($uuid);
                return;
            }
            // with Meilisearch, the sync of the record reads the text (FileText::documentFiles)
            if (!static::searched()) {
                return;
            }
            if (!is_nullorempty($model->parent_type) && !is_nullorempty($model->parent_id)) {
                \Exceedone\Exment\Jobs\ExtractMeiliFileTextJob::dispatch($uuid, strval($model->parent_type), $model->parent_id);
            }
        } catch (\Throwable $e) {
            \Log::warning('[Exment] the text of an attachment was not queued: ' . $e->getMessage());
        }
    }

    /**
     * The ids of the records of a table whose files the viewer may read hold the words.
     *
     * @return \Illuminate\Database\Query\Builder select parent_id
     */
    public static function recordIdsQuery(CustomTable $table, string $q)
    {
        $query = DB::table(static::TABLE)->select('parent_id')->where('parent_type', $table->table_name);
        $keys = FileText::readableKeys($table);
        if ($keys !== null) {
            $query->whereIn('file_key', $keys);
        }
        $q = trim($q);
        if (static::mode() === 'fulltext') {
            // the words as one phrase (the ngram parser cuts them itself)
            $query->whereRaw('MATCH(text) AGAINST (? IN BOOLEAN MODE)', ['"' . str_replace('"', ' ', $q) . '"']);
        } else {
            $query->where('text', 'like', '%' . addcslashes($q, '\\%_') . '%');
        }
        return $query;
    }

    /** For the tests. */
    public static function reset(): void
    {
        static::$ready = null;
        static::$forceMode = null;
    }
}
