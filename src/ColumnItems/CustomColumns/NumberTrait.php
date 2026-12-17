<?php

namespace Exceedone\Exment\ColumnItems\CustomColumns;

use Exceedone\Exment\Model\CustomColumnMulti;
use Exceedone\Exment\Enums\FilterOption;
use Exceedone\Exment\Services\Calc\CalcService;

/**
 * Intefer, decimal, currency common logic
 */
trait NumberTrait
{
    /**
     * whether column is Numeric
     *
     */
    public function isNumeric()
    {
        return true;
    }

    /**
     * The numeric index column of this column to sort and to filter a range by, instead of
     * CAST(<column> AS signed / decimal): `<table or join alias>`.`column_<suuid>_n`, wrapped. Null
     * where the table does not have it (made before, never made by an update: the command
     * "exment:index-numeric" makes it), on SQL Server, on a table reading typed columns, and with
     * `exment.sort_number_cast`: the CAST stays. Nothing is made here. On a table reading its typed
     * columns: the typed column `pcol_<suuid>` (NumericIndexColumn::numberKey).
     *
     * @return string|null
     */
    public function getNumericIndexColumn(): ?string
    {
        $name = \Exceedone\Exment\Services\Search\NumericIndexColumn::numberKey($this->custom_column);
        if ($name === null) {
            return null;
        }
        return \Exment::wrapColumn($this->getTableColumn($name));
    }

    /**
     * Compare two values.
     */
    // @phpstan-ignore-next-line
    public function compareTwoValues(CustomColumnMulti $compare_column, $this_value, $target_value)
    {
        /** @phpstan-ignore-next-line */
        switch ($compare_column->compare_type) {
            case FilterOption::COMPARE_GT:
                if ($this_value > $target_value) {
                    return true;
                }

                /** @phpstan-ignore-next-line */
                return $compare_column->getCompareErrorMessage('validation.not_gt', $compare_column->compare_column1, $compare_column->compare_column2);

            case FilterOption::COMPARE_GTE:
                if ($this_value >= $target_value) {
                    return true;
                }

                /** @phpstan-ignore-next-line */
                return $compare_column->getCompareErrorMessage('validation.not_gte', $compare_column->compare_column1, $compare_column->compare_column2);

            case FilterOption::COMPARE_LT:
                if ($this_value < $target_value) {
                    return true;
                }

                /** @phpstan-ignore-next-line */
                return $compare_column->getCompareErrorMessage('validation.not_lt', $compare_column->compare_column1, $compare_column->compare_column2);

            case FilterOption::COMPARE_LTE:
                if ($this_value <= $target_value) {
                    return true;
                }

                /** @phpstan-ignore-next-line */
                return $compare_column->getCompareErrorMessage('validation.not_lte', $compare_column->compare_column1, $compare_column->compare_column2);
        }

        return true;
    }


    /**
     * Set Custom Column Option Form. Using laravel-admin form option
     * https://laravel-admin.org/docs/#/en/model-form-fields
     *
     * @param mixed $form
     * @return void
     */
    public function setCustomColumnOptionFormNumber(&$form)
    {
        $id = request()->route('id');

        /** @phpstan-ignore-next-line */
        $form->number('number_min', exmtrans("custom_column.options.number_min"))
            ->disableUpdown()
            ->defaultEmpty();

        /** @phpstan-ignore-next-line */
        $form->number('number_max', exmtrans("custom_column.options.number_max"))
            ->disableUpdown()
            ->defaultEmpty();

        /** @phpstan-ignore-next-line */
        $form->switchbool('number_format', exmtrans("custom_column.options.number_format"))
            /** @phpstan-ignore-next-line */
            ->help(exmtrans("custom_column.help.number_format"));


        // calc
        /** @phpstan-ignore-next-line */
        $custom_table = $this->custom_table;
        /** @phpstan-ignore-next-line */
        $form->valueModal('calc_formula', exmtrans("custom_column.options.calc_formula"))
            /** @phpstan-ignore-next-line */
            ->help(exmtrans("custom_column.help.calc_formula") . \Exment::getMoreTag('column', 'custom_column.options.calc_formula'))
            /** @phpstan-ignore-next-line */
            ->ajax(admin_urls('column', $custom_table->table_name, $id, 'calcModal'))
            ->modalContentname('options_calc_formula')
            /** @phpstan-ignore-next-line */
            ->nullText(exmtrans('common.no_setting'))
            ->valueTextScript('Exment.CustomColumnEvent.GetSettingValText();')
            ->text(function ($value) use ($custom_table) {
                return CalcService::getCalcDisplayText($value, $custom_table);
            })
        ;

        /** @phpstan-ignore-next-line */
        $form->switchbool('force_caculate', exmtrans("custom_column.options.force_caculate"))
            /** @phpstan-ignore-next-line */
            ->help(exmtrans("custom_column.help.force_caculate"));
    }
}
