<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Exceptions\StorageConversionException;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Services\Encryption\EncryptedColumns;
use Illuminate\Support\Facades\DB;

/**
 * The records whose JSON has a value of a single-valued column that was written around Exment (an SQL of a plugin or of an
 * administrator), looked at and repaired one by one (exment:storage-clean --repair --rows). Exment shows the typed column,
 * and refuses to save such a record. Every state that shows the typed columns is taken, also the tables without the JSON
 * copy (cleaned); the state of the table and its other records stay as they are.
 *
 *  - typed: what Exment shows stays, the value in the JSON goes;
 *  - json: the value in the JSON is saved as a user would save it (the same checks, the calculated columns after it). A
 *    value the checks refuse changes nothing at all.
 * The value that goes is kept: in the history of the record, or in a file when the table keeps no history.
 */
final class StorageRowRepair
{
    public const STATES = [StorageState::PHYSICAL_READ, StorageState::CLEANING, StorageState::CLEANED, StorageState::REHYDRATING];

    /**
     * The columns of one stored record that have a value written around Exment.
     *
     * @param array<string, mixed> $raw the stored row: `value`, value_original and every typed column
     * @return array<string, array{json: mixed, shown: mixed, same: bool}> column_name => both values as they are stored
     *         (an encrypted one stays encrypted); same: the same value, maybe in another form
     */
    public static function cells(CustomTable $table, string $state, array $raw): array
    {
        $json = Projection::decode($raw['value'] ?? null) ?? [];
        $columns = PublicValueResolver::typedColumns($table);
        if (count(array_intersect_key($json, $columns)) === 0 || LateRows::wholeRow($columns, $json, $raw) !== null) {
            return []; // written late, whole: not a change of its values
        }
        $shown = PublicValueResolver::copyOfStored($table, $raw);
        $kinds = $state === StorageState::PHYSICAL_READ ? StorageCellRepair::classify($table, $raw) : [];
        $original = Projection::decode($raw[PhysicalNaming::VALUE_ORIGINAL] ?? null) ?? [];
        $out = [];
        foreach ($columns as $name => $column) {
            $name = (string)$name;
            if (!array_key_exists($name, $json)) {
                continue;
            }
            $value = $shown[$name] ?? null;
            $equal = json_encode($json[$name]) === json_encode($value);
            // a table without the copy keeps no such key at all; elsewhere the key is the copy, and only another value counts
            if ($state === StorageState::PHYSICAL_READ ? !isset($kinds[$name]) : ($equal && $state !== StorageState::CLEANED)) {
                continue;
            }
            $out[$name] = [
                'json' => $json[$name],
                'shown' => $value,
                'same' => $equal || (!array_key_exists($name, $original) && PublicValueResolver::sameValueInAnotherForm($column['type'], $json[$name], $raw[$column['pcol']] ?? null)),
            ];
        }
        return $out;
    }

    /**
     * Goes through the records that have such a value, in the order of their ids. Nothing is locked or changed.
     *
     * @param array<int, int>|null $ids only these records, null: all of the table (the deleted ones too)
     * @param \Closure(int, array<string, array{json: mixed, shown: mixed, same: bool}>): void $each
     */
    public static function find(CustomTable $table, ?array $ids, \Closure $each): void
    {
        $state = TableStorage::fresh($table)->state();
        $names = PublicValueResolver::typedColumns($table);
        $db = getDBTableName($table);
        $select = static::columnsToRead($table);
        $look = function ($rows) use ($table, $state, $names, $db, $select, $each) {
            // the typed columns are read only for the rows with such a key (without the copy: few)
            $with = $rows->filter(fn ($row) => count(array_intersect_key(Projection::decode($row->value) ?? [], $names)) > 0)->pluck('id')->all();
            foreach (count($with) > 0 ? DB::table($db)->whereIn('id', $with)->orderBy('id')->get($select) : [] as $row) {
                $cells = static::cells($table, $state, (array)$row);
                if (count($cells) > 0) {
                    $each((int)$row->id, $cells);
                }
            }
        };
        if ($ids === null) {
            DB::table($db)->select(['id', 'value'])->orderBy('id')->chunkById(1000, $look);
            return;
        }
        sort($ids);
        foreach (array_chunk($ids, 1000) as $chunk) {
            $look(DB::table($db)->whereIn('id', $chunk)->orderBy('id')->get(['id', 'value']));
        }
    }

    /**
     * Why the values of the JSON cannot be taken: what the checks of a save say of these columns, in words. Null: they can.
     *
     * @param array<string, array{json: mixed, shown: mixed, same: bool}> $cells cells()
     */
    public static function refusal(CustomTable $table, int $id, array $cells): ?string
    {
        $values = static::valuesOfJson($table, $cells);
        /** @var CustomValue|null $model */
        $model = count($values) === 0 ? null : getModelName($table)::query()->withoutGlobalScopes()->find($id);
        $said = $model === null ? [] : static::refusals($table, $model, $values);
        return count($said) === 0 ? null : strval(exmtrans('storage_conversion.repair_refused', ['id' => $id, 'columns' => implode(', ', array_keys($values)), 'why' => implode(' ', $said)]));
    }

    /**
     * The values --take=json saves: of the cells with another value, not encrypted.
     *
     * @param array<string, array{json: mixed, shown: mixed, same: bool}> $cells
     * @return array<string, mixed>
     */
    private static function valuesOfJson(CustomTable $table, array $cells): array
    {
        $values = array_map(fn (array $cell) => $cell['json'], array_filter($cells, fn (array $cell) => !$cell['same']));
        return EncryptedColumns::decryptNamed($values, array_intersect(EncryptedColumns::namesOf($table), array_keys($values)));
    }

    /**
     * @param array<string, mixed> $values column_name => value, not encrypted
     * @return array<int, string>
     */
    private static function refusals(CustomTable $table, CustomValue $model, array $values): array
    {
        $validator = $table->validateValue(['value' => $model->mergeValue($values)], $model, [
            'column_name_prefix' => 'value.',
            'appendKeyName' => false,
            'asApi' => true,
            'validateLock' => false,
            'batch' => true,
        ]);
        $said = [];
        foreach ($validator->fails() ? $validator->errors()->toArray() : [] as $key => $messages) {
            // "value.<column>", or "value.<column>.<n>"; another column that does not pass is not what is repaired here
            if (array_key_exists(explode('.', (string)$key)[1] ?? '', $values)) {
                $said = array_merge($said, array_map('strval', $messages));
            }
        }
        return array_values(array_unique($said));
    }

    /**
     * One record, in one transaction.
     *
     * @param \Closure(int, array<string, array{json: mixed, shown: mixed, same: bool}>): void|null $keep keeps the values that go
     *        of a table without a history; called in the transaction, what it throws leaves the record as it was
     * @return array<string, array{json: mixed, shown: mixed, same: bool}> the columns repaired, none: nothing to repair
     * @throws StorageConversionException the value of the JSON is refused, or the state of the table does not fit; nothing changed
     */
    public static function repair(CustomTable $table, int $id, string $take, ?\Closure $keep = null): array
    {
        if (!in_array($take, StorageCellRepair::TAKES, true)) {
            throw new \InvalidArgumentException('take must be ' . implode(' or ', StorageCellRepair::TAKES) . ", not {$take}");
        }
        return DB::transaction(function () use ($table, $id, $take, $keep) {
            $storage = StorageWriteGate::lock($table);
            if ($storage === null || !$storage->readsPhysical() || !in_array($storage->state(), self::STATES, true)) {
                throw new StorageConversionException('repair refused: the state is ' . ($storage === null ? '-' : $storage->mode() . '/' . $storage->state()), ['table' => $table->table_name]);
            }
            $db = getDBTableName($table);
            $row = DB::table($db)->where('id', $id)->lockForUpdate()->first(static::columnsToRead($table));
            $cells = $row === null ? [] : static::cells($table, $storage->state(), (array)$row);
            if ($row === null || count($cells) === 0) {
                return [];
            }
            $other = array_filter($cells, fn (array $cell) => !$cell['same']);
            static::dropFromJson($table, $storage->state(), $db, $row, array_map('strval', array_keys($cells)));

            if (count($other) > 0 && $take === StorageCellRepair::TAKE_JSON) {
                $refusal = static::refusal($table, $id, $other);
                if ($refusal !== null) {
                    throw new StorageConversionException($refusal, ['table' => $table->table_name, 'id' => $id, 'columns' => array_keys($other)]);
                }
                /** @var CustomValue $model */
                $model = getModelName($table)::query()->withoutGlobalScopes()->findOrFail($id);
                $model->saved_notify(false);
                $model->setValue(static::valuesOfJson($table, $other))->save();
            } elseif (count($other) > 0 && static::hasHistory($table)) {
                // what Exment shows did not change: the value that went is kept as the older one
                $encrypted = EncryptedColumns::namesOf($table);
                $shown = PublicValueResolver::publicOfStored($table, (array)$row) ?? [];
                $went = [];
                foreach ($other as $name => $cell) {
                    $went[$name] = in_array($name, $encrypted, true) ? (EncryptedColumns::convertValue($cell['json'], true) ?? $cell['json']) : $cell['json'];
                }
                StorageCellRepair::recordRevision($table, $id, array_merge($shown, $went), $shown);
            }
            if (count($other) > 0 && !static::hasHistory($table) && $keep !== null) {
                $keep($id, $other);
            }

            $after = DB::table($db)->where('id', $id)->first(static::columnsToRead($table));
            if ($after === null || count(static::cells($table, $storage->state(), (array)$after)) > 0) {
                throw new StorageConversionException("repair of the record {$id} left another value in its JSON; nothing was changed", ['table' => $table->table_name, 'id' => $id]);
            }
            return $cells;
        });
    }

    /** The table keeps the history of its records. */
    public static function hasHistory(CustomTable $table): bool
    {
        return boolval($table->getOption('revision_flg', true));
    }

    /**
     * The keys of these columns in the JSON become the copy of what Exment shows; where the table keeps no copy they go.
     *
     * @param \stdClass $row the row as it is locked
     * @param array<int, string> $names
     */
    private static function dropFromJson(CustomTable $table, string $state, string $db, \stdClass $row, array $names): void
    {
        $json = Projection::decode($row->value) ?? [];
        $copy = in_array($state, [StorageState::CLEANED, StorageState::CLEANING], true) ? [] : PublicValueResolver::copyOfStored($table, (array)$row);
        foreach ($names as $name) {
            if (array_key_exists($name, $copy)) {
                $json[$name] = $copy[$name];
            } else {
                unset($json[$name]);
            }
        }
        // the JSON itself, not the typed column its keys are read from
        ValuePath::asItIs(fn () => DB::table($db)->where('id', $row->id)->update(['value' => Projection::encodeObject($json)]));
        if ($state === StorageState::PHYSICAL_READ) {
            foreach ($names as $name) {
                StorageBulkWrite::projectKey($table, $db, $row->id, $name);
            }
        }
    }

    /** @return array<int, string> */
    private static function columnsToRead(CustomTable $table): array
    {
        return array_merge(['id', 'value', PhysicalNaming::VALUE_ORIGINAL], array_values(array_map(fn (array $column) => strval($column['pcol']), PublicValueResolver::typedColumns($table))));
    }
}
