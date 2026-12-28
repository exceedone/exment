<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\SchemaColumns;
use Illuminate\Contracts\Database\Query\Expression as ExpressionContract;
use Illuminate\Database\Query\Expression;

/**
 * A value compared with a typed column (`pcol_<suuid>`: a number, a date, a time, an id, yes/no) as a value of the
 * type of the column.
 *
 * On a table keeping its values as JSON a text is compared with a text: "10A" is not "10". Against a typed column the
 * database converts the text itself: it reads the digits it starts with ("10A" is 10, "abc" is 0, "1,000" is 1), and
 * refuses the query for a text that is no date (error 1525). So the value is converted here, before the query, and a
 * value the type cannot hold matches nothing.
 *
 * The query builder of Exment asks this class for every condition on a typed column (Query\ComparesTypedColumns), so
 * the callers write `where($key, $value)` as for a JSON table. SQL written by hand (whereRaw, selectRaw) is not seen by
 * the builder: there, use equalTo() / bind().
 *
 * What a value is:
 *  - a number: without the commas between the digits and the spaces around, as a save takes it; "007" is 7 and "12.50"
 *    is 12.5 (the value counts, not the text); "10A", "+5", "１２" and "1 000" are none (a save refuses them);
 *  - a decimal is never rounded to the places of the column: 12.345 is not in a column of 2 places;
 *  - a date: Y-m-d or Y/m/d, with or without a time; a day that does not exist, or a text after it, is none;
 *    In < <= > >= the beginning of one ("2026-12", "12:3") is before every value that begins so;
 *  - an id: digits only; "1,2" is a list of ids, not 12;
 *  - yes/no: 1 and 0.
 * Text columns are not touched.
 */
final class TypedComparison
{
    /** the condition as it is, with the operator and the value given back */
    public const COMPARE = 'compare';
    /** no row */
    public const NONE = 'none';
    /** every row with a value */
    public const FILLED = 'filled';
    /** a text search on the text of the column (textExpression): reads every row */
    public const TEXT = 'text';
    /** one of the ranges: the values whose text begins with a word, found with the index of the column */
    public const RANGES = 'ranges';

    /** fraction digits written in the SQL for a decimal bound */
    private const MAX_FRACTION = 30;

    private const LIKES = ['like', 'not like', 'like binary', 'not like binary', 'rlike', 'not rlike', 'regexp', 'not regexp'];

    /**
     * The physical type of the typed column a key names, or null when the key is anything else (the JSON path, an index
     * column, a text column, a system column): `pcol_x`, `table.pcol_x`, or the same quoted by the grammar in an
     * expression (`t`.`pcol_x`), not a function around it.
     *
     * @param mixed $key
     */
    public static function typeOf($key): ?string
    {
        $column = self::columnOf($key);
        $type = $column === null ? null : PhysicalColumnType::of($column);
        return $type !== null && PhysicalQueryRouting::isRoutedType($type) ? $type : null;
    }

    /**
     * The column whose typed column a key names (typeOf), or null.
     *
     * @param mixed $key
     */
    private static function columnOf($key): ?CustomColumn
    {
        if ($key instanceof ExpressionContract) {
            $key = $key->getValue(\DB::connection()->getQueryGrammar());
        }
        // this runs for every condition of every query: a plain search in the text first
        if (!is_string($key) || !str_contains($key, PhysicalNaming::STAGING_PREFIX)) {
            return null;
        }
        if (preg_match('/^(?:[^()>]*\.)?[`"\[]?' . PhysicalNaming::STAGING_PREFIX . '([0-9a-z]{1,40})[`"\]]?$/', $key, $m) !== 1) {
            return null;
        }
        // the cache of the columns of this request, made again when a column is saved
        $column = CustomColumn::firstRecordCacheBy(['suuid'], [$m[1]]);
        return $column instanceof CustomColumn ? $column : null;
    }

    /**
     * The ranges of a condition (RANGES) that can have a row: the ones between the smallest and the largest value of the
     * column, read from the two ends of its index. The database counts an empty range as one row, and many of them (12,
     * 120 to 129, ... 18 digits, for each number column a word is searched in) made it read the table in the order of
     * the list instead of the indexes.
     *
     * @param mixed $key the key of the condition
     * @param array<int, array{0: string, 1: mixed, 2: string, 3: mixed}> $ranges
     * @return array<int, array{0: string, 1: mixed, 2: string, 3: mixed}>
     */
    public static function withRows(\Illuminate\Database\ConnectionInterface $connection, $key, array $ranges): array
    {
        $column = count($ranges) > 1 ? self::columnOf($key) : null;
        $table = $column === null ? null : $column->custom_table_cache;
        if ($column === null || !($table instanceof CustomTable)) {
            return $ranges;
        }
        $db = getDBTableName($table);
        $name = PhysicalNaming::stagingColumn($column);
        if (!SchemaColumns::leadsIndex($db, $name)) {
            return $ranges;
        }
        $grammar = \DB::connection()->getQueryGrammar();
        $ends = (array)$connection->selectOne('select min(' . $grammar->wrap($name) . ') as lo, max(' . $grammar->wrap($name) . ') as hi from ' . $grammar->wrapTable($db));
        [$min, $max] = [$ends['lo'] ?? null, $ends['hi'] ?? null];
        if ($min === null || $max === null) {
            return [];
        }
        return array_values(array_filter($ranges, function (array $range) use ($min, $max): bool {
            return self::order(self::plain($range[1]), strval($max)) <= 0 && self::order(self::plain($range[3]), strval($min)) >= 0;
        }));
    }

    /** @param mixed $bound a bound of a range, as it is given to a query (bind) */
    private static function plain($bound): string
    {
        return strval($bound instanceof ExpressionContract ? $bound->getValue(\DB::connection()->getQueryGrammar()) : $bound);
    }

    /** The order of two numbers in plain digits, digit by digit: a float does not keep 18 digits. */
    private static function order(string $a, string $b): int
    {
        $sign = fn (string $number): int => trim($number, '-0.') === '' ? 0 : ($number[0] === '-' ? -1 : 1);
        if ($sign($a) !== $sign($b)) {
            return $sign($a) <=> $sign($b);
        }
        $digits = function (string $number): string {
            [$int, $fraction] = explode('.', ltrim($number, '-') . '.');
            return str_pad($int, 25, '0', STR_PAD_LEFT) . str_pad($fraction, self::MAX_FRACTION, '0');
        };
        return $sign($a) * strcmp($digits($a), $digits($b));
    }

    /**
     * The condition to use for `<column of $type> $operator $value`.
     *
     * @param mixed $value not null
     * @return array{0: string, 1?: string, 2?: mixed} [COMPARE, operator, value], [TEXT, operator, value], [RANGES, '',
     *     list of [operator, value, operator, value]], [NONE] or [FILLED]
     */
    public static function condition(string $type, string $operator, $value): array
    {
        $name = strtolower($operator);
        if ($value instanceof \DateTimeInterface) {
            if (!in_array($type, [PhysicalColumnType::DATE, PhysicalColumnType::DATETIME], true)) {
                return [self::COMPARE, $operator, $value];
            }
            $value = $value->format('Y-m-d H:i:s');
        }
        if (!is_scalar($value)) {
            return [self::COMPARE, $operator, $value];
        }
        if (in_array($name, self::LIKES, true)) {
            return self::like($type, $operator, $name, (string)$value);
        }
        switch ($name) {
            case '=':
            case '<=>':
                $typed = self::equalTo($type, $value);
                return $typed === null ? [self::NONE] : [self::COMPARE, $operator, self::bind($type, $typed)];
            case '<>':
            case '!=':
                $typed = self::equalTo($type, $value);
                return $typed === null ? [self::FILLED] : [self::COMPARE, $operator, self::bind($type, $typed)];
            case '<':
            case '<=':
            case '>':
            case '>=':
                return self::range($type, $name, $value);
        }
        return [self::COMPARE, $operator, $value];
    }

    /**
     * The value as the typed value equal to it, or null when no value of the type is equal to it.
     *
     * @param mixed $value
     * @return int|string|null
     */
    public static function equalTo(string $type, $value)
    {
        if (!is_scalar($value)) {
            return null;
        }
        switch ($type) {
            case PhysicalColumnType::BIGINT:
            case PhysicalColumnType::UINT:
                if (is_int($value)) {
                    return $value;
                }
                if (self::isListOfIds($type, $value)) {
                    return null;
                }
                $typed = self::typed($type, self::numberText($value));
                // an id is no amount: "01" is not the record 1, as the text of a JSON table (the spaces at the end do not count)
                return $type === PhysicalColumnType::UINT && is_string($value) && strval($typed) !== rtrim($value, ' ') ? null : $typed;
            case PhysicalColumnType::DECIMAL:
                if (is_float($value)) {
                    // a float is not exact (0.1 + 0.2): to the digits the column holds
                    return self::typed($type, self::numberText($value));
                }
                $parts = self::numberParts(self::numberText($value));
                if ($parts === null || $parts[0] === '+' || strlen($parts[1]) > CellConverter::DECIMAL_INTEGER_DIGITS
                    || strlen(rtrim($parts[2], '0')) > CellConverter::DECIMAL_FRACTION_DIGITS) {
                    return null;
                }
                return self::typed($type, $parts[0] . ($parts[1] === '' ? '0' : $parts[1]) . '.' . str_pad(rtrim($parts[2], '0'), 1, '0'));
            case PhysicalColumnType::TINYINT:
                return self::typed($type, is_float($value) ? strval($value) : $value);
            case PhysicalColumnType::DATE:
            case PhysicalColumnType::DATETIME:
            case PhysicalColumnType::TIME:
                $bound = self::timeBound($type, strval($value));
                return $bound !== null && $bound[1] ? $bound[0] : null;
        }
        return null;
    }

    /**
     * The values as typed values; the ones that do not fit are left out. A null is kept for "not in" only (no row, as SQL
     * answers): in an "in" it finds nothing, and MySQL finds no row at all for a list of times with a null.
     *
     * @param iterable<mixed> $values
     * @return array<int, mixed> to give to a query (bind)
     */
    public static function list(string $type, iterable $values, bool $not = false): array
    {
        $typed = [];
        foreach ($values as $value) {
            if (is_null($value) && !$not) {
                continue;
            }
            if (is_int($value) && ($type === PhysicalColumnType::UINT || $type === PhysicalColumnType::BIGINT)) {
                $typed[] = $value;
                continue;
            }
            $condition = is_null($value) ? [self::COMPARE, '=', null] : self::condition($type, '=', $value);
            if ($condition[0] === self::COMPARE) {
                $typed[] = $condition[2] ?? null;
            }
        }
        return $typed;
    }

    /**
     * A typed value (equalTo) as a query takes it. A decimal is written in the SQL as a number: given as a text, the
     * database compares it with the column as floating point numbers, and two numbers of more than 15 digits are equal.
     *
     * @param int|string $typed
     * @return mixed
     */
    public static function bind(string $type, $typed)
    {
        if ($type !== PhysicalColumnType::DECIMAL) {
            return $typed;
        }
        $typed = strval($typed);
        // only digits, a sign and a point ever get here
        if (preg_match('/^-?\d{1,65}(?:\.\d{1,30})?$/', $typed) !== 1) {
            throw new \InvalidArgumentException('not a decimal: ' . $typed);
        }
        // @phpstan-ignore argument.type (only digits, a sign and a point: checked above)
        return new Expression($typed);
    }

    /**
     * A value read from a typed column as the text a JSON table gives ("12.5", "1").
     *
     * @param mixed $value
     */
    public static function text(string $type, $value): ?string
    {
        if (is_null($value) || (!is_scalar($value) && !($value instanceof \DateTimeInterface))) {
            return null;
        }
        return PublicValueRenderer::renderSupported($type, is_bool($value) ? (int)$value : $value);
    }

    /**
     * The SQL giving the text a JSON table holds, for a text search: a decimal without the zeros at its end. Null: the
     * column itself (the database gives the same text).
     *
     * @param string $wrapped the column, quoted
     */
    public static function textExpression(string $type, string $wrapped): ?string
    {
        if ($type !== PhysicalColumnType::DECIMAL) {
            return null;
        }
        if (PhysicalSchemaManager::driverFamily() === 'sqlsrv') {
            // no TRIM(TRAILING ...) before SQL Server 2022: the zeros, then the point, as spaces at the end for RTRIM
            $zeros = "replace(rtrim(replace(convert(varchar(40), {$wrapped}), '0', ' ')), ' ', '0')";
            return "replace(rtrim(replace({$zeros}, '.', ' ')), ' ', '.')";
        }
        return "trim(trailing '.' from trim(trailing '0' from cast({$wrapped} as char)))";
    }

    // ------------------------------------------------------------------ internals

    /**
     * @return array{0: string, 1?: string, 2?: mixed}
     */
    private static function like(string $type, string $operator, string $name, string $pattern): array
    {
        if ($name !== 'like' && $name !== 'not like') {
            return [self::TEXT, $operator, $pattern];
        }
        $not = $name === 'not like';
        // the characters the pattern looks for as they are, without the wildcards; "\%" is a "%", which no value has
        $literal = str_replace(['%', '_'], '', $pattern);
        if (strspn($literal, self::characters($type)) !== strlen($literal)) {
            return [$not ? self::FILLED : self::NONE];
        }
        $word = rtrim($pattern, '%');
        if ($word === '' && $pattern !== '') {
            return [$not ? self::NONE : self::FILLED];
        }
        if (strpbrk($word, '%_') !== false) {
            return [self::TEXT, $operator, $pattern];
        }
        if ($word === $pattern) {
            // no wildcard: the text of one value
            $typed = self::equalTo($type, $pattern);
            if ($typed === null || self::text($type, $typed) !== $pattern) {
                return [$not ? self::FILLED : self::NONE];
            }
            return [self::COMPARE, $not ? '<>' : '=', self::bind($type, $typed)];
        }
        // the values whose text begins with the word
        $ranges = self::beginning($type, $word);
        if (count($ranges) === 0) {
            return [$not ? self::FILLED : self::NONE];
        }
        return $not ? [self::TEXT, $operator, $pattern] : [self::RANGES, '', $ranges];
    }

    /** The characters the text of a value of the type can have. */
    private static function characters(string $type): string
    {
        switch ($type) {
            case PhysicalColumnType::DECIMAL:
                return '0123456789-.';
            case PhysicalColumnType::DATETIME:
                return '0123456789-: ';
            case PhysicalColumnType::TIME:
                return '0123456789:';
            case PhysicalColumnType::TINYINT:
                return '01';
            case PhysicalColumnType::UINT:
                return '0123456789';
        }
        return '0123456789-';
    }

    /**
     * The ranges of the values whose text begins with $word: "12" is 12, 120 to 129, 1200 to 1299, ... for an integer.
     *
     * @return array<int, array{0: string, 1: mixed, 2: string, 3: mixed}>
     */
    private static function beginning(string $type, string $word): array
    {
        switch ($type) {
            case PhysicalColumnType::DATE:
                $days = self::daysBeginning($word);
                return $days === null ? [] : [['>=', $days[0], '<=', $days[1]]];
            case PhysicalColumnType::TIME:
                $times = self::timesBeginning($word);
                return $times === null ? [] : [['>=', $times[0], '<=', $times[1]]];
            case PhysicalColumnType::DATETIME:
                $days = self::daysBeginning(substr($word, 0, 10));
                $rest = substr($word, 10);
                $times = $rest === '' ? ['00:00:00', '23:59:59'] : ($rest[0] === ' ' ? self::timesBeginning(substr($rest, 1)) : null);
                return $days === null || $times === null ? [] : [['>=', $days[0] . ' ' . $times[0], '<=', $days[1] . ' ' . $times[1]]];
            case PhysicalColumnType::TINYINT:
                return $word === '0' || $word === '1' ? [['>=', (int)$word, '<=', (int)$word]] : [];
            case PhysicalColumnType::DECIMAL:
                return self::decimalsBeginning($word);
        }

        if ($word === '-') {
            return [['>=', -(int)str_repeat('9', CellConverter::BIGINT_MAX_DIGITS), '<', 0]];
        }
        if (preg_match('/^(-?)(0|[1-9]\d*)$/D', $word, $m) !== 1 || $word === '-0') {
            return [];
        }
        if ($m[2] === '0') {
            return [['>=', 0, '<=', 0]];
        }
        $digits = $type === PhysicalColumnType::UINT ? strlen((string)CellConverter::UINT_MAX) : CellConverter::BIGINT_MAX_DIGITS;
        $ranges = [];
        for ($more = 0; strlen($m[2]) + $more <= $digits; $more++) {
            $low = (int)($m[2] . str_repeat('0', $more));
            $high = (int)($m[2] . str_repeat('9', $more));
            $ranges[] = $m[1] === '-' ? ['>=', -$high, '<=', -$low] : ['>=', $low, '<=', $high];
        }
        return $ranges;
    }

    /**
     * beginning() of a decimal, whose text has no zeros at its end ("12.5", "12", "0.05").
     *
     * @return array<int, array{0: string, 1: mixed, 2: string, 3: mixed}>
     */
    private static function decimalsBeginning(string $word): array
    {
        $most = str_repeat('9', CellConverter::DECIMAL_INTEGER_DIGITS) . '.' . str_repeat('9', CellConverter::DECIMAL_FRACTION_DIGITS);
        $range = function (bool $negative, string $lowOperator, string $low, string $highOperator, string $high): array {
            $type = PhysicalColumnType::DECIMAL;
            return $negative
                ? [$highOperator === '<' ? '>' : '>=', self::bind($type, '-' . $high), $lowOperator === '>' ? '<' : '<=', self::bind($type, '-' . $low)]
                : [$lowOperator, self::bind($type, $low), $highOperator, self::bind($type, $high)];
        };
        if ($word === '-') {
            return [$range(true, '>', '0.0', '<=', $most)];
        }
        if (preg_match('/^(-?)(0|[1-9]\d*)(?:(\.)(\d*))?$/D', $word, $m) !== 1 || strlen($m[2]) > CellConverter::DECIMAL_INTEGER_DIGITS) {
            return [];
        }
        $negative = $m[1] === '-';
        $int = $m[2];
        if (isset($m[3])) {
            $fraction = $m[4] ?? '';
            if (strlen($fraction) > CellConverter::DECIMAL_FRACTION_DIGITS) {
                return [];
            }
            // from "12.5" up to the last value that begins so: 12.59999999. "12." begins 12.5, not 12. "12.50" also finds
            // 12.5: a value stored with that text (by a plugin, an old import) is shown so
            $after = $fraction === '' || ($negative && trim($int . $fraction, '0') === '');
            $last = str_pad($fraction, CellConverter::DECIMAL_FRACTION_DIGITS, '9');
            if ($after && $fraction !== '' && $last === $fraction) {
                return [];
            }
            return [$range($negative, $after ? '>' : '>=', $int . '.' . ($fraction === '' ? '0' : $fraction), '<=', $int . '.' . $last)];
        }
        $nines = str_repeat('9', CellConverter::DECIMAL_FRACTION_DIGITS);
        if ($int === '0') {
            // "-0" begins -0.5, not 0
            return [$range($negative, $negative ? '>' : '>=', '0.0', '<=', '0.' . $nines)];
        }
        $ranges = [];
        for ($more = 0; strlen($int) + $more <= CellConverter::DECIMAL_INTEGER_DIGITS; $more++) {
            $ranges[] = $range($negative, '>=', $int . str_repeat('0', $more) . '.0', '<=', $int . str_repeat('9', $more) . '.' . $nines);
        }
        return $ranges;
    }

    /**
     * The first and the last day whose text (Y-m-d) begins with $word, or null when there is none.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function daysBeginning(string $word): ?array
    {
        if (preg_match('/^(\d{1,4})(?:(?<=\d{4})-(\d{0,2})(?:(?<=\d{2})-(\d{0,2}))?)?$/D', $word, $m) !== 1) {
            return null;
        }
        $years = [max(1000, (int)str_pad($m[1], 4, '0')), (int)str_pad($m[1], 4, '9')];
        $months = self::partsBeginning($m[2] ?? '', 1, 12);
        if ($years[1] < 1000 || $months === null) {
            return null;
        }
        $lastDay = (int)date('t', (int)mktime(0, 0, 0, $months[1], 1, $years[1]));
        $days = self::partsBeginning($m[3] ?? '', 1, $lastDay);
        return $days === null ? null : [sprintf('%04d-%02d-%02d', $years[0], $months[0], $days[0]), sprintf('%04d-%02d-%02d', $years[1], $months[1], $days[1])];
    }

    /**
     * The first and the last time whose text (H:i:s) begins with $word, or null when there is none.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function timesBeginning(string $word): ?array
    {
        if (preg_match('/^(\d{0,2})(?:(?<=\d{2}):(\d{0,2})(?:(?<=\d{2}):(\d{0,2}))?)?$/D', $word, $m) !== 1) {
            return null;
        }
        $first = [];
        $last = [];
        foreach ([[$m[1], 23], [$m[2] ?? '', 59], [$m[3] ?? '', 59]] as [$part, $max]) {
            $parts = self::partsBeginning($part, 0, $max);
            if ($parts === null) {
                return null;
            }
            $first[] = sprintf('%02d', $parts[0]);
            $last[] = sprintf('%02d', $parts[1]);
        }
        return [implode(':', $first), implode(':', $last)];
    }

    /**
     * The first and the last number of two digits from $min to $max that begins with $part.
     *
     * @return array{0: int, 1: int}|null
     */
    private static function partsBeginning(string $part, int $min, int $max): ?array
    {
        $low = max($min, (int)str_pad($part, 2, '0'));
        $high = min($max, (int)str_pad($part, 2, '9'));
        return $low > $high ? null : [$low, $high];
    }

    /**
     * A bound at its place in the order of the column, also when no value of the type is equal to it: 10.5 for an
     * integer, a time for a date, 2026-02-31.
     *
     * @param bool|float|int|string $value
     * @return array{0: string, 1?: string, 2?: mixed}
     */
    private static function range(string $type, string $operator, $value): array
    {
        if (in_array($type, [PhysicalColumnType::DATE, PhysicalColumnType::DATETIME, PhysicalColumnType::TIME], true)) {
            // the beginning of a date or a time ("2026-12", "2026-12-22 1", "12:3") has its place in the order too, as in the
            // order of the texts: before the first value that begins so
            $first = self::firstBeginning($type, trim(strval($value)));
            if ($first !== null) {
                return [self::COMPARE, $operator[0] === '<' ? '<' : '>=', $first];
            }
            $bound = self::timeBound($type, strval($value));
            return $bound === null ? [self::NONE] : [self::COMPARE, $bound[1] ? $operator : self::afterFloor($operator), $bound[0]];
        }

        $parts = self::isListOfIds($type, $value) ? null : self::numberParts(self::numberText($value));
        if ($parts === null) {
            return [self::NONE];
        }
        [$sign, $int, $fraction] = $parts;
        $negative = $sign === '-';
        $decimal = $type === PhysicalColumnType::DECIMAL;
        if (strlen($int) > ($decimal ? CellConverter::DECIMAL_INTEGER_DIGITS : CellConverter::BIGINT_MAX_DIGITS)) {
            // larger (or smaller) than every value of the column
            return ($operator[0] === '<') !== $negative ? [self::FILLED] : [self::NONE];
        }
        $int = $int === '' ? '0' : $int;
        $fraction = rtrim($fraction, '0');
        if ($decimal) {
            $number = ($negative ? '-' : '') . $int . '.' . str_pad(substr($fraction, 0, self::MAX_FRACTION), 1, '0');
            return [self::COMPARE, $operator, self::bind($type, $number)];
        }
        $floor = $negative ? -(int)$int : (int)$int;
        if ($fraction === '') {
            return [self::COMPARE, $operator, $floor];
        }
        return [self::COMPARE, self::afterFloor($operator), $negative ? $floor - 1 : $floor];
    }

    /** The first date or time whose text begins with $word and is longer, or null. */
    private static function firstBeginning(string $type, string $word): ?string
    {
        $length = [PhysicalColumnType::DATE => 10, PhysicalColumnType::DATETIME => 19, PhysicalColumnType::TIME => 8][$type] ?? 0;
        if ($word === '' || strlen($word) >= $length) {
            return null;
        }
        $first = self::beginning($type, $word)[0][1] ?? null;
        return $first === null ? null : strval($first);
    }

    /** The operator to use with the value just below a bound that is not a value of the type. */
    private static function afterFloor(string $operator): string
    {
        return $operator[0] === '<' ? '<=' : '>';
    }

    /**
     * @param mixed $value
     * @return int|string|null
     */
    private static function typed(string $type, $value)
    {
        if (is_null($value)) {
            return null;
        }
        $typed = CellConverter::convertAs($type, $value)->typed();
        return is_int($typed) || is_string($typed) ? $typed : null;
    }

    /**
     * Whether a value for a column of ids (a row of another table, a user, an organization) has a comma: "1,2" is a list
     * of two ids, not the id 12.
     *
     * @param mixed $value
     */
    private static function isListOfIds(string $type, $value): bool
    {
        return $type === PhysicalColumnType::UINT && is_string($value) && str_contains($value, ',');
    }

    /** @param bool|float|int|string $value */
    private static function numberText($value): string
    {
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_float($value)) {
            if (!is_finite($value)) {
                return '';
            }
            return floor($value) === $value && abs($value) < 1e15 ? strval((int)$value) : (string)json_encode($value);
        }
        // as a save takes a number: rmcomma(), and the spaces around do not count
        return is_int($value) ? strval($value) : trim(str_replace(',', '', $value));
    }

    /**
     * [sign, integer digits without the zeros in front, fraction digits], or null when the text is no number.
     *
     * @return array{0: string, 1: string, 2: string}|null
     */
    private static function numberParts(string $text): ?array
    {
        $text = CellConverter::expandExponent($text) ?? $text;
        if (preg_match('/^([-+]?)(\d*)(?:\.(\d*))?$/D', $text, $m) !== 1 || $m[2] . ($m[3] ?? '') === '') {
            return null;
        }
        return [$m[1], ltrim($m[2], '0'), $m[3] ?? ''];
    }

    /**
     * [the value of the type at or just below the text, whether it is equal to the text], or null: no date, no time.
     *
     * @return array{0: string, 1: bool}|null
     */
    private static function timeBound(string $type, string $text): ?array
    {
        $text = trim($text);
        if ($type === PhysicalColumnType::TIME) {
            if (preg_match('/^(\d{2}):([0-5]\d)(?::([0-5]\d)(?:\.(\d{1,9}))?)?$/D', $text, $m) !== 1) {
                return null;
            }
            // after the last time of the day ("24:00")
            return (int)$m[1] > 23 ? ['23:59:59', false] : ["{$m[1]}:{$m[2]}:" . ($m[3] ?? '00'), trim($m[4] ?? '', '0') === ''];
        }

        if (preg_match('/^(\d{4})([-\/])(\d{1,2})\2(\d{1,2})(?:[ T](\d{2}):([0-5]\d)(?::([0-5]\d)(?:\.(\d{1,9}))?)?)?$/D', $text, $m) !== 1) {
            return null;
        }
        [$year, $month, $day] = [(int)$m[1], (int)$m[3], (int)$m[4]];
        $hour = $m[5] ?? '00';
        if ($year < 1000 || $month < 1 || $month > 12 || $day < 1 || $day > 31 || (int)$hour > 23) {
            return null;
        }
        if (!checkdate($month, $day, $year)) {
            // 2026-02-31: after the last moment of February, no day itself
            $last = (int)date('t', (int)mktime(0, 0, 0, $month, 1, $year));
            $date = sprintf('%04d-%02d-%02d', $year, $month, $last);
            return [$type === PhysicalColumnType::DATE ? $date : $date . ' 23:59:59', false];
        }
        $date = sprintf('%04d-%02d-%02d', $year, $month, $day);
        $time = $hour . ':' . ($m[6] ?? '00') . ':' . ($m[7] ?? '00');
        $whole = trim($m[8] ?? '', '0') === '';
        if ($type === PhysicalColumnType::DATE) {
            return [$date, $whole && $time === '00:00:00'];
        }
        return ["$date $time", $whole];
    }
}
