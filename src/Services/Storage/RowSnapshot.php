<?php

namespace Exceedone\Exment\Services\Storage;

/**
 * The rows of a table in few bytes: the id, whether the row is deleted, which columns hold a value (one bit each) and a
 * hash of the values. Taken before and after a long step it says which rows were changed, added and deleted, and which had
 * a value before and have none now. Not why, and not what the values were. The rows are added in the order of their ids.
 */
class RowSnapshot
{
    /** The bytes of the id, and of the hash. */
    private const WORD = 8;

    private string $rows = '';

    /**
     * @param array<int, string> $names the columns looked at for a value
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
     * @param string $json the same as JSON, its keys in one order
     */
    public function add(int $id, array $values, string $json, bool $deleted): void
    {
        $bits = array_fill(0, $this->width(), 0);
        foreach ($this->names as $i => $name) {
            $value = $values[$name] ?? null;
            if ($value !== null && $value !== '' && $value !== []) {
                $bits[$i >> 3] |= 1 << ($i & 7);
            }
        }
        $this->rows .= pack('J', $id) . ($deleted ? '1' : '0') . pack('C*', ...$bits) . substr(hash('sha256', $json, true), 0, self::WORD);
    }

    /**
     * What is different in $after.
     *
     * @return array{changed: array<int, int>, added: array<int, int>, deleted: array<int, int>, emptied: array<int, array<int, string>>}
     *   ids; changed: other values, or not deleted any more; deleted: gone, or marked as deleted; emptied: id => the
     *   columns that held a value and hold none (these rows are not in changed)
     */
    public function compare(self $after): array
    {
        $result = ['changed' => [], 'added' => [], 'deleted' => [], 'emptied' => []];
        $size = 2 * self::WORD + 1 + $this->width();
        $i = 0;
        $j = 0;
        while ($i < strlen($this->rows) || $j < strlen($after->rows)) {
            $was = substr($this->rows, $i, $size);
            $is = substr($after->rows, $j, $size);
            if ($was === $is) {
                $i += $size;
                $j += $size;
                continue;
            }
            // big endian: the order of the bytes is the order of the ids
            $order = $was === '' ? 1 : ($is === '' ? -1 : strcmp(substr($was, 0, self::WORD), substr($is, 0, self::WORD)));
            if ($order < 0) {
                $result['deleted'][] = self::id($was);
                $i += $size;
                continue;
            }
            if ($order > 0) {
                $result['added'][] = self::id($is);
                $j += $size;
                continue;
            }
            $emptied = $this->emptied($was, $is);
            if (count($emptied) > 0) {
                $result['emptied'][self::id($was)] = $emptied;
            } elseif ($was[self::WORD] < $is[self::WORD]) {
                $result['deleted'][] = self::id($was);
            } else {
                $result['changed'][] = self::id($was);
            }
            $i += $size;
            $j += $size;
        }
        return $result;
    }

    /**
     * @return array<int, string>
     */
    private function emptied(string $was, string $is): array
    {
        $columns = [];
        foreach ($this->names as $n => $name) {
            $byte = self::WORD + 1 + ($n >> 3);
            $bit = 1 << ($n & 7);
            if ((ord($was[$byte]) & $bit) !== 0 && (ord($is[$byte]) & $bit) === 0) {
                $columns[] = $name;
            }
        }
        return $columns;
    }

    private static function id(string $row): int
    {
        return (int)(unpack('J', substr($row, 0, self::WORD))[1] ?? 0);
    }

    private function width(): int
    {
        return max(1, intdiv(count($this->names) + 7, 8));
    }
}
