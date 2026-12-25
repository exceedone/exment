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
 *    show the typed column, and a save of the row on a screen is refused (CustomValue::save, ISS00064 H-07): a save
 *    cannot repair it. Not repaired by --repair alone: a person decides which side is right, with --take (TAKE_TYPED:
 *    keep what the screens show - the JSON key set to it; TAKE_JSON: take the value of the JSON - the typed column and
 *    value_original written from it, what the screens show changes). A JSON_NULL cell whose typed column has a value is
 *    taken the same way. Each cell taken is listed old -> new (plan(); --dry-run lists them without writing), kept in
 *    the storage history of the table, and a cell whose shown value changes gets a revision of its row.
 */
final class StorageCellRepair
{
    public const FORM = 'form';
    public const JSON_NULL = 'json_null';
    public const DIFFERS = 'differs';

    /** --take=typed: keep what Exment shows now (the typed column): the JSON key is set to it. */
    public const TAKE_TYPED = 'typed';
    /** --take=json: take the value of the JSON: the typed column and value_original are written from it. */
    public const TAKE_JSON = 'json';
    /** @var array<int, string> */
    public const TAKES = [self::TAKE_TYPED, self::TAKE_JSON];

    /** The longest value the list of the cells taken prints (longer ones are cut, an encrypted one is never printed). */
    private const SHOWN_LENGTH = 60;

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
     * What --repair would do with the cells of one stored row: for each cell the verification finds different, the side
     * it takes (TAKE_TYPED, TAKE_JSON; null: left, a person decides) and the values before and after - of the JSON key
     * and of what Exment shows. A FORM cell is always taken from the typed column (the same value: nothing shown
     * changes); a DIFFERS or JSON_NULL cell only as $take says. Nothing is written.
     *
     * @param array<string, mixed> $raw the stored row: `value`, value_original and every typed column
     * @param string|null $take TAKE_TYPED, TAKE_JSON, or null (only the FORM cells)
     * @return array<string, array{kind: string, take: string|null, json_before: mixed, json_after: mixed, json_after_has_key: bool, shown_before: mixed, shown_after: mixed}>
     */
    public static function plan(CustomTable $table, array $raw, ?string $take = null): array
    {
        static::assertTake($take);
        $json = Projection::decode($raw['value'] ?? null) ?? [];
        $copy = PublicValueResolver::copyOfStored($table, $raw);
        $shown = PublicValueResolver::publicOfStored($table, $raw) ?? [];
        $out = [];
        foreach (static::classify($table, $raw) as $name => $kind) {
            $side = $kind === self::FORM ? self::TAKE_TYPED : $take;
            $cell = [
                'kind' => $kind,
                'take' => $side,
                'json_before' => $json[$name] ?? null,
                'json_after' => $json[$name] ?? null,
                'json_after_has_key' => true,
                'shown_before' => $shown[$name] ?? null,
                'shown_after' => $shown[$name] ?? null,
            ];
            if ($side === self::TAKE_TYPED) {
                // the JSON key becomes what is shown now (no key when nothing is shown)
                $cell['json_after'] = $copy[$name] ?? null;
                $cell['json_after_has_key'] = array_key_exists($name, $copy);
            } elseif ($side === self::TAKE_JSON) {
                // the typed column and value_original written from the JSON: what is shown then
                $cell['shown_after'] = static::shownFromJson($table, $raw, (string)$name, $json);
            }
            $out[(string)$name] = $cell;
        }
        return $out;
    }

    /**
     * Repair the cells of these rows (table in physical_read), one row per transaction under the storage write protocol:
     * the FORM cells (their typed column and value_original written again from the JSON set to what is shown - nothing
     * shown changes), and with $take the DIFFERS and JSON_NULL cells too (TAKE_TYPED: as a FORM cell; TAKE_JSON: the
     * typed column and value_original written from the JSON as it is - what is shown changes in these cells, and in
     * nothing else: a row where anything else would change is rolled back and left). A cell whose shown value changed
     * gets a revision of its row (when the table keeps them); the repair is kept in the storage history of the table.
     *
     * @param array<int, int> $rowIds
     * @param string|null $take TAKE_TYPED, TAKE_JSON, or null (only the FORM cells)
     * @return array{repaired: array<int, array<int, string>>, left: array<int, array<string, string>>, taken: array<int, array<string, array{kind: string, take: string|null, json_before: mixed, json_after: mixed, json_after_has_key: bool, shown_before: mixed, shown_after: mixed}>>}
     *         row id => columns; taken: the DIFFERS and JSON_NULL cells written, with what plan() says of them
     */
    public static function repair(CustomTable $table, array $rowIds, ?string $take = null): array
    {
        static::assertTake($take);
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
        $taken = [];
        foreach ($rowIds as $id) {
            $row = DB::table($db)->where('id', $id)->first($select);
            if ($row === null) {
                continue;
            }
            $plan = static::plan($table, (array)$row, $take);
            $toTyped = [];
            $toJson = [];
            foreach ($plan as $name => $cell) {
                if ($cell['take'] === self::TAKE_TYPED) {
                    $toTyped[] = $name;
                } elseif ($cell['take'] === self::TAKE_JSON) {
                    $toJson[] = $name;
                } else {
                    $left[$id][$name] = $cell['kind'];
                }
            }
            $write = array_merge($toTyped, $toJson);
            if (count($write) === 0) {
                continue;
            }
            // the cells of another kind than FORM: checked once written (their typed column now says what the JSON says)
            $chosen = array_values(array_filter($write, function ($name) use ($plan) {
                return $plan[$name]['kind'] !== self::FORM;
            }));
            $copy = PublicValueResolver::copyOfStored($table, (array)$row);
            $before = null;
            try {
                StorageBulkWrite::run($db, function () use ($db, $id, $toTyped, $copy, $table, $select, &$before) {
                    // the row again, locked: what is shown now, and the JSON with the keys taken from the typed side set to it
                    $locked = DB::table($db)->where('id', $id)->lockForUpdate()->first($select);
                    if ($locked === null) {
                        return 0;
                    }
                    $before = PublicValueResolver::publicOfStored($table, (array)$locked);
                    if (count($toTyped) === 0) {
                        return 0;
                    }
                    $json = Projection::decode($locked->value) ?? [];
                    foreach ($toTyped as $name) {
                        if (array_key_exists($name, $copy)) {
                            $json[$name] = $copy[$name];
                        } else {
                            unset($json[$name]);
                        }
                    }
                    // the copy itself: the cells to write again are projected below
                    return ValuePath::asItIs(function () use ($db, $id, $json) {
                        return DB::table($db)->where('id', $id)->update(['value' => Projection::encodeObject($json)]);
                    });
                }, null, function ($storageTable) use ($db, $id, $write, $toJson, $chosen, $table, $select, &$before) {
                    foreach ($write as $name) {
                        StorageBulkWrite::projectKey($storageTable, $db, $id, (string)$name);
                    }
                    $after = DB::table($db)->where('id', $id)->first($select);
                    if ($after === null) {
                        return;
                    }
                    $shownAfter = PublicValueResolver::publicOfStored($table, (array)$after);
                    // what Exment shows must not change but in the cells taken from the JSON: otherwise the whole repair
                    // of the row is rolled back
                    if (!ShadowCopyRunner::samePublic(static::without($before, $toJson), static::without($shownAfter, $toJson))) {
                        throw new ShadowCopyBatchMismatch([$id]);
                    }
                    if (count(array_intersect(array_keys(static::classify($table, (array)$after)), $chosen)) > 0) {
                        throw new ShadowCopyBatchMismatch([$id]);
                    }
                    if (count($toJson) > 0 && !ShadowCopyRunner::samePublic($before, $shownAfter)) {
                        static::recordRevision($table, (int)$id, $before, $shownAfter);
                    }
                });
            } catch (ShadowCopyBatchMismatch $ex) {
                $left[$id] = array_fill_keys($write, self::DIFFERS) + ($left[$id] ?? []);
                continue;
            }
            $repaired[$id] = array_map('strval', $write);
            foreach ($chosen as $name) {
                $taken[$id][$name] = $plan[$name];
            }
        }
        if (count($repaired) > 0) {
            // the storage history of the table (no values: the rows and the columns, and the side taken)
            $columns = [];
            foreach ($repaired as $names) {
                $columns = array_merge($columns, $names);
            }
            $actor = \Exment::getUserId();
            StorageAudit::record((int)$table->id, $storage->state(), $storage->state(), $storage->generation(), $storage->generation(), [
                'operation' => 'cells_repaired',
                'take' => $take,
                'rows' => count($repaired),
                'cells' => count($columns),
                'taken_cells' => array_sum(array_map('count', $taken)),
                'columns' => array_values(array_unique($columns)),
                'row_ids' => array_slice(array_keys($repaired), 0, 100),
            ], $actor === null ? null : intval($actor));
        }
        return ['repaired' => $repaired, 'left' => $left, 'taken' => $taken];
    }

    /** What to do about a cell of a kind, for the command. */
    public static function hint(string $kind): string
    {
        switch ($kind) {
            case self::FORM:
                return 'the same value in another form (written around Exment): run the command with --repair (the JSON key is set to what Exment shows now, from the typed column, and the typed column and value_original are written from it; what the screens and the API show stays the same)';
            case self::JSON_NULL:
                return 'a JSON null where the typed column has a value (written around Exment; a save on the screen is refused): decide which side is right and run the command with --repair --take=typed (keep what the screens show) or --repair --take=json (empty the cell), for every such row or only some with --rows=<id,...>; add --dry-run first to see each cell old -> new. For a text column with the switch storage_json_null_as_text: php artisan exment:storage-text-collation';
        }
        return 'the JSON says another value than the typed column (changed outside Exment); the screens show the typed column, and a save on the screen is refused: decide which side is right and run the command with --repair --take=typed (keep what the screens show: the JSON is set to it) or --repair --take=json (take the value of the JSON: what the screens show changes, a revision of the row is kept), for every such row or only some with --rows=<id,...> (another side for other rows: run it again with them); add --dry-run first to see each cell old -> new';
    }

    /**
     * One cell of plan() for the command: its kind, the side taken, and old -> new of the JSON key and of what is shown.
     * An encrypted column never shows its value; a long one is cut.
     *
     * @param array{kind: string, take: string|null, json_before: mixed, json_after: mixed, json_after_has_key: bool, shown_before: mixed, shown_after: mixed} $cell
     */
    public static function describe(CustomTable $table, string $name, array $cell): string
    {
        $encrypted = in_array($name, \Exceedone\Exment\Services\Encryption\EncryptedColumns::namesOf($table), true);
        $value = function ($v, bool $present = true) use ($encrypted) {
            return $present ? static::shown($v, $encrypted) : '(no key)';
        };
        return "{$name} ({$cell['kind']}, take " . ($cell['take'] ?? 'none') . '): JSON ' . $value($cell['json_before'])
            . ' -> ' . $value($cell['json_after'], $cell['json_after_has_key'])
            . '; shown ' . $value($cell['shown_before']) . ' -> ' . $value($cell['shown_after']);
    }

    /**
     * A value as the lists of the command print it: a long one is cut, an encrypted one never printed.
     *
     * @param mixed $value
     */
    public static function shown($value, bool $encrypted): string
    {
        if ($encrypted) {
            return '(encrypted)';
        }
        $text = (string)json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        return mb_strlen($text) > self::SHOWN_LENGTH ? mb_substr($text, 0, self::SHOWN_LENGTH) . '...' : $text;
    }

    /** @throws \InvalidArgumentException a side that is not TAKE_TYPED or TAKE_JSON */
    private static function assertTake(?string $take): void
    {
        if ($take !== null && !in_array($take, self::TAKES, true)) {
            throw new \InvalidArgumentException('take must be ' . implode(' or ', self::TAKES) . ", not {$take}");
        }
    }

    /**
     * What Exment would show for a cell once its typed column and value_original are written from this JSON.
     *
     * @param array<string, mixed> $raw
     * @param array<string, mixed> $json
     * @return mixed
     */
    private static function shownFromJson(CustomTable $table, array $raw, string $name, array $json)
    {
        return (PublicValueResolver::publicOfStored($table, static::rowFromJson($table, $raw, $name, $json)) ?? [])[$name] ?? null;
    }

    /**
     * A stored row with the typed column and the value_original entry of one column as they are written from this JSON.
     *
     * @param array<string, mixed> $raw
     * @param array<string, mixed> $json
     * @return array<string, mixed>
     */
    public static function rowFromJson(CustomTable $table, array $raw, string $name, array $json): array
    {
        $column = static::column($table, $name);
        $projection = Projection::ofColumn($column, $json);
        $pcol = PhysicalNaming::stagingColumn($column);
        $raw[$pcol] = $projection->typed()[$pcol] ?? null;
        $original = Projection::decode($raw[PhysicalNaming::VALUE_ORIGINAL] ?? null) ?? [];
        if (array_key_exists($name, $projection->original())) {
            $original[$name] = $projection->original()[$name];
        } else {
            unset($original[$name]);
        }
        $raw[PhysicalNaming::VALUE_ORIGINAL] = Projection::encodeObject($original);
        return $raw;
    }

    /**
     * @param array<string, mixed>|null $values
     * @param array<int, string> $names
     * @return array<string, mixed>
     */
    private static function without(?array $values, array $names): array
    {
        return array_diff_key($values ?? [], array_flip($names));
    }

    /**
     * A revision of the row for a repair that changed what Exment shows (--take=json), or that took away the value of the
     * JSON (StorageRowRepair): the value before and after, as a save keeps them. Only where the table keeps revisions.
     *
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     */
    public static function recordRevision(CustomTable $table, int $id, ?array $before, ?array $after): void
    {
        if (!boolval($table->getOption('revision_flg', true))) {
            return;
        }
        $before = $before ?? [];
        $after = $after ?? [];
        ksort($before);
        ksort($after);
        $type = $table->getValueModel()->getMorphClass();
        $actor = \Exment::getUserId();
        $revision = new \Exceedone\Exment\Revisionable\Revision();
        $revision->forceFill([
            'revisionable_type' => $type,
            'revisionable_id' => $id,
            'revision_no' => intval(\Exceedone\Exment\Revisionable\Revision::query()->where('revisionable_type', $type)->where('revisionable_id', $id)->max('revision_no')) + 1,
            'key' => 'value',
            'old_value' => json_encode($before),
            'new_value' => json_encode($after),
            'create_user_id' => $actor === null ? null : intval($actor),
        ]);
        $revision->save();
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
