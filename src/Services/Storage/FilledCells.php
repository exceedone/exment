<?php

namespace Exceedone\Exment\Services\Storage;

/**
 * Which cells of the rows of a table hold a value, in 8 bytes for the id and one bit a column: taken before and after a
 * long step, it says which rows had a value before and have none now. Only that a cell is empty, not why: a user may have
 * emptied it. The rows are added in the order of their ids.
 */
class FilledCells
{
    private string $cells = '';

    /**
     * @param array<int, string> $names the columns looked at
     */
    public function __construct(private array $names)
    {
        $this->names = array_values($names);
    }

    /**
     * The same columns, no rows yet.
     */
    public function again(): self
    {
        return new self($this->names);
    }

    /**
     * @param array<array-key, mixed> $values the public value of the row
     */
    public function add(int $id, array $values): void
    {
        $bits = array_fill(0, $this->width(), 0);
        foreach ($this->names as $i => $name) {
            $value = $values[$name] ?? null;
            if ($value !== null && $value !== '' && $value !== []) {
                $bits[$i >> 3] |= 1 << ($i & 7);
            }
        }
        $this->cells .= pack('J', $id) . pack('C*', ...$bits);
    }

    /**
     * The rows that are in both, with the columns that hold a value here and none in $after.
     *
     * @return array<int, array<int, string>> id => column names
     */
    public function emptiedIn(self $after): array
    {
        $size = 8 + $this->width();
        $emptied = [];
        $j = 0;
        for ($i = 0; $i < strlen($this->cells); $i += $size) {
            $key = substr($this->cells, $i, 8);
            // big endian: the order of the bytes is the order of the ids
            while ($j < strlen($after->cells) && strcmp(substr($after->cells, $j, 8), $key) < 0) {
                $j += $size;
            }
            if (substr($after->cells, $j, 8) !== $key) {
                continue;
            }
            $was = substr($this->cells, $i + 8, $size - 8);
            $is = substr($after->cells, $j + 8, $size - 8);
            if ($was === $is) {
                continue;
            }
            $columns = [];
            foreach ($this->names as $n => $name) {
                $bit = 1 << ($n & 7);
                if ((ord($was[$n >> 3]) & $bit) !== 0 && (ord($is[$n >> 3]) & $bit) === 0) {
                    $columns[] = $name;
                }
            }
            if (count($columns) > 0) {
                $emptied[(int)(unpack('J', $key)[1] ?? 0)] = $columns;
            }
        }
        return $emptied;
    }

    private function width(): int
    {
        return max(1, intdiv(count($this->names) + 7, 8));
    }
}
