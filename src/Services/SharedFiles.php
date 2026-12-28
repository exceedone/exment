<?php

namespace Exceedone\Exment\Services;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\ConditionType;
use Exceedone\Exment\Enums\RelationType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomCopy;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\File as ExmentFile;
use Illuminate\Support\Facades\DB;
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
     * What ahead() found: by the id of a column a data copy fills, the names of files looked for
     * => the ids of the records that show them. null: not in ahead().
     *
     * @var array<int, array<string, array<int, int|string>>>|null
     */
    protected static ?array $found = null;

    /**
     * The files ahead() found nobody else for, to be looked for once more before they leave the
     * disk (kept()): path => their row, and the ids of the columns that may show them.
     *
     * @var array<string, array{row: array<string, mixed>|null, columns: array<int, int>}>
     */
    protected static array $letGo = [];

    /** @var array<string, bool> the files kept() found somebody for, until their own turn to leave the disk comes */
    protected static array $keptNow = [];

    /** @var array<int, array<int, CustomColumn>> columnsCopiedTo() while in ahead() */
    protected static array $copied = [];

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
            // SQL Server gives the number of a file in capitals
            $kept = array_flip(array_map(fn ($uuid) => strtolower(strval($uuid)), $kept));
            foreach (array_diff_key(array_change_key_case($made), $kept) as $path) {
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
            if (isset(static::$found) && !empty($columns = static::columnsCopiedTo($table))) {
                static::$letGo[$path] = ['row' => isset($file) ? $file->getAttributes() : null, 'columns' => array_map('intval', array_keys($columns))];
            }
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
        // the transaction around the save may be rolled back later, after finish()
        UploadCleanup::watch($copy);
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
        $diskName = static::diskName($path);
        $name = addcslashes($diskName, '%_\\');
        foreach (static::columnsCopiedTo($table) as $column) {
            $to = CustomTable::getEloquent($column->custom_table_id);
            if (is_null($to)) {
                continue;
            }
            $ahead = is_null($id) ? null : (static::$found[$column->id][$diskName] ?? null);
            if (isset($ahead)) {
                foreach ($ahead as $found) {
                    // it may have been deleted, or have got another file, since it was looked for
                    if (!($to->id == $table->id && isMatchString($found, $id)) && getModelName($to)::query()->withoutGlobalScopes()
                        ->where('id', $found)->where($column->getQueryKey(), 'LIKE', '%' . $name . '%')->exists()) {
                        return ['parent_type' => $to->table_name, 'parent_id' => $found, 'custom_column_id' => $column->id];
                    }
                }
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
        if (isset(static::$found, static::$copied[$table->id])) {
            return static::$copied[$table->id];
        }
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
        if (isset(static::$found)) {
            static::$copied[$table->id] = $columns;
        }
        return $columns;
    }

    /** At most so many names are looked for by the database; above it the names of the column are read. */
    protected const NAMES_BY_QUERY = 20;

    /**
     * Delete records for good, with the other records that show their files looked for beforehand and
     * together: not one search of a whole table for each file, and none while the transaction of the
     * delete holds its locks.
     *
     * What another user does in between: a copy made then gets a file of its own, as always. A record
     * found here that lost the file since is looked at again (otherUser()). A record that shows the
     * same file since (a plugin, a copy by a user who may not see the first record) keeps it: they
     * are looked for once more, together, after the commit and before the files leave the disk (kept()).
     *
     * @param iterable<CustomValue> $values the records $delete deletes; their child rows are added
     * @param \Closure $delete with its transaction
     * @return mixed what $delete returns
     */
    public static function ahead(iterable $values, \Closure $delete)
    {
        // the delete of a child row, or of one of the records
        if (isset(static::$found)) {
            return $delete();
        }
        static::$found = [];
        static::$copied = [];
        try {
            $names = [];
            foreach ($values as $value) {
                static::namesOf($value, $names);
            }
            $found = [];
            foreach ($names as $columnId => $columnNames) {
                $found[$columnId] = static::lookFor($columnId, array_map('strval', array_keys($columnNames)));
            }
            static::$found = $found;
            return $delete();
        } finally {
            static::$found = null;
            static::$copied = [];
        }
    }

    /**
     * Before files leave the disk, their delete committed: which of them stay, because a record shows
     * them since ahead() looked. That record gets the file.
     *
     * @param array<int, string> $paths
     * @return array<int, string>
     */
    public static function kept(array $paths): array
    {
        // the files of all the records at once, with the first of them
        if (!empty(array_intersect_key(static::$letGo, array_flip($paths)))) {
            $letGo = static::$letGo;
            $keep = $names = [];
            foreach ($letGo as $path => $file) {
                foreach ($file['columns'] as $columnId) {
                    $names[$columnId][static::diskName($path)] = $path;
                }
            }
            foreach ($names as $columnId => $columnNames) {
                $column = CustomColumn::getEloquent($columnId);
                $table = isset($column) ? CustomTable::getEloquent($column->custom_table_id) : null;
                foreach (static::lookFor($columnId, array_map('strval', array_keys($columnNames))) as $name => $ids) {
                    $path = $columnNames[$name];
                    if (empty($ids) || is_null($table) || isset($keep[$path])) {
                        continue;
                    }
                    $row = $letGo[$path]['row'];
                    if (isset($row)) {
                        $files = DB::table((new ExmentFile())->getTable());
                        // its row is there: that delete was rolled back, the file is not on its way
                        if ((clone $files)->where('uuid', $row['uuid'])->exists()) {
                            continue;
                        }
                        $files->insert(array_merge($row, ['parent_type' => $table->table_name, 'parent_id' => $ids[0], 'custom_column_id' => $columnId]));
                    }
                    $keep[$path] = true;
                }
            }
            // what is known of the other files stays: their turn comes after what this delete, or a
            // plugin called by it, deletes in between
            static::$keptNow = $keep + array_diff_key(static::$keptNow, $letGo);
            static::$letGo = [];
        }
        $kept = array_values(array_filter($paths, fn ($path) => isset(static::$keptNow[$path])));
        // told once: the turn of the file has come, and a later delete of it is another one
        static::$keptNow = array_diff_key(static::$keptNow, array_flip($kept));
        return $kept;
    }

    protected static function diskName(string $path): string
    {
        return basename(str_replace('\\', '/', $path));
    }

    /**
     * The names of the files of a record and of its child rows, by the id of each column that may show them.
     *
     * @param array<int, array<string, bool>> $names
     */
    protected static function namesOf(CustomValue $value, array &$names): void
    {
        $table = $value->custom_table;
        $to = static::columnsCopiedTo($table);
        foreach (empty($to) ? [] : $table->custom_columns_cache as $column) {
            if (!ColumnType::isAttachment($column)) {
                continue;
            }
            foreach (toArray(array_get($value->value, $column->column_name)) ?? [] as $path) {
                // a name with other letters is looked for by itself (otherUser())
                if (!is_string($path) || preg_match('/^[A-Za-z0-9_.\-]+$/D', $name = static::diskName($path)) !== 1) {
                    continue;
                }
                foreach ($to as $copied) {
                    $names[intval($copied->id)][$name] = true;
                }
            }
        }
        foreach (CustomRelation::getRelationsByParent($table, RelationType::ONE_TO_MANY) as $relation) {
            if (!static::isCopiedBelow($relation->child_custom_table)) {
                continue;
            }
            foreach ($value->getChildrenValues($relation, true)->withTrashed()->get() as $child) {
                static::namesOf($child, $names);
            }
        }
    }

    /**
     * Whether a data copy copies a file column of the table, or of a table below it.
     *
     * @param array<int, int|string> $seen
     */
    protected static function isCopiedBelow(?CustomTable $table, array $seen = []): bool
    {
        if (is_null($table) || in_array($table->id, $seen)) {
            return false;
        }
        if (count(static::columnsCopiedTo($table)) > 0) {
            return true;
        }
        $seen[] = $table->id;
        foreach (CustomRelation::getRelationsByParent($table, RelationType::ONE_TO_MANY) as $relation) {
            if (static::isCopiedBelow($relation->child_custom_table, $seen)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The records that show these files in a column, read once: those not deleted first.
     *
     * @param array<int, string> $names
     * @return array<string, array<int, int|string>> name => ids, of every name
     */
    protected static function lookFor(int $columnId, array $names): array
    {
        $result = $trashed = array_fill_keys($names, []);
        $column = CustomColumn::getEloquent($columnId);
        $table = isset($column) ? CustomTable::getEloquent($column->custom_table_id) : null;
        if (is_null($column) || is_null($table)) {
            return $result;
        }

        $key = $column->getQueryKey();
        $query = getModelName($table)::query()->withoutGlobalScopes()->toBase()
            ->select(['id', 'deleted_at', $key . ' as shown_files'])->whereNotNull($key);
        if (count($names) <= static::NAMES_BY_QUERY) {
            $query->where(function ($query) use ($key, $names) {
                foreach ($names as $name) {
                    $query->orWhere($key, 'LIKE', '%' . addcslashes($name, '%_\\') . '%');
                }
            });
        }
        $query->chunkById(5000, function ($rows) use (&$result, &$trashed) {
            foreach ($rows as $row) {
                foreach (array_unique(preg_split('/[^A-Za-z0-9_.\-]+/', strval($row->shown_files)) ?: []) as $name) {
                    if (!isset($result[$name])) {
                        continue;
                    }
                    if (is_null($row->deleted_at)) {
                        $result[$name][] = $row->id;
                    } else {
                        $trashed[$name][] = $row->id;
                    }
                }
            }
        });
        foreach ($names as $name) {
            $result[$name] = array_merge($result[$name], $trashed[$name]);
        }
        return $result;
    }
}
