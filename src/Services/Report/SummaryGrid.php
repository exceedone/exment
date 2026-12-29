<?php

namespace Exceedone\Exment\Services\Report;

use InvalidArgumentException;

/** Aggregate the current band using the same ownership rules as GROUPSUM. */
final class SummaryGrid
{
    /** @param list<array<string,mixed>> $records
     * @return list<list<string>>
     */
    public static function make(array $records, string $category, string $amount, ?string $column): array
    {
        $labels = $columns = $buckets = [];
        foreach ($records as $record) {
            $label = $record[$category];
            $key = $column === null ? '' : $record[$column];
            if (is_array($label) || is_array($key)) {
                throw new InvalidArgumentException();
            }
            $labels[(string)$label] = (string)$label;
            $columns[(string)$key] = (string)$key;
            $buckets[(string)$label][(string)$key][] = $record;
            if (count($labels) > 40 || count($columns) > 16) {
                throw new InvalidArgumentException();
            }
        }
        $sum = new Formula('GROUPSUM(['.$amount.'])');
        $grid = [['', ...array_values($columns)]];
        foreach ($labels as $label) {
            $line = [$label];
            foreach ($columns as $key) {
                $line[] = (string)$sum->calculate([], ['GROUPSUM' => $buckets[$label][$key] ?? []]);
            }
            $grid[] = $line;
        }
        return $grid;
    }
}
