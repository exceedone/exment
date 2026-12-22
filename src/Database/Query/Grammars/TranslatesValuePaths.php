<?php

namespace Exceedone\Exment\Database\Query\Grammars;

use Exceedone\Exment\Services\Storage\ValuePath;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;

/**
 * Writes the JSON path of a single-valued column (`value->code`) of a table whose JSON keeps no copy of it as the text
 * that JSON would hold (ValuePath). Every form of a query comes to one of the methods here: where, or, in, between,
 * null, like, a date, order by, group by, having, select, an aggregate, a join, a subquery, the JSON conditions. Every
 * other JSON path, and every other column, is written by Laravel as before.
 *
 * @mixin \Illuminate\Database\Query\Grammars\MySqlGrammar
 */
trait TranslatesValuePaths
{
    /** @var array<int, Builder> the queries being written, the innermost last: the tables and aliases a path may name */
    private $writtenQueries = [];

    /** @var array<int, array<string, ValuePath|null>> the paths looked up already in each of those queries */
    private $lookedUp = [];

    /** @var bool the query being written changes or removes rows */
    private $changesRows = false;

    /** @var bool the strings of the JSON are compared as they are written (ValuePath::comparesAsWritten) */
    private $asSaved = false;

    /**
     * @template T
     * @param \Closure(): T $write
     * @return T
     */
    protected function inQuery(Builder $query, \Closure $write, bool $changesRows = false)
    {
        $before = $this->changesRows;
        $this->changesRows = $before || $changesRows;
        $this->writtenQueries[] = $query;
        $this->lookedUp[] = [];
        try {
            return $write();
        } finally {
            array_pop($this->writtenQueries);
            array_pop($this->lookedUp);
            $this->changesRows = $before;
        }
    }

    /** @return string */
    public function compileSelect(Builder $query)
    {
        $this->writtenQueries[] = $query;
        $this->lookedUp[] = [];
        // a subquery in a whereNot(): its own conditions are not turned round
        [$negated, $antiJoined] = [$this->negated, $this->antiJoined];
        [$this->negated, $this->antiJoined, $this->antiJoins] = [false, $this->antiJoins, false];
        try {
            return parent::compileSelect($query);
        } finally {
            array_pop($this->writtenQueries);
            array_pop($this->lookedUp);
            [$this->negated, $this->antiJoined] = [$negated, $antiJoined];
        }
    }

    /**
     * @param array<mixed> $values
     * @return string
     */
    public function compileUpdate(Builder $query, array $values)
    {
        return $this->inQuery($query, fn () => parent::compileUpdate($query, $values), true);
    }

    /** @return string */
    public function compileDelete(Builder $query)
    {
        return $this->inQuery($query, fn () => parent::compileDelete($query), true);
    }

    /**
     * @param mixed $selector
     */
    private function valuePath($selector): ?ValuePath
    {
        // every column of every condition and sort comes here: a plain search in the text first
        if (!is_string($selector) || !str_contains($selector, 'value->') || count($this->writtenQueries) === 0) {
            return null;
        }
        $at = count($this->writtenQueries) - 1;
        if (!array_key_exists($selector, $this->lookedUp[$at])) {
            $this->lookedUp[$at][$selector] = ValuePath::find($selector, $this->writtenQueries);
        }
        return $this->lookedUp[$at][$selector];
    }

    /**
     * `value->code`: the text of the value.
     *
     * @param string $value
     * @return string
     */
    protected function wrapJsonSelector($value)
    {
        $path = $this->valuePath($value);
        if ($path === null || $path->deeper) {
            return parent::wrapJsonSelector($value);
        }
        return $path->unquoted($this->wrap($path->typedKey()), $this->wrap($path->originalKey()));
    }

    /**
     * The JSON a function reads and the path in it: a JSON object with the column in the place of `value`.
     *
     * @param string $column
     * @return array<int, string>
     */
    protected function wrapJsonFieldAndPath($column)
    {
        $parts = parent::wrapJsonFieldAndPath($column);
        $path = $this->valuePath($column);
        if ($path !== null) {
            $parts[0] = $path->document($this->wrap($path->typedKey()), $this->wrap($path->originalKey()), $this->asSaved);
        }
        return $parts;
    }

    /**
     * @param string $column
     * @param string $value
     * @return string
     */
    protected function compileJsonContains($column, $value)
    {
        return $this->comparingStrings(fn () => parent::compileJsonContains($column, $value));
    }

    /**
     * @param string $column
     * @param string $value
     * @return string
     */
    protected function compileJsonOverlaps($column, $value)
    {
        return $this->comparingStrings(fn () => parent::compileJsonOverlaps($column, $value));
    }

    /** @param \Closure(): string $write */
    private function comparingStrings(\Closure $write): string
    {
        $this->asSaved = ValuePath::comparesAsWritten();
        try {
            return $write();
        } finally {
            $this->asSaved = false;
        }
    }

    /**
     * `value->code` of an update that stays in the JSON (the builder has taken out the ones that do not).
     *
     * @param string $key
     * @param mixed $value
     * @return string
     */
    protected function compileJsonUpdateColumn($key, $value)
    {
        $queries = $this->writtenQueries;
        $this->writtenQueries = [];
        try {
            return parent::compileJsonUpdateColumn($key, $value);
        } finally {
            $this->writtenQueries = $queries;
        }
    }

    /**
     * A selected path without an alias keeps the name its result has on a JSON table. A path the query also groups by,
     * or sorts the distinct rows by, is selected as it is grouped (indexed()).
     *
     * @param array<mixed> $columns
     * @return string|null
     */
    protected function compileColumns(Builder $query, $columns)
    {
        if (is_null($query->aggregate)) {
            foreach ($columns as $i => $column) {
                if (is_string($column) && str_contains($column, 'value->')) {
                    $columns[$i] = $this->selected($query, $column);
                }
            }
        }
        return parent::compileColumns($query, $columns);
    }

    /**
     * @return string|Expression<float|int|literal-string>
     */
    private function selected(Builder $query, string $column)
    {
        $parts = preg_split('/\s+as\s+/i', $column) ?: [$column];
        $path = $this->valuePath($parts[0]);
        if ($path === null) {
            return $column;
        }
        $grouped = in_array($parts[0], $query->groups ?? [], true)
            || ($query->distinct && in_array($parts[0], array_column($query->orders ?? [], 'column'), true));
        $sql = $grouped ? $this->wrap($this->indexed($parts[0])) : $this->wrap($parts[0]);
        return $this->written($sql . ' as ' . $this->wrapValue($parts[1] ?? $this->asWritten($parts[0])));
    }

    /**
     * SQL of this grammar (names it quoted, numbers), not to be quoted again.
     *
     * @return Expression<float|int|literal-string>
     */
    private function written(string $sql): Expression
    {
        /** @phpstan-ignore argument.type (only names quoted by the grammar and text of this trait) */
        return new Expression($sql);
    }

    /** The SQL of a path as Laravel writes it. */
    private function asWritten(string $column): string
    {
        $queries = $this->writtenQueries;
        $this->writtenQueries = [];
        try {
            return $this->wrap($column);
        } finally {
            $this->writtenQueries = $queries;
        }
    }

    /**
     * A path where MySQL reads the search index of a JSON table (a comparison, a sort, a group): with the collation of
     * that index. Any other column: as it is.
     *
     * @param mixed $column
     * @return mixed
     */
    private function indexed($column)
    {
        $collation = $this->valuePath($column)?->indexCollation();
        return $collation === null ? $column : $this->written($this->wrap($column) . ' collate ' . $collation);
    }

    /**
     * @param array<mixed> $groups
     * @return string
     */
    protected function compileGroups(Builder $query, $groups)
    {
        return parent::compileGroups($query, array_map(fn ($group) => $this->indexed($group), $groups));
    }

    /**
     * @param array<int, array<string, mixed>> $orders
     * @return string
     */
    protected function compileOrders(Builder $query, $orders)
    {
        // the first rows (limit) of a list: read by the index
        $first = isset($query->limit) && empty($query->groups) && !$query->distinct;
        foreach ($orders as $i => $order) {
            if (isset($order['column'])) {
                $path = $first && !$this->changesRows ? $this->valuePath($order['column']) : null;
                $orders[$i]['column'] = $path?->sortsAsTyped() === true ? $path->typedKey() : $this->indexed($order['column']);
            }
        }
        return parent::compileOrders($query, $orders);
    }

    /**
     * @param array<string, mixed> $where
     * @return string
     */
    protected function whereNested(Builder $query, $where)
    {
        $before = $this->negated;
        $this->negated = $this->isNegated($where);
        try {
            return parent::whereNested($query, $where);
        } finally {
            $this->negated = $before;
        }
    }

    /** @var bool the next subquery written is in a "not exists" */
    private $antiJoins = false;

    /** @var bool the query being written is one in a "not exists": MySQL joins it, and reads no index column for its conditions */
    private $antiJoined = false;

    /**
     * @param array<string, mixed> $where
     * @return string
     */
    protected function whereExists(Builder $query, $where)
    {
        $this->antiJoins = $this->isNegated($where) && !$this->hasOr($query);
        return parent::whereExists($query, $where);
    }

    /**
     * @param array<string, mixed> $where
     * @return string
     */
    protected function whereNotExists(Builder $query, $where)
    {
        $this->antiJoins = !$this->isNegated($where) && !$this->hasOr($query);
        return parent::whereNotExists($query, $where);
    }

    private function hasOr(Builder $query): bool
    {
        return count(array_filter(array_slice($query->wheres, 1), fn ($where) => str_starts_with(strval($where['boolean'] ?? ''), 'or'))) > 0;
    }

    /** @var bool the conditions being written are in an odd number of whereNot() */
    private $negated = false;

    /** @param array<string, mixed> $where */
    private function isNegated(array $where): bool
    {
        return $this->negated !== str_ends_with(strval($where['boolean'] ?? ''), 'not');
    }

    /**
     * @param array<string, mixed> $where
     * @return string
     */
    protected function whereBasic(Builder $query, $where)
    {
        $path = $this->valuePath($where['column']);
        if ($path === null) {
            return parent::whereBasic($query, $where);
        }
        $equal = $where['operator'] === '=';
        $index = $equal ? !$this->isNegated($where)
            : (in_array($where['operator'], ['<', '>', '<=', '>='], true) || (in_array($where['operator'], ['<>', '!='], true) && $this->isNegated($where)));
        return $this->compared($path, $where, [$where['value']], $equal, $index, fn ($where) => parent::whereBasic($query, $where));
    }

    /**
     * @param array<string, mixed> $where
     * @return string
     */
    protected function whereIn(Builder $query, $where)
    {
        $path = $this->valuePath($where['column']);
        return $path === null ? parent::whereIn($query, $where)
            : $this->compared($path, $where, $where['values'], true, count($where['values']) > 1 || !$this->isNegated($where), fn ($where) => parent::whereIn($query, $where));
    }

    /**
     * @param array<string, mixed> $where
     * @return string
     */
    protected function whereNotIn(Builder $query, $where)
    {
        $path = $this->valuePath($where['column']);
        return $path === null ? parent::whereNotIn($query, $where)
            : $this->compared($path, $where, $where['values'], false, count($where['values']) > 1 || $this->isNegated($where), fn ($where) => parent::whereNotIn($query, $where));
    }

    /**
     * @param array<string, mixed> $where
     * @return string
     */
    protected function whereBetween(Builder $query, $where)
    {
        $path = $this->valuePath($where['column']);
        return $path === null ? parent::whereBetween($query, $where)
            : $this->compared($path, $where, is_array($where['values']) ? $where['values'] : [], false, true, fn ($where) => parent::whereBetween($query, $where));
    }

    /**
     * A comparison of a path. MySQL answers it with the search index of a JSON table, and so with the collation of that
     * index, when every value is a text and the comparison is one an index has ($index: not "not equal"). [measured on
     * MySQL 8.4 with EXPLAIN]
     *
     * The index of the typed column is put in front of an equality where that takes no row away.
     *
     * @param array<string, mixed> $where
     * @param array<mixed> $values
     * @param \Closure(array<string, mixed>): string $write
     */
    private function compared(ValuePath $path, array $where, array $values, bool $equal, bool $index, \Closure $write): string
    {
        $texts = array_filter($values, fn ($value) => is_string($value) || is_float($value) || $value instanceof \DateTimeInterface || $value instanceof \Stringable);
        $condition = $equal ? $path->indexCondition($this->wrap($path->typedKey()), array_values($values)) : null;
        if ($index && !$this->antiJoined && count($values) > 0 && count($texts) === count($values)) {
            $where['column'] = $this->indexed($where['column']);
        }
        $sql = $write($where);
        return $condition === null ? $sql : "($condition and $sql)";
    }
}
