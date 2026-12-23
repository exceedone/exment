<?php

namespace Exceedone\Exment\Services\Encryption;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;

/**
 * The ids of the keys used by the stored values, for "exment:data-key generate": a new key never
 * gets the id of a key that encrypted values kept here (a lost key too).
 */
class UsedDataKeys
{
    /** Rows (or revisions) read at a time. */
    public const CHUNK = 500;

    /**
     * The ids used by the rows of the tables with an encrypted column (deleted ones too), their
     * revisions, and the secrets of the settings kept with the keys. Nothing is decrypted: only
     * the rows with an encrypted value are read, and the id is taken from the text
     * ("enc:v1:<id>:...").
     *
     * @return array<int, string> sorted
     */
    public static function ids(): array
    {
        $ids = [];
        $collect = function ($text) use (&$ids) {
            if (!is_string($text) || !str_contains($text, EncryptedValue::PREFIX)) {
                return;
            }
            if (preg_match_all('/' . preg_quote(EncryptedValue::PREFIX, '/') . '([a-z0-9]{1,16}):/', $text, $matches) > 0) {
                foreach ($matches[1] as $id) {
                    $ids[$id] = true;
                }
            }
        };
        $like = '%' . EncryptedValue::PREFIX . '%';

        foreach (static::tables() as $table) {
            $after = 0;
            do {
                $rows = \DB::table(getDBTableName($table))->where('id', '>', $after)->where('value', 'like', $like)
                    ->orderBy('id')->limit(static::CHUNK)->get(['id', 'value']);
                foreach ($rows as $row) {
                    $after = intval($row->id);
                    $collect($row->value);
                }
            } while (count($rows) === static::CHUNK);

            $after = 0;
            do {
                $revisions = \DB::table('revisions')->whereIn('revisionable_type', ColumnConverter::revisionTypes($table))->where('key', 'value')
                    ->where('id', '>', $after)
                    ->where(function ($query) use ($like) {
                        $query->where('old_value', 'like', $like)->orWhere('new_value', 'like', $like);
                    })
                    ->orderBy('id')->limit(static::CHUNK)->get(['id', 'old_value', 'new_value']);
                foreach ($revisions as $revision) {
                    $after = intval($revision->id);
                    $collect($revision->old_value);
                    $collect($revision->new_value);
                }
            } while (count($revisions) === static::CHUNK);
        }

        // the secrets of the settings kept with the keys (ISS02929)
        foreach (\Exceedone\Exment\Services\CoreExtensions::systemSettings() as $name => $setting) {
            if (boolval(array_get($setting, 'data_key')) && array_get($setting, 'type') === 'password') {
                $collect(System::query()->where('system_name', $name)->value('system_value'));
            }
        }

        $ids = array_map('strval', array_keys($ids));
        sort($ids);
        return $ids;
    }

    /**
     * The tables with an encrypted column.
     *
     * @return array<int, CustomTable>
     */
    protected static function tables(): array
    {
        $tables = [];
        foreach (CustomColumn::query()->whereIn('column_type', EncryptedColumns::TYPES)->get() as $column) {
            /** @var CustomColumn $column */
            $table = CustomTable::getEloquent($column->custom_table_id);
            if (isset($table) && EncryptedColumns::isEncrypted($column)) {
                $tables[$table->id] = $table;
            }
        }
        return array_values($tables);
    }
}
