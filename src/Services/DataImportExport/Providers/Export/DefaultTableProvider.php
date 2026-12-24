<?php

namespace Exceedone\Exment\Services\DataImportExport\Providers\Export;

use Illuminate\Support\Collection;
use Exceedone\Exment\Enums\ConditionType;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Services\Encryption\EncryptedColumns;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\File as ExmentFile;
use Exceedone\Exment\Services\UserTimezone;
use Illuminate\Pagination\LengthAwarePaginator;

class DefaultTableProvider extends ProviderBase
{
    /** rows whose references are preloaded together (bounds the preload's memory) */
    protected const PRELOAD_WINDOW = 1000;

    // @phpstan-ignore-next-line
    protected $grid;
    // @phpstan-ignore-next-line
    protected $parent_table;
    // @phpstan-ignore-next-line
    protected $custom_table;

    /** @var \WeakMap<CustomColumn, array{name: string, simple_name: bool, type: mixed, encrypted: bool, datetime: bool, attachment: bool, select_table: bool, decimal: bool}>|null exportColumnInfo() */
    protected $exportColumnInfos;

    // @phpstan-ignore-next-line
    public function __construct($args = [])
    {
        parent::__construct();
        $this->custom_table = array_get($args, 'custom_table');

        $this->grid = array_get($args, 'grid');
        $this->parent_table = array_get($args, 'parent_table');
    }

    /**
     * get data name
     */
    // @phpstan-ignore-next-line
    public function name()
    {
        return $this->custom_table->table_name;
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
     * The rows of data() one at a time: the headers, then the bodies of a batch of records after
     * the other. Nothing of a batch is kept once its rows are given.
     *
     * @return iterable<int, mixed>
     */
    public function rows(): iterable
    {
        return $this->rowsOf($this->getColumnDefines());
    }

    /**
     * @param mixed $columnDefines what getHeaders() and getBodies() take
     * @return \Generator<int, mixed, mixed, void>
     */
    protected function rowsOf($columnDefines): \Generator
    {
        // get header and body
        foreach ($this->getHeaders($columnDefines) as $header) {
            yield $header;
        }

        // if only template, output only headers
        if ($this->template) {
            return;
        }

        foreach ($this->recordBatches() as $records) {
            foreach ($this->getBodies($records, $columnDefines) as $body) {
                yield $body;
            }
        }
    }

    /**
     * The reader of all the rows of the grid in batches, or null when they are read as before
     * (the current page, a summary: see ExportBatchReader).
     */
    protected function batchReader(): ?ExportBatchReader
    {
        if (!isset($this->grid)) {
            return null;
        }
        $this->grid->applyQuickSearch();
        return ExportBatchReader::forGrid($this->grid);
    }

    /**
     * The size of the sheet before it is written: [rows, columns], the header rows included.
     * Known only when all the rows of the table are read by their ids (ExportBatchReader, whose
     * ids are then used for the export itself); null otherwise (the current page, a summary, a
     * child table, only the headers).
     *
     * @return array{0: int, 1: int}|null
     */
    public function estimateSize(): ?array
    {
        if ($this->template || isset($this->parent_table)) {
            return null;
        }
        $reader = $this->batchReader();
        if (is_null($reader)) {
            return null;
        }

        $headers = $this->getHeaders($this->getColumnDefines());
        $columns = 0;
        foreach ($headers as $header) {
            $columns = max($columns, is_countable($header) ? count($header) : 0);
        }
        return [count($headers) + $reader->count(), $columns];
    }

    /**
     * The records of the export, a batch after the other. All the rows of the table (not a child
     * table): read by ExportBatchReader, without OFFSET. Otherwise getRecords() as one batch.
     *
     * @return \Generator<int, iterable<mixed>, mixed, void>
     */
    protected function recordBatches(): \Generator
    {
        $reader = isset($this->parent_table) ? null : $this->batchReader();
        if (is_null($reader)) {
            yield $this->getRecords();
            return;
        }

        $this->count = 0;
        foreach ($reader->batches() as $records) {
            $this->count += count($records);
            yield $records;
        }
    }

    /**
     * get column info
     * @return mixed list. first:fixed column id, suuid, parent_id, parent_type. second: custom columns: third: created_at, updated_at, deleted_at
     */
    protected function getColumnDefines()
    {
        $firstColumns = ['id','suuid','parent_id','parent_type'];
        $lastColumns = ['created_at','updated_at','deleted_at'];

        // get custom columns
        $custom_columns = $this->custom_table->custom_columns_cache;
        return [$firstColumns, $custom_columns, $lastColumns];
    }

    /**
     * The custom columns of a text type (ProviderBase::isTextColumnType), placed after the first columns.
     *
     * @return array<int, int>
     */
    public function textColumnIndexes(): array
    {
        list($firstColumns, $custom_columns) = $this->getColumnDefines();
        $indexes = [];
        $index = count($firstColumns);
        foreach ($custom_columns as $column) {
            if (static::isTextColumnType(array_get($column, 'column_type'))) {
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

        list($firstColumns, $custom_columns, $lastColumns) = $columnDefines;

        // 1st row, column name
        $rows[] = array_merge(
            $firstColumns,
            collect($custom_columns)->map(function ($value) {
                return "value.".array_get($value, 'column_name');
            })->toArray(),
            $lastColumns
        );

        // 2st row, column view name
        $rows[] = array_merge(
            collect($firstColumns)->map(function ($value) {
                return exmtrans("common.$value");
            })->toArray(),
            collect($custom_columns)->map(function ($value) {
                return array_get($value, 'column_view_name');
            })->toArray(),
            collect($lastColumns)->map(function ($value) {
                return exmtrans("common.$value");
            })->toArray()
        );
        return $rows;
    }

    /**
     * get target chunk records
     */
    // @phpstan-ignore-next-line
    public function getRecords(): Collection
    {
        $records = new Collection();
        $this->grid->applyQuickSearch();
        // all the rows: their ids are read once for the export (ExportBatchReader), without OFFSET
        $reader = ExportBatchReader::forGrid($this->grid);
        if (isset($this->parent_table)) {
            if (!is_null($reader)) {
                // the rows of the parent table are known by their ids: not read again.
                // The ids are integers written into the SQL: no limit of parameters
                $parentIds = $reader->ids();
                if (count($parentIds) > 0) {
                    return getModelName($this->name())::whereIntegerInRaw('parent_id', $parentIds)
                        ->where('parent_type', $this->parent_table)
                        ->orderBy('id')
                        ->get();
                }
                $this->count = 0;
                return $records;
            }

            $func = function ($data) use (&$records) {
                if (is_nullorempty($records)) {
                    $records = new Collection();
                }
                $records = $records->merge($data);
            };
            if ($this->grid->model()->eloquent() instanceof LengthAwarePaginator) {
                $this->grid->model()->chunk($func, 100) ?? new Collection();
            } else {
                $this->grid->model()->eloquent()->chunk(100, $func) ?? new Collection();
            }

            if ($records->count() > 0) {
                return getModelName($this->name())::whereIn('parent_id', $records->pluck('id'))
                    ->where('parent_type', $this->parent_table)
                    ->orderBy('id')
                    ->get();
            }
        } elseif (!is_null($reader)) {
            $all = [];
            foreach ($reader->batches() as $batch) {
                foreach ($batch as $record) {
                    $all[] = $record;
                }
            }
            $records = new Collection($all);
        } else {
            $this->grid->getFilter()->chunk(function ($data) use (&$records) {
                if (is_nullorempty($records)) {
                    $records = new Collection();
                }
                $records = $records->merge($data);
            }) ?? new Collection();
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

        list($firstColumns, $custom_columns, $lastColumns) = $columnDefines;
        foreach (collect($records)->chunk(static::PRELOAD_WINDOW) as $window) {
            $this->preloadReferenceValues($window, $columnDefines);

            foreach ($window as $record) {
                $body_items = [];
                // add items
                $body_items = array_merge($body_items, $this->getBodyItems($record, $firstColumns));
                $body_items = array_merge($body_items, $this->getBodyItems($record, $custom_columns, "value.", ConditionType::COLUMN));
                $body_items = array_merge($body_items, $this->getBodyItems($record, $lastColumns));

                $bodies[] = $body_items;
            }
        }

        return $bodies;
    }

    /**
     * Load the records referenced by one window of rows (select_table export column, parent id) in a few batches,
     * so that getSelectTableExportValue() / getParentExportValue() are answered from the request cache.
     * Only a cache warm-up: values that are not preloaded are queried one by one as before.
     *
     * @param iterable<mixed> $records
     * @param array<mixed> $columnDefines
     * @return void
     */
    protected function preloadReferenceValues($records, $columnDefines)
    {
        ExportReferencePreload::preload($this->custom_table, $records, $columnDefines);
    }

    /**
     * get export body items
     */
    // @phpstan-ignore-next-line
    protected function getBodyItems($record, $columns, $array_header_key = null, $view_column_type = ConditionType::SYSTEM)
    {
        $body_items = [];
        // the values of a record ("value"), read once per row, not once per column through Eloquent
        $readsValues = $array_header_key === "value." && $record instanceof CustomValue;
        $values = null;
        $valuesRead = false;
        foreach ($columns as $column) {
            // a custom column: its value from the values of the row, as array_get($record, "value.<name>") gives it
            if ($readsValues && $column instanceof CustomColumn) {
                $info = $this->exportColumnInfo($column);
                if ($info['simple_name']) {
                    if (!$valuesRead) {
                        $values = $record->value;
                        $valuesRead = true;
                    }
                    $body_items[] = $this->getBodyValue(is_array($values) ? ($values[$info['name']] ?? null) : null, $column, $view_column_type, $record);
                    continue;
                }
            }

            // get key.
            if (is_array($column) || $column instanceof CustomColumn) {
                $key = (isset($array_header_key) ? $array_header_key : "").array_get($column, 'column_name');
            } else {
                $key = (isset($array_header_key) ? $array_header_key : "").$column;
            }

            $value = $this->getBodyValue(array_get($record, $key), $column, $view_column_type, $record);
            $body_items[] = $value;
        }
        return $body_items;
    }

    /**
     * What the export needs to know of a custom column (its name, its type, whether it is encrypted), worked out once
     * per column, not once per cell: each of them is a read through Eloquent, the options a json decoded each time.
     * Kept with the column object while it lives (the columns of the table are the same objects for all the rows).
     *
     * @return array{name: string, simple_name: bool, type: mixed, encrypted: bool, datetime: bool, attachment: bool, select_table: bool, decimal: bool}
     */
    protected function exportColumnInfo(CustomColumn $column): array
    {
        if ($this->exportColumnInfos === null) {
            $this->exportColumnInfos = new \WeakMap();
        }
        $info = $this->exportColumnInfos[$column] ?? null;
        if ($info !== null) {
            return $info;
        }
        $name = strval(array_get($column, 'column_name'));
        $type = array_get($column, 'column_type');
        $info = [
            'name' => $name,
            // a name with a dot is read by array_get() as a path: left to it
            'simple_name' => $name !== '' && strpos($name, '.') === false,
            'type' => $type,
            'encrypted' => EncryptedColumns::isEncrypted($column),
            'datetime' => $type == ColumnType::DATETIME,
            'attachment' => boolval(ColumnType::isAttachment($type)),
            'select_table' => boolval(ColumnType::isSelectTable($type)),
            'decimal' => in_array($type, [ColumnType::DECIMAL, ColumnType::CURRENCY], true),
        ];
        $this->exportColumnInfos[$column] = $info;
        return $info;
    }

    /**
     * Get body value
     *
     * @param $values
     * @param $column
     * @param $view_column_type
     * @param $record
     * @return int|mixed|string|null
     */
    // @phpstan-ignore-next-line
    protected function getBodyValue($values, $column, $view_column_type, $record)
    {
        if (is_nullorempty($values)) {
            return null;
        }

        // the type of a custom column, once per cell (and for a column object, once per column: exportColumnInfo)
        $info = null;
        if ($view_column_type == ConditionType::COLUMN) {
            if ($column instanceof CustomColumn) {
                $info = $this->exportColumnInfo($column);
            } else {
                $type = array_get($column, 'column_type');
                $info = [
                    'encrypted' => false,
                    'datetime' => $type == ColumnType::DATETIME,
                    'attachment' => boolval(ColumnType::isAttachment($type)),
                    'select_table' => boolval(ColumnType::isSelectTable($type)),
                    'decimal' => in_array($type, [ColumnType::DECIMAL, ColumnType::CURRENCY], true),
                ];
            }
        }

        $convertValueFunc = function ($value, $column, $view_column_type) use ($record, $info) {
            // an export in the time zone of the user: the date and times in it (ISS02835)
            if (UserTimezone::dataAsUser()) {
                if ($info !== null && $info['datetime']) {
                    return UserTimezone::formatToUser($value);
                }
                if ($view_column_type == ConditionType::SYSTEM && in_array($column, ['created_at', 'updated_at', 'deleted_at'], true)) {
                    return UserTimezone::formatToUser($value);
                }
            }

            // if $view_column_type is column, get customcolumn
            if ($info !== null) {
                // an encrypted column is exported masked (ISS00148)
                if ($info['encrypted'] && $column instanceof CustomColumn) {
                    return EncryptedColumns::masked($column, $value);
                }

                // if attachment, set url
                if ($info['attachment']) {
                    return ExmentFile::getUrl($value);
                }

                // if select table and has select_export_column_id, change value
                elseif ($info['select_table']) {
                    return $this->getSelectTableExportValue($column, $value);
                }

                // a decimal stored by an earlier version in the exponent form ("5.0E-5"): its plain digits
                elseif ($info['decimal']) {
                    return \Exceedone\Exment\Services\DecimalText::plainIfExponent($value);
                }
            }

            // export parent id
            elseif ($view_column_type == ConditionType::SYSTEM && $column == 'parent_id') {
                return $this->getParentExportValue($value, array_get($record, 'parent_type'));
            }

            return $value;
        };

        if (!is_array($values)) {
            return $convertValueFunc($values, $column, $view_column_type);
        }

        // if array convert value and append comma
        return collect($values)->map(function ($value) use ($convertValueFunc, $column, $view_column_type) {
            return $convertValueFunc($value, $column, $view_column_type);
        })->filter(function ($value) {
            // only what is empty is left out: "0" is a choice
            return $value !== false && !is_nullorempty($value);
        })->implode(",");
    }

    /**
     * Get select target value. Convert to export_column_id
     *
     * @param CustomColumn $column
     * @param string|int|null $value export id
     * @return mixed
     */
    protected function getSelectTableExportValue($column, $value)
    {
        if (is_nullorempty($value)) {
            return $value;
        }

        $select_export_column_id = array_get($column, 'options.select_export_column_id');
        if (is_nullorempty($select_export_column_id)) {
            return $value;
        }

        $select_target_table = $column->select_target_table;
        if (is_nullorempty($select_target_table)) {
            return $value;
        }

        $select_custom_value = $select_target_table->getValueModel($value);
        if (is_nullorempty($select_custom_value)) {
            return $value;
        }

        return $select_custom_value->getValue($select_export_column_id, true);
    }

    /**
     * Get parent target value. Convert to export_column_id
     *
     * @param string|int|null $value export id
     * @param string|int|CustomTable|null $parent_table
     * @return mixed
     */
    protected function getParentExportValue($value, $parent_table)
    {
        if (is_nullorempty($value) || is_nullorempty($parent_table)) {
            return $value;
        }

        // get relation
        $relation = CustomRelation::getRelationByParentChild($parent_table, $this->custom_table);
        if (!isset($relation)) {
            return $value;
        }

        $parent_export_column_id = array_get($relation, 'options.parent_export_column_id');
        if (is_nullorempty($parent_export_column_id)) {
            return $value;
        }

        $parent_table = CustomTable::getEloquent($parent_table);
        if (is_nullorempty($parent_table)) {
            return $value;
        }

        $parent_custom_value = $parent_table->getValueModel($value);
        if (is_nullorempty($parent_custom_value)) {
            return $value;
        }

        return $parent_custom_value->getValue($parent_export_column_id, true);
    }
}
