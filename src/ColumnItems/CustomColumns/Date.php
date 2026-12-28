<?php

namespace Exceedone\Exment\ColumnItems\CustomColumns;

use Exceedone\Exment\ColumnItems\CustomItem;
use ExmentAdminCore\Admin\Form;
use ExmentAdminCore\Admin\Form\Field;
use Exceedone\Exment\Enums\DatabaseDataType;
use Exceedone\Exment\Enums\ColumnDefaultType;
use Exceedone\Exment\Enums\FilterOption;
use Exceedone\Exment\Grid\Filter as ExmFilter;
use Exceedone\Exment\Model\CustomColumnMulti;

class Date extends CustomItem
{
    // @phpstan-ignore-next-line
    protected $format = 'Y-m-d';

    // @phpstan-ignore-next-line
    protected function _text($v)
    {
        if ($this->displayDate() && boolval(array_get($this->options, 'public_form')) && !isset($v)) {
            return exmtrans('custom_value.auto_number_create');
        }

        // if not empty format, using carbon
        $format = array_get($this->custom_column, 'options.format');
        if (is_nullorempty($format)) {
            $format = array_get($this->options, 'format');
        }
        if (is_nullorempty($format)) {
            $format = $this->getDisplayFormat();
        }

        if (!isset($v)) {
            return null;
        }

        if (!is_nullorempty($format) && !boolval(array_get($this->options, 'summary'))) {
            return $this->getDateUseValue($v, $format);
        }

        // else, return
        return $this->_value($v);
    }

    /**
     * get cast Options
     */
    // @phpstan-ignore-next-line
    protected function getCastOptions()
    {
        return [DatabaseDataType::TYPE_DATE, true, []];
    }

    // @phpstan-ignore-next-line
    protected function getDisplayFormat()
    {
        return config('admin.date_format');
    }

    /**
     * The column to sort a view by: the index column itself, without CAST.
     *
     * The index column of a date / datetime / time column holds the text the save writes
     * (saving(): 'Y-m-d', 'Y-m-d H:i:s', 'H:i:s' - fixed width, zero padded), so the order of
     * the text is the order of the dates, and NULL (no value) keeps its place. With
     * `CAST(<column> AS date)` the index of the column could not be used and a sort read
     * every row. The filters of these columns compare the text already (whereDateMarkExment).
     *
     * A value that was not written by a save (not in the form above) is placed as text, not as
     * the date the CAST would read from it; `exment.sort_date_cast` brings the CAST back.
     *
     * @return string
     */
    public function getSortWrapTableColumn(): string
    {
        if ($this->sortsByStoredText()) {
            // the key of the cast (the index column, or the typed column of a table reading the
            // typed columns), resolved once as CustomItem::getSortWrapTableColumn() does
            $source = (string)$this->getCastSourceColumnName();
            if ($source !== '') {
                return \Exment::wrapColumn($this->getTableColumn($source));
            }
        }
        return parent::getSortWrapTableColumn();
    }

    /**
     * Whether the sort uses the stored text: a column with the search index, on MySQL / MariaDB
     * (SQL Server keeps the CAST: its computed column has no index), unless the setting asks
     * for the CAST.
     *
     * @return bool
     */
    protected function sortsByStoredText(): bool
    {
        if (!boolval($this->indexEnabled()) || \Exment::isSqlServer()) {
            return false;
        }
        return !boolval(config('exment.sort_date_cast', false));
    }

    // @phpstan-ignore-next-line
    public function saving()
    {
        if ($this->autoDate()) {
            $this->value = $this->getNowString();
            return $this->value;
        }

        if (isset($this->id) && boolval(array_get($this->custom_column, 'options.datetime_now_creating'))) {
            return $this->getOriginalValue();
        }

        if (is_nullorempty($this->value)) {
            return null;
        }

        return $this->getDateUseValue($this->value, $this->format);
    }

    /**
     * A date written in another way (2026/01/12, 20260112, 1/12/2026) as a save stores it, to look for the stored value:
     * the key of an import, the check of a unique column. Null: it is written that way already, or it is no date.
     *
     * @param mixed $value
     * @return string|null
     */
    public function storedForm($value): ?string
    {
        if (!is_string($value) || !$this->isReadAsDate(trim($value))) {
            return null;
        }
        try {
            $stored = $this->getDateUseValue(trim($value), $this->format);
        } catch (\Exception $ex) {
            return null;
        }
        return $stored === $value ? null : $stored;
    }

    /**
     * Whether the text has a day, a month and a year: what the rule "date" of the column accepts and a save reads. Not a
     * day followed only by letters PHP takes for a time zone ("2026-01-10x"): a slip of the hand.
     */
    protected function isReadAsDate(string $value): bool
    {
        $date = date_parse($value);
        return $date['error_count'] === 0 && $date['year'] !== false && $date['month'] !== false && $date['day'] !== false
            && checkdate($date['month'], $date['day'], $date['year']) && !($date['is_localtime'] && $date['hour'] === false);
    }

    /**
     * Get date again use format
     *
     * @param $v
     * @param $format
     * @return string|null
     */
    // @phpstan-ignore-next-line
    protected function getDateUseValue($v, $format)
    {
        if (is_array($v)) {
            $v = array_get($v, 'date');
        }

        // no date: Carbon reads an empty text as now
        if (is_nullorempty($v)) {
            return null;
        }

        try {
            // @phpstan-ignore-next-line
            return (new \Carbon\Carbon($v))->format($format) ?? null;
        } catch (\Exception $ex) {
            // a value that is not a date or a time ('25:00:00', '2026-13-01'): kept as it was, not a server error.
            // The form, the API and the import refuse it (the rules of the column); a save by the model or a plugin
            // keeps it, as the other columns keep a value of another form, and the screens show it as it is.
            return $v;
        }
    }

    /**
     * {@inheritdoc}
     */
    protected function urlValueShown($value, \ExmentAdminCore\Admin\Form\Field $field)
    {
        // the calendar of the page reads dates and times only, no words (e.g. "tomorrow")
        return is_string($value) && preg_match('/^\s*\d/', $value) === 1 ? $value : null;
    }

    // @phpstan-ignore-next-line
    protected function getAdminFieldClass()
    {
        if ($this->displayDate()) {
            return Field\Display::class;
        }
        return Field\Date::class;
    }


    // @phpstan-ignore-next-line
    protected function getCustomField($classname, $column_name_prefix = null)
    {
        $this->autoDate();
        return parent::getCustomField($classname, $column_name_prefix);
    }

    // @phpstan-ignore-next-line
    protected function setAdminOptions(&$field)
    {
        if ($this->displayDate()) {
            $field->default(exmtrans('custom_value.auto_number_create'));
            $field->setInternal(true);
        } else {
            $field->options(['useCurrent' => false]);
            // the calendar of this input is made when the input is first used, not when the form is
            // drawn (public/vendor/exment/js/datepicker_lazy.js): a child table has one a row and column
            $field->attribute('data-exment-lazy-picker', '1');
        }
    }

    // @phpstan-ignore-next-line
    protected function setValidates(&$validates)
    {
        $validates[] = 'date';
    }

    // @phpstan-ignore-next-line
    protected function setAdminFilterOptions(&$filter)
    {
        $filter->date();
    }

    // @phpstan-ignore-next-line
    protected function getAdminFilterClass()
    {
        return ExmFilter\BetweenDate::class;
    }

    /**
     * Set where query for grid filter. If class is "ExmWhere".
     *
     * @param \Illuminate\Database\Query\Builder|\Illuminate\Database\Schema\Builder $query
     * @param mixed $input
     * @return void
     */
    public function getAdminFilterWhereQuery($query, $input)
    {
        $this->getAdminFilterWhereQueryDate($query, $input);
    }

    /**
     * Whether this is autodate
     *
     * @return bool
     */
    protected function autoDate()
    {
        $autoDate = false;

        // if datetime_now_saving is true
        if (boolval(array_get($this->custom_column, 'options.datetime_now_saving'))) {
            $autoDate = true;
        }
        // if not has id(creating) and datetime_now_creating is true
        elseif (!isset($this->id) && boolval(array_get($this->custom_column, 'options.datetime_now_creating'))) {
            $autoDate = true;
        }

        if ($autoDate) {
            $this->required = false;
            return true;
        }

        return false;
    }

    /**
     * Whether only display
     *
     * @return bool
     */
    protected function displayDate()
    {
        // if datetime_now_saving is true
        return boolval(array_get($this->custom_column, 'options.datetime_now_saving')) || boolval(array_get($this->custom_column, 'options.datetime_now_creating'));
    }

    /**
     * get now string for saving
     *
     * @return string now string
     */
    protected function getNowString()
    {
        return \Carbon\Carbon::now()->format($this->format);
    }

    /**
     * whether column is date
     *
     */
    public function isDate()
    {
        return true;
    }

    /**
     * Compare two values.
     */
    // @phpstan-ignore-next-line
    public function compareTwoValues(CustomColumnMulti $compare_column, $this_value, $target_value)
    {
        try {
            $this_date = new \Carbon\Carbon($this_value);
            $target_date = new \Carbon\Carbon($target_value);

            switch ($compare_column->compare_type) {
                case FilterOption::COMPARE_GT:
                    if ($this_date->gt($target_date)) {
                        return true;
                    }

                    return $compare_column->getCompareErrorMessage('validation.not_gt_date', $compare_column->compare_column1, $compare_column->compare_column2);

                case FilterOption::COMPARE_GTE:
                    if ($this_date->gte($target_date)) {
                        return true;
                    }

                    return $compare_column->getCompareErrorMessage('validation.not_gte_date', $compare_column->compare_column1, $compare_column->compare_column2);

                case FilterOption::COMPARE_LT:
                    if ($this_date->lt($target_date)) {
                        return true;
                    }

                    return $compare_column->getCompareErrorMessage('validation.not_lt_date', $compare_column->compare_column1, $compare_column->compare_column2);

                case FilterOption::COMPARE_LTE:
                    if ($this_date->lte($target_date)) {
                        return true;
                    }

                    return $compare_column->getCompareErrorMessage('validation.not_lte_date', $compare_column->compare_column1, $compare_column->compare_column2);
            }
        }
        // if throw, return true. (Maybe validates as format other logic.)
        catch (\Exception $ex) {
            return true;
        }
    }


    /**
     * Get default value.
     *
     * @return mixed
     */
    protected function _getDefaultValue()
    {
        list($default_type, $default) = $this->getDefaultSetting();
        if (isMatchString($default_type, ColumnDefaultType::EXECUTING_DATE)) {
            // today of the user (ISS02835); the date itself is never converted
            return \Exceedone\Exment\Services\UserTimezone::today()->format($this->format);
        }

        return null;
    }


    /**
     * Set Custom Column Option Form. Using laravel-admin form option
     * https://laravel-admin.org/docs/#/en/model-form-fields
     *
     * @param Form $form
     * @return void
     */
    public function setCustomColumnOptionForm(&$form)
    {
        // date, time, datetime
        $form->switchbool('datetime_now_saving', exmtrans("custom_column.options.datetime_now_saving"))
            ->help(exmtrans("custom_column.help.datetime_now_saving"))
            ->default("0");

        $form->switchbool('datetime_now_creating', exmtrans("custom_column.options.datetime_now_creating"))
            ->help(exmtrans("custom_column.help.datetime_now_creating"))
            ->default("0");
    }


    /**
     * Set Custom Column Option default value Form. Using laravel-admin form option
     * https://laravel-admin.org/docs/#/en/model-form-fields
     *
     * @param Form $form
     * @return void
     */
    public function setCustomColumnDefaultValueForm(&$form, bool $asCustomForm = false)
    {
        $form->select('default_type', exmtrans("custom_column.options.default_type"))
            ->attribute(['data-filtertrigger' =>true])
            ->help(exmtrans("custom_column.help.default_type"))
            ->options(getTransArray(ColumnDefaultType::COLUMN_DEFAULT_TYPE_DATE(), 'custom_column.column_default_type_options'));

        $form->date('default', exmtrans("custom_column.options.default"))
            ->help(exmtrans("custom_column.help.default"))
            ->attribute(['data-filter' => json_encode(['parent' => !$asCustomForm, 'key' => $asCustomForm ? 'default_type' : 'options_default_type', 'value' => ColumnDefaultType::SELECT_DATE])])
        ;
    }
}
