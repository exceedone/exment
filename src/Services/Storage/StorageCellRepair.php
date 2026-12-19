<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Exceptions\StorageConversionException;
use Exceedone\Exment\Model\CustomTable;
use Illuminate\Support\Facades\DB;

/**
 * The cells a verification of physical_read finds different, sorted by what can be done about them, and the repair of
 * the ones that are the same value in another form (exment:storage-clean --repair).
 *
 *  - FORM: the JSON and the typed column hold the same value in another form, and value_original has no entry for it:
 *    a number 123 in a text column whose typed column holds '123', "1900.00" for a decimal 1900, "007" for an integer 7
 *    (PublicValueResolver::sameValueInAnotherForm). Written so by an SQL, a script or an import around Exment: Exment's
 *    own projection keeps such a JSON value in value_original. Repaired without changing what Exment shows: the table
 *    reads physical_read, so what it shows is the typed column (and value_original); the JSON key is set to that value
 *    (the text '123', not the number 123; '1.50' as the decimal shows it), and the typed column and the value_original
 *    entry are written again from it (StorageBulkWrite::projectKey), all under the storage write protocol. The public
 *    value of the row is the same before and after (checked: the repair of a row that would change it is refused).
 *  - JSON_NULL: the JSON holds null. With the D-3 switch of the text columns its typed column holds 'null' and
 *    value_original null (exment:storage-text-collation writes such rows); otherwise NULL. Not repaired here.
 *  - DIFFERS: anything else - the JSON says another value than the typed column (changed outside Exment). The screens
 *    show the typed column. Not repaired: a person decides (save the row again to keep what the screens show).
 */
final class StorageCellRepair
{
    public const FORM = 'form';
    public const JSON_NULL = 'json_null';
    public const DIFFERS = 'differs';

    /**
     * The cells of one stored row whose JSON key does not say what the typed column and value_original say, with their
     * kind. A cell without a JSON key is not listed.
     *
     * @param array<string, mixed> $raw the stored row: `value`, value_original and every typed column
     * @return array<string, string> column_name => self::FORM | self::JSON_NULL | self::DIFFERS
     */
    public static function classify(CustomTable $table, array $raw): array
    {
        $json = Projection::decode($raw['value'] ?? null) ?? [];
        $original = Projection::decode($raw[PhysicalNaming::VALUE_ORIGINAL] ?? null) ?? [];
        $copy = PublicValueResolver::copyOfStored($table, $raw);
        $out = [];
        foreach (Projection::plan($table) as [$pcol, $name, $type]) {
            if (!array_key_exists($name, $json)) {
                continue;
            }
            $expected = $copy[$name] ?? null;
            $typed = $raw[$pcol] ?? null;
            if (json_encode($json[$name]) === json_encode($expected)) {
                // the public value is right; the typed column and value_original may still not be what the projection
                // of the JSON gives (the verification checks that too)
                $projection = Projection::ofColumn(static::column($table, $name), $json);
                $wantTyped = $projection->typed()[$pcol] ?? null;
                $wantOriginal = array_key_exists($name, $projection->original());
                $sameTyped = ($wantTyped === null && $typed === null)
                    || ($wantTyped !== null && $typed !== null && PublicValueRenderer::render($type, $wantTyped) === PublicValueRenderer::render($type, $typed));
                if ($sameTyped && $wantOriginal === array_key_exists($name, $original)) {
                    continue;
                }
                $out[$name] = self::FORM;
                continue;
            }
            if ($json[$name] === null) {
                $out[$name] = self::JSON_NULL;
                continue;
            }
            $out[$name] = !array_key_exists($name, $original) && PublicValueResolver::sameValueInAnotherForm($type, $json[$name], $typed)
                ? self::FORM : self::DIFFERS;
        }
        return $out;
    }

    /**
     * Repair the FORM cells of these rows (table in physical_read): their typed column and value_original entry written
     * again from the JSON, one row per transaction under the storage write protocol.
     *
     * @param array<int, int> $rowIds
     * @return array{repaired: array<int, array<int, string>>, left: array<int, array<string, string>>} row id => columns
     */
    public static function repair(CustomTable $table, array $rowIds): array
    {
        $storage = TableStorage::fresh($table);
        if ($storage->state() !== StorageState::PHYSICAL_READ || !$storage->readsPhysical()) {
            throw new StorageConversionException('repair refused: the table must be physical_read, it is ' . $storage->mode() . '/' . $storage->state(), []);
        }
        $db = getDBTableName($table);
        $select = ['id', 'value', PhysicalNaming::VALUE_ORIGINAL];
        foreach (Projection::plan($table) as [$pcol]) {
            $select[] = $pcol;
        }
        $repaired = [];
        $left = [];
        foreach ($rowIds as $id) {
            $row = DB::table($db)->where('id', $id)->first($select);
            if ($row === null) {
                continue;
            }
            $cells = static::classify($table, (array)$row);
            $form = array_keys(array_filter($cells, function ($kind) {
                return $kind === self::FORM;
            }));
            $other = array_filter($cells, function ($kind) {
                return $kind !== self::FORM;
            });
            if (count($other) > 0) {
                $left[$id] = $other;
            }
            if (count($form) === 0) {
                continue;
            }
            $copy = PublicValueResolver::copyOfStored($table, (array)$row);
            $before = null;
            try {
                StorageBulkWrite::run($db, function () use ($db, $id, $form, $copy, $table, $select, &$before) {
                    // the row again, locked: what is shown now, and the JSON with the keys of the cells set to it
                    $locked = DB::table($db)->where('id', $id)->lockForUpdate()->first($select);
                    if ($locked === null) {
                        return 0;
                    }
                    $before = PublicValueResolver::publicOfStored($table, (array)$locked);
                    $json = Projection::decode($locked->value) ?? [];
                    foreach ($form as $name) {
                        if (array_key_exists($name, $copy)) {
                            $json[$name] = $copy[$name];
                        } else {
                            unset($json[$name]);
                        }
                    }
                    return DB::table($db)->where('id', $id)->update(['value' => json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
                }, null, function ($storageTable) use ($db, $id, $form, $table, $select, &$before) {
                    foreach ($form as $name) {
                        StorageBulkWrite::projectKey($storageTable, $db, $id, (string)$name);
                    }
                    // what Exment shows must not change: otherwise the whole repair of the row is rolled back
                    $after = DB::table($db)->where('id', $id)->first($select);
                    if ($after !== null && !ShadowCopyRunner::samePublic($before, PublicValueResolver::publicOfStored($table, (array)$after))) {
                        throw new ShadowCopyBatchMismatch([$id]);
                    }
                });
            } catch (ShadowCopyBatchMismatch $ex) {
                $left[$id] = array_fill_keys($form, self::DIFFERS) + ($left[$id] ?? []);
                continue;
            }
            $repaired[$id] = array_map('strval', $form);
        }
        return ['repaired' => $repaired, 'left' => $left];
    }

    /** What to do about a cell of a kind, for the command. */
    public static function hint(string $kind): string
    {
        switch ($kind) {
            case self::FORM:
                return 'the same value in another form (written around Exment): run the command with --repair (the JSON key is set to what Exment shows now, from the typed column, and the typed column and value_original are written from it; what the screens and the API show stays the same)';
            case self::JSON_NULL:
                return 'a JSON null: run php artisan exment:storage-text-collation for a text column with the switch storage_json_null_as_text, or save the row again (Exment removes the key)';
        }
        return 'the JSON says another value than the typed column (changed outside Exment); the screens show the typed column: save the row again to keep it, or correct the JSON';
    }

    private static function column(CustomTable $table, string $name): \Exceedone\Exment\Model\CustomColumn
    {
        foreach ($table->custom_columns_cache as $column) {
            if ((string)$column->column_name === $name) {
                return $column;
            }
        }
        throw new \InvalidArgumentException("no column $name");
    }
}
