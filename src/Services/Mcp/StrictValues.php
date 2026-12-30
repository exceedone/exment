<?php

namespace Exceedone\Exment\Services\Mcp;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Services\Ai\AiMasking;

/**
 * The values an AI gives for columns, before the validation every save has: the type of the JSON
 * is the one of the column, so a value that would be saved as another one is refused. Only for
 * MCP; the forms, the imports and the REST API take what they took.
 */
class StrictValues
{
    /**
     * What is wrong with a value, or null.
     */
    public static function error(CustomColumn $column, mixed $value): ?string
    {
        $type = strval($column->column_type);
        if (ColumnType::isAttachment($type)) {
            return 'files and images are not added here (add them on the page of the data).';
        }
        if ($type === ColumnType::AUTO_NUMBER) {
            return 'Exment gives this number itself.';
        }
        if (!is_nullorempty($column->getOption('calc_formula'))) {
            return 'Exment calculates this column itself.';
        }
        if ($value === null || $value === '') {
            return null;
        }
        if (is_array($value)) {
            if (!in_array($type, [ColumnType::SELECT, ColumnType::SELECT_VALTEXT, ColumnType::SELECT_TABLE, ColumnType::USER, ColumnType::ORGANIZATION], true)
                || !boolval($column->getOption('multiple_enabled'))) {
                return 'one value, not a list or an object.';
            }
            if (!array_is_list($value) || count($value) > 1000) {
                return 'a list of values.';
            }
            foreach ($value as $one) {
                $error = is_scalar($one) ? static::one($column, $type, $one) : 'a list of single values.';
                if (isset($error)) {
                    return $error;
                }
            }
            return null;
        }
        return static::one($column, $type, $value);
    }

    protected static function one(CustomColumn $column, string $type, mixed $value): ?string
    {
        if (is_string($value)) {
            if (str_contains($value, AiMasking::MASK)) {
                return 'a masked value (' . AiMasking::MASK . ') is not written back.';
            }
            if (!mb_check_encoding($value, 'UTF-8') || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1) {
                return 'control characters are not allowed.';
            }
        }
        $matches = fn (string $pattern) => is_string($value) && preg_match($pattern, $value) === 1;
        switch ($type) {
            case ColumnType::INTEGER:
                return is_int($value) || $matches('/\A-?(0|[1-9]\d{0,17})\z/') ? null : 'a whole number.';
            case ColumnType::DECIMAL:
            case ColumnType::CURRENCY:
                return is_int($value) || is_float($value) || $matches('/\A-?\d{1,30}(\.\d{1,30})?\z/') ? null : 'a number (no separators or units).';
            case ColumnType::DATE:
                return static::isDate($value, ['Y-m-d']) ? null : 'a date, YYYY-MM-DD.';
            case ColumnType::TIME:
                return static::isDate($value, ['H:i', 'H:i:s']) ? null : 'a time, HH:MM or HH:MM:SS.';
            case ColumnType::DATETIME:
                return static::isDate($value, ['Y-m-d H:i', 'Y-m-d H:i:s']) ? null : 'a date and time, YYYY-MM-DD HH:MM:SS.';
            case ColumnType::YESNO:
                return in_array($value, [true, false, 0, 1, '0', '1'], true) ? null : '1 (yes) or 0 (no).';
            case ColumnType::BOOLEAN:
                $options = array_map('strval', array_filter([$column->getOption('true_value'), $column->getOption('false_value')], 'is_scalar'));
                return !is_bool($value) && in_array(strval($value), $options, true) ? null : 'one of ' . implode(', ', $options) . '.';
            case ColumnType::SELECT:
            case ColumnType::SELECT_VALTEXT:
                if (is_string($value) && boolval($column->getOption('free_input'))) {
                    return null;
                }
                $choices = array_map('strval', array_keys((array)$column->createSelectOptions()));
                return (is_string($value) || is_int($value)) && in_array(strval($value), $choices, true) ? null
                    : 'not one of its choices (' . mb_substr(implode(', ', $choices), 0, 500) . ').';
            case ColumnType::SELECT_TABLE:
            case ColumnType::USER:
            case ColumnType::ORGANIZATION:
                return (is_int($value) && $value > 0) || $matches('/\A[1-9]\d{0,17}\z/') ? null : 'the id of a row.';
            case ColumnType::URL:
                return $matches('#\Ahttps?://[^\s]+\z#i') ? null : 'a URL that begins with https:// or http://.';
            case ColumnType::TEXT:
            case ColumnType::TEXTAREA:
            case ColumnType::EDITOR:
            case ColumnType::EMAIL:
                return is_bool($value) ? 'a text.' : null;
        }
        return null;
    }

    /**
     * @param array<int, string> $formats
     */
    protected static function isDate(mixed $value, array $formats): bool
    {
        foreach (is_string($value) ? $formats : [] as $format) {
            $date = \DateTimeImmutable::createFromFormat('!' . $format, $value);
            if ($date !== false && $date->format($format) === $value) {
                return true;
            }
        }
        return false;
    }
}
