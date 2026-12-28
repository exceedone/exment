<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\System;
use Illuminate\Database\Query\Expression;

/**
 * Find the record a value names (the key of a parent or of a row of another table in an import, findKeys of the API,
 * CustomTable::findValue): the text given must be the text of the stored value, on every kind of table.
 *
 * On a table keeping its values as JSON the key is a text and the database compares two texts. On a typed column
 * (`pcol_<suuid>`: a number, a date, a time, an id, yes/no) it would convert the text and find another record, or refuse
 * the query. There, the value is converted first, the record is found by its typed
 * value with the index of the column (a text that is not of the type: among the records whose value the column could not
 * hold, kept in value_original), and its stored text (value_original when the value was saved in another form, else
 * the text of the typed value: "12.5", not "12.50000000") must be the text given (a date given as 2026/01/12 names the
 * record saved with that text, not the one of 2026-01-12). As the database compares two texts,
 * the spaces at the end do not count. A number that is not a text (the JSON of the API) is compared as a number.
 *
 * A reference to one record is named by its id: "1.0" and "01" name what "1" does, as a save stores it (ReferenceId).
 *
 * Every other key (the JSON path, an index column, a text column) is compared as before.
 */
final class KeyLookup
{
    /** the text of a value kept in value_original (MySQL / MariaDB); bound: the path of the column */
    private const STORED_TEXT = 'json_unquote(json_extract(' . PhysicalNaming::VALUE_ORIGINAL . ', ?))';

    /**
     * The physical type of $column when $key is its typed column and is not a text; null: compared as it is.
     */
    public static function typeOf(?CustomColumn $column, string $key): ?string
    {
        if (!str_starts_with($key, PhysicalNaming::STAGING_PREFIX) || is_null($column) || $key !== PhysicalNaming::stagingColumn($column)) {
            return null;
        }
        $type = PhysicalColumnType::of($column);
        return $type !== null && PhysicalQueryRouting::isRoutedType($type) ? $type : null;
    }

    /**
     * `where $key = $value` for a value that names a record.
     *
     * @param mixed $query a query of the table of the column (of its model, or of the database)
     * @param mixed $value
     * @return mixed $query
     */
    public static function where($query, ?CustomColumn $column, string $key, $value)
    {
        $type = static::typeOf($column, $key);
        $id = static::idOf($column, $value);
        if ($type === PhysicalColumnType::UINT && is_string($value) && ReferenceId::of($value) !== null) {
            // by the id, however the text of the record was written
            $query->where($key, '=', static::typed($type, $value) ?? -1);
            return $query;
        }
        if ($id !== null && $type === null) {
            // a record saved before keeps the text it was given
            $query->whereIn($key, [$id, $value]);
            return $query;
        }
        return static::whereSameText($query, $column, $key, $value);
    }

    /**
     * `where $key = $value` for the records whose stored text is the one given, a reference too ("1" is not the one saved as
     * "1.0").
     *
     * @param mixed $query
     * @param mixed $value
     * @return mixed $query
     */
    public static function whereSameText($query, ?CustomColumn $column, string $key, $value)
    {
        $type = static::typeOf($column, $key);
        if ($type === null || is_null($value)) {
            $query->where($key, $value);
            return $query;
        }
        /** @var CustomColumn $column */
        $typed = static::typed($type, $value);
        if ($typed === null) {
            if (is_string($value) && rtrim($value, ' ') !== '' && PhysicalSchemaManager::driverFamily() !== 'sqlsrv') {
                static::whereKept($query, $column, $key, [rtrim($value, ' ')]);
            } else {
                $query->whereRaw('1 = 0');
            }
            return $query;
        }
        if (static::isOtherDateForm($type, $typed, $value) && PhysicalSchemaManager::driverFamily() !== 'sqlsrv') {
            static::whereKept($query, $column, $key, [rtrim($value, ' ')], $typed);
            return $query;
        }
        $query->where($key, '=', static::bind($type, $typed));
        if (is_string($value) && PhysicalSchemaManager::driverFamily() !== 'sqlsrv') {
            $text = rtrim($value, ' ');
            $stored = self::STORED_TEXT;
            $path = '$."' . $column->column_name . '"';
            if (PublicValueRenderer::renderSupported($type, $typed) === $text) {
                $query->whereRaw("($stored is null or $stored = ?)", [$path, $path, $text]);
            } else {
                $query->whereRaw("$stored = ?", [$path, $text]);
            }
        }
        return $query;
    }

    /**
     * `where $key in ($values)`: the rows that may hold one of the values. The caller takes the row of a value by the
     * text of the row (textOf(), or its public value).
     *
     * @param mixed $query a query of the table of the column (of its model, or of the database)
     * @param iterable<mixed> $values
     */
    public static function whereIn($query, ?CustomColumn $column, string $key, iterable $values): void
    {
        $type = static::typeOf($column, $key);
        if ($type === null) {
            $all = [];
            foreach ($values as $value) {
                $all[] = $value;
                if (($id = static::idOf($column, $value)) !== null) {
                    $all[] = $id;
                }
            }
            $query->whereIn($key, $all);
            return;
        }
        /** @var CustomColumn $column */
        $typed = [];
        $texts = [];
        foreach ($values as $value) {
            $one = is_null($value) ? null : static::typed($type, $value);
            if ($one !== null) {
                $typed['v' . $one] = static::bind($type, $one);
            }
            if ($one !== null && (!static::isOtherDateForm($type, $one, $value) || !static::hasDatesNotTyped($column, $key))) {
                continue;
            }
            if (is_string($value) && rtrim($value, ' ') !== '') {
                $texts['v' . rtrim($value, ' ')] = rtrim($value, ' ');
            }
        }
        if (count($texts) === 0 || PhysicalSchemaManager::driverFamily() === 'sqlsrv') {
            $query->whereIn($key, array_values($typed));
            return;
        }
        $query->where(function ($query) use ($key, $typed, $texts, $column) {
            $query->whereIn($key, array_values($typed))->orWhere(function ($query) use ($key, $texts, $column) {
                static::whereKept($query, $column, $key, array_values($texts));
            });
        });
    }

    /**
     * The rows with a number too large for its typed column (NULL there, the text is in value_original), for the check of a
     * unique column. False, and nothing asked: another type of column, or a number the typed column holds.
     *
     * @param mixed $query a query of the table of the column
     * @param array<int, mixed> $forms the number as it will be saved, and as it is given
     */
    public static function whereNumberNotHeld($query, CustomColumn $column, string $key, array $forms): bool
    {
        $type = static::typeOf($column, $key);
        if (!in_array($type, [PhysicalColumnType::BIGINT, PhysicalColumnType::DECIMAL], true) || PhysicalSchemaManager::driverFamily() === 'sqlsrv') {
            return false;
        }
        $first = $forms[0] ?? null;
        if (!is_scalar($first) || is_bool($first) || !is_numeric($first) || static::typed($type, $first) !== null) {
            return false;
        }
        $texts = [rtrim(strval($first), ' ')];
        foreach ($forms as $form) {
            if (is_scalar($form) && rtrim(strval($form), ' ') !== '') {
                $texts[] = rtrim(strval($form), ' ');
            }
        }
        // an integer past the numbers of PHP is saved as the largest one
        if ($type === PhysicalColumnType::BIGINT && preg_match('/^-?\d+$/', $texts[0]) === 1) {
            $texts[] = strval(intval($texts[0]));
        }
        static::whereKept($query, $column, $key, array_unique($texts));
        return true;
    }

    /**
     * The id a text names when it is another form of it ("1.0" for a reference to one record), else null.
     *
     * @param mixed $value
     */
    public static function idOf(?CustomColumn $column, $value): ?string
    {
        if (!is_string($value) || !ReferenceId::takesOne($column)) {
            return null;
        }
        $id = ReferenceId::of($value);
        return $id === $value ? null : $id;
    }

    /**
     * Whether a date is given in another form than the one of the typed column (2026/01/12). A record saved with that
     * text has the date in its typed column; one converted by a release candidate of 8.0 has NULL there. Both keep the text.
     *
     * @param int|string $typed typed() of the value
     * @param mixed $value
     * @phpstan-assert-if-true string $value
     */
    private static function isOtherDateForm(string $type, $typed, $value): bool
    {
        return is_string($value) && in_array($type, [PhysicalColumnType::DATE, PhysicalColumnType::DATETIME], true)
            && PublicValueRenderer::renderSupported($type, $typed) !== rtrim($value, ' ');
    }

    /**
     * Whether a record of the table has a date its typed column does not hold: one converted by a release candidate of
     * 8.0, or a text that is no date. Asked once a request: a list of keys (an import) read every record without a
     * date for each 100 keys, and a record of that kind is not made any more.
     */
    private static function hasDatesNotTyped(CustomColumn $column, string $key): bool
    {
        if (PhysicalSchemaManager::driverFamily() === 'sqlsrv') {
            return false;
        }
        return boolval(System::requestSession('key_lookup_dates_not_typed:' . $key, function () use ($column, $key) {
            return \DB::table(getDBTableName($column->custom_table_cache))->whereNull($key)->whereNotNull(PhysicalNaming::VALUE_ORIGINAL)
                ->whereRaw('json_contains_path(' . PhysicalNaming::VALUE_ORIGINAL . ", 'one', ?) = 1", ['$."' . $column->column_name . '"'])->exists();
        }));
    }

    /**
     * The rows whose value the typed column could not hold (it is NULL) and is kept in value_original as one of the texts.
     *
     * @param mixed $query
     * @param non-empty-array<int, string> $texts
     * @param int|string|null $orTyped also the rows with this value in the typed column
     */
    private static function whereKept($query, CustomColumn $column, string $key, array $texts, $orTyped = null): void
    {
        $marks = implode(', ', array_fill(0, count($texts), '?'));
        $bindings = array_merge(['$."' . $column->column_name . '"'], $texts);
        if ($orTyped === null) {
            $query->whereNull($key);
        } else {
            $query->where(fn ($either) => $either->where($key, '=', $orTyped)->orWhereNull($key));
        }
        $query->whereNotNull(PhysicalNaming::VALUE_ORIGINAL)->whereRaw(self::STORED_TEXT . " in ($marks)", $bindings);
    }

    /**
     * The stored text of a single-valued column of a row read with its typed column and value_original.
     *
     * @param mixed $typedValue the typed column as read
     * @param mixed $original value_original as read
     */
    public static function textOf(CustomColumn $column, string $type, $typedValue, $original): ?string
    {
        $originals = is_string($original) && $original !== '' ? json_decode($original, true) : $original;
        $stored = is_array($originals) ? ($originals[$column->column_name] ?? null) : null;
        if (is_scalar($stored)) {
            return is_string($stored) ? $stored : (string)json_encode($stored);
        }
        return is_scalar($typedValue) && !is_bool($typedValue) ? PublicValueRenderer::renderSupported($type, $typedValue) : null;
    }

    /**
     * @param mixed $value
     * @return int|string|null
     */
    private static function typed(string $type, $value)
    {
        if (is_string($value)) {
            $value = rtrim($value, ' ');
        }
        return is_scalar($value) ? CellConverter::convertAs($type, $value)->typed() : null;
    }

    /**
     * A decimal is written in the SQL as a number: given as a text, the database compares it with the column as floating
     * point numbers, and two numbers of more than 15 digits are equal. CellConverter gives only digits, a sign and a point.
     *
     * @param int|string $typed
     * @return mixed
     */
    private static function bind(string $type, $typed)
    {
        if ($type !== PhysicalColumnType::DECIMAL || preg_match('/^-?\d{1,20}\.\d{1,8}$/D', strval($typed)) !== 1) {
            return $typed;
        }
        // @phpstan-ignore argument.type (only digits, a sign and a point: checked above)
        return new Expression(strval($typed));
    }
}
