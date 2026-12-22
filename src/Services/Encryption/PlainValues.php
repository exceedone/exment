<?php

namespace Exceedone\Exment\Services\Encryption;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\DeletedArchive;

/**
 * The values of the encrypted columns that are not in the encrypted form yet (e.g. written by an SQL). For
 * php artisan exment:encrypt-column (--check: counted only). They are read as any other value; ColumnConverter
 * converts them.
 */
class PlainValues
{
    /**
     * The tables with an encrypted column.
     *
     * @return array<int, CustomTable>
     */
    public static function tables(?CustomTable $only = null): array
    {
        $tables = [];
        foreach (CustomColumn::query()->whereIn('column_type', EncryptedColumns::TYPES)->orderBy('custom_table_id')->get() as $column) {
            /** @var CustomColumn $column */
            if (!EncryptedColumns::isEncrypted($column) || (isset($only) && $only->id != $column->custom_table_id)) {
                continue;
            }
            $table = CustomTable::getEloquent($column->custom_table_id);
            if (isset($table)) {
                $tables[$table->id] = $table;
            }
        }
        return array_values($tables);
    }

    /**
     * Count the values not converted yet of the rows and of their history, or convert them: only one that is so when it is
     * written, a part of the rows at a time (ColumnConverter), so no table is locked long and no save is lost. It may be
     * stopped, and run again. Nothing else of the row is touched (the date of the update, the history, a notification).
     *
     * @param string|null $column only this one
     * @param float|null $until stop then (microtime(true); each part is written for itself), null: to the end
     * @param int|null $left how many are left when it stopped, -1: not all was looked at; 0: done
     * @return array<string, array{rows: int, revisions: int}> "table.column" => how many
     * @throws \RuntimeException when $write and there is no key, or it does not fit the values: nothing is changed then
     */
    public static function run(?CustomTable $only, ?string $column, bool $write, ?float $until = null, ?int &$left = null): array
    {
        $left = 0;
        $found = [];
        $samples = [];
        $tables = [];
        foreach (static::tables($only) as $table) {
            if ($until !== null && microtime(true) >= $until) {
                $left = -1;
                break;
            }
            foreach (static::count($table, $samples, $until, $left) as $name => $counts) {
                if ((isset($column) && $column !== $name) || array_sum($counts) === 0) {
                    continue;
                }
                $found[$table->table_name . '.' . $name] = $counts;
                $tables[] = [$table, $name];
            }
        }
        if ($write && count($tables) > 0) {
            static::assertKey($samples);
            foreach ($tables as [$table, $name]) {
                $counts = $found[$table->table_name . '.' . $name];
                $converted = $until !== null && microtime(true) >= $until
                    ? ['converted' => 0, 'done' => false]
                    : ColumnConverter::all($table, $name, true, ColumnConverter::CHUNK, true, $until);
                if (!$converted['done'] && $left >= 0) {
                    $left += max(1, array_sum($counts) - $converted['converted']);
                }
            }
        }
        return $found;
    }

    /**
     * After rows were put into a table around the model (the restore of an archive): convert what is not in the encrypted
     * form yet. Never the end of the restore: a failure is logged (the next update looks again).
     */
    public static function afterRestore(CustomTable $table): void
    {
        try {
            if (count(static::tables($table)) > 0) {
                static::run($table, null, true);
            }
        } catch (\Throwable $e) {
            \Log::warning("[Exment] the encrypted columns of {$table->table_name} were not checked after the restore: " . $e->getMessage());
        }
    }

    /**
     * There is a key, and it is the one of the values that are encrypted already: with another one, some values would be
     * readable with the one and some with the other.
     *
     * @param array<string, string> $samples key id => an encrypted value
     */
    protected static function assertKey(array $samples): void
    {
        if (!DataKeys::hasKey()) {
            throw new \RuntimeException('No key: set DATA_ENCRYPTION_KEYS first (php artisan exment:data-key generate).');
        }
        $current = DataKeys::currentId();
        $try = isset($samples[$current]) ? [$samples[$current]] : array_values($samples);
        foreach ($try as $value) {
            if (EncryptedValue::decrypt($value) !== null) {
                return;
            }
        }
        if (count($try) > 0) {
            throw new \RuntimeException('The key (DATA_ENCRYPTION_KEYS) is not the one of the values that are encrypted: nothing was changed.');
        }
    }

    /**
     * How many rows (deleted ones too) and entries of the history have a plain value, for each encrypted column.
     *
     * @param array<string, string> $samples key id => a value encrypted with it (added)
     * @param int|null $left -1 when it stopped at $until
     * @return array<string, array{rows: int, revisions: int}>
     */
    public static function count(CustomTable $table, array &$samples = [], ?float $until = null, ?int &$left = null): array
    {
        $names = EncryptedColumns::namesOf($table);
        $inRows = $inRevisions = array_fill_keys($names, 0);
        // a table without the JSON copy of the single-valued columns: the value is in the typed column (ShadowFreeRows)
        $lackCopy = \Exceedone\Exment\Services\Storage\ShadowFreeRows::lackCopy($table);
        $select = $lackCopy
            ? array_merge(['id'], \Exceedone\Exment\Services\Storage\ShadowFreeRows::valueColumns($table, getDBTableName($table)))
            : ['id', 'value'];
        $read = fn (\stdClass $row) => $lackCopy
            ? \Exceedone\Exment\Services\Storage\ShadowFreeRows::storedValue($table, $row)
            : json_decode(strval($row->value), true);
        $after = 0;
        do {
            $rows = \DB::table(getDBTableName($table))->where('id', '>', $after)->orderBy('id')->limit(ColumnConverter::CHUNK)->get($select);
            foreach ($rows as $row) {
                $after = intval($row->id);
                $values = $read($row);
                foreach (static::plainNames($values, $names) as $name) {
                    $inRows[$name]++;
                }
                foreach (is_array($values) ? $names : [] as $name) {
                    $id = EncryptedValue::keyId($values[$name] ?? null);
                    if (isset($id)) {
                        $samples[$id] = $samples[$id] ?? strval($values[$name]);
                    }
                }
            }
            if ($until !== null && microtime(true) >= $until) {
                $left = -1;
                break;
            }
        } while (count($rows) === ColumnConverter::CHUNK);

        $after = 0;
        do {
            $revisions = \DB::table('revisions')->where('revisionable_type', ColumnConverter::morphClass($table))->where('key', 'value')
                ->where('id', '>', $after)->orderBy('id')->limit(ColumnConverter::CHUNK)->get(['id', 'old_value', 'new_value']);
            foreach ($revisions as $revision) {
                $after = intval($revision->id);
                $plain = array_merge(
                    static::plainNames(json_decode(strval($revision->old_value), true), $names),
                    static::plainNames(json_decode(strval($revision->new_value), true), $names)
                );
                foreach (array_unique($plain) as $name) {
                    $inRevisions[$name]++;
                }
            }
            if ($until !== null && microtime(true) >= $until) {
                $left = -1;
                break;
            }
        } while (count($revisions) === ColumnConverter::CHUNK);
        $counts = [];
        foreach ($names as $name) {
            $counts[$name] = ['rows' => $inRows[$name], 'revisions' => $inRevisions[$name]];
        }
        return $counts;
    }

    /**
     * The archives of the rows deleted for good (exment:trash-purge) with a plain value of an encrypted column, in the row
     * or in a row under it.
     *
     * @param CustomTable|null $only the archives of the rows of a table
     * @param bool $write encrypt them
     * @return int how many
     */
    public static function archives(?CustomTable $only = null, bool $write = false): int
    {
        if (count(static::tables()) === 0 || !hasTable(DeletedArchive::TABLE)) {
            return 0;
        }
        if ($write) {
            $samples = [];
            foreach (static::tables() as $table) {
                static::count($table, $samples);
            }
            static::assertKey($samples);
        }
        $count = 0;
        $query = DeletedArchive::query();
        if (isset($only)) {
            $query->where('custom_table_name', $only->table_name);
        }
        $query->chunkById(50, function ($archives) use (&$count, $write) {
            foreach ($archives as $archive) {
                /** @var DeletedArchive $archive */
                $name = strval($archive->custom_table_name);
                $row = static::archivedRow([
                    'table_name' => $name,
                    'value' => $archive->value['value'] ?? null,
                    'revisions' => $archive->revisions,
                    'children' => $archive->children,
                ], $write);
                if (!$row['plain']) {
                    continue;
                }
                $count++;
                if ($write) {
                    $archive->value = array_merge((array)$archive->value, ['value' => $row['row']['value']]);
                    $archive->revisions = $row['row']['revisions'];
                    $archive->children = $row['row']['children'];
                    $archive->save();
                }
            }
        });
        return $count;
    }

    /**
     * @param array<string, mixed> $row the row of an archive, or a row under it
     * @return array{plain: bool, row: array<string, mixed>} encrypted when $write
     */
    protected static function archivedRow(array $row, bool $write): array
    {
        $plain = false;
        $names = EncryptedColumns::namesOf(CustomTable::getEloquent(strval($row['table_name'] ?? '')));
        $convert = function ($values) use (&$plain, $names, $write) {
            foreach (static::plainNames($values, $names) as $name) {
                $plain = true;
                if ($write) {
                    $values[$name] = EncryptedValue::encrypt(strval($values[$name]));
                }
            }
            return $values;
        };
        $row['value'] = $convert($row['value'] ?? null);
        foreach (is_array($row['revisions'] ?? null) ? $row['revisions'] : [] as $i => $revision) {
            foreach (($revision['key'] ?? null) === 'value' ? ['old_value', 'new_value'] : [] as $field) {
                $values = json_decode(strval($revision[$field] ?? ''), true);
                if (count(static::plainNames($values, $names)) > 0) {
                    $row['revisions'][$i][$field] = json_encode($convert($values));
                }
            }
        }
        foreach (is_array($row['children'] ?? null) ? $row['children'] : [] as $i => $child) {
            $done = static::archivedRow((array)$child, $write);
            $plain = $plain || $done['plain'];
            $row['children'][$i] = $done['row'];
        }
        return ['plain' => $plain, 'row' => $row];
    }

    /**
     * The encrypted columns with a plain value.
     *
     * @param mixed $values
     * @param array<int, string> $names
     * @return array<int, string>
     */
    protected static function plainNames($values, array $names): array
    {
        $plain = [];
        foreach (is_array($values) ? $names : [] as $name) {
            $value = $values[$name] ?? null;
            if (is_int($value) || is_float($value) || (is_string($value) && $value !== '' && !EncryptedValue::isEncrypted($value))) {
                $plain[] = $name;
            }
        }
        return $plain;
    }
}
