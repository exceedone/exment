<?php

namespace Exceedone\Exment\Services\DataImportExport\Providers\Export;

use Illuminate\Support\Collection;

class ViewProvider extends DefaultTableProvider
{
    // @phpstan-ignore-next-line
    protected $custom_view;

    // @phpstan-ignore-next-line
    protected $summary_index_and_view_columns;

    // @phpstan-ignore-next-line
    public function __construct($args = [])
    {
        parent::__construct($args);

        $this->custom_view = array_get($args, 'custom_view');

        $this->summary_index_and_view_columns = $this->custom_view->getSummaryIndexAndViewColumns();
    }

    /**
     * get data
     */
    // @phpstan-ignore-next-line
    public function data()
    {
        return iterator_to_array($this->rows(), false);
    }

    /**
     * The rows of data() one at a time: the headers, then the rows of the view a batch of records
     * after the other (all the rows of a view that is not a summary), or as getRecords() reads them.
     *
     * @return iterable<int, mixed>
     */
    public function rows(): iterable
    {
        return $this->rowsOf(null);
    }

    /**
     * The view columns of a text column (ProviderBase::isTextColumnType).
     *
     * @return array<int, int>
     */
    public function textColumnIndexes(): array
    {
        $indexes = [];
        // in the order of the cells of a row (getHeaders(), getBodies())
        $index = 0;
        foreach ($this->summary_index_and_view_columns as $summary_index_and_view_column) {
            $item = array_get($summary_index_and_view_column, 'item');
            $column_item = $item->column_item ?? null;
            if ($column_item instanceof \Exceedone\Exment\ColumnItems\CustomItem
                && static::isTextColumnType(array_get($column_item->getCustomColumn(), 'column_type'))) {
                $indexes[] = $index;
            }
            $index++;
        }
        return $indexes;
    }

    /**
     * get export headers
     * contains custom column name, column view name
     */
    // @phpstan-ignore-next-line
    protected function getHeaders($columnDefines)
    {
        // create 2 rows.
        $rows = [];

        // 1st row, column name
        $rows[] = collect($this->summary_index_and_view_columns)->map(function ($summary_index_and_view_column) {
            $item = array_get($summary_index_and_view_column, 'item');
            return $item->column_item->name() ?? null;
        })->toArray();

        $rows[] = collect($this->summary_index_and_view_columns)->map(function ($summary_index_and_view_column) {
            $item = array_get($summary_index_and_view_column, 'item');
            return array_get($item, 'view_column_name')?? $item->column_item->label();
        })->toArray();

        return $rows;
    }

    /**
     * get target chunk records
     */
    // @phpstan-ignore-next-line
    public function getRecords(): Collection
    {
        $this->grid->applyQuickSearch();

        $result = $this->grid->getFilter()->execute(false);
        if ($result instanceof Collection) {
            $records = $result;
        } else {
            $records = new Collection();
            $records = $records->merge($result);
        }

        $this->count = count($records);
        return $records;
    }

    /**
     * get export bodies
     */
    // @phpstan-ignore-next-line
    protected function getBodies($records, $columnDefines)
    {
        if (!isset($records)) {
            return [];
        }

        $bodies = [];

        foreach ($records as $record) {
            // add items
            $body_items = collect($this->summary_index_and_view_columns)->map(function ($summary_index_and_view_column) use ($record) {
                $index = array_get($summary_index_and_view_column, 'index');
                $item = array_get($summary_index_and_view_column, 'item');

                $options = [
                    'disable_number_format' => true,
                    'disable_currency_symbol' => true,
                    'view_pivot_column' => $item->view_pivot_column_id ?? null,
                    'view_pivot_table' => $item->view_pivot_table_id ?? null,
                ];

                $options = $this->appendBodyItemOptions($options, $index);

                return $item->column_item->options($options)
                    ->setCustomValue($record)->text();
                //return array_get($record, 'column_' . $index);
            })->toArray();

            $bodies[] = $body_items;
        }

        return $bodies;
    }


    // @phpstan-ignore-next-line
    protected function appendBodyItemOptions(array $options, $index)
    {
        return $options;
    }
}
