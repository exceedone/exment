<?php

namespace Exceedone\Exment\Services\Report;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Resolve a published child as the caller. Bind fields, never request parameters or SQL. */
final class ReportData
{
    private int $remaining = 32;
    private int $lines = 10000;

    public function __construct(private DataSource $source)
    {
    }

    /**
     * @param list<int> $ids
     * @param list<int> $stack
     * @return list<array<string,mixed>>
     */
    public function load(Layout $layout, array $ids, array $stack = [], bool $validate = false): array
    {
        if (count($stack) > 5 || --$this->remaining < 0) {
            throw new InvalidArgumentException();
        }
        $d = $layout->definition;
        $source = $this->source->withMatches($d['matches'] ?? []);
        $links = [];
        $fields = $layout->fields;
        foreach ($layout->bands['detail'] as $item) {
            if ($item['type'] !== 'subreport') {
                continue;
            }
            $id = $item['report'];
            if (in_array($id, $stack, true)) {
                throw new InvalidArgumentException();
            }
            $report = DB::table('report_designs')->where('id', $id)->whereNotNull('published')->first();
            if (!$report || !isset($this->source->schema[$report->custom_table_id])) {
                throw new InvalidArgumentException();
            }
            $version = Reports::revision($report, (int)$report->published);
            $child = new Layout(json_decode($version->definition, true, 32, JSON_THROW_ON_ERROR), $this->source);
            if ($child->definition['table'] !== (int)$report->custom_table_id) {
                throw new InvalidArgumentException();
            }
            foreach ($item['keys'] as $pair) {
                $source->resolve($d['table'], $pair[0]);
                $this->source->resolve($child->definition['table'], $pair[1]);
                $fields[] = $pair[0];
                $child->fields[] = $pair[1];
            }
            $links[] = [$item, $child];
        }
        $rows = $validate ? [] : $source->rows($d['table'], $ids, $fields, $d['detail'] ?? '', $layout->images);
        foreach ($links as [$item,$child]) {
            $left = array_column($item['keys'], 0);
            $right = array_column($item['keys'], 1);
            $childIds = [];
            if ($right === ['id']) {
                foreach ($rows as $row) {
                    foreach ((array)$row[$left[0]] as $id) {
                        if (ctype_digit((string)$id)) {
                            $childIds[(int)$id] = (int)$id;
                        }
                    }
                }
            }
            // A parent key does not confer access to the referenced record. An
            // inaccessible key and a missing key both produce an empty child.
            if ($childIds) {
                $query = $this->source->table($child->definition['table'])->getValueQuery();
                $visible = [];
                foreach (array_chunk($childIds, DataSource::LIMIT) as $chunk) {
                    foreach ((clone $query)->whereIntegerInRaw('id', $chunk)->pluck('id') as $id) {
                        $visible[] = (int)$id;
                    }
                    if (count($visible) > DataSource::LIMIT) {
                        throw new InvalidArgumentException();
                    }
                }
                $childIds = $visible;
                if (!$childIds) {
                    continue;
                }
            }
            $children = $this->load($child, $childIds, [...$stack, $item['report']], $validate);
            $index = [];
            foreach ($child->filter($children) as $line) {
                foreach ($this->keys($line, $right) as $key) {
                    $index[$key][] = $line;
                }
            }
            foreach ($rows as &$row) {
                $matching = [];
                foreach ($this->keys($row, $left) as $key) {
                    $found = $index[$key] ?? [];
                    $this->lines -= count($found);
                    if ($this->lines < 0) {
                        throw new InvalidArgumentException();
                    }
                    array_push($matching, ...$found);
                }
                if ($matching) {
                    $row['_sub'][$item['id']] = [$child, $matching];
                }
            }
            unset($row);
        }
        return $rows;
    }

    /**
     * @param array<string,mixed> $row
     * @param list<string> $fields
     * @return list<string>
     */
    private function keys(array $row, array $fields): array
    {
        $values = [];
        foreach ($fields as $field) {
            if (!isset($row[$field])) {
                return [];
            }
            if (is_array($row[$field])) {
                if (count($fields) !== 1) {
                    throw new InvalidArgumentException();
                }
                return array_values(array_unique(array_map(static fn ($v) => json_encode([(string)$v], JSON_THROW_ON_ERROR), array_filter($row[$field], static fn ($v) => $v !== null))));
            }
            $values[] = (string)$row[$field];
        }
        return [json_encode($values, JSON_THROW_ON_ERROR)];
    }
}
