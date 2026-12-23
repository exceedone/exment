<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\SchemaColumns;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;

/**
 * `value` as a plugin reads it with DB::table(), on a table whose JSON keeps no copy of the single-valued columns: the
 * whole JSON, as Exment 7 gives it. `json_decode(DB::table($t)->where('id', 1)->value('value'))` then has every column,
 * and changed and written back it loses none.
 *
 * Only when a class of the site itself asks (App\, so App\Plugins too) - not the code of Exment a plugin calls, which
 * reads what is stored, such as a save - only for a query of DB::table() (the `value` of a model is whole already), and
 * only for `value` or `*` in the select: any other query is not looked at further. The database makes the JSON: the one
 * that is stored, with each typed column as the text the JSON copy would have (ValuePath::text()) and value_original. An
 * encrypted column stays encrypted, as in the copy.
 *
 * A `*` (or `a.*`) of a table with typed columns, with the JSON copy or without, gives the columns of Exment 7.
 *
 * Not completed: `value` in an expression or in a subquery, with group by or union, `*` of a query with a join (name
 * `a.value`), the query of a model by getQuery() (toBase() is), and code without a class (tinker). MySQL / MariaDB. Off with EXMENT_STORAGE_VALUE_PATH=false.
 */
final class WholeValueRead
{
    /**
     * The columns to select in the place of the ones of a query, or null: nothing to complete (nearly every query).
     *
     * @return array<int, mixed>|null
     */
    public static function columnsOf(Builder $query): ?array
    {
        $columns = $query->columns ?? ['*'];
        $at = [];
        foreach ($columns as $i => $column) {
            if (is_string($column) && preg_match('/^(?:`?(\w+)`?\.)?(?:`?value`?(?:\s+as\s+`?(\w+)`?)?|(\*))$/iu', $column, $m, PREG_UNMATCHED_AS_NULL) === 1) {
                $at[$i] = $m;
            }
        }
        if (count($at) === 0 || !is_string($query->from) || (!str_starts_with($query->from, 'exm__') && $query->joins === null)
            || !is_null($query->aggregate) || !empty($query->groups) || !empty($query->unions) || !ValuePath::enabled()) {
            return null;
        }
        $found = false;
        $out = [];
        foreach ($columns as $i => $column) {
            [, $qualifier, $as, $all] = $at[$i] ?? [null, null, null, null];
            if (!isset($at[$i])) {
                $out[] = $column;
            } elseif ($all === null) {
                $table = ValuePath::tableIn($query, $qualifier);
                $found = $found || $table !== null;
                $out[] = $table === null ? $column : self::expression($query, $table, $qualifier, $as ?? 'value');
            } else {
                // two tables may have columns of the same name in a `*`
                $table = $qualifier === null && !empty($query->joins) ? null : ValuePath::tableIn($query, $qualifier, true);
                $found = $found || $table !== null;
                array_push($out, ...($table === null ? [$column] : self::everyColumn($query, $table, $qualifier)));
            }
        }
        return $found && self::askedByTheSite() ? $out : null;
    }

    /**
     * The columns of the query of a model that names `value` (`select(['id', 'value'])`) on a table without the copy: with
     * the typed columns and value_original the model makes its value of. Null: nothing to add. They are not shown in
     * toArray() (CustomValue).
     *
     * @return array<int, mixed>|null
     */
    public static function columnsOfModel(Builder $query): ?array
    {
        if (!is_string($query->from) || !str_starts_with($query->from, 'exm__') || $query->columns === null || $query->distinct !== false
            || !is_null($query->aggregate) || !empty($query->groups) || !empty($query->unions)) {
            return null;
        }
        $names = preg_split('/\s+(?:as\s+)?/i', trim($query->from)) ?: [$query->from];
        $from = $names[1] ?? $names[0];
        $named = false;
        foreach ($query->columns as $column) {
            if (!is_string($column)) {
                continue;
            }
            $name = str_replace('`', '', $column);
            if ($name === PhysicalNaming::VALUE_ORIGINAL || $name === "$from." . PhysicalNaming::VALUE_ORIGINAL || $name === '*' || $name === "$from.*") {
                return null;
            }
            $named = $named || $name === 'value' || $name === "$from.value" || $name === "$names[0].value";
        }
        $typed = $named ? ShadowlessQuery::valueSelectColumns(ValuePath::tableIn($query, null), $from) : [];
        return count($typed) === 0 ? null : array_merge($query->columns, $typed);
    }

    /**
     * The columns of a `*` as Exment 7 has them: by name, without the typed columns and value_original (the values are in
     * `value`; named in a select they are given as any other). They made a row about 1.7 times as large.
     *
     * @return array<int, mixed>
     */
    private static function everyColumn(Builder $query, CustomTable $table, ?string $qualifier): array
    {
        $of = $qualifier === null ? '' : $qualifier . '.';
        $names = SchemaColumns::listing(getDBTableName($table));
        if (count($names) === 0) {
            return [$of . '*'];
        }
        $whole = ShadowlessQuery::appliesTo($table);
        $columns = [];
        foreach ($names as $name) {
            if ($whole && strtolower($name) === 'value') {
                $columns[] = self::expression($query, $table, $qualifier, 'value');
            } elseif (!PhysicalNaming::isInternalAttribute($name)) {
                $columns[] = $of . $name;
            }
        }
        return $columns;
    }

    /** Whether the code that made the query is a class of the site: the first on the stack behind the query builder. */
    public static function askedByTheSite(): bool
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 40) as $frame) {
            $class = strval($frame['class'] ?? '');
            if ($class === '' || $class === self::class || $class === ValuePath::class || str_starts_with($class, 'Illuminate\\') || str_starts_with($class, 'Exceedone\\Exment\\Database\\')) {
                continue;
            }
            return str_starts_with($class, 'App\\');
        }
        return false;
    }

    /** @var \WeakMap<object, array<string, string>>|null the SQL by the collection of columns of the table (as Projection::plan) */
    private static $sql = null;

    /** @return Expression<float|int|literal-string> */
    private static function expression(Builder $query, CustomTable $table, ?string $qualifier, string $as): Expression
    {
        self::$sql ??= new \WeakMap();
        $columns = $table->custom_columns_cache;
        $kept = self::$sql[$columns] ?? [];
        $of = $qualifier === null ? '' : $qualifier . '.';
        if (!isset($kept[$of])) {
            $kept[$of] = self::sql($query, $table, $of);
            self::$sql[$columns] = $kept;
        }
        /** @phpstan-ignore argument.type (names quoted by the grammar, the names of the columns as literals) */
        return new Expression($kept[$of] . ' as ' . $query->getGrammar()->wrap($as));
    }

    private static function sql(Builder $query, CustomTable $table, string $of): string
    {
        $wrap = fn (string $name) => $query->getGrammar()->wrap($of . $name);
        $cells = [];
        $empty = [$wrap(PhysicalNaming::VALUE_ORIGINAL) . ' is null'];
        foreach (Projection::plan($table) as [$pcol, $name, $type]) {
            if (SchemaColumns::hasColumn(getDBTableName($table), $pcol)) {
                $cells[] = ValuePath::literal((string)$name) . ', ' . ValuePath::textOf($type, $wrap($pcol));
                $empty[] = $wrap($pcol) . ' is null';
            }
        }
        // a null in the typed columns takes its key out; a row without anything keeps its NULL
        return 'json_merge_patch(coalesce(' . $wrap('value') . ', case when ' . implode(' and ', $empty) . " then null else '{}' end), json_object("
            . implode(', ', $cells) . '), coalesce(' . $wrap(PhysicalNaming::VALUE_ORIGINAL) . ", '{}'))";
    }
}
