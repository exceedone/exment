<?php

namespace Exceedone\Exment\Services\DataImportExport\Providers\Import;

use Carbon\Carbon;
use Exceedone\Exment\Services\DataImportExport\DataImportExportService;
use Exceedone\Exment\Enums\ErrorCode;
use Exceedone\Exment\Enums\ValidateCalledType;
use Exceedone\Exment\Model\CustomValueModelScope;
use Exceedone\Exment\Services\Storage\ReferenceId;
use Illuminate\Support\Facades\DB;

class DefaultTableProvider extends ProviderBase
{
    // @phpstan-ignore-next-line
    protected $custom_table;

    // @phpstan-ignore-next-line
    protected $custom_columns;

    // @phpstan-ignore-next-line
    protected $primary_key;

    // @phpstan-ignore-next-line
    protected $filter;

    /**
     * Select Table not found errors
     *
     * @var array
     */
    // @phpstan-ignore-next-line
    protected $selectTableNotFounds;

    /**
     * @var int
     */
    protected $oneRecordCreateCount = 0;

    /**
     * In-file unique check index. Only set while validateImportData() is running.
     *
     * @var ImportUniqueCheckIndex|null
     */
    protected $uniqueCheckIndex;

    /**
     * Immutable validation descriptors. Only set while validateImportData() is running.
     *
     * @var ImportValidationDescriptors|null
     */
    protected $validationDescriptors;

    /**
     * The rows found by their key whose ID in the file is not the ID of the record: ID in the file => ID of the record.
     *
     * @var array<int|string, int>
     */
    protected $idsOfRecords = [];

    /**
     * The records that have another ID in the file: a file of another site.
     *
     * @var array<int, true>
     */
    protected $otherIds = [];

    /**
     * The records that have another SUUID in the file: a file of another site, also when the IDs are the same.
     *
     * @var array<int, true>
     */
    protected $otherSuuids = [];

    /**
     * The IDs in the file of the new records (not found by their key).
     *
     * @var array<int|string, true>
     */
    protected $newIds = [];

    /**
     * How many rows were found by their key and had another ID or SUUID in the file.
     *
     * @var int
     */
    protected $otherIdCount = 0;

    // @phpstan-ignore-next-line
    public function __construct($args = [])
    {
        $this->custom_table = array_get($args, 'custom_table');

        $this->custom_columns = $this->custom_table->custom_columns_cache;

        $this->primary_key = array_get($args, 'primary_key', 'id');

        $this->filter = array_get($args, 'filter');

        $this->selectTableNotFounds = [];
    }

    /**
     * get data and object.
     * set matched model data
     */
    // @phpstan-ignore-next-line
    public function getDataObject($data, $options = [])
    {
        $headers = [];
        $value_customs = [];
        $primary_values = [];
        // the number of the record among the rows of data, from 1, also in a file imported in parts
        $records = [];
        $row_count = 0;

        foreach ($data as $line_no => $value) {
            // get header if $line_no == 0
            if ($line_no == 0) {
                $headers = $value;
                continue;
            }
            // continue if $line_no == 1
            elseif ($line_no == 1) {
                continue;
            }

            $row_count++;
            if (!$this->isReadRow($row_count, $options)) {
                continue;
            }

            // combine value
            $null_merge_array = collect(range(1, count($headers)))->map(function () {
                return null;
            })->toArray();
            $value = $value + $null_merge_array;
            $value_custom = array_combine($headers, $value);

            // filter data
            if ($this->filterData($value_custom)) {
                continue;
            }

            $value_customs[$line_no] = $value_custom;
            $records[$line_no] = $row_count;

            // get primary values
            $primary_values[] = array_get($value_custom, $this->primary_key);
        }

        // get all custom value for performance
        $models = $this->custom_table->getMatchedCustomValues($primary_values, $this->primary_key);

        // set all select table's value
        $this->custom_table->setSelectTableValues(collect($value_customs));

        $results = [];
        // parent lookups of this sheet / chunk only; released when this method returns
        $options['parentLookup'] = new ImportParentLookup($value_customs);
        foreach ($value_customs as $line_no => $value_custom) {
            $options['datalist'] = $value_customs;
            ///// convert data first.
            $value_custom = $this->dataProcessingFirst($value_custom, $records[$line_no], $options);

            // get model
            $modelName = getModelName($this->custom_table);
            // select $model using primary key and value
            $primary_value = array_get($value_custom, $this->primary_key);
            // if not exists, new instance
            if (is_nullorempty($primary_value)) {
                $model = new $modelName();
            }
            // if exists, firstOrNew
            else {
                // get model from models
                $model = array_get($models, strval($primary_value));
                if (!isset($model)) {
                    $model = new $modelName();
                }
            }
            if (!isset($model)) {
                continue;
            }
            $model->saved_notify(false);
            $count = $this->otherIdCount;
            $value_custom = $this->keepIdOfRecord($value_custom, $model);

            // the errors of the checks count from the key
            $results[$records[$line_no] - 1] = ['data' => $value_custom, 'model' => $model, 'line' => $line_no + 1, 'other_id' => $this->otherIdCount > $count];
        }

        return $this->withoutTakenSuuids($results);
    }

    /**
     * A record found by its key keeps its ID and its SUUID: those of the file (often of another site) are not used. Its
     * child rows, relations, files, shares, workflow and history point to the ID, and links have the SUUID.
     * When the key is the ID, the SUUID of the file is written as before.
     *
     * @param array<string, mixed> $data
     * @param \Exceedone\Exment\Model\CustomValue $model
     * @return array<string, mixed>
     */
    protected function keepIdOfRecord(array $data, $model): array
    {
        $id = array_get($data, 'id');
        if (is_scalar($id) && !is_null($same = ReferenceId::of($id)) && $same !== strval($id)) {
            // "12.0" is 12
            $data['id'] = $id = $same;
        }
        if (!$model->exists && $this->primary_key != 'id' && !is_nullorempty($id)) {
            $this->newIds[static::idKey($id)] = true;
        }
        if (!$model->exists) {
            return $data;
        }

        $suuid = array_get($data, 'suuid');
        $otherId = !is_nullorempty($id) && !(is_numeric($id) && $id == $model->id);
        $otherSuuid = !is_nullorempty($suuid) && strval($suuid) !== strval($model->suuid);
        if ($otherSuuid) {
            $this->otherSuuids[intval($model->id)] = true;
        }
        if ($this->primary_key == 'id') {
            return $data;
        }
        if ($otherId) {
            $this->idsOfRecords[static::idKey($id)] = intval($model->id);
            $this->otherIds[intval($model->id)] = true;
            $data['id'] = $model->id;
        }
        if ($otherSuuid) {
            $data['suuid'] = $model->suuid;
        }
        if ($otherId || $otherSuuid) {
            $this->otherIdCount++;
        }
        return $data;
    }

    /**
     * @param mixed $id an ID as the file has it (12, "12", "12.0")
     */
    protected static function idKey($id): string
    {
        return is_numeric($id) && $id == intval($id) ? strval(intval($id)) : strval($id);
    }

    /**
     * The ID of the record a row of this sheet was saved to, for the other sheets of the file which name the row by its ID
     * in the file. The same ID when the row was not found by its key, or is not in the sheet.
     *
     * @param mixed $id
     * @return mixed
     */
    public function idOfRecord($id)
    {
        return is_scalar($id) ? ($this->idsOfRecords[static::idKey($id)] ?? $id) : $id;
    }

    /**
     * The new rows whose ID is another record's, also one in the trash, or that of a row before. Saved, the first of them
     * would stop the import, with the rows before it saved: child rows that name it would be child rows of that record.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, string>
     */
    public function takenIdErrors(array $rows): array
    {
        $new = array_filter(array_map(fn ($row) => $row['model']->exists ? 0 : intval(array_get($row['data'], 'id')), $rows));
        $taken = $this->existing('id', $new);
        $errors = [];
        foreach ($new as $index => $id) {
            if (array_key_exists($id, $taken)) {
                $message = is_null($taken[$id]) ? 'id_taken' : 'id_taken_in_trash';
                $errors[] = sprintf(exmtrans('custom_value.import.import_error_format'), $index + 1, exmtrans("custom_value.import.message.$message"));
            }
            $taken += [$id => null];
        }
        return $errors;
    }

    /**
     * @param array<int, int|string> $values
     * @return array<int|string, string|null> the values that records have, also in the trash => deleted_at
     */
    private function existing(string $column, array $values): array
    {
        $found = [];
        foreach (array_chunk($values, 1000) as $chunk) {
            $found += DB::table(getDBTableName($this->custom_table))->whereIn($column, $chunk)->pluck('deleted_at', $column)->all();
        }
        return $found;
    }

    /**
     * A new record whose SUUID is another record's, or that of a row before, gets a new one: a child row imported again
     * without its ID. When the key is the SUUID it stays as it is.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function withoutTakenSuuids(array $rows): array
    {
        $suuids = $this->primary_key == 'suuid' ? [] : array_filter(array_map(fn ($row) => $row['model']->exists ? '' : strval(array_get($row['data'], 'suuid')), $rows));
        $taken = $this->existing('suuid', $suuids);
        foreach ($suuids as $index => $suuid) {
            if (array_key_exists($suuid, $taken)) {
                $rows[$index]['data']['suuid'] = null;
            }
            $taken += [$suuid => null];
        }
        return $rows;
    }

    /**
     * Whether the row with this ID in the file makes a new record.
     *
     * @param mixed $id
     */
    public function isNewId($id): bool
    {
        return is_scalar($id) && isset($this->newIds[static::idKey($id)]);
    }

    /**
     * Whether the record has another ID in the file.
     *
     * @param mixed $id the ID of the record
     */
    public function hasOtherIdInFile($id): bool
    {
        return isset($this->otherIds[intval($id)]);
    }

    /**
     * Whether the record has another SUUID in the file.
     *
     * @param mixed $id the ID of the record
     */
    public function hasOtherSuuidInFile($id): bool
    {
        return is_scalar($id) && isset($this->otherSuuids[intval($id)]);
    }

    public function getOtherIdCount(): int
    {
        return $this->otherIdCount;
    }

    /**
     * validate imported all data.
     * @param mixed $dataObjects
     * @return array
     */
    // @phpstan-ignore-next-line
    public function validateImportData($dataObjects)
    {
        if (count($this->selectTableNotFounds) > 0) {
            return [[], $this->selectTableNotFounds];
        }

        // the ids were converted after getDataObject() preloaded the raw values: load them in batches instead of one find() per id
        $this->preloadSelectTableValues($dataObjects);

        ///// get all table columns
        $validate_columns = $this->custom_table->custom_columns;

        $error_data = [];
        $success_data = [];
        // index for the in-file unique check, valid only for this data set (chunk / sheet)
        $this->uniqueCheckIndex = new ImportUniqueCheckIndex($dataObjects);
        // descriptors are valid only for this call: table definition, user and request must not change in between
        $this->validationDescriptors = new ImportValidationDescriptors();
        try {
            foreach ($dataObjects as $line_no => $value) {
                $check = $this->validateDataRow($line_no, $value, $validate_columns, $dataObjects);
                if ($check === true) {
                    $success_data[] = $value;
                } else {
                    $error_data = array_merge($error_data, $check);
                }
            }
        } finally {
            $this->uniqueCheckIndex = null;
            $this->validationDescriptors = null;
        }

        return [$success_data, $error_data];
    }

    /**
     * Preload the records referenced through select_table columns (see ImportSelectTablePreload). Protected so that
     * the harness can switch it off to compare with the previous step.
     *
     * @param mixed $dataObjects
     * @return void
     */
    protected function preloadSelectTableValues($dataObjects)
    {
        ImportSelectTablePreload::preload($this->custom_table, $dataObjects);
    }

    /**
     * validate data row
     *
     * @param int $line_no
     * @param array $dataAndModel
     * @param array $validate_columns
     * @param array $dataObjects
     * @return array|true
     */
    // @phpstan-ignore-next-line
    public function validateDataRow($line_no, $dataAndModel, $validate_columns, $dataObjects)
    {
        $data = array_get($dataAndModel, 'data');
        $model = array_get($dataAndModel, 'model');

        $errors = [];

        $validateRow = true;
        $code = null;

        
        if (isset($model) && !$model->exists && $this->custom_table->isOneRecord()) {
            $existingCount = $this->custom_table->getValueModel()->query()
                ->withoutGlobalScope(CustomValueModelScope::class)
                ->count();
            $totalAfterThisRow = ++$this->oneRecordCreateCount + $existingCount;
            if ($totalAfterThisRow > 1) {
                $code = ErrorCode::ONE_RECORD_ALREADY();
                $validateRow = false;
            }
        }

        // check create or update check
        // *Only check user object for batch
        if ($validateRow && isset($model) && !is_nullorempty(\Exment::user())) {
            if (!$model->exists && ($code = $this->custom_table->enableCreate()) !== true) {
                $validateRow = false;
            } elseif (array_key_value_exists('deleted_at', $data) && ($code = $model->enableDelete()) !== true) {
                $validateRow = false;
            } elseif ($model->exists && ($code = $model->enableEdit()) !== true) {
                $validateRow = false;
            }
        }

        if (!$validateRow && isset($code) && $code !== true) {
            $errors[] = sprintf(exmtrans('custom_value.import.import_error_format'), ($line_no+1), $code->getMessage());
        }

        if (isset($this->uniqueCheckIndex)) {
            $uniqueCheckOptions = [
                'uniqueCheckIndex' => $this->uniqueCheckIndex,
                'uniqueCheckRowKey' => $line_no,
                'uniqueCheckIgnoreIds' => $this->uniqueCheckIndex->getIgnoreIds(),
            ];
        } else {
            list($uniqueCheckSiblings, $uniqueCheckIgnoreIds) = $this->getUniqueCheckParams($line_no, $dataObjects);
            $uniqueCheckOptions = [
                'uniqueCheckSiblings' => $uniqueCheckSiblings,
                'uniqueCheckIgnoreIds' => $uniqueCheckIgnoreIds,
            ];
        }

        // execute validation
        $validator = $this->custom_table->validateValue(array_dot_reverse($data), $model, [
            'systemColumn' => true,
            'column_name_prefix' => 'value.',
            'appendKeyName' => true,
            'checkCustomValueExists' => false,
            'validateLock' => false,
            'calledType' => ValidateCalledType::IMPORT,
            'validationDescriptors' => $this->validationDescriptors,
        ] + $uniqueCheckOptions);

        if ($validator->fails()) {
            // create error message
            foreach ($validator->getMessages() as $message) {
                $errors[] = sprintf(exmtrans('custom_value.import.import_error_format'), ($line_no+1), implode(',', $message));
            }
            // return $errors;
        }

        if (!is_nullorempty($errors)) {
            return $errors;
        }
        return true;
    }

    /**
     * @param int $current_no
     * @param array $dataObjects
     * @return array
     */
    // @phpstan-ignore-next-line
    protected function getUniqueCheckParams($current_no, $dataObjects)
    {
        $siblings = [];
        $ignoreIds = [];

        foreach ($dataObjects as $line_no => $value) {
            if ($line_no != $current_no) {
                $siblings[] = array_get($value, 'data');
            }
            $model = array_get($value, 'model');
            if (isset($model) && !is_null($id = array_get($model, 'id'))) {
                $ignoreIds[] =  $id;
            }
        }
        return [$siblings, $ignoreIds];
    }

    /**
     *
     *
     * @param array $data
     * @return array
     */
    // @phpstan-ignore-next-line
    public function dataProcessing($data)
    {
        $data_custom = [];
        $value_arr = [];
        foreach ($data as $key => $value) {
            if (strpos($key, "value.") !== false) {
                $new_key = str_replace('value.', '', $key);
                $value_arr[$new_key] = is_nullorempty($value) ? null : preg_replace("/\\\\r\\\\n|\\\\r|\\\\n/", "\n", $value);
            } else {
                $data_custom[$key] = is_nullorempty($value) ? null : $value;
            }
        }
        $data_custom['value'] = $value_arr;
        return $data_custom;
    }


    /**
     * Data processing before getting model using imported data
     *
     * @param array $data
     * @param int $record_no the number of the record, from 1
     * @param array $options
     * @return array
     */
    // @phpstan-ignore-next-line
    public function dataProcessingFirst($data, $record_no, $options = [])
    {
        ///// convert data first.
        $options['errorCallback'] = function ($message, $key) use ($record_no) {
            $this->selectTableNotFounds[] = sprintf(exmtrans('custom_value.import.import_error_format'), $record_no, $message);
        };

        return DataImportExportService::processCustomValue($this->custom_columns, $data, $options);
    }

    /**
     * import data
     */
    // @phpstan-ignore-next-line
    public function importData($dataAndModel)
    {
        $data = array_get($dataAndModel, 'data');
        $model = array_get($dataAndModel, 'model');
        // select $model using primary key and value
        $primary_value = array_get($data, $this->primary_key);
        // if not exists, new instance
        if (is_nullorempty($primary_value)) {
            $isCreate = true;
        }
        // if exists, firstOrNew
        else {
            $isCreate = !$model->exists;
        }
        if (!isset($model)) {
            return;
        }

        // loop for data
        foreach ($data as $dkey => $dvalue) {
            $dvalue = is_nullorempty($dvalue) ? null : $dvalue;
            // if not exists column, continue
            if (!in_array($dkey, ['id', 'suuid', 'parent_id', 'parent_type', 'value', 'created_at', 'updated_at', 'deleted_at'])) {
                continue;
            }
            // setvalue function if key is value
            if ($dkey == 'value' && is_list($dvalue)) {
                $model->setValue($dvalue);
            }
            // if timestamps
            elseif (in_array($dkey, ['created_at', 'updated_at', 'deleted_at'])) {
                // if null, contiune
                if (is_nullorempty($dvalue)) {
                    continue;
                }
                // if not create and created_at, continue(because time back)
                if (!$isCreate && $dkey == 'created_at') {
                    continue;
                }
                // set as date
                $model->{$dkey} = Carbon::parse($dvalue);
            }
            // if id or suuid
            elseif (in_array($dkey, ['id', 'suuid'])) {
                // if null, contiune
                if (is_nullorempty($dvalue)) {
                    continue;
                }
                $model->{$dkey} = $dvalue;
            }
            // else, set
            else {
                $model->{$dkey} = $dvalue;
            }
        }

        // if not has deleted_at value, remove deleted_at value
        if (!array_key_value_exists('deleted_at', $data)) {
            $model->deleted_at = null;
        }

        // a file of another record (its address in the data) is copied: this record gets its own
        $saved = false;
        try {
            \ExmentDB::transaction(function () use ($model, $data) {
                \Exceedone\Exment\Services\SharedFiles::own($model, array_keys((array)array_get($data, 'value')));
                // save model
                $model->save();
            });
            $saved = true;
        } finally {
            \Exceedone\Exment\Services\SharedFiles::finish($saved);
        }

        return $model;
    }

    /**
     * check filter data
     */
    // @phpstan-ignore-next-line
    protected function filterData($value_custom)
    {
        $is_filter = false;
        if (is_array($this->filter) && count($this->filter) > 0) {
            foreach ($this->filter as $key => $list) {
                $value = array_get($value_custom, $key);
                if (!isset($value) || !in_array($value, $list)) {
                    $is_filter = true;
                    break;
                }
            }
        }
        return $is_filter;
    }
}
