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
        $this->namesColumnsOfNow();
        if (!$this->writesValue($values)) {
            return (int)$this->underLocks($this->valueTables(false, $this->sqlIn($values)), fn () => parent::update($values));
        }
        return (int)$this->underLocks($this->valueTables(true, $this->sqlIn($values)), fn () => $this->updateOfValue($values));
    }

    /**
     * @param mixed $id
     * @return int
     */
    public function delete($id = null)
    {
        $this->namesColumnsOfNow();
        return (int)$this->underLocks($this->valueTables(false), fn () => parent::delete($id));
    }

    /**
     * A write under the shared locks of the state of every table whose values it names (ValuePath::underLocks). A process that
     * did not know yet that one of them was converted made the write for the state of before: it is made once more for the
     * state of now. The write of a save is under the lock of the save.
     *
     * @template T
     * @param array<int, string> $tables
     * @param \Closure(): T $write
     * @return T
     */
    private function underLocks(array $tables, \Closure $write)
    {
        if (count($tables) === 0 || $this->ofSave || $this->connection !== \Illuminate\Support\Facades\DB::connection()) {
            return $write();
        }
        for ($try = 0; ; $try++) {
            try {
                return ValuePath::underLocks($tables, $write);
            } catch (\Exceedone\Exment\Exceptions\StorageJustConvertedException $ex) {
                // each time one more table is known as it is now
                if ($try >= count($tables) || !TableStorage::learnNow($ex->dbTableName() ?? strval($tables[0]))) {
                    throw $ex;
                }
            } catch (\Throwable $ex) {
                // a column was added to the table between the look and the write (1412, MySQL and MariaDB): the transaction was
                // only the one of this write, so it can be made again
                if ($try >= 3 || !($ex instanceof \Illuminate\Database\QueryException) || intval($ex->errorInfo[1] ?? 0) !== 1412 || $this->connection->transactionLevel() > 0) {
                    throw $ex;
                }
            }
        }
    }

    /**
     * The value tables a write has to lock: none when it is found by its id and writes no value (the delete of a record).
     *
     * @param bool $writesValue
     * @param string $sql what else is in the statement (the SELECT of an INSERT, an expression)
     * @return array<int, string>
     */
    private function valueTables(bool $writesValue, string $sql = ''): array
    {
        if (!is_string($this->from) || !str_starts_with($this->from, 'exm__')) {
            return $sql === '' ? [] : self::namesIn($sql);
        }
        $own = preg_split('/\s/u', $this->from)[0] ?? $this->from;
        if ($sql === '' && empty($this->joins) && self::areSimple($this->wheres)) {
            return $writesValue ? [$own] : [];
        }
        return array_values(array_unique(array_merge([$own], self::namesIn($this->toSql() . ' ' . $sql))));
    }

    /** @return array<int, string> */
    private static function namesIn(string $sql): array
    {
        return preg_match_all('/\bexm__\w+/u', $sql, $m) > 0 ? array_values(array_unique($m[0])) : [];
    }

    /**
     * Whether conditions name neither a value nor another query.
     *
     * @param array<int, array<string, mixed>> $wheres
     */
    private static function areSimple(array $wheres): bool
    {
        foreach ($wheres as $where) {
            $column = $where['column'] ?? null;
            if (!in_array($where['type'] ?? '', ['Basic', 'In', 'NotIn', 'InRaw', 'NotInRaw', 'Null', 'NotNull', 'between'], true) || !is_string($column)
                || preg_match('/value|' . PhysicalNaming::VIRTUAL_PREFIX . '|' . PhysicalNaming::STAGING_PREFIX . '/u', $column) === 1
                || ($where['value'] ?? null) instanceof \Illuminate\Contracts\Database\Query\Expression) {
                return false;
            }
        }
        return true;
    }

    /**
     * The SQL written in the values of an update.
     *
     * @param array<mixed> $values
     */
    private function sqlIn(array $values): string
    {
        $sql = '';
        foreach ($values as $value) {
            if ($value instanceof \Illuminate\Contracts\Database\Query\Expression) {
                $sql .= ' ' . strval($value->getValue($this->getGrammar()));
            } elseif ($value instanceof \Illuminate\Database\Query\Builder || $value instanceof \Illuminate\Database\Eloquent\Builder) {
                $sql .= ' ' . $value->toSql();
            }
        }
        return trim($sql);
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
        if ($query instanceof \Closure) {
            $query($query = $this->forSubQuery());
        }
        $names = $this->valueTables(true, is_string($query) ? $query : $query->toSql());
        return (int)$this->underLocks($names, function () use ($columns, $query) {
            ValuePath::assertNoValue($this, $columns, 'an insert of a query');
            return parent::insertUsing($columns, $query);
        });
    }

    /**
     * @param array<mixed> $columns
     * @param mixed $query
     * @return int
     */
    public function insertOrIgnoreUsing(array $columns, $query)
    {
        $columns = array_map(fn ($name) => is_string($name) ? PhysicalTextSearch::columnName($name) : $name, $columns);
        if ($query instanceof \Closure) {
            $query($query = $this->forSubQuery());
        }
        $names = $this->valueTables(true, is_string($query) ? $query : $query->toSql());
        return (int)$this->underLocks($names, function () use ($columns, $query) {
            ValuePath::assertNoValue($this, $columns, 'an insert of a query');
            return parent::insertOrIgnoreUsing($columns, $query);
        });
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
        $named = array_merge(array_keys(is_array($first) ? $first : $values), array_values($update ?? []), array_keys($update ?? []));
        return (int)$this->underLocks(in_array('value', $named, true) ? $this->valueTables(true) : [], function () use ($named, $values, $uniqueBy, $update) {
            ValuePath::assertNoValue($this, $named, 'an upsert');
            /** @phpstan-ignore argument.type (the arguments of the caller) */
            return parent::upsert($values, $uniqueBy, $update);
        });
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
        $first = is_array(reset($values)) ? reset($values) : $values;
        $names = count(preg_grep('/(?:^|\.)value$|' . PhysicalNaming::STAGING_PREFIX . '/u', array_map('strval', array_keys($first))) ?: []) > 0 ? [preg_split('/\s/u', $this->from)[0] ?? $this->from] : [];
        return $this->underLocks($names, fn () => $this->insertOfValue($values, $insert));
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
