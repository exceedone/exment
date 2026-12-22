<?php

namespace Exceedone\Exment\Services;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\ConditionType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomCopy;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\File as ExmentFile;
use Illuminate\Support\Facades\Storage;

/**
 * A file of a file or image column belongs to one record (the row of the table files names it).
 *
 * - A record made from another one (the data copy, an import with the address of a file) gets a
 *   file of its own: own().
 * - The records made before that keep the path of the file of the record they were made from:
 *   before a file is deleted, keep() tells whether another record still shows it, and gives the
 *   file to that record when it was the one of the record that lets it go.
 */
class SharedFiles
{
    /** @var array<string, string> the files made by own(), uuid => path */
    protected static array $made = [];

    /**
     * Give a record that is about to be saved files of its own in the place of those of another record.
     *
     * A file of a record the user may not see is not copied (the path stays, as it was). A file that
     * is not on the disk is left out, with a line in the log.
     *
     * @param array<int, string>|null $columnNames only these columns
     */
    public static function own(CustomValue $value, ?array $columnNames = null): void
    {
        foreach ($value->custom_table->custom_columns_cache as $column) {
            $name = $column->column_name;
            if (!ColumnType::isAttachment($column) || (isset($columnNames) && !in_array($name, $columnNames, true))) {
                continue;
            }
            $current = array_get($value->value, $name);
            if (is_nullorempty($current)) {
                continue;
            }
            $paths = toArray($current) ?? [];
            $owned = array_values(array_filter(array_map(function ($path) use ($value, $column) {
                return static::ownPath($value, $column, $path);
            }, $paths)));
            if ($owned !== array_values($paths)) {
                $value->setValue($name, is_array($current) || $current instanceof \Illuminate\Support\Collection ? $owned : ($owned[0] ?? null));
            }
        }
    }

    /**
     * The save of the records given their own files is over: with an error, the files made for them
     * are removed (their rows went back with the save).
     */
    public static function finish(bool $saved): void
    {
        $made = static::$made;
        static::$made = [];
        if ($saved || empty($made)) {
            return;
        }
        try {
            // from the database that is written to: a replica may be behind
            $kept = ExmentFile::query()->useWritePdo()->whereIn('uuid', array_keys($made))->pluck('uuid')->all();
            foreach (array_diff_key($made, array_flip($kept)) as $path) {
                Storage::disk(config('admin.upload.disk'))->delete($path);
            }
        } catch (\Throwable $e) {
            // a file too many does no harm
            \Log::warning('[Exment] the files of a copy that was not saved could not be removed: ' . $e->getMessage());
        }
    }

    /**
     * Whether a file stays when a record does not show it any more: it is the file of another
     * record, or a record made from this one still shows it. That record gets the file, so that it
     * is still opened with the rights of that record, and goes with it later.
     *
     * The records are looked through only when a data copy copies a file column of the table.
     *
     * @param ExmentFile|null $file the row of the file, null when it has none
     * @param mixed $path the path in the column
     * @param mixed $id the id of the record, null when it is not known
     */
    public static function keep(?ExmentFile $file, $path, ?CustomTable $table, $id): bool
    {
        if (!is_string($path) || $path === '' || is_null($table)) {
            return false;
        }
        if (isset($file) && !is_nullorempty($file->parent_type) && !is_nullorempty($file->parent_id)
            && !($file->parent_type === $table->table_name && (is_null($id) || isMatchString($file->parent_id, $id)))) {
            return true;
        }

        $user = static::otherUser($path, $table, $id);
        if (is_null($user)) {
            return false;
        }
        if (isset($file)) {
            $file->fill($user)->save();
        }
        return true;
    }

    /**
     * Whether a data copy copies a file column of the table: records made by it before may show
     * the files of its records.
     */
    public static function isCopied(CustomTable $table): bool
    {
        return count(static::columnsCopiedTo($table)) > 0;
    }

    /**
     * @param CustomColumn $column
     * @param mixed $path
     * @return mixed the path of the file of the record, null: none
     */
    protected static function ownPath(CustomValue $value, $column, $path)
    {
        $file = is_string($path) ? ExmentFile::getData($path) : null;
        if (is_null($file) || is_nullorempty($file->parent_type) || is_nullorempty($file->parent_id)) {
            return $path;
        }
        $table = $value->custom_table;
        if ($value->exists && $file->parent_type === $table->table_name && isMatchString($file->parent_id, $value->id)) {
            return $path;
        }
        if (!static::mayRead($file)) {
            return $path;
        }

        $disk = Storage::disk(config('admin.upload.disk'));
        if (!$disk->exists($file->path)) {
            \Log::warning('[Exment] a record was copied without a file that is not on the disk: ' . $file->path);
            return null;
        }
        $copy = ExmentFile::saveFileInfo($file->file_type, $table->table_name, ['filename' => $file->filename]);
        static::$made[strval($copy->uuid)] = strval($copy->path);
        static::copyOnDisk($disk, strval($file->path), strval($copy->path));
        // the save gives the file to the record
        \Exment::setFileRequestSession($copy, $column->column_name, $table, false);
        return $copy->path;
    }

    /**
     * On the storage itself (S3: nothing is downloaded); as a stream when the storage refuses that.
     *
     * @param \Illuminate\Contracts\Filesystem\Filesystem $disk
     */
    protected static function copyOnDisk($disk, string $from, string $to): void
    {
        try {
            if ($disk->copy($from, $to)) {
                return;
            }
        } catch (\Throwable $e) {
            \Log::info('[Exment] a file is copied as a stream: ' . $e->getMessage());
        }
        $stream = $disk->readStream($from);
        try {
            if (!is_resource($stream) || !$disk->writeStream($to, $stream)) {
                throw new \RuntimeException("The file could not be copied: {$from}");
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    protected static function mayRead(ExmentFile $file): bool
    {
        if (is_null(\Exment::user())) {
            // a command
            return app()->runningInConsole();
        }
        $table = CustomTable::getEloquent($file->parent_type);
        return isset($table) && boolval($table->hasPermissionData($file->parent_id));
    }

    /**
     * A record that shows the file: one a data copy may have made from this record.
     *
     * @param mixed $id
     * @return array<string, mixed>|null the columns of the row of the file
     */
    protected static function otherUser(string $path, CustomTable $table, $id): ?array
    {
        // the name on the disk is a uuid: it is in the text of a single and of a multiple column
        $name = addcslashes(basename(str_replace('\\', '/', $path)), '%_\\');
        foreach (static::columnsCopiedTo($table) as $column) {
            $to = CustomTable::getEloquent($column->custom_table_id);
            if (is_null($to)) {
                continue;
            }
            $ids = getModelName($to)::query()->withoutGlobalScopes()
                ->where($column->getQueryKey(), 'LIKE', '%' . $name . '%')
                ->orderByRaw('CASE WHEN deleted_at IS NULL THEN 0 ELSE 1 END')->orderBy('id')
                ->limit(2)->pluck('id');
            if ($to->id == $table->id) {
                // the record itself; when it is not known, one of the two is
                $ids = is_null($id) ? $ids->slice(1) : $ids->reject(function ($found) use ($id) {
                    return isMatchString($found, $id);
                });
            }
            if ($ids->isNotEmpty()) {
                return ['parent_type' => $to->table_name, 'parent_id' => $ids->first(), 'custom_column_id' => $column->id];
            }
        }
        return null;
    }

    /**
     * The file columns the data copies fill from this table, also through other tables.
     *
     * @return array<int, CustomColumn>
     */
    protected static function columnsCopiedTo(CustomTable $table): array
    {
        $columns = [];
        $seen = [];
        $next = [$table->id];
        while (!empty($next)) {
            $seen = array_merge($seen, $next);
            $copies = CustomCopy::query()->whereIn('from_custom_table_id', $next)->with('custom_copy_columns')->get();
            $next = [];
            foreach ($copies as $copy) {
                foreach ($copy->custom_copy_columns as $copyColumn) {
                    if (strval($copyColumn->to_column_type) !== ConditionType::COLUMN) {
                        continue;
                    }
                    $column = CustomColumn::getEloquent($copyColumn->to_column_target_id);
                    if (!isset($column) || !ColumnType::isAttachment($column)) {
                        continue;
                    }
                    $columns[$column->id] = $column;
                    if (!in_array($column->custom_table_id, $seen) && !in_array($column->custom_table_id, $next)) {
                        $next[] = $column->custom_table_id;
                    }
                }
            }
        }
        return $columns;
    }
}
