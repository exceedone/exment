<?php

namespace Exceedone\Exment\ColumnItems;

use Exceedone\Exment\Database\Query\WideCharacters;
use Exceedone\Exment\Enums\SummaryCondition;
use Exceedone\Exment\Enums\GroupCondition;
use Exceedone\Exment\Model\CustomColumn;

/**
 *
 * @property CustomColumn $custom_column
 */
trait SummaryItemTrait
{
    //for summary  --------------------------------------------------

    /**
     * Get summary condion enum.
     * SUM, COUNT, MIN, MAX
     *
     * @return string|null
     */
    protected function getSummaryCondition()
    {
        $summary_option = array_get($this->options, 'summary_condition');
        $summary_condition = is_null($summary_option) ? null : SummaryCondition::getEnum($summary_option);
        return $summary_condition;
    }
    /**
     * Get summary condion name.
     * SUM, COUNT, MIN, MAX
     *
     * @return string|null
     */
    protected function getSummaryConditionName()
    {
        $summary_condition = $this->getSummaryCondition();
        if (!is_null($summary_condition)) {
            return $summary_condition->lowerKey();
        }
        return null;
    }


    /**
     * Get sqlname for summary
     * Join table: true
     * Wrap: true
     *
     * @return string
     */
    public function getSummaryWrapTableColumn(): string
    {
        $options = $this->getSummaryParams();
        $value_table_column = $options['value_table_column'];
        $group_condition = $options['group_condition'];

        $summary_condition = $this->getSummaryConditionName();
        if (isset($summary_condition)) {
            // get cast. Already set table, so getCastColumn 3 arg is false.
            $wrapCastColumn = $this->getCastColumn($value_table_column, true, false);
            $result = "$summary_condition($wrapCastColumn)";
        } elseif (isset($group_condition)) {
            /** @phpstan-ignore-next-line */
            $result = \DB::getQueryGrammar()->getDateFormatString($group_condition, $value_table_column, false);
        } else {
            /** @phpstan-ignore-next-line */
            $result = \Exment::wrapColumn($value_table_column);
        }

        return $result;
    }

    /**
     * Get sqlname for group by
     * Join table: true
     * Wrap: true
     *
     * @param boolean $asSelect if true, get sqlname for select column
     * @param boolean $asSqlAsName if true, get sqlname as name.
     * @return string group by column name
     */
    public function getGroupByWrapTableColumn(bool $asSelect = false, bool $asSqlAsName = false): string
    {
        $options = $this->getSummaryParams();
        $value_table_column = $asSqlAsName ? $this->getTableColumn($this->sqlAsName()) : $options['value_table_column'];
        $group_condition = $options['group_condition'];
        $is_wrapped = $options['is_wrapped'];

        if (isset($group_condition) && !$asSqlAsName) {
            /** @phpstan-ignore-next-line */
            $result = \DB::getQueryGrammar()->getDateFormatString($group_condition, $value_table_column, !$asSelect);
        } else {
            /** @phpstan-ignore-next-line */
            $result = $is_wrapped? $value_table_column: \Exment::wrapColumn($value_table_column);
            if (!$asSqlAsName) {
                $result = $this->getWideGroupKeys()[0] ?? $result;
            }
        }

        return $result;
    }

    /**
     * The text and a second key to group by, when the text is read from an index column that holds "?" for a character
     * outside the BMP (an emoji, a rare kanji). Null: every other column.
     *
     * @return array{0: string, 1: string}|null
     */
    public function getWideGroupKeys(): ?array
    {
        return WideCharacters::grouped(\DB::getQueryGrammar(), $this->getTableColumn($this->sqlname()));
    }

    // @phpstan-ignore-next-line
    protected function getSummaryParams()
    {
        $group_condition = array_get($this->options, 'group_condition');
        $group_condition = isset($group_condition) ? GroupCondition::getEnum($group_condition) : null;

        // get value_table_column(Contains table and column)
        $value_table_column = $this->getTableColumn($this->sqlname());

        $is_wrapped = false;

        if ($this->isMultipleEnabled()) {
            /** @phpstan-ignore-next-line */
            $value_table_column = \Exment::wrapColumn($value_table_column);
            $value_table_column = "CASE WHEN {$value_table_column} = '[]' THEN NULL ELSE {$value_table_column} END";
            $is_wrapped = true;
        }

        return [
            'group_condition' => $group_condition,
            'value_table_column' => $value_table_column,
            'is_wrapped' => $is_wrapped,
        ];
    }

    /**
     * Get API column name
     *
     * @return string
     */
    protected function _apiName()
    {
        return $this->uniqueName();
    }
}
