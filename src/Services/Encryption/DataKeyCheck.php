<?php

namespace Exceedone\Exment\Services\Encryption;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Encryption\KeyProviders\KeyProviders;

/**
 * Whether the values kept encrypted can still be read (ISS03002): every key id used by a value
 * of an encrypted column (the rows, deleted ones too) or by a secret of the settings is among the
 * keys of now (DATA_ENCRYPTION_KEYS or the key service), and a few values of each key are read.
 *
 * The result keeps only ids and numbers (never a key, never a value), in the setting
 * "data_key_check", so that the dashboard can tell the system administrators without reading
 * the data again. Run by "php artisan exment:data-key check", the security check and the
 * schedule.
 */
class DataKeyCheck
{
    /** The values of each key that are decrypted. */
    public const SAMPLES = 5;

    /** Rows read at a time. */
    public const CHUNK = 500;

    /**
     * @return array{at: string, provider: string, unavailable: bool, keys: array<int, string>, columns: int, values: int, counts: array<string, int>, missing: array<string, int>, failed: array<string, int>, sampled: int}
     */
    public static function run(int $samples = self::SAMPLES): array
    {
        $keys = DataKeys::all();
        $result = [
            'at' => date('Y-m-d H:i:s'),
            'provider' => KeyProviders::name(),
            'unavailable' => DataKeys::unavailable() !== null,
            'keys' => array_map('strval', array_keys($keys)),
            'columns' => 0,
            'values' => 0,
            'counts' => [],
            'missing' => [],
            'failed' => [],
            'sampled' => 0,
        ];
        $tried = [];
        $look = function ($value) use (&$result, &$tried, $samples) {
            $id = EncryptedValue::keyId($value);
            if (!isset($id)) {
                return;
            }
            $result['values']++;
            $result['counts'][$id] = ($result['counts'][$id] ?? 0) + 1;
            if ($result['unavailable']) {
                // the service is not reached: told by the item "where the keys are", not as lost keys
                return;
            }
            if (!DataKeys::has($id)) {
                $result['missing'][$id] = ($result['missing'][$id] ?? 0) + 1;
                return;
            }
            if (($tried[$id] ?? 0) >= $samples) {
                return;
            }
            $tried[$id] = ($tried[$id] ?? 0) + 1;
            $result['sampled']++;
            if (EncryptedValue::decrypt(strval($value)) === null) {
                $result['failed'][$id] = ($result['failed'][$id] ?? 0) + 1;
            }
        };

        foreach (static::columns() as [$table, $column]) {
            $result['columns']++;
            $name = $column->column_name;
            $after = 0;
            do {
                $rows = \DB::table(getDBTableName($table))->where('id', '>', $after)->orderBy('id')->limit(static::CHUNK)->get(['id', 'value']);
                foreach ($rows as $row) {
                    $after = intval($row->id);
                    $values = json_decode(strval($row->value), true);
                    if (is_array($values) && array_key_exists($name, $values)) {
                        $look($values[$name]);
                    }
                }
            } while (count($rows) === static::CHUNK);
        }

        // the secrets of the settings kept with the keys (ISS02929)
        foreach (\Exceedone\Exment\Services\CoreExtensions::systemSettings() as $name => $setting) {
            if (!boolval(array_get($setting, 'data_key')) || array_get($setting, 'type') !== 'password') {
                continue;
            }
            $look(System::query()->where('system_name', $name)->value('system_value'));
        }

        static::store($result);
        return $result;
    }

    /**
     * Whether the result tells of values that cannot be read.
     *
     * @param array<string, mixed>|null $result
     */
    public static function hasProblem(?array $result): bool
    {
        return isset($result) && (count((array) array_get($result, 'missing', [])) > 0 || count((array) array_get($result, 'failed', [])) > 0);
    }

    /**
     * The last result kept (ids and numbers only), null: not checked yet.
     *
     * @return array<string, mixed>|null
     */
    public static function last(): ?array
    {
        try {
            $last = System::data_key_check();
        } catch (\Throwable $e) {
            return null;
        }
        // a json setting is read as objects
        $last = json_decode(strval(json_encode($last)), true);
        return is_array($last) && isset($last['at']) ? $last : null;
    }

    /**
     * "k1 (3), k2 (1)": the ids of the keys with their numbers of values.
     *
     * @param array<int|string, mixed> $ids
     */
    public static function describe(array $ids): string
    {
        $parts = [];
        foreach ($ids as $id => $count) {
            $parts[] = strval($id) . ' (' . intval($count) . ')';
        }
        return implode(', ', $parts);
    }

    /**
     * The encrypted columns of the site.
     *
     * @return array<int, array{0: CustomTable, 1: CustomColumn}>
     */
    public static function columns(): array
    {
        $list = [];
        foreach (CustomColumn::query()->whereIn('column_type', EncryptedColumns::TYPES)->get() as $column) {
            /** @var CustomColumn $column */
            $table = CustomTable::getEloquent($column->custom_table_id);
            if (isset($table) && EncryptedColumns::isEncrypted($column)) {
                $list[] = [$table, $column];
            }
        }
        return $list;
    }

    /**
     * @param array<string, mixed> $result
     */
    protected static function store(array $result): void
    {
        try {
            System::data_key_check(array_intersect_key($result, array_flip(['at', 'provider', 'unavailable', 'columns', 'values', 'missing', 'failed', 'sampled'])));
        } catch (\Throwable $e) {
            // the result is still returned
        }
    }
}
