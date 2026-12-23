<?php

namespace Exceedone\Exment\Database\Query;

use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\PhysicalTextSearch;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Services\Storage\ValuePath;

/**
 * The writes of a query that name a single-valued column by its JSON path (`update(['value->code' => 'A-1'])`), or give
 * the whole `value` as a JSON text, on a table with typed columns: written to the typed columns too, and to the JSON when
 * the table keeps the copy there (ValuePath). Every other write is the one of Laravel.
 *
 * @mixin \Illuminate\Database\Query\Builder
 */
trait WritesValuePaths
{
    /**
     * @param array<mixed> $values
     * @return int
     */
    public function update(array $values)
    {
        if (!$this->writesValue($values)) {
            return parent::update($values);
        }
        return $this->forTheStateOfNow(fn () => $this->updateOfValue($values));
    }

    /**
     * A process that did not know yet that the table was converted makes the write for the state of before, which is refused
     * under the lock. It is made once more, for the state of now.
     *
     * @template T
     * @param \Closure(): T $write
     * @return T
     */
    private function forTheStateOfNow(\Closure $write)
    {
        try {
            return $write();
        } catch (\Exceedone\Exment\Exceptions\StorageJustConvertedException $ex) {
            if (!is_string($this->from) || !TableStorage::learnNow($this->from)) {
                throw $ex;
            }
            return $write();
        }
    }

    /**
     * @param array<mixed> $values
     */
    private function updateOfValue(array $values): int
    {
        $values = self::columnNames($values);
        // a copy: the check may hold an update of the first rows to the rows it looked at
        $target = clone $this;
        $split = ValuePath::update($target, $values);
        if ($split === null) {
            return parent::update($values);
        }
        return (int)ValuePath::write($split[0], fn () => parent::update($values), fn () => $target->updateAsItIs($split[1]), $split[2]);
    }

    /**
     * @param array<mixed> $values
     */
    private function updateAsItIs(array $values): int
    {
        return parent::update($values);
    }

    /** @var bool the query of the UPDATE of a save (CustomValue::setKeysForSaveQuery) */
    public $ofSave = false;

    /**
     * @param array<mixed> $columns
     * @param mixed $query
     * @return int
     */
    public function insertUsing(array $columns, $query)
    {
        $columns = array_map(fn ($name) => is_string($name) ? PhysicalTextSearch::columnName($name) : $name, $columns);
        ValuePath::assertNoValue($this, $columns, 'an insert of a query');
        return parent::insertUsing($columns, $query);
    }

    /**
     * @param array<mixed> $columns
     * @param mixed $query
     * @return int
     */
    public function insertOrIgnoreUsing(array $columns, $query)
    {
        $columns = array_map(fn ($name) => is_string($name) ? PhysicalTextSearch::columnName($name) : $name, $columns);
        ValuePath::assertNoValue($this, $columns, 'an insert of a query');
        return parent::insertOrIgnoreUsing($columns, $query);
    }

    /**
     * @param array<mixed> $values
     * @return bool
     */
    public function insert(array $values)
    {
        return (bool)$this->insertSplit($values, fn (array $rows) => parent::insert($rows));
    }

    /**
     * @param array<mixed> $values
     * @return int
     */
    public function insertOrIgnore(array $values)
    {
        return (int)$this->insertSplit($values, fn (array $rows) => parent::insertOrIgnore($rows));
    }

    /**
     * @param array<mixed> $values
     * @param string|null $sequence
     * @return int
     */
    public function insertGetId(array $values, $sequence = null)
    {
        return $this->insertSplit($values, fn (array $row) => parent::insertGetId($row, $sequence));
    }

    /**
     * An upsert decides row by row whether it writes a new row or changes one, so a whole `value` in it cannot be split
     * without the risk to empty a column: refused on a table with typed columns.
     *
     * @param array<mixed> $values
     * @param array<int, string>|string $uniqueBy
     * @param array<mixed>|null $update
     * @return int
     */
    public function upsert(array $values, array|string $uniqueBy, ?array $update = null)
    {
        $values = is_array(reset($values)) ? array_map(fn ($row) => self::columnNames((array)$row), $values) : self::columnNames($values);
        $uniqueBy = array_map(fn ($name) => PhysicalTextSearch::columnName(strval($name)), (array)$uniqueBy);
        $update = $update === null ? null : self::columnNames(array_map(fn ($name) => is_string($name) && str_contains($name, PhysicalNaming::STAGING_PREFIX) ? PhysicalTextSearch::columnName($name) : $name, $update));
        $first = reset($values);
        ValuePath::assertNoValue($this, array_merge(array_keys(is_array($first) ? $first : $values), array_values($update ?? []), array_keys($update ?? [])), 'an upsert');
        /** @phpstan-ignore argument.type (the arguments of the caller) */
        return parent::upsert($values, $uniqueBy, $update);
    }

    /**
     * @param array<mixed> $values one row, or a list of rows
     * @param \Closure $insert
     * @return mixed
     */
    private function insertSplit(array $values, \Closure $insert)
    {
        if (!is_string($this->from) || !str_starts_with($this->from, 'exm__')) {
            return $insert($values);
        }
        return $this->forTheStateOfNow(fn () => $this->insertOfValue($values, $insert));
    }

    /**
     * @param array<mixed> $values
     * @param \Closure $insert
     * @return mixed
     */
    private function insertOfValue(array $values, \Closure $insert)
    {
        $list = is_array(reset($values));
        /** @var array<int, array<string, mixed>> $rows */
        $rows = array_map(fn ($row) => self::columnNames($row), $list ? $values : [$values]);
        $values = $list ? $rows : $rows[0];
        $split = ValuePath::insert($this, $rows);
        if ($split === null) {
            return $insert($values);
        }
        return ValuePath::write($split[0], fn () => $insert($values), fn () => $insert($list ? $split[1] : $split[1][0]));
    }

    /**
     * The names a write gives: the key of a text column (getQueryKey()) may have a COLLATE for its comparison, which is no
     * part of the name (PhysicalTextSearch::binary()).
     *
     * @param array<mixed> $values
     * @return array<mixed>
     * @throws \Exceedone\Exment\Exceptions\StorageConversionException one column named twice with two values
     */
    private static function columnNames(array $values): array
    {
        $names = [];
        foreach ($values as $key => $value) {
            $name = is_string($key) ? PhysicalTextSearch::columnName($key) : $key;
            if ($name === $key) {
                continue;
            }
            if (array_key_exists($name, $values) && $values[$name] !== $value) {
                throw new \Exceedone\Exment\Exceptions\StorageConversionException("write refused: two values for $name in one write", ['column' => $name]);
            }
            $names[$key] = $name;
        }
        if (count($names) === 0) {
            return $values;
        }
        $out = [];
        foreach ($values as $key => $value) {
            $out[$names[$key] ?? $key] = $value;
        }
        return $out;
    }

    /**
     * Whether an update names `value` or a typed column (every update comes here: only the names are looked at).
     *
     * @param array<mixed> $values
     */
    private function writesValue(array $values): bool
    {
        if (array_key_exists('value', $values)) {
            return true;
        }
        foreach ($values as $key => $value) {
            if (is_string($key) && (str_contains($key, 'value->') || str_ends_with($key, '.value') || str_contains($key, PhysicalNaming::STAGING_PREFIX))) {
                return true;
            }
        }
        return false;
    }
}
