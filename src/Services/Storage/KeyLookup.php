<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Model\CustomColumn;
use Illuminate\Database\Query\Expression;

/**
 * Find the record a value names (the key of a parent or of a row of another table in an import, findKeys of the API,
 * CustomTable::findValue): the text given must be the text of the stored value, on every kind of table.
 *
 * On a table keeping its values as JSON the key is a text and the database compares two texts. On a typed column
 * (`pcol_<suuid>`: a number, a date, a time, an id, yes/no) it would convert the text and find another record, or refuse
 * the query. There, the value is converted first (no value of the type: no record), the record is found by its typed
 * value with the index of the column, and its stored text (value_original when the value was saved in another form, else
 * the text of the typed value: "12.5", not "12.50000000") must be the text given. As the database compares two texts,
 * the spaces at the end do not count. A number that is not a text (the JSON of the API) is compared as a number.
 *
 * Every other key (the JSON path, an index column, a text column) is compared as before.
 */
final class KeyLookup
{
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
        if ($type === null || is_null($value)) {
            $query->where($key, $value);
            return $query;
        }
        $typed = static::typed($type, $value);
        if ($typed === null) {
            $query->whereRaw('1 = 0');
            return $query;
        }
        $query->where($key, '=', static::bind($type, $typed));
        if (is_string($value) && PhysicalSchemaManager::driverFamily() !== 'sqlsrv') {
            /** @var CustomColumn $column */
            $text = rtrim($value, ' ');
            $stored = 'json_unquote(json_extract(' . PhysicalNaming::VALUE_ORIGINAL . ', ?))';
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
            $query->whereIn($key, $values);
            return;
        }
        $typed = [];
        foreach ($values as $value) {
            $one = is_null($value) ? null : static::typed($type, $value);
            if ($one !== null) {
                $typed['v' . $one] = static::bind($type, $one);
            }
        }
        $query->whereIn($key, array_values($typed));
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
