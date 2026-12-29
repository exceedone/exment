<?php

namespace Exceedone\Exment\Services\Report;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\RelationType;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\Document\ExmentDocumentRecord;
use Exceedone\Exment\Services\Encryption\EncryptedColumns;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A scoped query per path, never a product of siblings. An order with five
 * lines and three payments has two independent vectors of lengths five and three.
 */
final class DataSource
{
    public const LIMIT = 2000;
    private RecordFields $recordFields;
    /** @var array<int,CustomTable> */
    private array $tables = [];
    /** @var array<int,array<string,mixed>> */
    public array $schema = [];
    /** @var array<int,array<string,mixed>> */
    private array $columns = [];
    /** @var array<int,CustomRelation> */
    private array $relations = [];

    /** @var array<string,array<string,mixed>> */
    private array $matches = [];

    /** @param array<mixed> $links */
    public function withMatches(array $links): self
    {
        if (count($links) > 12) {
            throw new InvalidArgumentException();
        }
        $source = clone $this;
        foreach ($links as $key => $link) {
            if (!is_string($key) || !preg_match('/^m\d{1,8}$/D', $key) || !is_array($link)
                || array_diff(array_keys($link), ['from', 'to', 'name', 'keys', 'mode'])
                || !is_int($link['from'] ?? null) || !is_int($link['to'] ?? null)
                || !isset($this->tables[$link['from']],$this->tables[$link['to']])
                || !is_string($link['name'] ?? null) || mb_strlen($link['name']) > 100
                || !in_array($link['mode'] ?? null, ['all', 'first', 'latest', 'oldest'], true)
                || !is_array($link['keys'] ?? null) || !array_is_list($link['keys']) || !$link['keys'] || count($link['keys']) > 8) {
                throw new InvalidArgumentException();
            }
            foreach ($link['keys'] as $pair) {
                if (!is_array($pair) || !array_is_list($pair) || count($pair) !== 2 || !is_string($pair[0]) || !is_string($pair[1])
                    || !isset($this->schema[$link['from']]['fields'][$pair[0]],$this->schema[$link['to']]['fields'][$pair[1]])) {
                    throw new InvalidArgumentException();
                }
                foreach ([$link['from'], $link['to']] as $i => $table) {
                    if (in_array($pair[$i], RecordFields::SYSTEM, true) || in_array($this->columns[$table][$pair[$i]]->column_type ?? null, RecordFields::SPECIAL, true)) {
                        throw new InvalidArgumentException();
                    }
                }
            }
            $source->schema[$link['from']]['links'][$key] = [$link['to'], $link['name']];
            $source->matches[$key] = $link;
        }
        return $source;
    }

    public function __construct()
    {
        $this->recordFields = new RecordFields();
        foreach (CustomTable::allRecords() as $table) {
            if (!Reports::available($table) || $table->enableAccess() !== true) {
                continue;
            }
            $id = (int)$table->id;
            $this->tables[$id] = $table;
            $this->schema[$id] = [
                'name' => $table->table_view_name, 'edit' => (bool)$table->hasSystemViewPermission(),
                'fields' => ['id' => 'ID', 'created_at' => trans('admin.created_at'), 'updated_at' => trans('admin.updated_at')],
                'events' => $table->hasSystemViewPermission() ? ReportEvents::choices($table) : [],
                'links' => [],
            ];
        }
        foreach ($this->tables as $id => $table) {
            foreach (RecordFields::SYSTEM as $key) {
                $this->schema[$id]['fields'][$key] = trans('exment::report.'.$key);
            }
            foreach ($table->custom_columns_cache as $column) {
                if (EncryptedColumns::isEncrypted($column) || $column->getOption('hidden') || $column->getOption('password')
                    || preg_match('/password|secret|token|api_key/i', $column->column_name)) {
                    continue;
                }
                $key = 'c'.$column->id;
                if ($column->column_type === ColumnType::SELECT_TABLE) {
                    $target = (int)$column->getOption('select_target_table');
                    if (isset($this->tables[$target])) {
                        $this->schema[$id]['links'][$key] = [$target, $column->column_view_name];
                        $this->columns[$id][$key] = $column;
                    }
                    continue;
                }
                $this->schema[$id]['fields'][$key] = $column->column_view_name;
                $this->columns[$id][$key] = $column;
            }
        }
        foreach (CustomRelation::query()->get() as $rel) {
            $parent = (int)$rel->parent_custom_table_id;
            $child = (int)$rel->child_custom_table_id;
            if (isset($this->tables[$parent],$this->tables[$child])) {
                $this->relations[$rel->id] = $rel;
                $this->schema[$parent]['links']['d'.$rel->id] = [$child, '↓ '.$this->schema[$child]['name']];
                $this->schema[$child]['links']['u'.$rel->id] = [$parent, '↑ '.$this->schema[$parent]['name']];
            }
        }
    }

    public function table(int $id): CustomTable
    {
        return $this->tables[$id] ?? throw new InvalidArgumentException();
    }

    public function target(int $root, string $path): int
    {
        $this->table($root);
        if ($path === '') {
            return $root;
        }
        $steps = explode('.', $path);
        if (count($steps) > 12) {
            throw new InvalidArgumentException();
        }
        foreach ($steps as $key) {
            $root = $this->schema[$root]['links'][$key][0] ?? throw new InvalidArgumentException();
        }
        return $root;
    }

    /** @return array{string,string} */
    public function resolve(int $root, string $field): array
    {
        $keys = explode('.', $field);
        $key = array_pop($keys);
        $path = implode('.', $keys);
        $id = $this->target($root, $path);
        if (!isset($this->schema[$id]['fields'][$key])) {
            throw new InvalidArgumentException();
        }
        return [$path, $key];
    }

    /**
     * @param list<string> $images
     * @param list<int> $ids
     * @param list<string> $fields
     * @return list<array<string,mixed>>
     */
    public function rows(int $root, array $ids, array $fields, string $detail = '', array $images = []): array
    {
        $this->target($root, $detail);
        $query = $this->table($root)->getValueQuery();
        if ($ids) {
            $query->whereIntegerInRaw('id', $ids);
        }
        $records = $query->orderBy('id')->limit(self::LIMIT + 1)->get()->keyBy('id')->all();
        if (count($records) > self::LIMIT || ($ids && count($records) !== count($ids))) {
            throw new InvalidArgumentException();
        }
        $paths = ['' => [$root, $records]];
        $wanted = [$detail];
        $refs = [];
        foreach (array_unique($fields) as $field) {
            [$path,$key] = $this->resolve($root, $field);
            $refs[$field] = [$path, $key];
            $wanted[] = $path;
        }
        $children = [];
        $budget = 20000;
        foreach (array_unique($wanted) as $path) {
            if ($path === '') {
                continue;
            }
            $prev = '';
            foreach (explode('.', $path) as $edge) {
                $next = ltrim($prev.'.'.$edge, '.');
                if (!isset($paths[$next])) {
                    [$from,$parents] = $paths[$prev];
                    $to = $this->target($from, $edge);
                    [$items,$map] = $this->fetch($from, $to, $edge, $parents);
                    $paths[$next] = [$to, $items];
                    $children[$next] = $map;
                }
                $prev = $next;
            }
        }
        $resolved = $pictures = [];
        foreach ($refs as $field => [$path,$key]) {
            [$table,$items] = $paths[$path];
            $column = $this->columns[$table][$key] ?? null;
            if (in_array($key, RecordFields::SYSTEM, true) || in_array($column?->column_type, RecordFields::SPECIAL, true)) {
                $resolved[$field] = $this->recordFields->values($this->table($table), $items, $key, $column, false);
            }
            if (in_array($field, $images, true)) {
                if ($column?->column_type !== ColumnType::IMAGE) {
                    throw new InvalidArgumentException();
                }
                $pictures[$field] = $this->recordFields->values($this->table($table), $items, $key, $column, true);
            }
        }
        $result = [];
        foreach ($ids ?: array_keys($records) as $id) {
            // Each detail row retains its ancestors. Two lines can point to
            // the same product and still belong to different orders.
            $lines = [['' => $id]];
            $prev = '';
            foreach (array_filter(explode('.', $detail)) as $edge) {
                $next = ltrim($prev.'.'.$edge, '.');
                $expanded = [];
                foreach ($lines as $line) {
                    foreach (($children[$next][$line[$prev]] ?? []) ?: [null] as $child) {
                        if (--$budget < 0) {
                            throw new InvalidArgumentException();
                        }
                        $expanded[] = $line + [$next => $child];
                    }
                }
                $lines = $expanded;
                $prev = $next;
            }
            foreach ($lines as $line) {
                $row = ['_root' => $id, '_line' => $line[$detail], '_path' => $line];
                foreach ($refs as $field => [$path,$key]) {
                    [$table,$items] = $paths[$path];
                    $indexes = [$id];
                    $cursor = '';
                    foreach (array_filter(explode('.', $path)) as $edge) {
                        $cursor = ltrim($cursor.'.'.$edge, '.');
                        if (array_key_exists($cursor, $line)) {
                            $indexes = isset($line[$cursor]) ? [$line[$cursor]] : [];
                            continue;
                        }
                        $descendants = [];
                        foreach ($indexes as $index) {
                            $batch = $children[$cursor][$index] ?? [];
                            $budget -= count($batch);
                            if ($budget < 0) {
                                throw new InvalidArgumentException();
                            }
                            array_push($descendants, ...$batch);
                        }
                        $indexes = $descendants;
                    }
                    $values = [];
                    foreach ($indexes as $index) {
                        if (--$budget < 0) {
                            throw new InvalidArgumentException();
                        }
                        $item = $items[$index];
                        if (isset($resolved[$field])) {
                            $values[] = $resolved[$field][$index] ?? null;
                            if (isset($pictures[$field][$index])) {
                                $row['_pictures'][$field] ??= $pictures[$field][$index];
                            }
                        } elseif (isset($this->columns[$table][$key])) {
                            $column = $this->columns[$table][$key];
                            $value = (new ExmentDocumentRecord($item))->field([$column->column_name]);
                            $values[] = ColumnType::isCalc($column->column_type) ? ($value['raw'] ?? null) : ($value['text'] ?? null);
                        } else {
                            $values[] = $item->{$key} === null ? null : (string)$item->{$key};
                        }
                    }
                    $row[$field] = count($values) > 1 ? $values : ($values[0] ?? null);
                }
                $result[] = $row;
            }
        }
        return $result;
    }

    /**
     * @param array<int,mixed> $parents
     * @return array{array<int,mixed>,array<int,list<int>>}
     */
    private function fetch(int $from, int $to, string $edge, array $parents): array
    {
        if (!$parents) {
            return [[], []];
        }
        $query = $this->table($to)->getValueQuery();
        $map = [];
        if (isset($this->matches[$edge])) {
            // Restrict the visible candidates with one indexed or JSON key,
            // then compare complete tuples. Null never matches null.
            $link = $this->matches[$edge];
            $value = function ($row, $table, $key) {
                return isset($this->columns[$table][$key]) ? $row->getValue($this->columns[$table][$key]) : $row->{$key};
            };
            $tuple = static function ($row, $table, $side) use ($link, $value) {
                $values = [];
                foreach ($link['keys'] as $pair) {
                    $v = $value($row, $table, $pair[$side]);
                    if ($v === null || is_array($v) || is_object($v) && !$v instanceof \Stringable) {
                        return null;
                    }
                    $values[] = (string)$v;
                }
                return json_encode($values, JSON_THROW_ON_ERROR);
            };
            [$left,$right] = $link['keys'][0];
            $keys = [];
            foreach ($parents as $item) {
                if ($tuple($item, $from, 0) !== null) {
                    $keys[] = (string)$value($item, $from, $left);
                }
            }
            $column = isset($this->columns[$to][$right]) ? $this->columns[$to][$right]->getQueryKey() : $right;
            if (in_array($link['mode'], ['latest', 'oldest'], true)) {
                $query->orderBy('created_at', $link['mode'] === 'latest' ? 'desc' : 'asc');
            }
            // Values can be text. Keep each statement small even with permission
            // bindings. Identical keys share a chunk, so each tuple keeps its order.
            $query->orderBy('id', $link['mode'] === 'latest' ? 'desc' : 'asc')->limit(self::LIMIT + 1);
            $rows = [];
            foreach (array_chunk(array_unique($keys), 500) as $chunk) {
                $rows += (clone $query)->whereIn($column, $chunk)->get()->keyBy('id')->all();
                if (count($rows) > self::LIMIT) {
                    throw new InvalidArgumentException();
                }
            }
            $index = [];
            foreach ($rows as $id => $item) {
                $key = $tuple($item, $to, 1);
                if ($key !== null && (!isset($index[$key]) || $link['mode'] === 'all')) {
                    $index[$key][] = (int)$id;
                }
            }
            foreach ($parents as $id => $item) {
                $map[$id] = $index[$tuple($item, $from, 0)] ?? [];
            }
            return [$rows, $map];
        }
        $down = $edge[0] === 'd';
        $rel = $this->relations[(int)substr($edge, 1)] ?? null;
        $byParent = false;
        if ($edge[0] === 'c') {
            $name = $this->columns[$from][$edge]->column_name;
            foreach ($parents as $id => $row) {
                $map[$id] = array_map('intval', (array)($row->value[$name] ?? []));
            }
        } elseif ($rel && (int)$rel->relation_type === RelationType::ONE_TO_MANY) {
            if ($down) {
                $query->where('parent_type', $this->table($from)->table_name)->whereIntegerInRaw('parent_id', array_keys($parents));
                $byParent = true;
            } else {
                foreach ($parents as $id => $row) {
                    if ($row->parent_type === $this->table($to)->table_name) {
                        $map[$id] = [(int)$row->parent_id];
                    }
                }
            }
        } elseif ($rel) {
            [$left,$right] = $down ? ['parent_id', 'child_id'] : ['child_id', 'parent_id'];
            $pairs = DB::table($rel->getRelationName())->whereIntegerInRaw($left, array_keys($parents))->orderBy('id')->limit(self::LIMIT + 1)->get();
            if ($pairs->count() > self::LIMIT) {
                throw new InvalidArgumentException();
            }
            foreach ($pairs as $pair) {
                $map[$pair->{$left}][] = (int)$pair->{$right};
            }
        }
        if (!$byParent) {
            $keys = array_unique(array_merge(...array_values($map)));
            if (count($keys) > self::LIMIT) {
                throw new InvalidArgumentException();
            }
            $query->whereIntegerInRaw('id', $keys);
        }
        $rows = $query->orderBy('id')->limit(self::LIMIT + 1)->get()->keyBy('id')->all();
        if (count($rows) > self::LIMIT) {
            throw new InvalidArgumentException();
        }
        if ($byParent) {
            foreach ($rows as $row) {
                $map[$row->parent_id][] = (int)$row->id;
            }
        } else {
            foreach ($map as $id => $keys) {
                $map[$id] = array_values(array_filter($keys, static fn ($v) => isset($rows[$v])));
            }
        }
        return [$rows, $map];
    }
}
