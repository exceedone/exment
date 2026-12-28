<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Exceptions\StorageConversionException;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Services\Calc\CalcEvaluator;
use Exceedone\Exment\Services\Encryption\EncryptedColumns;
use Exceedone\Exment\Services\Encryption\EncryptedValue;
use Illuminate\Support\Facades\DB;

/**
 * The records whose JSON has a value of a single-valued column that was written around Exment (an SQL of a plugin or of an
 * administrator), looked at and repaired one by one (exment:storage-clean --repair --rows). Exment shows the typed column,
 * and refuses to save such a record. Every state that shows the typed columns is taken, also the tables without the JSON
 * copy (cleaned); the state of the table and its other records stay as they are.
 *
 *  - typed: what Exment shows stays, the value in the JSON goes (looked at once more after it: a record that would show
 *    another value is put back);
 *  - json: the value in the JSON is saved as a user would save it (the same checks, and the calculated columns
 *    that read it are worked out again, as the form does). A value the checks refuse, or a calculated column that cannot be
 *    worked out here, changes nothing at all.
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
     * @param \Closure(int, array<string, array{json: mixed, shown: mixed, same: bool}>, array<string, mixed>): void $each with
     *        the stored row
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
                    $each((int)$row->id, $cells, (array)$row);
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
     * Why --take=typed leaves a record as it is, in words: with the keys taken out of its JSON it would show another value.
     * Null: it shows the same. Worked out from the stored row, nothing is written.
     *
     * @param array<string, mixed> $raw the stored row
     * @param array<string, array{json: mixed, shown: mixed, same: bool}> $cells cells()
     */
    public static function refusalOfTyped(CustomTable $table, int $id, array $raw, array $cells): ?string
    {
        $state = TableStorage::fresh($table)->state();
        $names = array_map('strval', array_keys($cells));
        $json = static::jsonAfter($table, $state, $raw, $names);
        $after = array_merge($raw, ['value' => Projection::encodeObject($json)]);
        foreach ($state === StorageState::PHYSICAL_READ ? $names : [] as $name) {
            $after = StorageCellRepair::rowFromJson($table, $after, $name, $json);
        }
        return static::shownChanged($table, $id, $raw, $after);
    }

    /**
     * What to do about a record that was refused with one side, in words: the other side, for this record only; or, when that
     * is refused too, whom to ask.
     *
     * @param string $take the side that was refused
     * @param array<string, mixed> $raw the stored row
     * @param array<string, array{json: mixed, shown: mixed, same: bool}> $cells cells()
     */
    public static function advice(CustomTable $table, int $id, string $take, array $raw, array $cells): string
    {
        $json = $take === StorageCellRepair::TAKE_JSON;
        $other = $json ? static::refusalOfTyped($table, $id, $raw, $cells) : static::taken($table, $id, $cells)['refusal'];
        if ($other !== null) {
            return strval(exmtrans('storage_conversion.repair_neither', ['id' => $id]));
        }
        // a value the screen shows as empty is erased only when it is said
        $empty = array_filter($cells, fn (array $cell) => $cell['shown'] === null && !is_nullorempty($cell['json']));
        if (!$json) {
            return strval(exmtrans('storage_conversion.repair_use_json', ['id' => $id]));
        }
        $advice = strval(exmtrans('storage_conversion.repair_use_typed', ['id' => $id, 'empty' => count($empty) > 0 ? ' --empty-json-values' : '']));
        // maybe another column than the refused one, with a value somebody wants
        return count($empty) === 0 ? $advice : $advice . ' ' . strval(exmtrans('storage_conversion.repair_use_typed_empties', ['columns' => implode(', ', array_keys($empty))]));
    }

    /**
     * The same comparison as the repair of a table (StorageCellRepair::repair), but no key and a null are the same here: the
     * screen shows both as empty.
     *
     * @param array<string, mixed> $before the stored row
     * @param array<string, mixed> $after
     */
    private static function shownChanged(CustomTable $table, int $id, array $before, array $after): ?string
    {
        $before = array_filter(PublicValueResolver::publicOfStored($table, $before) ?? [], fn ($value) => $value !== null);
        $after = array_filter(PublicValueResolver::publicOfStored($table, $after) ?? [], fn ($value) => $value !== null);
        if (ShadowCopyRunner::samePublic($before, $after)) {
            return null;
        }
        $names = array_filter(array_keys($before + $after), fn ($name) => !ShadowCopyRunner::samePublic(array_intersect_key($before, [$name => 1]), array_intersect_key($after, [$name => 1])));
        return strval(exmtrans('storage_conversion.repair_shown_changes', ['id' => $id, 'columns' => implode(', ', $names)]));
    }

    /**
     * What --take=json does with the values of one record: why they cannot be taken, in words (null: they can), what is saved,
     * and the calculated columns that get another value because they read a value taken. Nothing is changed here.
     *
     * @param array<string, array{json: mixed, shown: mixed, same: bool}> $cells cells()
     * @return array{refusal: string|null, values: array<string, mixed>, changed: array<string, array{json: mixed, shown: mixed, same: bool}>}
     *         changed: json is the new result, shown the value until now
     */
    public static function taken(CustomTable $table, int $id, array $cells): array
    {
        $values = static::valuesOfJson($table, $cells);
        $refused = fn (string $why) => ['refusal' => $why, 'values' => [], 'changed' => []];
        /** @var CustomValue|null $model */
        $model = count($values) === 0 ? null : getModelName($table)::query()->withoutGlobalScopes()->find($id);
        if ($model === null) {
            return ['refusal' => null, 'values' => $values, 'changed' => []];
        }
        [$worked, $left, $own] = static::workedOut($table, $id, $values);
        // the value of a calculated column itself: only the one the formula gives too
        $other = array_filter($own, fn (string $name) => !array_key_exists($name, $worked) || !static::sameNumber($worked[$name], $values[$name]));
        if (count($other) > 0) {
            return $refused(static::notTaken($id, $other));
        }
        if (count($left) > 0) {
            return $refused(strval(exmtrans('storage_conversion.repair_calc_left', ['id' => $id, 'columns' => implode(', ', $left)])));
        }
        $row = count($worked) === 0 ? null : DB::table(getDBTableName($table))->where('id', $id)->first(static::columnsToRead($table));
        $shown = $row === null ? [] : PublicValueResolver::copyOfStored($table, (array)$row);
        $changed = [];
        foreach ($worked as $name => $number) {
            if (!in_array($name, $own, true) && !static::sameNumber($number, $shown[$name] ?? null)) {
                $changed[$name] = ['json' => $number, 'shown' => $shown[$name] ?? null, 'same' => false];
            }
        }
        $values = array_merge($values, array_intersect_key($worked, array_flip($own)), array_map(fn (array $cell) => $cell['json'], $changed));
        $said = static::refusals($table, $model, $values);
        return count($said) === 0 ? ['refusal' => null, 'values' => $values, 'changed' => $changed]
            : $refused(strval(exmtrans('storage_conversion.repair_refused', ['id' => $id, 'columns' => implode(', ', array_keys($values)), 'why' => implode(' ', $said)])));
    }

    /**
     * @param mixed $a
     * @param mixed $b
     */
    private static function sameNumber($a, $b): bool
    {
        return is_numeric($a) && is_numeric($b) && (string)(0 + $a) === (string)(0 + $b);
    }

    /**
     * A column whose value a save works out itself: the value of the JSON would not be there after it.
     *
     * @param array<int, string> $names
     */
    private static function notTaken(int $id, array $names): string
    {
        return strval(exmtrans('storage_conversion.repair_not_taken', ['id' => $id, 'columns' => implode(', ', $names)]));
    }

    /**
     * The calculated columns that read these values, worked out again: the form does it when a user saves, a save of the model
     * does not.
     *
     * @param array<string, mixed> $values column_name => value, not encrypted
     * @return array{0: array<string, int|float>, 1: array<int, string>, 2: array<int, string>} column_name => result; the columns
     *         that cannot be worked out here (a function in the formula, or a value it reads is empty) while they would have to
     *         change; the calculated columns among $values (they are worked out too)
     */
    private static function workedOut(CustomTable $table, int $id, array $values): array
    {
        $columns = CalcEvaluator::calcColumns($table);
        /** @var CustomValue|null $model */
        $model = count($columns) === 0 || count($values) === 0 ? null : getModelName($table)::query()->withoutGlobalScopes()->find($id);
        if ($model === null) {
            return [[], [], []];
        }
        // while it is only looked at, the JSON still has these values: set again they would count as not changed
        $raw = $model->getAttributes();
        $raw['value'] = Projection::encodeObject(array_diff_key(Projection::decode($raw['value'] ?? null) ?? [], $values));
        $model->setRawAttributes($raw, true);
        $own = array_values(array_intersect(array_map(fn ($column) => strval($column->column_name), $columns), array_map('strval', array_keys($values))));
        $taken = array_diff_key($values, array_flip($own));
        $model->setValue($taken);
        $worked = [];
        $left = [];
        // a formula may read the result of another one: again until nothing changes
        for ($pass = 0; $pass <= count($columns); $pass++) {
            $before = $worked;
            foreach ($columns as $column) {
                $name = strval($column->column_name);
                if (!in_array($name, $own, true) && count(array_intersect(CalcEvaluator::columnsRead($column, $table), array_map('strval', array_keys($taken + $worked)))) === 0) {
                    continue;
                }
                [$result, $number] = CalcEvaluator::outcome($column, $model);
                if ($result === CalcEvaluator::RESULT && $number !== null) {
                    $worked[$name] = $number;
                    unset($left[$name]); // what it reads was empty until another one was worked out
                    $model->setValue($name, $number);
                } elseif ($result === CalcEvaluator::UNSUPPORTED || !is_nullorempty(array_get($model->value, $name))) {
                    $left[$name] = $name;
                }
            }
            if ($before === $worked) {
                break;
            }
        }
        return [$worked, array_values($left), $own];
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
     * @param \Closure(int, array<int, array{name: string, json: mixed, shown: mixed, calculated: bool}>): void|null $keep keeps the values that go
     *        of a table without a history (asKept()); called at the end of the transaction, what it throws leaves the record as it was
     * @return array<string, array{json: mixed, shown: mixed, same: bool}> the columns repaired and the calculated ones that
     *         changed with them (taken()), none: nothing to repair
     * @throws StorageConversionException the value of the JSON is refused, or the state of the table does not fit; nothing changed
     */
    public static function repair(CustomTable $table, int $id, string $take, ?\Closure $keep = null): array
    {
        if (!in_array($take, StorageCellRepair::TAKES, true)) {
            throw new \InvalidArgumentException('take must be ' . implode(' or ', StorageCellRepair::TAKES) . ", not {$take}");
        }
        $refused = null;
        try {
            return static::repairLocked($table, $id, $take, $keep, $refused);
        } catch (StorageConversionException $ex) {
            if ($refused === null) {
                throw $ex;
            }
            // the record is as it was again: what to do about it is worked out from that
            throw new StorageConversionException($ex->reason() . ' ' . static::advice($table, $id, $take, $refused['raw'], $refused['cells']), $ex->details());
        }
    }

    /**
     * @param \Closure(int, array<int, array{name: string, json: mixed, shown: mixed, calculated: bool}>): void|null $keep
     * @param array{raw: array<string, mixed>, cells: array<string, array{json: mixed, shown: mixed, same: bool}>}|null $refused set
     *        when this side is refused for the values of the record (not for an error): the row before the repair
     * @return array<string, array{json: mixed, shown: mixed, same: bool}>
     */
    private static function repairLocked(CustomTable $table, int $id, string $take, ?\Closure $keep, ?array &$refused): array
    {
        return DB::transaction(function () use ($table, $id, $take, $keep, &$refused) {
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
            $changed = [];
            static::dropFromJson($table, $storage->state(), $db, $row, array_map('strval', array_keys($cells)));

            if (count($other) > 0 && $take === StorageCellRepair::TAKE_JSON) {
                $taken = static::taken($table, $id, $other);
                $changed = $taken['changed'];
                if ($taken['refusal'] !== null) {
                    $refused = ['raw' => (array)$row, 'cells' => $cells];
                    throw new StorageConversionException($taken['refusal'], ['table' => $table->table_name, 'id' => $id, 'columns' => array_keys($other)]);
                }
                /** @var CustomValue $model */
                $model = getModelName($table)::query()->withoutGlobalScopes()->findOrFail($id);
                $model->saved_notify(false);
                if ($model->setValue($taken['values'])->save() === false) {
                    throw new StorageConversionException(strval(exmtrans('storage_conversion.repair_failed', ['id' => $id, 'error' => 'save()'])), ['table' => $table->table_name, 'id' => $id]);
                }
            } elseif (count($other) > 0 && static::hasHistory($table)) {
                // what Exment shows did not change: the value that went is kept as the older one
                $shown = PublicValueResolver::publicOfStored($table, (array)$row) ?? [];
                StorageCellRepair::recordRevision($table, $id, array_merge($shown, array_column(static::asKept($table, $other), 'json', 'name')), $shown);
            }

            $after = DB::table($db)->where('id', $id)->first(static::columnsToRead($table));
            $refusal = $take === StorageCellRepair::TAKE_TYPED && $after !== null ? static::shownChanged($table, $id, (array)$row, (array)$after) : null;
            if ($refusal !== null) {
                $refused = ['raw' => (array)$row, 'cells' => $cells];
                throw new StorageConversionException($refusal, ['table' => $table->table_name, 'id' => $id]);
            }
            if ($after === null || count(static::cells($table, $storage->state(), (array)$after)) > 0) {
                throw new StorageConversionException(strval(exmtrans('storage_conversion.repair_failed', ['id' => $id, 'error' => 'value'])), ['table' => $table->table_name, 'id' => $id]);
            }
            if ($take === StorageCellRepair::TAKE_JSON) {
                // a value that a save sets itself
                $now = PublicValueResolver::copyOfStored($table, (array)$after);
                $same = array_keys(array_filter($other, fn (array $cell, string $name) => json_encode($now[$name] ?? null) === json_encode($cell['shown']), ARRAY_FILTER_USE_BOTH));
                if (count($same) > 0) {
                    $refused = ['raw' => (array)$row, 'cells' => $cells];
                    throw new StorageConversionException(static::notTaken($id, $same), ['table' => $table->table_name, 'id' => $id, 'columns' => $same]);
                }
            }
            if (count($other) > 0 && !static::hasHistory($table) && $keep !== null) {
                $keep($id, static::asKept($table, $other + $changed, array_keys($changed)));
            }
            return $cells + $changed;
        });
    }

    /**
     * The values of these cells as the history of a record writes them (StorageCellRepair::recordRevision).
     *
     * @param array<string, array{json: mixed, shown: mixed, same: bool}> $cells
     * @param array<int, string> $calculated the names of those that were worked out (json: the new result)
     * @return array<int, array{name: string, json: mixed, shown: mixed, calculated: bool}>
     */
    private static function asKept(CustomTable $table, array $cells, array $calculated = []): array
    {
        $encrypted = EncryptedColumns::namesOf($table);
        $kept = [];
        foreach ($cells as $name => $cell) {
            foreach (in_array($name, $encrypted, true) ? ['json', 'shown'] : [] as $side) {
                if (!is_nullorempty($cell[$side]) && !EncryptedValue::isEncrypted($cell[$side])) {
                    $cell[$side] = EncryptedValue::encrypt(is_string($cell[$side]) ? $cell[$side] : strval(json_encode($cell[$side])));
                }
            }
            $kept[] = ['name' => strval($name), 'json' => $cell['json'], 'shown' => $cell['shown'], 'calculated' => in_array($name, $calculated, true)];
        }
        return $kept;
    }

    /** The table keeps the history of its records. */
    public static function hasHistory(CustomTable $table): bool
    {
        return boolval($table->getOption('revision_flg', true));
    }

    /**
     * The JSON of a row whose keys of these columns are the copy of what Exment shows; where the table keeps no copy, without them.
     *
     * @param array<string, mixed> $raw the stored row
     * @param array<int, string> $names
     * @return array<string, mixed>
     */
    private static function jsonAfter(CustomTable $table, string $state, array $raw, array $names): array
    {
        $json = Projection::decode($raw['value'] ?? null) ?? [];
        $copy = in_array($state, [StorageState::CLEANED, StorageState::CLEANING], true) ? [] : PublicValueResolver::copyOfStored($table, $raw);
        foreach ($names as $name) {
            if (array_key_exists($name, $copy)) {
                $json[$name] = $copy[$name];
            } else {
                unset($json[$name]);
            }
        }
        return $json;
    }

    /**
     * @param \stdClass $row the row as it is locked
     * @param array<int, string> $names
     */
    private static function dropFromJson(CustomTable $table, string $state, string $db, \stdClass $row, array $names): void
    {
        $json = static::jsonAfter($table, $state, (array)$row, $names);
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
