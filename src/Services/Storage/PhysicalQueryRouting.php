<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;

/**
 * Storage-aware query keys (Stage B block 4, 02 §15.15), applied through the P1 contract
 * CustomColumn::getQueryKeyFor($purpose).
 *
 * On a table that reads physical (TableStorage::readsPhysical, from the cached model - safe for
 * reads, see TableStorage::fromModel), a single-valued column whose physical type is NOT a
 * string type resolves to its typed column `pcol_<suuid>` for the purposes whose semantics on
 * typed values are decided (L5, 02 §15.5):
 *   QUERY_PURPOSE_GENERAL (select / where / group / summary / join), SORT, CAST.
 * Everything else keeps the existing key (index column or `value->col`), read from the JSON
 * shadow, which is complete and synchronized in physical_read - an explicit choice, not a guess:
 *   - multi-valued columns (always JSON, R2);
 *   - string types (text/textarea/editor/url, email/select/valtext/auto_number/boolean,
 *     file/image): collation of typed strings is open (D-6) - with exment.storage_text_on_pcol on they are read
 *     from the typed column for every purpose, as recommended for D-6 (PhysicalTextSearch);
 *   - NULL_CHECK: empty semantics of a cell held only in value_original is open (D-3);
 *   - LOOKUP: coercion of a typed input to a typed column is not designed (§15.11.2);
 *   - UNIQUE: duplicate normalization on typed values is open (§15.11.11);
 *   - CONTAINS: element matching of a scalar typed value is not designed (§15.11.6).
 * The key is relative to the column's OWN table (custom_table_cache), so callers qualify it with
 * that table's name or join alias exactly as they qualify the existing key.
 * Index-name policies (ColumnQueryKey index / index_without_ddl / index_if_present) and direct
 * getQueryKey() / getQueryKeyWithoutAlter() callers keep the generated index column, which is
 * computed from the JSON shadow.
 */
final class PhysicalQueryRouting
{
    private const ROUTED_PURPOSES = [
        CustomColumn::QUERY_PURPOSE_GENERAL,
        CustomColumn::QUERY_PURPOSE_SORT,
        CustomColumn::QUERY_PURPOSE_CAST,
    ];

    private const STRING_TYPES = [
        PhysicalColumnType::MEDIUMTEXT,
        PhysicalColumnType::VARCHAR255,
        PhysicalColumnType::VARCHAR768,
    ];

    /**
     * The purposes a text column is read from its typed column for, with exment.storage_text_on_pcol on
     * (PhysicalTextSearch, D-6 as recommended): every purpose. NULL_CHECK keeps `IS NULL` (the same on both sides but
     * for a JSON null, see PhysicalTextSearch); LOOKUP and UNIQUE compare text with text; CONTAINS of a single value
     * matches the same text (whereInArrayString).
     */
    private const TEXT_PURPOSES = [
        CustomColumn::QUERY_PURPOSE_GENERAL,
        CustomColumn::QUERY_PURPOSE_SORT,
        CustomColumn::QUERY_PURPOSE_CAST,
        CustomColumn::QUERY_PURPOSE_NULL_CHECK,
        CustomColumn::QUERY_PURPOSE_LOOKUP,
        CustomColumn::QUERY_PURPOSE_CONTAINS,
        CustomColumn::QUERY_PURPOSE_UNIQUE,
    ];

    /**
     * The typed column of $column for $purpose, or null to keep the existing key.
     * A text column (exment.storage_text_on_pcol on, PhysicalTextSearch::key): the typed column for a column with the
     * search index, `pcol_<suuid> COLLATE utf8mb4_bin` for one without (the same result as the JSON side).
     */
    public static function keyFor(CustomColumn $column, string $purpose): ?string
    {
        $typedPurpose = in_array($purpose, self::ROUTED_PURPOSES, true);
        if (!$typedPurpose && !(in_array($purpose, self::TEXT_PURPOSES, true) && PhysicalTextSearch::enabled())) {
            return null;
        }
        $table = $column->custom_table_cache;
        if (!($table instanceof CustomTable) || !TableStorage::fromModel($table)->readsPhysical()) {
            return null;
        }
        $type = PhysicalColumnType::of($column);
        if ($type === null) {
            return null;
        }
        if (!static::isRoutedType($type)) {
            // a long text is sorted by its index column, as on a JSON table (the index of the typed column cannot sort)
            return ($purpose === CustomColumn::QUERY_PURPOSE_SORT ? PhysicalTextSearch::sortKey($column) : null)
                ?? static::textKey($column, boolval($column->index_enabled));
        }
        return $typedPurpose ? PhysicalNaming::stagingColumn($column) : null;
    }

    /**
     * The key of a text column on its typed column (PhysicalTextSearch::key), or null (the switch off, not a text
     * column, not a table reading physical, or the typed column not ready). $indexed: compared as the column with the
     * search index compares (its generated column's collation); false: as `value->column` compares (binary).
     */
    public static function textKey(CustomColumn $column, bool $indexed): ?string
    {
        return PhysicalTextSearch::key($column, $indexed);
    }

    /**
     * keyFor() for the callers that handle a typed value (a number, a date, an id, yes/no): null for a text column,
     * which is compared with its text as on the JSON side (an empty text '' is a value there, a search value is not
     * converted).
     */
    public static function typedKeyFor(CustomColumn $column, string $purpose): ?string
    {
        $type = PhysicalColumnType::of($column);
        if ($type === null || !static::isRoutedType($type)) {
            return null;
        }
        return static::keyFor($column, $purpose);
    }

    /**
     * Whether `CAST(<column> AS <cast type>)` returns the typed column unchanged, so the filter /
     * sort expression can use the column itself (and its index). True only when ALL hold:
     *  - the key being cast IS the column's typed column on a table reading physical (resolved from
     *    storage state and column metadata; a name that merely looks like pcol_* does not count);
     *  - the cast type is the logical type the physical type stores:
     *      integer (signed)  <- bigint / int unsigned   (value-preserving, ordering identical)
     *      date, datetime, time <- date / datetime / time (datetime(0): no fractional part to cut)
     *      decimal(p, s)     <- decimal(22,8) only when s >= 8 and p >= 22 (a smaller scale ROUNDS:
     *                           the cast is then a real transformation and stays).
     * Strings never get a cast. NULL stays NULL in both forms.
     *
     * @param array<string, mixed> $castOptions options of CustomItem::getCastOptions()
     */
    public static function isCastRedundant(CustomColumn $column, string $resolvedKey, string $castType, array $castOptions): bool
    {
        $typed = static::keyFor($column, CustomColumn::QUERY_PURPOSE_CAST);
        if ($typed === null || $resolvedKey !== $typed) {
            return false;
        }
        $physical = PhysicalColumnType::of($column);
        switch ($castType) {
            case \Exceedone\Exment\Enums\DatabaseDataType::TYPE_INTEGER:
                // SQL Server: the grammar's integer cast is `int` (32 bit) and CAST(bigint AS int) RAISES an
                // overflow error (8115) above 2147483647 [measured]. On a physical BIGINT column the cast is
                // therefore NOT an identity - it is a defect of the JSON-era expression (the JSON path keeps
                // it: unchanged). The integer semantics the operation wants (compare / order as an integer)
                // are the column's own, so the cast is dropped: values beyond the signed INT range filter
                // and sort correctly instead of failing the whole query. INTENTIONAL OVERFLOW BUG FIX
                // (physical_read tables only; documented 02 §15.21).
                return in_array($physical, [PhysicalColumnType::BIGINT, PhysicalColumnType::UINT], true);
            case \Exceedone\Exment\Enums\DatabaseDataType::TYPE_DATE:
                return $physical === PhysicalColumnType::DATE;
            case \Exceedone\Exment\Enums\DatabaseDataType::TYPE_DATETIME:
                return $physical === PhysicalColumnType::DATETIME;
            case \Exceedone\Exment\Enums\DatabaseDataType::TYPE_TIME:
                return $physical === PhysicalColumnType::TIME;
            case \Exceedone\Exment\Enums\DatabaseDataType::TYPE_DECIMAL:
                if ($physical !== PhysicalColumnType::DECIMAL) {
                    return false;
                }
                // CustomItem option-less decimal casts with the grammar default (length 50, digits 2)
                $length = (int)($castOptions['length'] ?? 50);
                $digits = (int)($castOptions['decimal_digit'] ?? 2);
                return $length >= 22 && $digits >= 8;
        }
        return false;
    }

    /**
     * Whether the SORT of a view may order by the typed column itself instead of `CAST(<column> AS <cast type>)`.
     * Everything isCastRedundant() allows, and also a decimal cast with a smaller scale (a decimal column with
     * "decimal digits" set, e.g. 2: `CAST(pcol AS DECIMAL(50, 2))`). That cast rounds, so it stays in a filter (a
     * rounded value can pass a bound the stored value does not), but rounding never reverses two values: the
     * order of the stored values is the order of the rounded ones, only values that round to the same number are
     * no longer tied (they were ordered by id, now by the stored value, then by id). With the cast the index of the
     * typed column could not be used and a sort of 1,000,000 rows read every row (ISS00064, 2026-12-10: the sort
     * of an amount with 2 decimal digits took 1.9-2.3 s, the dates 0.4 s).
     *
     * @param array<string, mixed> $castOptions options of CustomItem::getCastOptions()
     */
    public static function isSortCastRedundant(CustomColumn $column, string $resolvedKey, string $castType, array $castOptions): bool
    {
        if (static::isCastRedundant($column, $resolvedKey, $castType, $castOptions)) {
            return true;
        }
        if ($castType !== \Exceedone\Exment\Enums\DatabaseDataType::TYPE_DECIMAL) {
            return false;
        }
        $typed = static::keyFor($column, CustomColumn::QUERY_PURPOSE_CAST);
        return $typed !== null && $resolvedKey === $typed && PhysicalColumnType::of($column) === PhysicalColumnType::DECIMAL;
    }

    /** Whether queries on a table reading physical use the typed column of this physical type. */
    public static function isRoutedType(string $type): bool
    {
        return !in_array($type, self::STRING_TYPES, true);
    }

    /**
     * Whether a read may create a missing generated index column (getIndexColumnName auto-DDL).
     * Only plain JSON tables: during conversion and on physical tables a read never runs DDL - a
     * missing column makes the query fail instead.
     */
    public static function allowsReadTimeDdl(?CustomTable $table): bool
    {
        return !($table instanceof CustomTable) || TableStorage::fromModel($table)->isJson();
    }
}
