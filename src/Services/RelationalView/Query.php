<?php

namespace Exceedone\Exment\Services\RelationalView;

use Exceedone\Exment\Services\BoardQuery;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class Query
{
    public const OPERATORS = ['=', '<>', '>', '<', '>=', '<=', 'like', 'null', 'not null'];

    /** @var array<int, array<string, bool>> */
    private array $needed = [];

    /** @var list<int> */
    private array $tables = [];

    /** @var list<string> */
    public array $labels = [];

    public function __construct(private Catalog $catalog)
    {
    }

    /** @phpstan-assert true $valid */
    private function check(bool $valid): void
    {
        if (!$valid) {
            throw new InvalidArgumentException();
        }
    }

    /**
     * @param mixed $items
     * @return list<array<string, mixed>>
     */
    private function rows($items, int $limit): array
    {
        $this->check(is_array($items) && array_is_list($items) && count($items) <= $limit);
        foreach ($items as $item) {
            $this->check(is_array($item));
        }
        return $items;
    }

    /** @param mixed $key */
    private function field($key, bool $numeric = false): string
    {
        $this->check(is_string($key) && preg_match('/^n(0|[1-9][0-9]*)_(id|c[0-9]+)$/D', $key, $parts) === 1);
        $i = (int)$parts[1];
        $column = $parts[2];
        $field = $this->catalog->schema[$this->tables[$i] ?? -1]['fields'][$column] ?? null;
        $this->check($field !== null && (!$numeric || $field['number']));
        $this->needed[$i][$column] = true;
        return $key;
    }

    /**
     * @param array<string, mixed> $definition
     */
    public function build(int $root, array $definition): Builder
    {
        $branches = $this->rows($definition['branches'] ?? null, 8);
        $this->check(isset($branches[0]) && ($branches[0]['table'] ?? null) === $root);
        $this->labels = [];
        $result = $this->branch($branches[0], true);
        foreach (array_slice($branches, 1) as $branch) {
            $result->union($this->branch($branch, false), ($branch['all'] ?? false) === true);
        }
        $query = DB::query()->fromSub($result, 'rv');
        $ordered = [];
        foreach ($this->rows($definition['sort'] ?? [], 64) as $sort) {
            $index = $sort['index'] ?? null;
            $direction = $sort['direction'] ?? null;
            $this->check(is_int($index) && isset($this->labels[$index]) && in_array($direction, ['asc', 'desc'], true));
            $ordered[$index] = $direction;
        }
        // Stable pages, including when there is no explicit order.
        foreach ($ordered + array_fill(0, count($this->labels), 'asc') as $index => $direction) {
            $query->orderBy('v' . $index, $direction);
        }
        return $query;
    }

    // Keep automatic headings out of the saved definition. A later run uses
    // the current language and the current table and field names.
    private function heading(string $field, string $operation): string
    {
        if ($operation === 'count_all') {
            return exmtrans('relational_view.count_all');
        }
        [$node, $key] = explode('_', $field, 2);
        $index = (int)substr($node, 1);
        $id = $this->tables[$index];
        $table = $this->catalog->schema[$id];
        $prefix = count(array_keys($this->tables, $id, true)) > 1 ? ($index + 1) . '. ' : '';
        $heading = $prefix . $table['label'] . ' · ' . $table['fields'][$key]['label'];
        return $operation === '' ? $heading : exmtrans('relational_view.' . $operation) . ' ' . $heading;
    }

    /** @param array<string, mixed> $branch */
    private function branch(array $branch, bool $first): Builder
    {
        $this->tables = [];
        $this->needed = [];
        $joins = $this->rows($branch['joins'] ?? [], 24);
        foreach (array_merge([$branch], $joins) as $item) {
            $id = $item['table'] ?? null;
            $this->check(is_int($id) && isset($this->catalog->schema[$id]));
            $this->tables[] = $id;
        }

        $predicates = [];
        foreach ($joins as $i => $join) {
            $predicates[] = $this->predicate($join, $i + 1);
        }
        $columns = $this->rows($branch['columns'] ?? null, 64);
        $this->check(count($columns) > 0 && ($first || count($columns) === count($this->labels)));
        $groups = [];
        $expressions = [];
        $aggregate = false;
        foreach ($columns as $i => $column) {
            $op = $column['aggregate'] ?? '';
            $this->check(in_array($op, ['', 'count', 'sum', 'avg', 'min', 'max', 'count_distinct', 'count_all'], true));
            $field = $op === 'count_all' ? '*' : $this->field($column['field'] ?? null, in_array($op, ['sum', 'avg'], true));
            if ($op === '') {
                $groups[$field] = $field;
                $expressions[] = $field;
            } else {
                $aggregate = true;
                $expressions[] = match ($op) {
                    'count_all' => 'count(*)',
                    'count_distinct' => "count(distinct $field)",
                    default => "$op($field)",
                };
            }
            if ($first) {
                $label = $column['label'] ?? '';
                $this->check(is_string($label) && mb_strlen($label) <= 128);
                $this->labels[] = trim($label) === '' ? $this->heading($field, $op) : $label;
            }
        }

        $filters = $this->rows($branch['filters'] ?? [], 64);
        foreach ($filters as $filter) {
            $this->field($filter['field'] ?? null);
        }
        $source = $this->source(0);
        foreach ($joins as $i => $join) {
            $source = $this->combine($source, $this->source($i + 1), $join['type'], $predicates[$i], $i);
        }
        $query = DB::query()->fromSub($source, 'records');
        foreach ($expressions as $i => $sql) {
            $query->addSelect(BoardQuery::raw("$sql as v$i"));
        }
        if (($branch['distinct'] ?? false) === true) {
            $query->distinct();
        }
        foreach ($filters as $filter) {
            $this->condition($query, $filter['field'], $filter);
        }
        if ($aggregate && $groups) {
            $query->groupBy(...array_values($groups));
        }
        foreach ($this->rows($branch['having'] ?? [], 64) as $filter) {
            $index = $filter['index'] ?? null;
            $this->check($aggregate && is_int($index) && isset($expressions[$index]));
            $this->condition($query, $expressions[$index], $filter, true);
        }
        return $query;
    }

    /** @param array<string, mixed> $filter */
    private function condition(Builder $query, string $field, array $filter, bool $having = false): void
    {
        $op = $filter['op'] ?? null;
        $value = $filter['value'] ?? '';
        $this->check(in_array($op, self::OPERATORS, true) && is_string($value) && mb_strlen($value) <= 1024);
        $method = $having ? 'having' : 'where';
        if ($op === 'null' || $op === 'not null') {
            if ($having) {
                $query->havingNull([BoardQuery::raw($field)], 'and', $op === 'not null');
            } else {
                $query->whereNull($field, 'and', $op === 'not null');
            }
        } else {
            $query->{$method}(BoardQuery::raw($field), $op, $value);
        }
    }

    private function source(int $i): Builder
    {
        return $this->catalog->source($this->tables[$i], "n{$i}_", $this->needed[$i] ?? []);
    }

    /** @param array<string, mixed> $join */
    private function predicate(array $join, int $i): \Closure
    {
        $type = $join['type'] ?? null;
        $this->check(in_array($type, ['inner', 'left', 'right', 'full', 'cross'], true));
        $conditions = [];
        if ($type === 'cross') {
            return static function (): void {
            };
        }
        if (isset($join['edge'])) {
            $edge = is_string($join['edge']) ? ($this->catalog->edges[$join['edge']] ?? null) : null;
            $other = $join['node'] ?? null;
            $this->check($edge !== null && is_int($other) && $other >= 0 && $other < $i);
            [$child, $parent] = ($join['reverse'] ?? false) === true ? [$i, $other] : [$other, $i];
            $this->check($this->tables[$child] === $edge['from'] && $this->tables[$parent] === $edge['to']);
            $a = "n{$child}_";
            $b = "n{$parent}_id";
            if (!empty($edge['multiple'])) {
                $member = $this->catalog->membership($edge['from'], $edge['key'], $a . 'id', $b);
                $conditions[] = static fn (JoinClause $on) => $on->whereExists($member);
            } elseif (isset($edge['key'])) {
                $key = $this->field($a . $edge['key']);
                $conditions[] = static fn (JoinClause $on) => $on->on($key, '=', $b);
            } elseif ($edge['label'] === 'N:1') {
                $this->needed[$child]['parent'] = true;
                $name = $this->catalog->parentName($edge['to']);
                $conditions[] = static fn (JoinClause $on) => $on->on($a . 'parent', '=', $b)->where($a . 'type', $name);
            } else {
                $pivot = $this->catalog->pivot($edge['to'], $edge['from']);
                $conditions[] = static fn (JoinClause $on) => $on->whereExists(
                    DB::table($pivot)->select('id')->whereColumn('parent_id', $b)->whereColumn('child_id', $a . 'id')
                );
            }
        }
        foreach ($this->rows($join['keys'] ?? [], 16) as $pair) {
            $a = $this->field($pair['left'] ?? null);
            $b = $this->field($pair['right'] ?? null);
            $this->check((int)substr($a, 1) < $i && str_starts_with($b, "n{$i}_"));
            $conditions[] = static fn (JoinClause $on) => $on->on($a, '=', $b);
        }
        $this->check(count($conditions) > 0);
        return static function (JoinClause $on) use ($conditions): void {
            foreach ($conditions as $condition) {
                $condition($on);
            }
        };
    }

    private function combine(Builder $left, Builder $right, string $type, \Closure $on, int $index): Builder
    {
        // Even a row produced by an earlier RIGHT/FULL join with a null root
        // must count as a match. Mark the whole left input, not its first ID.
        $full = $type === 'full';
        if ($full) {
            $this->check(strlen($left->toSql()) < 65536);
            $left = DB::query()->fromSub($left, 'prior')->select('prior.*')->addSelect(BoardQuery::raw("1 as matched$index"));
        }
        $base = DB::query()->fromSub($left, 'a')->select('a.*', 'b.*');
        if ($type === 'cross') {
            return $base->crossJoinSub($right, 'b');
        }
        if (!$full) {
            return $base->joinSub($right, 'b', $on, null, null, $type);
        }
        $missing = (clone $base)->rightJoinSub($right, 'b', $on)->whereNull("matched$index");
        return $base->leftJoinSub($right, 'b', $on)->unionAll($missing);
    }
}
