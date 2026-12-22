<?php

namespace Exceedone\Exment\Services\Ai;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Services\Encryption\EncryptedColumns;
use Exceedone\Exment\Services\Features;

/**
 * What of the data may go to an AI (BYO AI, ISS03067): every way data leaves Exment for an AI
 * goes through here: the tools of the MCP server (also when no AI agent is used) and the runs of
 * the AI agents (MCP or the server calling the AI).
 *
 * - a column with the option "Not given to AI" (ai_excluded) is never given: left out of the
 *   values, of the columns of a table, of the label of a row and of the columns searched
 * - a table with the option "Hidden from AI" (ai_hidden) is as a table that is not there
 * - the encrypted columns (ISS00148) are treated as before: masked in the answers of MCP, left
 *   out of what an AI agent is given
 * - the texts are masked (AiMasking: personal numbers, card numbers, phone numbers, email
 *   addresses, bank accounts and the patterns of the administrators), on by default
 */
class AiDataFilter
{
    /** The option of a column: its values are never given to an AI. */
    public const COLUMN_OPTION = 'ai_excluded';

    /** The option of a table: an AI does not see it. */
    public const TABLE_OPTION = 'ai_hidden';

    /** The column types whose values are not texts people write (numbers, dates, ids): not masked. */
    public const NOT_MASKED_TYPES = [
        ColumnType::INTEGER, ColumnType::DECIMAL, ColumnType::CURRENCY, ColumnType::DATE, ColumnType::TIME,
        ColumnType::DATETIME, ColumnType::SELECT_TABLE, ColumnType::USER, ColumnType::ORGANIZATION,
        ColumnType::YESNO, ColumnType::BOOLEAN, ColumnType::AUTO_NUMBER, ColumnType::FILE, ColumnType::IMAGE,
    ];

    /**
     * Whether the settings are shown on the pages of the columns and tables: when a feature that
     * gives data to an AI is on (a setting already made is shown too; it is saved either way).
     */
    public static function settingShown(): bool
    {
        return Features::enabled(Features::MCP) || Features::enabled(Features::AI_AGENT);
    }

    /**
     * Whether a column has the option "Not given to AI".
     *
     * @param CustomColumn|null $column
     */
    public static function columnExcluded($column): bool
    {
        return isset($column) && boolval($column->getOption(static::COLUMN_OPTION));
    }

    /**
     * Whether a table has the option "Hidden from AI".
     *
     * @param CustomTable|null $table
     */
    public static function tableHidden($table): bool
    {
        return isset($table) && boolval($table->getOption(static::TABLE_OPTION));
    }

    /**
     * The names of the columns of a table never given to an AI ("Not given to AI"; with the
     * encrypted columns too when asked).
     *
     * @param CustomTable|null $table
     * @return array<int, string>
     */
    public static function excludedNames($table, bool $withEncrypted = false): array
    {
        if (!isset($table)) {
            return [];
        }
        $names = [];
        foreach ($table->custom_columns_cache as $column) {
            if (static::columnExcluded($column) || ($withEncrypted && EncryptedColumns::isEncrypted($column))) {
                $names[] = strval($column->column_name);
            }
        }
        return $names;
    }

    /**
     * The columns of a table an AI may know of (not "Not given to AI").
     *
     * @return array<int, CustomColumn>
     */
    public static function columns(CustomTable $table): array
    {
        $columns = [];
        foreach ($table->custom_columns_cache as $column) {
            if (!static::columnExcluded($column)) {
                $columns[] = $column;
            }
        }
        return $columns;
    }

    /**
     * The values of a row as an AI is given them: the columns "Not given to AI" left out; the
     * encrypted columns masked (MCP, as before) or left out ($dropEncrypted: the AI agents); the
     * texts masked (AiMasking; not the numbers, dates and ids).
     *
     * @param mixed $values the json of the row
     * @return array<string, mixed>
     */
    public static function values($values, ?CustomTable $table, bool $dropEncrypted = false): array
    {
        $values = is_array($values) ? $values : [];
        if (!isset($table)) {
            return (array)AiMasking::maskValue($values);
        }
        foreach (static::excludedNames($table, $dropEncrypted) as $name) {
            unset($values[$name]);
        }
        $values = (array)EncryptedColumns::maskValues($values, $table);
        $types = [];
        foreach ($table->custom_columns_cache as $column) {
            $types[strval($column->column_name)] = $column;
        }
        foreach ($values as $name => $value) {
            $column = $types[strval($name)] ?? null;
            // the masked values of the encrypted columns stay as they are
            if (isset($column) && (in_array($column->column_type, static::NOT_MASKED_TYPES, true) || EncryptedColumns::isEncrypted($column))) {
                continue;
            }
            // the name and the label of the column tell a postal code written alone
            $values[$name] = AiMasking::maskValue($value, $name . (isset($column) ? ' ' . $column->column_view_name : ''));
        }
        // how much is given to an AI (never the values)
        AiSent::row(strval($table->table_name), count($values));
        return $values;
    }

    /**
     * A value given to an AI with its texts masked (AiMasking).
     *
     * @param mixed $value
     * @return mixed
     */
    public static function text($value)
    {
        return AiMasking::maskValue($value);
    }

    /**
     * The label of a row as an AI is given it: made of the label columns an AI may be given only
     * (not "Not given to AI", not encrypted, not a reference to a table hidden from AI or whose
     * label has such a column). The label of the site when none of them is left out.
     */
    public static function label(CustomValue $value): string
    {
        return AiMasking::mask(static::plainLabel($value));
    }

    /**
     * The label before the masking.
     */
    protected static function plainLabel(CustomValue $value): string
    {
        $table = $value->custom_table;
        if (!isset($table)) {
            return strval($value->id);
        }
        $labelColumns = $table->getLabelColumns();
        if (is_string($labelColumns)) {
            // a format of the label (${value:column}): made by people, read as it is
            foreach (static::excludedNames($table, true) as $name) {
                if (str_contains($labelColumns, $name)) {
                    return '#' . strval($value->id);
                }
            }
            return strval($value->getLabel());
        }
        $columns = static::labelColumnsOf($table, $labelColumns);
        $kept = array_values(array_filter($columns, fn ($column) => static::labelColumnGiven($column)));
        if (count($kept) === count($columns)) {
            return strval($value->getLabel());
        }
        $labels = [];
        if (boolval($table->getOption('use_label_id_flg', false))) {
            $labels[] = '#' . strval($value->id);
        }
        foreach ($kept as $column) {
            $label = $value->getValue($column, true);
            if (!empty($label)) {
                $labels[] = is_array($label) ? implode(',', array_map('strval', $label)) : strval($label);
            }
        }
        return count($labels) > 0 ? implode(' ', $labels) : '#' . strval($value->id);
    }

    /**
     * The columns of the label of a table (as CustomValue::getBasicLabel takes them).
     *
     * @param mixed $labelColumns
     * @return array<int, CustomColumn>
     */
    protected static function labelColumnsOf(CustomTable $table, $labelColumns): array
    {
        if (!isset($labelColumns) || count($labelColumns) === 0) {
            $first = $table->custom_columns_cache->first();
            return $first instanceof CustomColumn ? [$first] : [];
        }
        $columns = [];
        foreach ($labelColumns as $labelColumn) {
            $column = $labelColumn instanceof CustomColumn ? $labelColumn : CustomColumn::getEloquent($labelColumn->table_label_id);
            if ($column instanceof CustomColumn) {
                $columns[] = $column;
            }
        }
        return $columns;
    }

    /**
     * Whether a column of a label may be given to an AI.
     */
    protected static function labelColumnGiven(CustomColumn $column, int $depth = 0): bool
    {
        if (static::columnExcluded($column) || EncryptedColumns::isEncrypted($column)) {
            return false;
        }
        if (!ColumnType::isSelectTable($column->column_type)) {
            return true;
        }
        // a reference: the label of the row it points to
        $target = $column->select_target_table;
        if (!$target instanceof CustomTable) {
            return true;
        }
        if (static::tableHidden($target)) {
            return false;
        }
        if ($depth > 0) {
            // not deeper than one table: a reference of a reference is left out when it has any column left out
            return count(static::excludedNames($target, true)) === 0;
        }
        $targetLabel = $target->getLabelColumns();
        if (is_string($targetLabel)) {
            return count(static::excludedNames($target, true)) === 0;
        }
        foreach (static::labelColumnsOf($target, $targetLabel) as $targetColumn) {
            if (!static::labelColumnGiven($targetColumn, $depth + 1)) {
                return false;
            }
        }
        return true;
    }

    /**
     * The columns of a table searched by words for an AI: those the table searches, not "Not given
     * to AI" or encrypted (a search would tell what they hold).
     *
     * @return \Illuminate\Support\Collection<int, CustomColumn>
     */
    public static function searchColumns(CustomTable $table): \Illuminate\Support\Collection
    {
        $excluded = static::excludedNames($table, true);
        $columns = [];
        foreach ($table->getFreewordSearchColumns() as $column) {
            if ($column instanceof CustomColumn && !in_array(strval($column->column_name), $excluded, true)) {
                $columns[] = $column;
            }
        }
        return collect($columns);
    }
}
