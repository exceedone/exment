<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Database\Query\ExtendedBuilder;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Exceptions\StorageConversionException;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\Encryption\EncryptedColumns;
use Exceedone\Exment\Services\Encryption\EncryptedValue;
use Exceedone\Exment\Services\SchemaColumns;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression as RawExpression;

/**
 * `value-><column>` in a query on a table whose JSON `value` keeps no copy of the single-valued columns
 * (ShadowlessQuery::appliesTo). A plugin written for Exment 7 asks `->where('value->code', 'A-1')`, sorts by
 * `value->day`, or reads `select('value->name')`: on such a table the JSON path is NULL for every row, and the query
 * found nothing without saying so. The grammar (Query\Grammars\TranslatesValuePaths) asks this class for each JSON path
 * it writes, and gets the SQL of the text the JSON would hold: the value kept in value_original, else the typed column
 * written as Exment writes it in the JSON (PublicValueRenderer).
 *
 * The answers are the ones of a JSON table, the text comparisons included: 10 sorts before 9, "007" is not "7", capital
 * and small letters differ. A query that wants the typed column (numbers in the order of numbers, the index) asks for
 * its key: CustomColumn::getQueryKey(), ValueKey::of().
 *
 * The rule for writes: on a table with typed columns, a write of `value` or `value-><column>` through the query builder
 * either changes the JSON and the typed columns to the same thing, or is refused with the reason. None passes and leaves
 * the two sides different, and none empties a column nobody named (assertNothingLost).
 *
 * Not touched: a JSON table, any other table, the reads of a table with the copy, a multi-valued column (it stays in the JSON), a
 * name that is not a column, and SQL written by hand (whereRaw, selectRaw, DB::raw). MySQL / MariaDB only: a table on
 * SQL Server always keeps the copy. Off (EXMENT_STORAGE_VALUE_PATH=false): the SQL as it is written.
 */
final class ValuePath
{
    /** @var CustomTable */
    public $table;
    /** @var CustomColumn */
    public $column;
    /** @var string the physical type of the typed column */
    public $type;
    /** @var string|null what is written before `value` (a table name or an alias) */
    public $qualifier;
    /** @var bool the path goes on below the column (`value->column->key`, `value->column[0]`) */
    public $deeper;

    private function __construct(CustomTable $table, CustomColumn $column, string $type, ?string $qualifier, bool $deeper)
    {
        $this->table = $table;
        $this->column = $column;
        $this->type = $type;
        $this->qualifier = $qualifier;
        $this->deeper = $deeper;
    }

    public static function enabled(): bool
    {
        return boolval(config('exment.storage_value_path', true));
    }

    /**
     * The single-valued column a JSON selector names, or null (the selector is left as it is).
     *
     * @param array<int, Builder> $queries the queries being written, the innermost last: their tables and aliases
     */
    public static function find(string $selector, array $queries): ?self
    {
        return static::findIn($selector, $queries, fn (string $dbTable) => static::withoutCopy($dbTable));
    }

    /**
     * @param array<int, Builder> $queries
     * @param \Closure(string): ?CustomTable $tableOf the custom table of a value table name, null to leave its paths
     */
    private static function findIn(string $selector, array $queries, \Closure $tableOf): ?self
    {
        $at = strpos($selector, 'value->');
        if ($at === false || ($at > 0 && $selector[$at - 1] !== '.')) {
            return null;
        }
        $qualifier = $at === 0 ? null : str_replace('`', '', substr($selector, 0, $at - 1));
        $table = static::tableOf($qualifier, $queries, $tableOf);
        return $table === null || !static::enabled() ? null : static::of($table, substr($selector, $at + 7), $qualifier);
    }

    /** The single-valued column at the start of a path (`column`, `column->key`, `column[0]`) of a table without the copy. */
    private static function of(CustomTable $table, string $path, ?string $qualifier): ?self
    {
        $name = explode('->', $path, 2)[0];
        $column = StorageBulkWrite::typedColumn($table, $name);
        if ($column === null && ($bracket = strpos($name, '[')) !== false) {
            $column = StorageBulkWrite::typedColumn($table, substr($name, 0, $bracket));
        }
        $type = $column === null ? null : PhysicalColumnType::of($column);
        if ($column === null || $type === null) {
            return null;
        }
        return new self($table, $column, $type, $qualifier, $path !== (string)$column->column_name);
    }

    /**
     * The table without the copy that `value` is of: by the name or the alias in front of it, else the first table of
     * custom data of the innermost query that has one.
     *
     * @param array<int, Builder> $queries
     * @param \Closure(string): ?CustomTable $of
     */
    private static function tableOf(?string $qualifier, array $queries, \Closure $of): ?CustomTable
    {
        foreach (array_reverse($queries) as $query) {
            foreach (static::namesOf($query) as [$alias, $name]) {
                $custom = str_starts_with($name, 'exm__');
                if ($qualifier === null ? $custom : ($qualifier === $alias || ($custom && $qualifier === $name))) {
                    return $custom ? $of($name) : null;
                }
            }
        }
        // the table of an outer query, named in a subquery that Laravel writes before the outer one
        return $qualifier !== null && str_starts_with($qualifier, 'exm__') ? $of($qualifier) : null;
    }

    /** The custom table of a value table name when its rows have no JSON copy, else null. */
    public static function withoutCopy(string $dbTableName): ?CustomTable
    {
        if (!str_starts_with($dbTableName, 'exm__')) {
            return null;
        }
        $table = CustomTable::firstRecordCacheBy(['suuid'], [substr($dbTableName, 5)]);
        return $table instanceof CustomTable && ShadowlessQuery::appliesTo($table) ? $table : null;
    }

    /**
     * The custom table of a value table name when a write has to reach its typed columns, else null: a table without the
     * copy, and a table with typed columns and the JSON copy, where a save writes both (being converted, or converted).
     */
    private static function withTypedColumns(string $dbTableName): ?CustomTable
    {
        $table = static::withoutCopy($dbTableName);
        if ($table !== null || !str_starts_with($dbTableName, 'exm__')) {
            return $table;
        }
        $table = CustomTable::firstRecordCacheBy(['suuid'], [substr($dbTableName, 5)]);
        return $table instanceof CustomTable && in_array(TableStorage::fromModel($table)->state(), StorageState::projectingWriteStates(), true) ? $table : null;
    }

    /**
     * [alias, table name] of the from and the joins of a query.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    private static function namesOf(Builder $query): array
    {
        $names = [];
        foreach (array_merge([$query->from], array_map(fn ($join) => $join->table, $query->joins ?? [])) as $from) {
            if ($from instanceof Expression) {
                $from = $from->getValue($query->getGrammar());
            }
            if (is_string($from) && preg_match('/^\s*`?(\w+)`?(?:\s+(?:as\s+)?`?(\w+)`?)?\s*$/iu', $from, $m) === 1) {
                $names[] = [$m[2] ?? $m[1], $m[1]];
            }
        }
        return $names;
    }

    /**
     * The table without the copy that `value` of a query is of, by the name in front of it (null: the from).
     *
     * @param bool $orWithCopy also a table with typed columns and the copy
     */
    public static function tableIn(Builder $query, ?string $qualifier, bool $orWithCopy = false): ?CustomTable
    {
        return static::tableOf($qualifier, [$query], fn (string $dbTable) => $orWithCopy ? static::withTypedColumns($dbTable) : static::withoutCopy($dbTable));
    }

    /** The value table of the from of a query (`exm__x`, `exm__x as a`), or null. */
    public static function fromTable(Builder $query): ?CustomTable
    {
        $names = static::namesOf($query);
        return isset($names[0]) ? static::withoutCopy($names[0][1]) : null;
    }

    // ------------------------------------------------------------------ the SQL of a read

    /** A column of the row (the typed column, value_original), with the name or the alias in front as it was written. */
    public function key(string $name): string
    {
        return ($this->qualifier === null ? '' : $this->qualifier . '.') . $name;
    }

    public function typedKey(): string
    {
        return $this->key(PhysicalNaming::stagingColumn($this->column));
    }

    public function originalKey(): string
    {
        return $this->key(PhysicalNaming::VALUE_ORIGINAL);
    }

    /** The JSON path of the column, as a literal: '$."column"'. */
    public function path(): string
    {
        return static::pathOf((string)$this->column->column_name);
    }

    private static function pathOf(string $name): string
    {
        return static::literal('$."' . $name . '"');
    }

    /** @return RawExpression<float|int|literal-string> */
    private static function sql(string $sql): RawExpression
    {
        /** @phpstan-ignore argument.type (names quoted by the grammar, literals of literal() and hex()) */
        return new RawExpression($sql);
    }

    /** A text of Exment (the name of a column) as a literal. */
    public static function literal(string $text): string
    {
        return "'" . str_replace(['\\', "'"], ['\\\\', "''"], $text) . "'";
    }

    /** A text of the caller as a literal: its bytes in hexadecimal, so nothing in it can end the literal. */
    private static function hex(string $text): string
    {
        return $text === '' ? "''" : '_utf8mb4 0x' . bin2hex($text);
    }

    /**
     * The typed column as the text the JSON holds: a number without the zeros at its end, a date as Y-m-d.
     *
     * @param string $typed the typed column, quoted
     */
    public function text(string $typed): string
    {
        return static::textOf($this->type, $typed);
    }

    /** text() of a typed column of the type $type. */
    public static function textOf(string $type, string $typed): string
    {
        if (PhysicalTextSearch::isTextType($type)) {
            return $typed;
        }
        $text = "cast($typed as char)";
        return $type === PhysicalColumnType::DECIMAL
            ? "trim(trailing '.' from trim(trailing '0' from $text))" : $text;
    }

    /**
     * What `json_unquote(json_extract(value, path))` gives on a JSON table. json_quote and json_unquote around the text:
     * the result has the collation (binary) and the rank of the one of the JSON function when it meets another column.
     *
     * @param string $typed the typed column, quoted
     * @param string $original value_original, quoted
     */
    public function unquoted(string $typed, string $original): string
    {
        $path = $this->path();
        return "json_unquote(case when json_contains_path($original, 'one', $path) then json_extract($original, $path) else json_quote({$this->text($typed)}) end)";
    }

    /**
     * A JSON object with this column only, as the JSON would hold it (no key without a value): in the place of `value`,
     * for every other JSON function (is null, contains, length, a path below the column).
     *
     * @param string $typed the typed column, quoted
     * @param string $original value_original, quoted
     * @param bool $asSaved the letters written as a save writes them (savedText())
     */
    public function document(string $typed, string $original, bool $asSaved = false): string
    {
        $name = (string)$this->column->column_name;
        $object = $asSaved
            ? 'concat(' . static::literal('{"' . $name . '":') . ', ' . static::savedText($this->text($typed)) . ", '}')"
            : 'json_object(' . static::literal($name) . ', ' . $this->text($typed) . ')';
        return "(case when json_contains_path($original, 'one', {$this->path()}) then $original when $typed is null then json_object() else $object end)";
    }

    /**
     * A text as a JSON string the way PHP writes it when a record is saved. MariaDB compares the strings of
     * json_contains() and json_overlaps() as they are written, not the letters they stand for: `\/` is found by `\/`
     * only, and a text saved with `\u65e5` is not found by the letter Laravel sends. Here such a text gets a mark that
     * nothing sent is equal to. (MySQL compares the letters.)
     */
    private static function savedText(string $text): string
    {
        $quoted = "replace(json_quote($text), '/', '\\\\/')";
        return "case when length($text) = char_length($text) then $quoted else concat('\"\\\\u0000', substr($quoted, 2)) end";
    }

    /** MariaDB: see savedText(). */
    public static function comparesAsWritten(): bool
    {
        return PhysicalSchemaManager::driverFamily() === 'mariadb';
    }

    /**
     * The collation of `=`, `<`, `>`, in and between on a text column with the search index: MySQL (not MariaDB) reads
     * the generated index column of a JSON table there, with its collation (PhysicalTextSearch::jsonPathComparesAsIndex).
     * Null: as the text is (binary).
     */
    public function indexCollation(): ?string
    {
        if ($this->deeper || !PhysicalTextSearch::isTextType($this->type) || !PhysicalTextSearch::jsonPathComparesAsIndex($this->column)) {
            return null;
        }
        $collation = PhysicalTextSearch::collationFor(getDBTableName($this->table), PhysicalNaming::virtualColumn($this->column));
        return preg_match('/^\w+$/', $collation) === 1 ? $collation : null;
    }

    /**
     * Whether the first rows sorted by the text are read by the index of the typed column (sorted by it instead): MySQL,
     * a column with the search index, whose index gives that order on a JSON table too, and a type whose values sort as
     * their texts (a choice, an address, a number made by Exment; a date or a time, written in one form). Not a number
     * (10 is before 9), and not a long text (only its first characters are in the index). A value its typed column
     * cannot hold has its place among the empty ones there.
     */
    public function sortsAsTyped(): bool
    {
        if ($this->deeper || !PhysicalTextSearch::jsonPathComparesAsIndex($this->column)) {
            return false;
        }
        $pcol = PhysicalNaming::stagingColumn($this->column);
        $dbTable = getDBTableName($this->table);
        if ($this->type === PhysicalColumnType::VARCHAR255) {
            if (strtolower(SchemaColumns::collations($dbTable)[$pcol] ?? '') !== strtolower((string)$this->indexCollation())) {
                return false;
            }
        } elseif (!in_array($this->type, [PhysicalColumnType::DATE, PhysicalColumnType::DATETIME, PhysicalColumnType::TIME], true)) {
            return false;
        }
        return SchemaColumns::leadsIndex($dbTable, $pcol);
    }

    /**
     * A condition on the typed column that is true for every row whose text is one of $values, so that the index of the
     * typed column is read before the texts are compared; null when there is no index, or for a value where that is not
     * sure. "or is null": a cell its typed column could not hold.
     *
     * @param string $typed the typed column, quoted
     * @param array<mixed> $values
     */
    public function indexCondition(string $typed, array $values): ?string
    {
        if ($this->deeper || count($values) === 0 || count($values) > 1000) {
            return null;
        }
        $literals = [];
        foreach ($values as $value) {
            $literal = $this->typedLiteral($value);
            if ($literal === null) {
                return null;
            }
            $literals[] = $literal;
        }
        $pcol = PhysicalNaming::stagingColumn($this->column);
        $dbTable = getDBTableName($this->table);
        if (!SchemaColumns::leadsIndex($dbTable, $pcol)) {
            return null;
        }
        if (PhysicalTextSearch::isTextType($this->type)) {
            // a collation that ignores the spaces at the end, as the JSON side does
            $collation = strtolower(SchemaColumns::collations($dbTable)[$pcol] ?? '');
            if (!str_starts_with($collation, 'utf8mb4_') || preg_match('/0900|nopad/', $collation) === 1) {
                return null;
            }
        }
        return "($typed in (" . implode(', ', $literals) . ") or $typed is null)";
    }

    /**
     * A value as a literal of the type of the typed column, when every text equal to it is held there as that value;
     * else null.
     *
     * @param mixed $value
     */
    private function typedLiteral($value): ?string
    {
        if (!is_int($value) && !is_string($value)) {
            return null;
        }
        $text = (string)$value;
        switch ($this->type) {
            case PhysicalColumnType::BIGINT:
            case PhysicalColumnType::UINT:
                return preg_match('/^(?:0|-?[1-9]\d{0,17})\z/', $text) === 1 ? $text : null;
            case PhysicalColumnType::DECIMAL:
                return preg_match('/^(?:0|-?[1-9]\d{0,13}|-?(?:0|[1-9]\d{0,13})\.\d{0,7}[1-9])\z/', $text) === 1 ? $text : null;
            case PhysicalColumnType::DATE:
                return is_string($value) && preg_match('/^\d{4}-\d\d-\d\d\z/', $text) === 1 && $this->isTyped($text) ? "'$text'" : null;
            case PhysicalColumnType::DATETIME:
                return is_string($value) && preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\z/', $text) === 1 && $this->isTyped($text) ? "'$text'" : null;
            case PhysicalColumnType::MEDIUMTEXT:
            case PhysicalColumnType::VARCHAR255:
            case PhysicalColumnType::VARCHAR768:
                // compared as a number with an int; a number, a yes/no or a list in the JSON has a text of its own
                $same = is_string($value) && $text !== '' && strlen($text) <= 80 && mb_check_encoding($text, 'UTF-8')
                    && !str_contains('{["', $text[0]) && !in_array($text, ['true', 'false', 'null'], true)
                    && (!is_numeric($text) || preg_match('/^-?[1-9]\d{0,17}\z/', $text) === 1);
                return $same ? static::hex($text) : null;
        }
        return null;
    }

    private function isTyped(string $text): bool
    {
        return CellConverter::convertAs($this->type, $text)->isLossless();
    }

    // ------------------------------------------------------------------ writes

    /** @var bool the writes go to the JSON as they are given (asItIs) */
    private static $asItIs = false;

    /**
     * Run writes that mean the JSON itself, not the values of a record: the copy of the single-valued columns taken out,
     * written back or repaired. Whatever the table is at that moment, the typed columns are left alone. (The writes in
     * StorageBulkWrite::run() are left as they are too.)
     *
     * @template T
     * @param \Closure(): T $write
     * @return T
     */
    public static function asItIs(\Closure $write)
    {
        $before = self::$asItIs;
        self::$asItIs = true;
        try {
            return $write();
        } finally {
            self::$asItIs = $before;
        }
    }

    /**
     * The values of an update with `value-><column>` on a table with typed columns, written to them as a save writes
     * them: [the table, the values], or null when there is nothing to translate. A table with the JSON copy gets both:
     * the JSON as it is given and the typed column. While such a table still reads its JSON (it is being converted), a
     * value that cannot be written so goes to the JSON as before; the check of the conversion finds it.
     *
     * @param array<mixed> $values
     * @return array{0: CustomTable, 1: array<string, mixed>, 2: \Closure|null}|null the third: to run before the write (write())
     * @throws StorageConversionException a value that cannot be written so
     */
    public static function update(Builder $query, array $values): ?array
    {
        // the statement of a save (CustomValue::setKeysForSaveQuery) has its typed columns
        if (self::$asItIs || ($query instanceof ExtendedBuilder && $query->ofSave)) {
            return null;
        }
        $given = $values;
        $values = static::namedAsPaths($query, $values);
        // `value->x` made here from a typed column, none written by the caller
        $madeHere = $values !== $given && count(array_filter(array_keys($given), fn ($key) => is_string($key) && str_contains($key, 'value->'))) === 0;
        $whole = null;
        $table = null;
        $copy = false;
        $out = [];
        /** @var array<string, array{path: self, set: array<string, string>, remove: array<int, string>}> $rows by qualifier */
        $rows = [];
        $typedCells = [];
        $given = [];
        /** @var array<int, self> $sums */
        $sums = [];
        foreach ($values as $key => $value) {
            $path = is_string($key) && str_contains($key, 'value->') ? static::findIn($key, [$query], fn (string $dbTable) => static::withTypedColumns($dbTable)) : null;
            if ($path === null || StorageBulkWrite::isRunning($path->table)) {
                $out[$key] = $value;
                continue;
            }
            if ($table !== null && $table->id !== $path->table->id) {
                throw $path->refused('one update writes one table');
            }
            $table = $path->table;
            $copy = !ShadowlessQuery::appliesTo($table);
            $name = (string)$path->column->column_name;
            $sum = $value instanceof Expression && TableStorage::fromModel($table)->readsPhysical() ? $path->sum($query, $value) : null;
            if ($sum !== null) {
                if (array_key_exists($path->typedKey(), $values)) {
                    throw $path->refused('the same update gives another value for its typed column ' . $path->typedKey());
                }
                if ($copy) {
                    $out[$key] = static::sql($path->text($sum));
                }
                $typedCells[$path->typedKey()] = static::sql($sum);
                $sums[] = $path;
                $of = $path->qualifier ?? '';
                $rows[$of] ??= ['path' => $path, 'set' => [], 'remove' => []];
                $rows[$of]['remove'][] = static::pathOf($name);
                continue;
            }
            try {
                $projection = $path->cell($value);
            } catch (StorageConversionException $ex) {
                if (TableStorage::fromModel($table)->readsPhysical()) {
                    throw $ex;
                }
                $out[$key] = $value;
                continue;
            }
            if ($copy) {
                $out[$key] = $value;
            }
            $typed = $projection->typed()[PhysicalNaming::stagingColumn($path->column)];
            foreach ([$path->typedKey(), PhysicalNaming::stagingColumn($path->column)] as $named) {
                if (array_key_exists($named, $values) && !static::sameTyped($path->type, $values[$named], $typed)) {
                    throw $path->refused("the same update gives another value for its typed column $named");
                }
                $given[$named] = true;
            }
            $typedCells[$path->typedKey()] = $typed;
            $of = $path->qualifier ?? '';
            $rows[$of] ??= ['path' => $path, 'set' => [], 'remove' => []];
            $rows[$of]['remove'][] = static::pathOf($name);
            if (array_key_exists($name, $projection->original())) {
                $json = json_encode($projection->original()[$name], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
                $rows[$of]['set'][static::pathOf($name)] = static::hex($json);
            }
        }
        if ($table === null) {
            return static::updateWhole($query, $values);
        }
        $out = array_merge(array_diff_key($out, $given), $typedCells);
        foreach (array_keys($values) as $key) {
            if ($key === 'value' || (is_string($key) && str_ends_with($key, '.value'))) {
                if ($madeHere && !$copy && static::namesNoColumn($table, $values[$key])) {
                    // only what the JSON of this table holds
                    $whole = $key;
                    continue;
                }
                throw static::refusedWhole($table, 'one update gives the whole value and a column of it.');
            }
        }
        $grammar = $query->getGrammar();
        foreach ($rows as ['path' => $path, 'set' => $set, 'remove' => $remove]) {
            $original = $grammar->wrap($path->originalKey());
            $kept = "json_remove($original, " . implode(', ', $remove) . ')';
            if (count($set) === 0) {
                $sql = "case when json_length($kept) > 0 then $kept else null end";
            } else {
                $sql = "json_set(coalesce($kept, json_object())";
                foreach ($set as $at => $json) {
                    $sql .= ", $at, json_extract($json, '$')";
                }
                $sql .= ')';
            }
            $out[$path->originalKey()] = static::sql($sql);
            // a key written around Exment before: the row could not be saved while it was there
            if (!$copy && $whole === null && !array_key_exists($path->key('value'), $out)) {
                $json = $grammar->wrap($path->key('value'));
                $out = [$path->key('value') => static::sql("json_remove($json, " . implode(', ', $remove) . ')')] + $out;
            }
        }
        return [$table, $out, count($sums) === 0 ? null : function () use ($query, $sums) {
            foreach ($sums as $path) {
                $path->assertNumbers($query);
            }
        }];
    }

    /**
     * The SQL of `<this column> + 1` (increment(), decrement(), or written so by the caller) on its typed column, or null
     * when the expression is anything else. No value stays no value and an empty text counts as 0, as on a JSON table; a
     * decimal is rounded to the digits its typed column holds.
     *
     * @param Expression $value
     * @throws StorageConversionException a column that is no number, a part added to a column of whole numbers
     */
    private function sum(Builder $query, $value): ?string
    {
        if ($this->deeper) {
            return null;
        }
        $grammar = $query->getGrammar();
        $text = strval($value->getValue($grammar));
        $names = [strval($grammar->wrap($this->key('value->' . $this->column->column_name)))];
        foreach ([$this->typedKey(), PhysicalNaming::stagingColumn($this->column), getDBTableName($this->table) . '.' . PhysicalNaming::stagingColumn($this->column)] as $name) {
            array_push($names, strval($grammar->wrap($name)), $name);
        }
        foreach ($names as $name) {
            if (str_starts_with($text, $name) && preg_match('/^\s*([+-])\s*(-?\d+(?:\.\d+)?(?:E[+-]?\d+)?)\s*$/i', substr($text, strlen($name)), $m) === 1) {
                $typed = $grammar->wrap($this->typedKey());
                $sum = "(case when $typed is null and " . $this->keptText($query) . " = '' then 0 else $typed end $m[1] (" . $this->amount($m[2]) . '))';
                return $this->type === PhysicalColumnType::DECIMAL ? "cast($sum as decimal(22, 8))" : $sum;
            }
        }
        return null;
    }

    /** A number to add to this column, in plain digits (PHP writes a small float as 1.0E-7). */
    private function amount(string $number): string
    {
        if (!in_array($this->type, [PhysicalColumnType::BIGINT, PhysicalColumnType::DECIMAL], true) || EncryptedColumns::isEncrypted($this->column)) {
            throw $this->refused('only a column of numbers can be added to');
        }
        [$int, $part] = explode('.', (CellConverter::expandExponent($number) ?? $number) . '.');
        if ($this->type === PhysicalColumnType::BIGINT) {
            if (trim($part, '0') !== '') {
                throw $this->refused("$number cannot be added to a column of whole numbers");
            }
            $part = '';
        }
        if (strlen(ltrim($int, '-0')) > ($this->type === PhysicalColumnType::BIGINT ? CellConverter::BIGINT_MAX_DIGITS : CellConverter::DECIMAL_INTEGER_DIGITS)) {
            throw $this->refused("$number is too large for the column");
        }
        return $int . ($part === '' ? '' : '.' . substr($part, 0, 30));
    }

    /** The text of this column in value_original, as SQL. */
    private function keptText(Builder $query): string
    {
        return 'json_unquote(json_extract(' . $query->getGrammar()->wrap($this->originalKey()) . ', ' . $this->path() . '))';
    }

    /** Refuse a sum when one of its rows has a text that is no number of the typed column (the rows are locked). */
    private function assertNumbers(Builder $query): void
    {
        $of = $this->qualifier !== null ? $this->qualifier . '.' : (static::namesOf($query)[0][0] ?? getDBTableName($this->table)) . '.';
        $rows = static::rowsOf($query, $of);
        // @phpstan-ignore argument.type (names quoted by the grammar, the name of the column as a literal)
        $rows->whereNull($of . PhysicalNaming::stagingColumn($this->column))->whereRaw($this->keptText($query) . " <> ''");
        $id = $rows->lockForUpdate()->select([$of . 'id'])->value('id');
        if ($id !== null) {
            throw $this->refused("the value of the row $id is not a number the column can hold");
        }
    }

    /**
     * The values of an update with the typed columns it names (`pcol_x`) as `value->x`, so that the text kept in
     * value_original and the JSON copy change with them (update()). Two cases only:
     *
     *  - the code of the site names one: `update([$column->getQueryKey() => 1])` is `value->x` in Exment 7. The code of
     *    Exment writes the other two itself;
     *  - next to a `value` that has only what the JSON of a table without the copy holds (`{}`, multi-valued columns).
     *
     * Not when the update writes value_original itself.
     *
     * @param array<mixed> $values
     * @return array<mixed>
     */
    private static function namedAsPaths(Builder $query, array $values): array
    {
        $found = [];
        $value = null;
        foreach ($values as $key => $given) {
            if (!is_string($key)) {
                continue;
            }
            $last = ($dot = strrpos($key, '.')) === false || str_contains($key, '->') ? $key : substr($key, $dot + 1);
            if ($last === PhysicalNaming::VALUE_ORIGINAL) {
                return $values;
            }
            if ($last === 'value') {
                $value = $key;
            } elseif (str_starts_with($last, PhysicalNaming::STAGING_PREFIX)) {
                $qualifier = $last === $key ? null : str_replace('`', '', substr($key, 0, -strlen($last) - 1));
                $table = static::tableOf($qualifier, [$query], fn (string $dbTable) => static::withTypedColumns($dbTable));
                $column = $table === null ? null : CustomColumn::firstRecordCacheBy(['suuid'], [substr($last, strlen(PhysicalNaming::STAGING_PREFIX))]);
                if ($table !== null && $column instanceof CustomColumn && (int)$column->custom_table_id === (int)$table->id && !StorageBulkWrite::isRunning($table)) {
                    $found[$key] = [($qualifier === null ? '' : $qualifier . '.') . 'value->' . $column->column_name, $table];
                }
            }
        }
        if (count($found) === 0 || !static::enabled()) {
            return $values;
        }
        $table = reset($found)[1];
        if ($value !== null ? ShadowlessQuery::appliesTo($table) !== true || !static::namesNoColumn($table, $values[$value]) : !WholeValueRead::askedByTheSite()) {
            return $values;
        }
        $out = [];
        foreach ($values as $key => $given) {
            $path = $found[$key][0] ?? null;
            // named twice: looked at in update()
            $out[$path === null || array_key_exists($path, $values) ? $key : $path] = $given;
        }
        return $out;
    }

    /**
     * Whether a whole `value` is a JSON object without a single-valued column of the table.
     *
     * @param mixed $value
     */
    private static function namesNoColumn(CustomTable $table, $value): bool
    {
        $value = $value instanceof \Stringable ? (string)$value : $value;
        $value = $value instanceof \Illuminate\Contracts\Support\Arrayable ? $value->toArray() : $value;
        $json = is_string($value) || is_array($value) ? Projection::decode($value) : null;
        return $json !== null && count(array_intersect_key($json, array_flip(array_column(Projection::plan($table), 1)))) === 0;
    }

    /**
     * An update with the whole `value` as a JSON text (or an array, which Laravel writes as one): split into the typed
     * columns and the JSON that stays.
     *
     * On a table without the copy, the `value` a plugin reads with DB::table() does not hold the single-valued columns.
     * Read, one key changed and written back whole, it would empty every other column: such an update is refused when a
     * column it leaves out holds a value in one of its rows (assertNothingLost()). A null in the JSON empties a column.
     *
     * @param array<mixed> $values
     * @return array{0: CustomTable, 1: array<string, mixed>, 2: \Closure|null}|null
     */
    private static function updateWhole(Builder $query, array $values): ?array
    {
        foreach ($values as $key => $given) {
            if ($key !== 'value' && !(is_string($key) && str_ends_with($key, '.value'))) {
                continue;
            }
            $qualifier = $key === 'value' ? null : str_replace('`', '', substr($key, 0, -6));
            $table = static::tableOf($qualifier, [$query], fn (string $dbTable) => static::withTypedColumns($dbTable));
            if ($table === null || !static::enabled() || StorageBulkWrite::isRunning($table)) {
                return null;
            }
            static::assertNotRehydrating($table);
            $of = $qualifier === null ? '' : $qualifier . '.';
            $json = $given instanceof \Illuminate\Support\Collection ? $given->all() : static::asSent($table, $given);
            $json = is_array($json) ? strval(json_encode($json)) : $json;
            if ($json !== null && !is_string($json)) {
                return null;
            }
            $row = ['value' => $json];
            $out = $values;
            $typedNames = array_column(Projection::plan($table), 1, 0);
            foreach ([PhysicalNaming::VALUE_ORIGINAL => null] + $typedNames as $name => $ignored) {
                foreach (array_unique([$of . $name, $name, getDBTableName($table) . '.' . $name]) as $named) {
                    if (array_key_exists($named, $values)) {
                        $row[$name] = $values[$named];
                        unset($out[$named]);
                    }
                }
            }
            $split = static::splitRows($table, [$row], true);
            if ($split === null) {
                return null;
            }
            foreach ($split[0] as $name => $cell) {
                $out[$of . $name] = $cell;
            }
            // null for the whole value empties every column, as on a JSON table
            $check = $json !== null && ShadowlessQuery::appliesTo($table) && !array_key_exists(PhysicalNaming::VALUE_ORIGINAL, $row)
                ? fn () => static::assertNothingLost($query, $table, $of, (Projection::decode($json) ?? []) + array_flip(array_intersect_key($typedNames, $row))) : null;
            return [$table, $out, $check];
        }
        return null;
    }

    /**
     * A whole `value` given to a write as Laravel sends it: a text for a Stringable (Str::of()).
     *
     * @param mixed $value
     * @return mixed
     * @throws StorageConversionException an SQL expression
     */
    private static function asSent(CustomTable $table, $value)
    {
        if ($value instanceof Expression || $value instanceof \Illuminate\Contracts\Database\Query\Builder) {
            throw static::refusedWhole($table, 'the whole value is an SQL expression, which cannot be split into the columns.');
        }
        return $value instanceof \Stringable ? (string)$value : $value;
    }

    /** The copy of the table is being written back: the JSON of a row may not say its values yet. */
    private static function assertNotRehydrating(CustomTable $table): void
    {
        if (TableStorage::fromModel($table)->state() === StorageState::REHYDRATING) {
            throw static::beingConverted($table);
        }
    }

    private static function beingConverted(CustomTable $table): StorageConversionException
    {
        return new \Exceedone\Exment\Exceptions\StorageJustConvertedException('write refused: ' . strval(exmtrans('storage_conversion.message_being_converted', ['table' => strval($table->table_view_name)])), ['table' => (string)$table->table_name], getDBTableName($table));
    }

    /**
     * Refuse an update with a whole `value` that leaves out a column holding a value in one of its rows. The rows are
     * looked at with the conditions of the update, locked, in its transaction (write()). An update of the first rows
     * (limit) is held to the rows looked at.
     *
     * @param array<string, mixed> $given
     */
    private static function assertNothingLost(Builder $query, CustomTable $table, string $of, array $given): void
    {
        $missing = [];
        foreach (Projection::plan($table) as [$pcol, $name]) {
            if (!array_key_exists($name, $given)) {
                $missing[$name] = $pcol;
            }
        }
        if (count($missing) === 0) {
            return;
        }
        $of = $of !== '' ? $of : (static::namesOf($query)[0][0] ?? getDBTableName($table)) . '.';
        $rows = static::rowsOf($query, $of);
        $original = $rows->getGrammar()->wrap($of . PhysicalNaming::VALUE_ORIGINAL);
        $paths = implode(', ', array_map(fn ($name) => static::pathOf($name), array_map('strval', array_keys($missing))));
        $rows->where(function ($any) use ($missing, $of, $original, $paths) {
            foreach ($missing as $pcol) {
                $any->orWhereNotNull($of . $pcol);
            }
            // a value its typed column cannot hold
            $any->orWhereRaw("json_contains_path($original, 'one', $paths) = 1");
        });
        $columns = array_merge([$of . 'id', $of . PhysicalNaming::VALUE_ORIGINAL], array_map(fn ($pcol) => $of . $pcol, array_values($missing)));
        $row = (array)$rows->lockForUpdate()->select($columns)->first();
        if (count($row) === 0) {
            return;
        }
        $kept = Projection::decode($row[PhysicalNaming::VALUE_ORIGINAL] ?? null) ?? [];
        $lost = array_keys(array_filter($missing, fn ($pcol, $name) => $row[$pcol] !== null || array_key_exists($name, $kept), ARRAY_FILTER_USE_BOTH));
        $columns = array_map('strval', $lost);
        $text = strval(exmtrans('storage_conversion.message_value_lacks_columns', ['columns' => implode(', ', $columns), 'id' => strval($row['id'])]));
        throw new StorageConversionException("write refused: value of the table {$table->table_name}: $text", ['table' => (string)$table->table_name, 'id' => (string)$row['id'], 'missing' => $columns]);
    }

    /**
     * The rows an update changes, to look at them before it: the conditions of the update, without its order. An update
     * of the first rows (limit) is held to the rows looked at.
     *
     * @param string $of the name in front of a column, with the dot
     */
    private static function rowsOf(Builder $query, string $of): Builder
    {
        if (isset($query->limit)) {
            $query->whereIn($of . 'id', (clone $query)->select([$of . 'id'])->lockForUpdate()->pluck('id')->all());
        }
        $rows = clone $query;
        $rows->orders = null;
        $rows->limit = null;
        $rows->offset = null;
        $rows->setBindings([], 'order');
        // the conditions of the caller in brackets: they may have an "or"
        $wheres = $rows->forNestedWhere();
        $wheres->wheres = $rows->wheres;
        $wheres->setBindings($rows->getRawBindings()['where'], 'where');
        $rows->wheres = [];
        $rows->setBindings([], 'where');
        $rows->addNestedWhereQuery($wheres);
        return $rows;
    }

    private static function refusedWhole(CustomTable $table, string $reason): StorageConversionException
    {
        return new StorageConversionException("write refused: value of the table {$table->table_name}: $reason"
            . " Write the changed column alone, update(['value->column' => ...]), or use getValueModel(id)->setValue('column', ...)->save(). A null in the JSON empties a column.", ['table' => (string)$table->table_name]);
    }

    /**
     * The cell of a value given to an update, as the JSON would have held it.
     *
     * @param mixed $value
     */
    private function cell($value): Projection
    {
        if ($this->deeper) {
            throw $this->refused('only a whole value of the column can be written');
        }
        if ($value instanceof Expression || $value instanceof Builder || $value instanceof \Illuminate\Contracts\Database\Query\Builder) {
            throw $this->refused('the value is an SQL expression (or increment / decrement)');
        }
        if ($value instanceof \UnitEnum) {
            $value = \Illuminate\Support\enum_value($value);
        } elseif ($value instanceof \DateTimeInterface) {
            $value = $value->format('Y-m-d H:i:s');
        } elseif ($value instanceof \Illuminate\Contracts\Support\Arrayable) {
            $value = $value->toArray();
        } elseif ($value instanceof \Stringable) {
            $value = (string)$value;
        } elseif (is_float($value)) {
            // as PDO sends it
            $value = (string)$value;
        }
        $this->assertNotPlain($value);
        $name = (string)$this->column->column_name;
        $projection = Projection::ofColumn($this->column, [$name => $value]);
        $typed = $projection->typed()[PhysicalNaming::stagingColumn($this->column)] ?? null;
        if ($value !== null && $value !== '' && $typed === null) {
            throw $this->refused('the value does not fit the column (' . ($projection->reasons()[$name] ?? 'invalid') . ')');
        }
        return $projection;
    }

    /**
     * An encrypted column takes an encrypted text only (a save encrypts it).
     *
     * @param mixed $value
     */
    private function assertNotPlain($value): void
    {
        if ($value === null || $value === '' || !EncryptedColumns::isEncrypted($this->column)) {
            return;
        }
        if (!is_string($value) || !str_starts_with($value, EncryptedValue::PREFIX)) {
            throw $this->refused('the column is encrypted');
        }
    }

    private function refused(string $reason): StorageConversionException
    {
        $table = (string)$this->table->table_name;
        $name = (string)$this->column->column_name;
        return new StorageConversionException(
            "write refused: value->$name of the table $table: $reason. The table keeps this column in a typed column."
            . " Write it with getValueModel(id)->setValue('$name', ...)->save().",
            ['table' => $table, 'column' => $name]
        );
    }

    /**
     * The rows of an insert whose `value` is a JSON text with single-valued columns, split into the typed columns and
     * the JSON that stays (the whole JSON on a table with the copy), as a save stores them: [the table, the rows], or
     * null when there is nothing to do.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array{0: CustomTable, 1: array<int, array<string, mixed>>}|null
     * @throws StorageConversionException a plain value of an encrypted column
     */
    public static function insert(Builder $query, array $rows): ?array
    {
        $first = reset($rows);
        if (self::$asItIs || !is_string($query->from) || !str_starts_with($query->from, 'exm__') || !is_array($first) || !static::enabled()) {
            return null;
        }
        $whole = array_key_exists('value', $first);
        // only typed columns named (pcol_x): the JSON copy of the table is made of them below
        if (!$whole && count(array_filter(array_keys($first), fn ($name) => str_starts_with(strval($name), PhysicalNaming::STAGING_PREFIX))) === 0) {
            return null;
        }
        $table = static::withTypedColumns($query->from);
        if ($table === null || StorageBulkWrite::isRunning($table) || (!$whole && ShadowlessQuery::appliesTo($table))) {
            return null;
        }
        if (!$whole) {
            $rows = array_map(fn ($row) => $row + ['value' => null], $rows);
        }
        static::assertNotRehydrating($table);
        foreach ($rows as $i => $row) {
            if (array_key_exists('value', $row)) {
                $rows[$i]['value'] = static::asSent($table, $row['value']);
            }
        }
        $split = static::splitRows($table, $rows);
        return $split === null ? null : [$table, $split];
    }

    /**
     * The rows with `value` split into the typed columns and the JSON that stays, or null when there is nothing to do.
     *
     * A row read whole (`select *`) and put back or copied has its typed columns: without the JSON copy they stay, but
     * for the ones its JSON names (changed by the caller); with the copy, the JSON says every value. A row that names
     * some typed columns itself: see withNamedColumns().
     *
     * @param array<int, array<string, mixed>> $rows
     * @param bool $update an update: a null for the whole value empties the columns
     * @return array<int, array<string, mixed>>|null
     */
    private static function splitRows(CustomTable $table, array $rows, bool $update = false): ?array
    {
        $dbTable = getDBTableName($table);
        $names = array_flip(array_column(Projection::plan($table), 1));
        $values = [];
        $found = false;
        foreach ($rows as $i => $row) {
            $value = $row['value'] ?? null;
            if ($value !== null && !is_string($value)) {
                return null;
            }
            $values[$i] = Projection::decode($value);
            // no JSON at all: the database refuses it
            if ($values[$i] === null && $value !== null && trim($value) !== 'null') {
                return null;
            }
            $typed = array_intersect_key($values[$i] ?? [], $names);
            $found = $found || count($typed) > 0;
            foreach ($typed as $name => $cell) {
                static::of($table, (string)$name, null)?->assertNotPlain($cell);
            }
        }
        $copy = !ShadowlessQuery::appliesTo($table);
        $typedColumns = array_flip(array_column(Projection::plan($table), 0)) + [PhysicalNaming::VALUE_ORIGINAL => true];
        // some typed columns named in the row itself
        $named = fn (array $row): bool => count(array_diff_key($typedColumns, $row)) > 0 && count(array_intersect_key($typedColumns, $row)) > 0;
        // without the copy, a JSON without these columns is what the table stores already
        if (!$found && !$copy && !($update && $rows[0]['value'] === null) && count(array_filter($rows, $named)) === 0) {
            return null;
        }
        $out = [];
        foreach ($rows as $i => $row) {
            if ($named($row)) {
                $out[$i] = static::withNamedColumns($table, $row, $values[$i], $copy, $update);
                continue;
            }
            $stored = StorageBulkWrite::storedColumns($table, $dbTable, $values[$i]);
            if ($copy) {
                unset($stored['value']);
            } elseif (array_key_exists(PhysicalNaming::VALUE_ORIGINAL, $row)) {
                $stored = static::overWholeRow($table, $row, $values[$i] ?? [], $stored);
            }
            $out[$i] = array_merge($row, $stored);
        }
        return $out;
    }

    /**
     * What to store for a row that brings its typed columns and value_original: the cells its JSON names from the JSON,
     * the others as the row has them.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $given
     * @param array<string, mixed> $stored StorageBulkWrite::storedColumns() of $given
     * @return array<string, mixed>
     */
    private static function overWholeRow(CustomTable $table, array $row, array $given, array $stored): array
    {
        $original = Projection::decode($stored[PhysicalNaming::VALUE_ORIGINAL] ?? null) ?? [];
        $kept = Projection::decode($row[PhysicalNaming::VALUE_ORIGINAL] ?? null) ?? [];
        foreach (Projection::plan($table) as [$pcol, $name]) {
            if (array_key_exists($name, $given)) {
                continue;
            }
            unset($stored[$pcol]);
            if (array_key_exists($name, $kept)) {
                $original[$name] = $kept[$name];
            }
        }
        $stored[PhysicalNaming::VALUE_ORIGINAL] = count($original) === 0 ? null : json_encode($original);
        return $stored;
    }

    /**
     * What to store for a row that names some typed columns itself, next to its `value` (`['value' => '{}', 'pcol_x' =>
     * 12]`): a column the JSON does not name has the value given for its typed column, in the JSON too where the table
     * keeps the copy; a column both name is refused when they say two things.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed>|null $given the JSON of the row
     * @return array<string, mixed>
     * @throws StorageConversionException
     */
    private static function withNamedColumns(CustomTable $table, array $row, ?array $given, bool $copy, bool $update): array
    {
        $kept = Projection::decode($row[PhysicalNaming::VALUE_ORIGINAL] ?? null) ?? [];
        $all = $given ?? [];
        $untouched = [];
        foreach (Projection::plan($table) as [$pcol, $name, $type]) {
            if (array_key_exists($name, $all) || array_key_exists($name, $kept)) {
                $cell = $all[$name] ?? (array_key_exists($name, $all) ? null : $kept[$name]);
                $typed = $cell === null ? null : CellConverter::convertAs($type, $cell)->typed();
                if (array_key_exists($pcol, $row) && !static::sameTyped($type, $row[$pcol], $typed)) {
                    throw static::refusedWhole($table, "the JSON and the typed column $pcol give two values for $name.");
                }
                $all[$name] = $cell;
            } elseif (isset($row[$pcol])) {
                $typed = static::typedOf($type, $row[$pcol]);
                if ($typed === null) {
                    throw static::refusedWhole($table, "the value given for the typed column $pcol of $name is an SQL expression or does not fit the column.");
                }
                $all[$name] = $type === PhysicalColumnType::DECIMAL ? CellConverter::decimalCanonical(strval($typed)) : strval($typed);
                static::of($table, (string)$name, null)?->assertNotPlain($all[$name]);
            } elseif (!$copy && $update && !array_key_exists($pcol, $row) && array_key_exists(PhysicalNaming::VALUE_ORIGINAL, $row)) {
                // neither named: as it is in the row
                $untouched[$pcol] = true;
            }
        }
        $stored = array_diff_key(StorageBulkWrite::storedColumns($table, getDBTableName($table), count($all) === 0 ? $given : $all), $untouched);
        if ($copy) {
            $stored['value'] = count($all) === count($given ?? []) ? $row['value'] : Projection::encodeObject($all);
        }
        return array_merge($row, $stored);
    }

    /**
     * The value of a typed column as it is stored, or null: nothing, an SQL expression, or a value it cannot hold.
     *
     * @param mixed $value
     * @return mixed
     */
    private static function typedOf(string $type, $value)
    {
        if ($value instanceof \DateTimeInterface) {
            $value = $value->format('Y-m-d H:i:s');
        } elseif ($value instanceof \Stringable) {
            $value = (string)$value;
        }
        return is_scalar($value) ? CellConverter::convertAs($type, $value)->typed() : null;
    }

    /**
     * Whether a value given for a typed column is the one made from the JSON (12.5 and "12.50000000" are the same).
     *
     * @param mixed $given
     * @param mixed $typed
     */
    private static function sameTyped(string $type, $given, $typed): bool
    {
        if ($given === null || $typed === null) {
            return $given === $typed;
        }
        return static::typedOf($type, $given) === $typed;
    }

    /**
     * Refuse an upsert or an "insert ... select" that writes `value` of a table with typed columns: which rows it adds and
     * which it changes, or what it reads, is not known here.
     *
     * @param array<int|string, mixed> $columns the names of the columns it writes
     * @throws StorageConversionException
     */
    public static function assertNoValue(Builder $query, array $columns, string $what): void
    {
        if (self::$asItIs || !is_string($query->from) || !str_starts_with($query->from, 'exm__') || !in_array('value', $columns, true) || !static::enabled()) {
            return;
        }
        $table = static::withTypedColumns($query->from);
        if ($table !== null && !StorageBulkWrite::isRunning($table)) {
            throw static::refusedWhole($table, "$what cannot fill the columns of it: use insert() and update(), or updateOrInsert().");
        }
    }

    /**
     * A write by the code of a site that names the values of tables: the state of each is locked as for a save (shared, in the
     * order of the ids), so no step of a conversion comes between the look and the write, and it has to be the one the write
     * is made for. (StorageWriteGate::skipsGate: no lock where nothing can be converted.)
     *
     * @template T
     * @param array<int, string> $names
     * @param \Closure(): T $write
     * @return T
     * @throws \Exceedone\Exment\Exceptions\StorageJustConvertedException this process knew another state of a table
     */
    public static function underLocks(array $names, \Closure $write)
    {
        if (self::$asItIs || !static::enabled() || !TableStorage::installed()) {
            return $write();
        }
        $tables = [];
        foreach ($names as $name) {
            $table = CustomTable::firstRecordCacheBy(['suuid'], [substr($name, 5)]);
            if ($table instanceof CustomTable && !StorageBulkWrite::isRunning($table) && !StorageBulkWrite::isLocked($table) && !StorageWriteGate::skipsGate($table)) {
                $tables[(int)$table->id] = $table;
            }
        }
        if (count($tables) === 0) {
            return $write();
        }
        ksort($tables);
        $locked = function () use ($tables, $write) {
            foreach ($tables as $table) {
                $storage = StorageWriteGate::lockOnce($table);
                if ($storage !== null && $storage->generation() !== TableStorage::fromModel($table)->generation()) {
                    throw static::beingConverted($table);
                }
                if ($storage !== null) {
                    TableStorage::assertRowsOfNow($table, $storage);
                }
            }
            return $write();
        };
        // in a transaction that has the locks already, the write is one statement more (no savepoint for each)
        return StorageWriteGate::hasAll(array_keys($tables)) ? $locked() : \Illuminate\Support\Facades\DB::transaction($locked);
    }

    /**
     * Run a translated write under the storage write protocol (StorageBulkWrite::run): the table is read again with a
     * lock, and a table changed to JSON since gets the write as it was given.
     *
     * @param \Closure $asGiven the write as the caller gave it
     * @param \Closure $translated the write to the typed columns
     * @param \Closure|null $check runs before it, in its transaction; throws to refuse the write
     * @return mixed
     */
    public static function write(CustomTable $table, \Closure $asGiven, \Closure $translated, ?\Closure $check = null)
    {
        $withoutCopy = ShadowlessQuery::appliesTo($table);
        // the first closure runs for a table that is JSON now, and for one that keeps the copy: said by the check
        $write = (object)['statement' => $asGiven];
        return StorageBulkWrite::run(getDBTableName($table), function () use ($write) {
            return ($write->statement)();
        }, function (CustomTable $table) use ($withoutCopy, $write, $translated, $check) {
            if (StorageBulkWrite::writesWithoutShadow($table) !== $withoutCopy) {
                throw static::beingConverted($table);
            }
            $write->statement = $translated;
            if ($check !== null) {
                $check();
            }
        }, function () {
        }, $translated);
    }
}
