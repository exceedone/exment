<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Model\CustomTable;

/**
 * The physical projection of one row's JSON value (02 §15.2, §15.4, §15.13): for every
 * single-valued column with a physical type, the typed value of its staging column, and the
 * value_original object of the cells typed storage cannot reconstruct. A pure function of the
 * JSON - the same for the model dual-write, the set-based writes and the backfill.
 *
 * null and absent are the same cell (V-2 / V-6): typed NULL, no value_original entry - except a text cell
 * whose JSON is null with PhysicalTextSearch::jsonNullAsText() (D-3): the text 'null', value_original null.
 * Multi-valued columns and keys that are not columns of the table are not projected (JSON only).
 */
final class Projection
{
    /** @var array<string, int|string|null> staging column => typed value */
    private $typed = [];
    /** @var array<string, mixed> column_name => original JSON value (non-lossless cells) */
    private $original = [];
    /** @var array<string, string> column_name => reason (non-lossless cells; counts only) */
    private $reasons = [];

    /**
     * @param array<string, mixed>|null $json decoded `value`
     */
    public static function of(CustomTable $table, ?array $json): self
    {
        $projection = new self();
        $json = $json ?? [];
        foreach (static::plan($table) as [$pcol, $name, $type]) {
            $projection->put($pcol, $name, $type, $json);
        }
        return $projection;
    }

    /** @var \WeakMap<object, array<int, array{0: string, 1: string, 2: string}>>|null plans by the collection of columns */
    private static $plans = null;

    /**
     * The columns of a table that have a typed column: [staging column, column_name, physical type], in the order of the
     * columns. Worked out once for each set of columns and reused for every row (Projection::of): working it out again
     * for each row decoded the options of every column and checked every name, the larger part of projecting a row.
     *
     * Kept for the collection of columns the table holds (custom_columns_cache): a change of the columns (saved, or the
     * caches cleared) gives the table a new collection, and so a new plan; the old one goes with its collection.
     *
     * @return array<int, array{0: string, 1: string, 2: string}>
     */
    public static function plan(CustomTable $table): array
    {
        $columns = $table->custom_columns_cache;
        if (self::$plans === null) {
            self::$plans = new \WeakMap();
        }
        if (!isset(self::$plans[$columns])) {
            self::$plans[$columns] = static::buildPlan($columns);
        }
        return self::$plans[$columns];
    }

    /**
     * The plan of a set of columns, not kept (plan() keeps it).
     *
     * @param iterable<\Exceedone\Exment\Model\CustomColumn> $columns
     * @return array<int, array{0: string, 1: string, 2: string}>
     */
    public static function buildPlan(iterable $columns): array
    {
        $plan = [];
        foreach ($columns as $column) {
            $type = PhysicalColumnType::of($column);
            if ($type === null) {
                continue;
            }
            $plan[] = [PhysicalNaming::stagingColumn($column), (string)$column->column_name, $type];
        }
        return $plan;
    }

    /**
     * The projection of one column only (set-based write of one key).
     *
     * @param array<string, mixed>|null $json
     */
    public static function ofColumn(\Exceedone\Exment\Model\CustomColumn $column, ?array $json): self
    {
        $projection = new self();
        $type = PhysicalColumnType::of($column);
        if ($type !== null) {
            $projection->put(PhysicalNaming::stagingColumn($column), (string)$column->column_name, $type, $json ?? []);
        }
        return $projection;
    }

    /**
     * The JSON without the keys of the single-valued columns that have a typed column (the JSON a table that keeps no
     * JSON copy stores, TableStorage::writesWithoutShadow): the multi-valued columns and the keys that are not columns
     * of the table stay, in their order. null stays null.
     *
     * @param array<string, mixed>|null $json
     * @return array<string, mixed>|null
     */
    public static function withoutTyped(CustomTable $table, ?array $json): ?array
    {
        if ($json === null) {
            return null;
        }
        foreach (static::plan($table) as [, $name]) {
            unset($json[$name]);
        }
        return $json;
    }

    /** @param array<string, mixed> $json */
    private function put(string $pcol, string $name, string $type, array $json): void
    {
        $value = array_key_exists($name, $json) ? $json[$name] : null;
        if ($value === null) {
            if (array_key_exists($name, $json) && PhysicalTextSearch::isTextType($type) && PhysicalTextSearch::jsonNullAsText()) {
                // D-3, switchable: a text cell whose JSON is null holds the text the JSON side reads ('null'); the
                // public value stays null through value_original
                $this->typed[$pcol] = PhysicalTextSearch::JSON_NULL_TEXT;
                $this->original[$name] = null;
                return;
            }
            $this->typed[$pcol] = null;
            return;
        }
        $cell = CellConverter::convertAs($type, $value);
        $this->typed[$pcol] = $cell->typed();
        if (!$cell->isLossless()) {
            $this->original[$name] = $value;
            $this->reasons[$name] = (string)$cell->reason();
        }
    }

    /** @return array<string, int|string|null> */
    public function typed(): array
    {
        return $this->typed;
    }

    /** @return array<string, mixed> */
    public function original(): array
    {
        return $this->original;
    }

    /** @return array<string, string> */
    public function reasons(): array
    {
        return $this->reasons;
    }

    /**
     * A JSON `value` as the writes without the copy store it: an object, also when no key is left (`{}`, never `[]`:
     * a plugin or a script that decodes `value` to an object, or reads `value->'$.x'`, expects an object), letters as
     * they are (MariaDB keeps the text it is given). null stays null.
     *
     * @param array<mixed>|null $json
     */
    public static function encodeObject(?array $json): ?string
    {
        if ($json === null) {
            return null;
        }
        if (count($json) === 0) {
            return '{}';
        }
        return (string)json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Decode a stored JSON text (or an already decoded array) to an array; null when absent.
     *
     * @param mixed $json
     * @return array<string, mixed>|null
     */
    public static function decode($json): ?array
    {
        if (is_array($json)) {
            return $json;
        }
        if ($json === null || $json === '') {
            return null;
        }
        $decoded = json_decode((string)$json, true);
        return is_array($decoded) ? $decoded : null;
    }
}
