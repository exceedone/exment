<?php

namespace Exceedone\Exment\Database\Query;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\Storage\PhysicalColumnType;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\PhysicalTextSearch;
use Exceedone\Exment\Services\Storage\ShadowlessQuery;
use Exceedone\Exment\Services\Storage\ValuePath;
use Illuminate\Database\Grammar;
use Illuminate\Database\Query\Builder;

/**
 * Characters outside the BMP (an emoji, or a kanji such as the first one of the name 𠮷野) compared with the index column of
 * a text (`column_<suuid>`). It is nvarchar, which is utf8mb3 on MySQL and MariaDB: it holds "?" in the place of such a
 * character, and the database refuses to compare it with a text that has one (error 1267). So a search, a filter and
 * the check for duplicates failed.
 *
 * Such a text is compared twice: the index column with the text as the index column holds it ("?野"), which uses the
 * index and compares every other character as before (upper and lower case are the same), and the value itself with these
 * characters alone, each in its place ("𠮷_"). A "?" is looked at in the value too: else "?野" would find 𠮷野. Every other
 * condition is the one of Laravel, with the same SQL.
 *
 * The typed column of a text (`pcol_<suuid>`) is utf8mb4 and has the character itself, but its collation (general_ci) takes
 * all characters outside the BMP for the same one: there too the characters are looked at in their places.
 */
final class WideCharacters
{
    private const NAME = '/^(?:(.*)\.)?[`]?(' . PhysicalNaming::VIRTUAL_PREFIX . '|' . PhysicalNaming::STAGING_PREFIX . ')([0-9a-z]{20})[`]?$/';

    private const WIDE = '[\x{10000}-\x{10FFFF}]';

    /** operator => whether it is a "not" */
    private const OPERATORS = ['=' => false, 'like' => false, '<>' => true, '!=' => true, 'not like' => true];

    /** The comparisons of `value->code` MySQL makes with the index column in its place (LIKE and "not equal": the value) */
    private const BY_INDEX = ['=', '<', '<=', '>', '>='];

    /** How many names of joined() are kept: a process that runs for days makes new ones with each view */
    private const JOINED_MAX = 1000;

    /** @var array<string, string> the name Exment gave to a table it joined => the table */
    private static array $joined = [];

    /**
     * Exment joins a custom table (not a subquery) under a name of its own, made for this one query (RelationTable). The
     * conditions on it are written in closures, whose queries do not know the joins outside of them (tableName()).
     */
    public static function joined(string $name, string $dbTableName): void
    {
        self::$joined = array_slice(self::$joined, 1 - self::JOINED_MAX, null, true);
        self::$joined[$name] = $dbTableName;
    }

    /**
     * Whether a value is compared here: a text with such a character, or with a "?".
     *
     * @param mixed $value
     */
    public static function has($value): bool
    {
        return is_string($value) && strpbrk($value, "?\xF0\xF1\xF2\xF3\xF4") !== false;
    }

    /**
     * The condition `$key $operator $value` as SQL and its values, or null: the one of Laravel.
     *
     * @param mixed $key
     * @param mixed $operator
     * @param mixed $value
     * @return array{0: string, 1: array<int, string>}|null
     */
    public static function condition(Builder $query, $key, $operator, $value): ?array
    {
        $operator = is_string($operator) ? strtolower($operator) : '';
        if (!is_string($value) || !static::has($value) || ($names = static::names($query->getGrammar(), $key, $query)) === null
            || ($names[3] && !in_array($operator, self::BY_INDEX, true))) {
            return null;
        }
        if (!isset(self::OPERATORS[$operator])) {
            // before or after such a text: as the index column holds it
            $held = $names[0] === $names[1] ? $value : static::replace($value);
            return $held !== $value && in_array($operator, self::BY_INDEX, true) ? ["{$names[0]} {$operator} ?", [$held]] : null;
        }
        $like = str_contains($operator, 'like');
        $found = $like || static::isWide($value) ? static::matches($names, $value, $like) : static::isOneOf($names, [$value]);
        return $found === null ? null : [(self::OPERATORS[$operator] ? 'not ' : '') . $found[0], $found[1]];
    }

    /**
     * The condition `$key in ($values)` as SQL and its values, or null: the one of Laravel.
     *
     * @param mixed $key
     * @param array<mixed> $values
     * @return array{0: string, 1: array<int, mixed>}|null
     */
    public static function inList(Builder $query, $key, array $values, bool $not): ?array
    {
        $wide = array_filter($values, [static::class, 'isWide']);
        $marked = array_filter(array_diff_key($values, $wide), [static::class, 'has']);
        if (count($wide) + count($marked) === 0 || ($names = static::names($query->getGrammar(), $key, $query)) === null) {
            return null;
        }
        $others = array_diff_key($values, $wide, $marked);
        foreach ($others as $value) {
            if (!is_null($value) && !is_scalar($value)) {
                return null;
            }
        }
        $found = [];
        if (count($others) > 0) {
            $found[] = [$names[0] . ' in (' . static::marks($others) . ')', array_values($others)];
        }
        if (count($marked) > 0) {
            $found[] = static::isOneOf($names, $marked) ?? [$names[0] . ' in (' . static::marks($marked) . ')', array_values($marked)];
        }
        foreach ($wide as $value) {
            $found[] = static::matches($names, $value, false);
        }
        return [($not ? 'not ' : '') . '(' . implode(' or ', array_column($found, 0)) . ')', array_merge(...array_column($found, 1))];
    }

    /**
     * A value as the index column of $key holds it, "?" for each character it cannot hold; as it is for any other key.
     *
     * @param mixed $key
     * @param mixed $value
     * @return mixed
     */
    public static function held(Builder $query, $key, $value)
    {
        if (!static::isWide($value) || ($names = static::names($query->getGrammar(), $key, $query)) === null || $names[0] === $names[1]) {
            return $value;
        }
        return static::replace($value);
    }

    /**
     * The value itself behind the index column (or the typed column) of a text, as SQL that compares it exactly; null for
     * any other key, and when it is not surely known which table is meant (tableName()).
     *
     * @param mixed $key
     * @param mixed $query the query, also of a model
     */
    public static function exact(Grammar $grammar, $key, $query = null): ?string
    {
        $query = $query instanceof \Illuminate\Database\Eloquent\Builder ? $query->getQuery() : $query;
        $names = static::names($grammar, $key, $query instanceof Builder ? $query : null);
        return $names === null ? null : $names[1] . ' collate ' . PhysicalTextSearch::BINARY_COLLATION;
    }

    /**
     * The text of the index column of $key as SQL to show and to group by: the value itself where the index column holds
     * "?" for a character, else the index column, with the collation of the index column; and the second key to group by
     * (apart()). Null: any other key, also a list, a number and a typed column.
     *
     * @param mixed $key the key of the item of a column (ItemTrait::getTableColumn()): with the name Exment itself joins the
     *     table under
     * @return array{0: string, 1: string}|null
     */
    public static function grouped(Grammar $grammar, $key): ?array
    {
        $names = static::names($grammar, $key, null, true);
        if ($names === null || $names[0] === $names[1]
            || ($column = $names[2])->isMultipleEnabled() || !PhysicalTextSearch::isTextType(PhysicalColumnType::of($column))) {
            return null;
        }
        $collation = PhysicalTextSearch::collationFor(getDBTableName($column->custom_table_cache), PhysicalNaming::virtualColumn($column));
        $text = "if(instr({$names[0]}, '?') > 0, {$names[1]}, convert({$names[0]} using utf8mb4)) collate {$collation}";
        return [$text, "if(instr({$names[0]}, '?') = 0, '', " . static::apart($text) . ')'];
    }

    /**
     * A second key to group a text by: its collation takes all characters outside the BMP for the same one. The text
     * itself when it has one, "" for every other text.
     *
     * @param string $text the first of grouped(), or the name it has in a subquery
     */
    public static function apart(string $text): string
    {
        $exact = "({$text}) collate " . PhysicalTextSearch::BINARY_COLLATION;
        return "if({$exact} = convert({$text} using utf8mb3), '', {$exact})";
    }

    /** @param mixed $value */
    private static function isWide($value): bool
    {
        return is_string($value) && preg_match('/' . self::WIDE . '/u', $value) === 1;
    }

    private static function replace(string $value): string
    {
        return preg_replace('/' . self::WIDE . '/u', '?', $value) ?? $value;
    }

    /** @param array<mixed> $values */
    private static function marks(array $values): string
    {
        return implode(', ', array_fill(0, count($values), '?'));
    }

    /**
     * One of texts without such a character: the value has none either (it is what the index column holds). Null: the
     * typed column, which holds the text itself.
     *
     * @param array{0: string, 1: string, 2: CustomColumn, 3: bool} $names
     * @param array<mixed> $values
     * @return array{0: string, 1: array<int, mixed>}|null
     */
    private static function isOneOf(array $names, array $values): ?array
    {
        [$index, $text] = $names;
        $is = count($values) === 1 ? '= ?' : 'in (' . static::marks($values) . ')';
        return $index === $text ? null
            : ["({$index} {$is} and {$index} = {$text} collate " . PhysicalTextSearch::BINARY_COLLATION . ')', array_values($values)];
    }

    /**
     * A text, or a pattern of LIKE: compared with the index column, and its characters outside the BMP and its "?" with the
     * value.
     *
     * @param array{0: string, 1: string, 2: CustomColumn, 3: bool} $names
     * @return array{0: string, 1: array<int, string>}|null
     */
    private static function matches(array $names, string $value, bool $like): ?array
    {
        [$index, $text] = $names;
        if ($index === $text && !static::isWide($value)) {
            return null;
        }
        // every other character of the text is "_"; of a pattern, "%" stays, and an escaped character is one character
        $places = preg_replace_callback('/' . ($like ? '\\\\?' : '') . './su', function ($m) use ($like) {
            $char = mb_substr($m[0], -1);
            return $char === '?' || strlen($char) === 4 || ($like && $m[0] === '%') ? $char : '_';
        }, $value);
        return ["({$index} " . ($like ? 'like' : '=') . " ? and {$text} collate " . PhysicalTextSearch::BINARY_COLLATION . ' like ?)',
            [$index === $text ? $value : static::replace($value), strval($places)]];
    }

    /**
     * The index column a key names (also with its table, or quoted in an expression) and the value it is made from, as
     * SQL, the column, and whether the key is the value itself (`value->code`): MySQL compares it with the index column when
     * there is one. Null: anything else, and SQL Server, whose nvarchar has every character.
     *
     * The name of an index column is the only one in the whole database, so it is used without its table, also where tables
     * are joined; `value` is a column of every custom table, and always gets its table here.
     *
     * @param mixed $key
     * @param bool $known the name of the table in the key is a name of that table (grouped()); else tableName() says it
     * @return array{0: string, 1: string, 2: CustomColumn, 3: bool}|null
     */
    private static function names(Grammar $grammar, $key, ?Builder $query = null, bool $known = false): ?array
    {
        if (!($grammar instanceof \Illuminate\Database\Query\Grammars\MySqlGrammar)) {
            return null;
        }
        if ($key instanceof \Illuminate\Contracts\Database\Query\Expression) {
            $key = $key->getValue($grammar);
        }
        if ($query !== null && is_string($key) && str_contains($key, 'value->')) {
            return static::path($grammar, $key, $query);
        }
        if (!is_string($key) || preg_match(self::NAME, $key, $m) !== 1 || strpbrk($m[1], '() ') !== false) {
            return null;
        }
        $column = CustomColumn::firstRecordCacheBy(['suuid'], [$m[3]]);
        if (!($column instanceof CustomColumn)) {
            return null;
        }
        $name = str_replace('`', '', $m[1]);
        $of = $known && $name !== '' ? $name : static::tableName($query, $name, getDBTableName($column->custom_table_cache));
        if ($of === null) {
            return null;
        }
        $table = $name === '' ? '' : $name . '.';
        $typed = $grammar->wrap($table . PhysicalNaming::stagingColumn($column));
        if ($m[2] === PhysicalNaming::STAGING_PREFIX) {
            return PhysicalTextSearch::isTextType(PhysicalColumnType::of($column)) ? [$typed, $typed, $column, false] : null;
        }
        $text = ShadowlessQuery::key($column, true) !== null ? $typed : $grammar->wrap($of . '.' . CustomColumn::jsonValuePath($column->column_name));
        return [$grammar->wrap($table . PhysicalNaming::virtualColumn($column)), $text, $column, false];
    }

    /**
     * The name under which a query has the table of a column, for a key with the name $name ("": a key without one). Only what
     * is surely known is answered:
     *  - the name of a table, or its alias, in the "from" or a join of this very query (or of the join being written);
     *  - else a name Exment itself joined the table under (joined()), or the name of the table itself: a query in a closure,
     *    or a subquery, does not know the joins and the tables outside of it.
     * Null for everything else (a subquery of fromSub or joinSub, an alias this query does not know, a key without a name whose
     * table this query does not have): the condition stays the one of Laravel, to the letter.
     */
    private static function tableName(?Builder $query, string $name, string $dbTableName): ?string
    {
        $tables = $query === null ? [] : static::tablesOf($query);
        if ($name === '') {
            $found = array_search($dbTableName, $tables, true);
            return $found === false ? null : strval($found);
        }
        return (array_key_exists($name, $tables) ? $tables[$name] : (self::$joined[$name] ?? $name)) === $dbTableName ? $name : null;
    }

    /**
     * What a query reads from (its "from", its joins, the table of a join being written), by the names it gives: the table, or
     * null for a subquery. Anything written in another way is left out.
     *
     * @return array<string, string|null>
     */
    private static function tablesOf(Builder $query): array
    {
        $sources = [$query instanceof \Illuminate\Database\Query\JoinClause ? $query->table : null, $query->from];
        foreach ($query->joins ?? [] as $join) {
            $sources[] = $join->table;
        }
        $tables = [];
        foreach ($sources as $source) {
            $source = $source instanceof \Illuminate\Contracts\Database\Query\Expression ? $source->getValue($query->getGrammar()) : $source;
            $source = is_string($source) ? trim(str_replace('`', '', $source)) : '';
            if (preg_match('/^([^\s()]+)(?:\s+as\s+(\S+))?(?:\s+use index\s*\([^()]*\))?$/i', $source, $m) === 1) {
                $tables[($m[2] ?? '') !== '' ? $m[2] : $m[1]] = $m[1];
            } elseif (preg_match('/\)\s+as\s+(\S+)$/i', $source, $m) === 1) {
                $tables[$m[1]] = null;
            }
        }
        return $tables;
    }

    /**
     * names() of `value->code` of the table the query reads.
     *
     * @return array{0: string, 1: string, 2: CustomColumn, 3: bool}|null
     */
    private static function path(Grammar $grammar, string $key, Builder $query): ?array
    {
        [$table, $name] = explode('value->', $key, 2);
        if (!is_string($query->from) || !in_array($table, ['', $query->from . '.'], true) || preg_match('/^exm__([0-9a-z]+)$/', $query->from, $m) !== 1
            || ValuePath::find($key, [$query]) !== null) {
            return null;
        }
        $custom_table = CustomTable::firstRecordCacheBy(['suuid'], [$m[1]]);
        $column = $custom_table instanceof CustomTable ? CustomColumn::getEloquent($name, $custom_table) : null;
        return !($column instanceof CustomColumn) || !PhysicalTextSearch::jsonPathComparesAsIndex($column) ? null
            : [$grammar->wrap($table . PhysicalNaming::virtualColumn($column)), $grammar->wrap($key), $column, true];
    }
}
