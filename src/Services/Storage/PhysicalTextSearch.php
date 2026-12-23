<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\SchemaColumns;
use Illuminate\Support\Facades\DB;

/**
 * Text columns (D-6) searched, sorted and grouped on their typed column `pcol_<suuid>` of a table reading physical,
 * with the same result as the JSON side. Behind a switch, on by default: exment.storage_text_on_pcol
 * (EXMENT_STORAGE_TEXT_ON_PCOL=false turns it off). Off, as before: the text types stay on the JSON shadow (PhysicalQueryRouting)
 * and a typed text column is created with the default collation of the table, as before. MySQL and MariaDB only
 * (SQL Server keeps the JSON shadow).
 *
 * What the JSON side compares with today (measured, physical-only-d6-collation-20261220.md):
 *  - a column with the search index (index_enabled): its generated column column_<suuid>, nvarchar(768) = utf8mb3
 *    with the server's default collation of utf8mb3 (utf8mb3_general_ci on MySQL 8 and MariaDB 10.x / 11.4,
 *    utf8mb3_uca1400_ai_ci on MariaDB 11.5+);
 *  - a column without it: json_unquote(json_extract(value, ...)), utf8mb4_bin.
 * The rules (the recommended ones of the proposal; snoro has not decided D-6 yet):
 *  - R1: a typed text column is created (and altered by exment:storage-text-collation) with the utf8mb4 version of
 *    the collation of the generated column of the column - the one it has, or the server's default for utf8mb3 when
 *    there is none (collationFor()). The typed column's own collation in the schema is the record of the choice.
 *  - R2: a column without the search index is compared, sorted and grouped `pcol COLLATE utf8mb4_bin` (binary(); the
 *    query grammar of MySQL / MariaDB wraps the suffix: MySqlGrammar::wrapSegments).
 *  - R3: the search index setting changes no typed column (no DDL); only R2 is added or left out.
 * A column with the search index is read from the typed column only when the typed column has the collation R1 asks
 * for (ready()): a table converted before (utf8mb4_unicode_ci, which also matches full-width / half-width, kana and
 * voiced marks) keeps the JSON shadow until exment:storage-text-collation is run.
 *
 * Not the same as the JSON side (D-3): a cell whose JSON is null (only written from outside Exment) is the text
 * 'null' on the JSON side and NULL in the typed column, unless exment.storage_json_null_as_text (jsonNullAsText()); a JSON true in a text column is 'true' there and '1'
 * in the typed column. A value that the generated column cannot hold (over 768 characters, 4-byte characters such
 * as emoji) is not in the JSON-side result of an indexed column at all, and is in the typed one.
 */
final class PhysicalTextSearch
{
    public const BINARY_COLLATION = 'utf8mb4_bin';

    /** What binary() appends; the grammar of MySQL / MariaDB keeps it outside the quoted name. */
    public const BINARY_SUFFIX = ' COLLATE ' . self::BINARY_COLLATION;

    /** The prefix length (characters) of the index of a mediumtext typed column. */
    public const MEDIUMTEXT_INDEX_PREFIX = 255;

    private const TEXT_TYPES = [
        PhysicalColumnType::MEDIUMTEXT,
        PhysicalColumnType::VARCHAR255,
        PhysicalColumnType::VARCHAR768,
    ];

    /** @var array<string, string> connection name => the server's default collation of utf8mb3, in utf8mb4 */
    private static $serverDefault = [];

    /** Whether the switch is on and the database is MySQL or MariaDB. */
    public static function enabled(): bool
    {
        if (!boolval(config('exment.storage_text_on_pcol', true))) {
            return false;
        }
        return in_array(PhysicalSchemaManager::driverFamily(), ['mysql', 'mariadb'], true);
    }

    /** What a text cell whose JSON is null holds in its typed column with jsonNullAsText() (the text of the JSON side). */
    public const JSON_NULL_TEXT = 'null';

    /**
     * D-3 (not decided; switchable): whether a text cell whose JSON is null (a value cleared on a save: the key is there,
     * its value null) holds the text 'null' in its typed column, as the JSON side reads it (json_unquote gives 'null',
     * and the generated index column too), with value_original[column] = null so the public value stays null
     * (PublicValueResolver reads value_original first). Then every search, sort and group finds what the JSON side
     * finds. Off (exment.storage_json_null_as_text false, the default): the typed column holds NULL - the cell is
     * "empty", is not in "not equal x", sorts first and groups with a cell without the key. Exment itself never writes
     * a JSON null (every way of emptying a value removes the key, measured on rc18 by 207): only a row written from
     * outside (SQL) has one. Only with the switch of the text columns on
     * (enabled()). A text value 'null' typed by a user is told apart by value_original: it has no entry.
     */
    public static function jsonNullAsText(): bool
    {
        return static::enabled() && boolval(config('exment.storage_json_null_as_text', false));
    }

    /** Whether a physical type is one of the text types. */
    public static function isTextType(?string $type): bool
    {
        return in_array($type, self::TEXT_TYPES, true);
    }

    /** The key compared as binary (R2): `<key> COLLATE utf8mb4_bin`. */
    public static function binary(string $key): string
    {
        return $key . self::BINARY_SUFFIX;
    }

    /**
     * A name segment that binary() made: [the typed column name, the collation], or null for any other segment (the
     * grammar wraps it as before).
     *
     * @return array{0: string, 1: string}|null
     */
    public static function splitBinary(string $segment): ?array
    {
        if (preg_match('/^(' . PhysicalNaming::STAGING_PREFIX . '[0-9a-z]{1,40}) COLLATE (' . self::BINARY_COLLATION . ')$/', $segment, $m) !== 1) {
            return null;
        }
        return [$m[1], $m[2]];
    }

    /**
     * The key as the name of a column, without the COLLATE of binary(), also with the table in front
     * (`t.pcol_... COLLATE utf8mb4_bin`): what a write names. Any other key as it is.
     */
    public static function columnName(string $key): string
    {
        if (!str_ends_with($key, self::BINARY_SUFFIX)) {
            return $key;
        }
        $dot = strrpos($key, '.');
        $qualifier = $dot === false ? '' : substr($key, 0, $dot + 1);
        $split = static::splitBinary(substr($key, strlen($qualifier)));
        return $split === null ? $key : $qualifier . $split[0];
    }

    /**
     * The key of a text column of a table reading physical (null: keep the key of the JSON side): the typed column when
     * the switch is on and the typed column is ready; compared as binary (R2) unless $indexed (the search index on:
     * the typed column's own collation, R1).
     */
    public static function key(CustomColumn $column, bool $indexed): ?string
    {
        if (!static::enabled() || !static::isTextType(PhysicalColumnType::of($column))) {
            return null;
        }
        $table = $column->custom_table_cache;
        if (!($table instanceof CustomTable) || !TableStorage::fromModel($table)->readsPhysical()) {
            return null;
        }
        if (!static::ready($column, $indexed)) {
            return null;
        }
        $pcol = PhysicalNaming::stagingColumn($column);
        if ($indexed && !static::indexed($table, $pcol) && !ShadowlessQuery::appliesTo($table)) {
            // the typed column has no index yet (the index job has not run) and the generated column of the search
            // index is there with its index: keep it, with the same answers (R1), instead of reading every row
            return null;
        }
        return $indexed ? $pcol : static::binary($pcol);
    }

    /**
     * The key a long text column (mediumtext) with the search index is SORTED by on a table reading physical: its index
     * column column_<suuid> - the text a JSON table sorts by (its first 768 characters, the same collation), with an index
     * over all of it. The index of the typed column has the first 255 characters only, and the database cannot sort by
     * such an index: a page of a list read every row (100,000 rows: 0.2 s, not 0.01 s). With the JSON copy the index column is
     * the one of the JSON; without it, it is made from the typed column (sortColumnSql(), StorageAutoIndexer). Null: no such
     * column of this table (yet) - sorted by the typed column, the same order but for emoji (and texts equal in their first 256 characters), every row read.
     */
    public static function sortKey(CustomColumn $column): ?string
    {
        if (!static::sortsByIndexColumn($column) || !static::enabled()) {
            return null;
        }
        $table = $column->custom_table_cache;
        if (!($table instanceof CustomTable) || !TableStorage::fromModel($table)->readsPhysical()) {
            return null;
        }
        $db_table_name = getDBTableName($table);
        $name = PhysicalNaming::virtualColumn($column);
        if (!SchemaColumns::leadsIndex($db_table_name, $name)) {
            return null;
        }
        return !ShadowlessQuery::appliesTo($table) || in_array($name, SchemaColumns::generatedFromTyped($db_table_name), true) ? $name : null;
    }

    /** Whether a column is sorted by its index column (sortKey()): a single-valued long text with the search index. */
    public static function sortsByIndexColumn(CustomColumn $column): bool
    {
        if (!boolval($column->index_enabled) || $column->isMultipleEnabled()) {
            return false;
        }
        $type = PhysicalColumnType::of($column);
        if ($type === PhysicalColumnType::MEDIUMTEXT) {
            return true;
        }
        // a choice, a file ... made without the search index is a mediumtext too (PhysicalColumnType::creationType)
        $table = $column->custom_table_cache;
        return static::isTextType($type) && $table instanceof CustomTable
            && in_array(PhysicalNaming::stagingColumn($column), SchemaColumns::mediumtexts(getDBTableName($table)), true);
    }

    /**
     * Whether the expression of a generated column is the one of sortColumnDefinition() on this database: made from a typed
     * column, and on MariaDB with the replacement (a backup of MySQL restored there has the column without it).
     */
    public static function sortsRight(string $expression): bool
    {
        return strpos($expression, PhysicalNaming::STAGING_PREFIX) !== false
            && (PhysicalSchemaManager::driverFamily() !== 'mariadb' || stripos($expression, 'regexp_replace') !== false);
    }

    /**
     * The definition of the index column of a long text column, made from its typed column. Type, collation and content
     * as on a JSON table: nvarchar(768), the first 768 characters, '?' for a character utf8mb3 cannot hold (an emoji). No
     * text stops a save, also not in the strict mode of the database (MariaDB refuses such a character in CONVERT ...
     * USING then, so it is replaced before).
     */
    public static function sortColumnDefinition(CustomColumn $column): string
    {
        $grammar = DB::connection()->getQueryGrammar();
        $text = $grammar->wrap(PhysicalNaming::stagingColumn($column));
        if (PhysicalSchemaManager::driverFamily() === 'mariadb') {
            $text = "regexp_replace({$text}, '[^\\\\x{0}-\\\\x{FFFF}]', '?')";
        }
        return $grammar->wrap(PhysicalNaming::virtualColumn($column)) . " nvarchar(768) generated always as (left(convert({$text} using utf8mb3), 768)) " . (static::sortColumnStored() ? 'stored' : 'virtual');
    }

    /**
     * Whether the column of sortColumnDefinition() keeps its text (STORED): on MariaDB. MariaDB copies a table, and every
     * save waits (1,000,000 records: half a minute), each time a column is added or dropped while the table has an index on a
     * virtual column; with a stored one it changes the definition only. The table is a little larger (6 %), and the column
     * itself is added with a copy: for a new table that is nothing, for a large one it is when the search index of a long
     * text is turned on. MySQL adds and drops columns at once either way.
     */
    public static function sortColumnStored(): bool
    {
        return PhysicalSchemaManager::driverFamily() === 'mariadb' && boolval(config('exment.storage_sort_column_stored', true));
    }

    /**
     * Whether a live column (Schema::getColumns()) is the one sortColumnDefinition() makes now. One of a release candidate
     * is virtual on MariaDB: it sorts right (sortsRight()), and is made again by exment:update on a small table and by
     * exment:storage-reindex.
     *
     * @param array<string, mixed> $live
     */
    public static function isSortColumnOfNow(array $live): bool
    {
        return static::sortsRight(strval($live['generation']['expression'] ?? ''))
            && !(static::sortColumnStored() && PhysicalSchemaManager::isVirtualGenerated($live));
    }

    /**
     * Whether the typed column $pcol is the first column of an index of the table (StorageAutoIndexer makes it), so a
     * search on it (`= ?`, `LIKE 'word%'`) reads the index, not every row.
     */
    public static function indexed(CustomTable $table, string $pcol): bool
    {
        return SchemaColumns::leadsIndex(getDBTableName($table), $pcol);
    }

    /**
     * Whether `value-><column>` (ValueKey::VALUE) compares as the search index on the JSON side: on MySQL (not
     * MariaDB) a comparison `json_unquote(json_extract(value, ...)) = ?` (also IN, <, >) of a column whose generated
     * index column is there is replaced by the generated column, so it compares with its collation, not as binary
     * [measured, CI MySQL 8.4 2026-12-19]. LIKE and ORDER BY are not replaced (binary); VALUE is used for lookups by
     * equality, so the typed column follows the equality.
     */
    public static function jsonPathComparesAsIndex(CustomColumn $column): bool
    {
        if (!boolval($column->index_enabled) || PhysicalSchemaManager::driverFamily() !== 'mysql') {
            return false;
        }
        $table = $column->custom_table_cache;
        // a table without the JSON copy may have no generated column (PhysicalSchemaManager::needsNoIndexColumn): the same comparison
        return $table instanceof CustomTable
            && (ShadowlessQuery::appliesTo($table) || hasColumn(getDBTableName($table), PhysicalNaming::virtualColumn($column)));
    }

    /**
     * Whether the typed column can give the result of the JSON side: it is there, in utf8mb4, and for a column with
     * the search index it has the collation R1 asks for (collationFor()).
     */
    public static function ready(CustomColumn $column, bool $indexed): bool
    {
        $table = $column->custom_table_cache;
        if (!($table instanceof CustomTable)) {
            return false;
        }
        $db_table_name = getDBTableName($table);
        $collations = SchemaColumns::collations($db_table_name);
        $own = $collations[PhysicalNaming::stagingColumn($column)] ?? null;
        if ($own === null || strpos(strtolower($own), 'utf8mb4_') !== 0) {
            return false;
        }
        if (!$indexed) {
            // compared as binary (R2): the column's own collation is not used
            return true;
        }
        return strtolower($own) === strtolower(static::collationFor($db_table_name, PhysicalNaming::virtualColumn($column)));
    }

    /**
     * R1: the collation of a typed text column - the utf8mb4 version of the collation of the generated column
     * $generatedColumn when the table has it, else of the server's default collation of utf8mb3.
     */
    public static function collationFor(string $db_table_name, string $generatedColumn): string
    {
        $generated = SchemaColumns::collations($db_table_name)[$generatedColumn] ?? null;
        if ($generated !== null && preg_match('/^[a-z0-9_]+$/i', $generated) === 1) {
            return static::toUtf8mb4($generated);
        }
        return static::serverDefault();
    }

    /**
     * The collation to create the typed column $pcol of $type with (R1), or null to create it as before (the switch
     * off, not a text type, or SQL Server).
     */
    public static function creationCollation(string $db_table_name, string $pcol, string $type): ?string
    {
        if (!static::enabled() || !static::isTextType($type) || !PhysicalNaming::isStagingName($pcol)) {
            return null;
        }
        $generated = PhysicalNaming::VIRTUAL_PREFIX . substr($pcol, strlen(PhysicalNaming::STAGING_PREFIX));
        return static::collationFor($db_table_name, $generated);
    }

    /** `utf8mb3_x` / `utf8_x` -> `utf8mb4_x`; a utf8mb4 collation as it is. */
    public static function toUtf8mb4(string $collation): string
    {
        $collation = strtolower($collation);
        if (strpos($collation, 'utf8mb3_') === 0) {
            return 'utf8mb4_' . substr($collation, strlen('utf8mb3_'));
        }
        if (strpos($collation, 'utf8_') === 0) {
            return 'utf8mb4_' . substr($collation, strlen('utf8_'));
        }
        return $collation;
    }

    /** The server's default collation of utf8mb3 (what nvarchar gets), in utf8mb4; read once per process. */
    public static function serverDefault(): string
    {
        $name = strval(DB::connection()->getName());
        if (!isset(self::$serverDefault[$name])) {
            $found = null;
            foreach (["CONVERT('' USING utf8mb3)", "CONVERT('' USING utf8)"] as $expr) {
                try {
                    $row = DB::selectOne('SELECT COLLATION(' . $expr . ') AS c');
                    $found = $row !== null ? strval(((array)$row)['c'] ?? '') : null;
                } catch (\Illuminate\Database\QueryException $ex) {
                    $found = null;
                }
                if (!empty($found)) {
                    break;
                }
            }
            self::$serverDefault[$name] = static::toUtf8mb4(!empty($found) && preg_match('/^[a-z0-9_]+$/i', $found) === 1 ? $found : 'utf8mb3_general_ci');
        }
        return self::$serverDefault[$name];
    }

    /** The SQL type of a typed text column, for an ALTER ... MODIFY. */
    public static function sqlType(string $type): string
    {
        switch ($type) {
            case PhysicalColumnType::MEDIUMTEXT:
                return 'MEDIUMTEXT';
            case PhysicalColumnType::VARCHAR255:
                return 'VARCHAR(255)';
            case PhysicalColumnType::VARCHAR768:
                return 'VARCHAR(768)';
        }
        throw new \InvalidArgumentException("not a text type: $type");
    }

    /**
     * The typed text columns of a table whose collation is not what R1 asks for, each with the statement that changes
     * it (O-6): the definitions go into one ALTER TABLE ... MODIFY ..., MODIFY ... (alterCollationSql()). Reads only.
     *
     * @return array<int, array{column: string, staging_column: string, type: string, has: string, wants: string, definition: string}>
     */
    public static function collationChanges(CustomTable $table): array
    {
        $db_table_name = getDBTableName($table);
        $collations = SchemaColumns::collations($db_table_name);
        $grammar = DB::connection()->getQueryGrammar();
        $out = [];
        $live = null;
        foreach ($table->custom_columns_cache as $column) {
            $type = PhysicalColumnType::of($column);
            if (!static::isTextType($type)) {
                continue;
            }
            /** @var string $type */
            $pcol = PhysicalNaming::stagingColumn($column);
            $has = $collations[$pcol] ?? null;
            if ($has === null) {
                continue; // no typed column (not provisioned)
            }
            $wants = static::collationFor($db_table_name, PhysicalNaming::virtualColumn($column));
            if (strtolower($has) === strtolower($wants) || preg_match('/^[a-z0-9_]+$/', $wants) !== 1) {
                continue;
            }
            // the type the column has (PhysicalColumnType::creationType): only the collation is changed
            $live = $live ?? array_column(DB::connection()->getSchemaBuilder()->getColumns($db_table_name), 'type_name', 'name');
            $type = strtolower(strval($live[$pcol] ?? '')) === 'mediumtext' ? PhysicalColumnType::MEDIUMTEXT : $type;
            $out[] = [
                'column' => strval($column->column_name),
                'staging_column' => $pcol,
                'type' => $type,
                'has' => $has,
                'wants' => $wants,
                'definition' => $grammar->wrap($pcol) . ' ' . static::sqlType($type) . ' CHARACTER SET utf8mb4 COLLATE ' . $wants . ' NULL',
            ];
        }
        return $out;
    }

    /**
     * One ALTER TABLE for the changes of collationChanges() (the table is copied once), or null when there is none.
     *
     * @param array<int, array{definition: string}> $changes
     */
    public static function alterCollationSql(CustomTable $table, array $changes): ?string
    {
        if (empty($changes)) {
            return null;
        }
        $grammar = DB::connection()->getQueryGrammar();
        return 'ALTER TABLE ' . $grammar->wrapTable(getDBTableName($table)) . ' ' . implode(', ', array_map(function ($c) {
            return 'MODIFY ' . $c['definition'];
        }, $changes));
    }

    /**
     * The text cells whose typed column does not hold what exment.storage_json_null_as_text asks for, by column name.
     * Reads only. Both directions:
     *  - the setting on: the JSON is null and the typed column NULL (written before the setting) -> to the text 'null';
     *  - the setting off: the typed column holds 'null' BECAUSE of the setting - value_original has the column with a
     *    JSON null, the marker Projection writes with it (a text "null" typed by a user has no value_original entry) ->
     *    back to NULL.
     *
     * @return array<string, array<int, int>> column name => ids
     */
    public static function jsonNullRows(CustomTable $table): array
    {
        if (!in_array(PhysicalSchemaManager::driverFamily(), ['mysql', 'mariadb'], true)) {
            return [];
        }
        $db_table_name = getDBTableName($table);
        if (!hasColumn($db_table_name, PhysicalNaming::VALUE_ORIGINAL)) {
            return [];
        }
        $asText = static::jsonNullAsText();
        $collations = SchemaColumns::collations($db_table_name);
        $out = [];
        foreach ($table->custom_columns_cache as $column) {
            if (!static::isTextType(PhysicalColumnType::of($column))) {
                continue;
            }
            $pcol = PhysicalNaming::stagingColumn($column);
            if (!isset($collations[$pcol])) {
                continue;
            }
            $path = '$."' . str_replace('"', '', strval($column->column_name)) . '"';
            $query = DB::table($db_table_name);
            if ($asText) {
                $query->whereNull($pcol)->whereRaw("JSON_TYPE(JSON_EXTRACT(`value`, ?)) = 'NULL'", [$path]);
            } else {
                $query->where(static::binary($pcol), static::JSON_NULL_TEXT)
                    ->whereRaw("JSON_TYPE(JSON_EXTRACT(`value_original`, ?)) = 'NULL'", [$path]);
            }
            $ids = $query->pluck('id')->map(function ($id) {
                return intval($id);
            })->all();
            if (!empty($ids)) {
                $out[strval($column->column_name)] = $ids;
            }
        }
        return $out;
    }

    /**
     * jsonNullRows() written again (StorageBulkWrite::projectKey, which projects as the setting says now: the text
     * 'null' and value_original null, or NULL and no value_original entry), one row at a time. Returns the number of cells written.
     */
    public static function writeJsonNullRows(CustomTable $table): int
    {
        $db_table_name = getDBTableName($table);
        $count = 0;
        foreach (static::jsonNullRows($table) as $name => $ids) {
            foreach ($ids as $id) {
                DB::transaction(function () use ($table, $db_table_name, $id, $name) {
                    StorageBulkWrite::projectKey($table, $db_table_name, $id, $name);
                });
                $count++;
            }
        }
        return $count;
    }

    /** For tests: read the server's default again. */
    public static function forget(): void
    {
        self::$serverDefault = [];
    }
}
