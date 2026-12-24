<?php

namespace Exceedone\Exment\Services\DataImportExport\Actions\Import;

use Exceedone\Exment\Services\DataImportExport\Providers\Import;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Enums\RelationType;

class CustomTableAction implements ActionInterface
{
    use SavesRows;

    /**
     * target custom table
     */
    // @phpstan-ignore-next-line
    protected $custom_table;

    /**
     * custom_table's relations
     */
    // @phpstan-ignore-next-line
    protected $relations;

    /**
     * import data filter
     */
    // @phpstan-ignore-next-line
    protected $filter;

    // @phpstan-ignore-next-line
    protected $primary_key;

    /**
     * The IDs in the file of the new records of the sheet of the parents that were not saved.
     *
     * @var array<int, true>
     */
    private $parentsNotSaved = [];

    // @phpstan-ignore-next-line
    public function __construct($args = [])
    {
        $this->custom_table = array_get($args, 'custom_table');
        $this->filter = array_get($args, 'filter');

        // get relations
        $this->relations = CustomRelation::getRelationsByParent($this->custom_table);

        $this->primary_key = array_get($args, 'primary_key', 'id');
    }

    /**
     * Import and validate the divided data
     *
     * @param array $datalist
     * @param array $options
     * @return array
     */
    // @phpstan-ignore-next-line
    public function importChunk($datalist, $options = [])
    {
        $messages = [];
        $data_import_cnt = 0;
        $parent_provider = null;
        $refused = [];

        foreach ($datalist as $table_name => &$data) {
            if ($table_name == Define::SETTING_SHEET_NAME) {
                continue;
            }

            // get setting info
            if (array_has($datalist, Define::SETTING_SHEET_NAME)) {
                $settings = $this->getImportTableSetting($datalist[Define::SETTING_SHEET_NAME], $table_name);
                $options['setting'] = $settings;
            }

            $provider = $this->getProvider($table_name);
            if (!isset($provider)) {
                continue;
            }
            if ($table_name == $this->custom_table->table_name) {
                $parent_provider = $provider;
            }

            $import_loop_count = 0;
            $take = $options['take'] ?? 100;
            $table_import_cnt = 0;
            while (true) {
                $options['row_start'] = ($import_loop_count * $take) + 1;
                $options['row_end'] = (($import_loop_count + 1) * $take);

                // get target data and model list
                $dataObject = $provider->getDataObject($data, $options);
                // check has data
                if (empty($dataObject)) {
                    break;
                }
                // only commands come here (importBackground), and exment:import finds the records by their ID: a child sheet
                // before the sheet of its parents is not re-pointed
                $dataObject = $this->pointToRecords($dataObject, $table_name, $parent_provider, $options['setting'] ?? [], $child_errors);

                // execute command: the rows of this chunk, not a range past the last row (the sheet
                // has 2 lines of headers before the rows)
                if (is_countable($data)) {
                    $options['row_end'] = min($options['row_end'], max($options['row_start'], count($data) - 2));
                }
                if (isset($options['command'])) {
                    $options['command']->line(exmtrans(
                        'command.import.file_row_info',
                        $options['file_name'] ?? null,
                        $table_name,
                        // @phpstan-ignore-next-line
                        $options['row_start'] ?? null,
                        // @phpstan-ignore-next-line
                        $options['row_end'] ?? null
                    ));
                }

                // validate data
                list($data_import, $error_data) = $provider->validateImportData($dataObject);
                $error_data = array_merge($this->takenIdErrors($provider, $dataObject), $child_errors, $error_data ?? []);

                // if has error data, return error data
                if (count($error_data) > 0) {
                    $error_msg = [];
                    if ($table_import_cnt > 0) {
                        $messages[] = $table_name.':'.$table_import_cnt;
                    }
                    if (count($messages) > 0) {
                        $error_msg[] = exmtrans('command.import.error_info_ex', implode(',', $messages));
                    }
                    $error_msg[] = exmtrans('command.import.error_info');
                    $error_msg[] = implode("\r\n", $error_data);

                    // execute command
                    if (isset($options['command'])) {
                        $options['command']->error(exmtrans(
                            'command.import.file_row_error',
                            $options['file_name'] ?? null,
                            $table_name,
                            $options['row_start'],
                            $options['row_end'],
                            implode("\r\n", $error_msg)
                        ));
                    }

                    return [
                        'result' => false,
                    ];
                }

                try {
                    $notSaved = $this->saveSheet($provider, $table_name, $data_import, $data_import_cnt, function (string $message) use ($options) {
                        if (isset($options['command'])) {
                            $options['command']->error($message);
                        }
                    });
                } finally {
                    // per chunk, and also when a row throws: earlier rows stay written
                    if (is_object($provider) && method_exists($provider, 'afterImportData')) {
                        $provider->afterImportData();
                    }
                }

                // $get_index++;
                foreach ($notSaved as $line => $message) {
                    // the lines are of one file; an xlsx file with several sheets says the sheet too
                    $refused[count($datalist) > 1 ? "$table_name:$line" : $line] = $message;
                }
                $data_import_cnt += count($data_import) - count($notSaved);
                $table_import_cnt += count($data_import) - count($notSaved);
                $import_loop_count++;

                // Clear Select table's request session
                $reauestSessionKeys = System::getRequestSessionKeys();
                foreach ($reauestSessionKeys as $reauestSessionKey) {
                    if (strpos($reauestSessionKey, Define::SYSTEM_KEY_SESSION_IMPORT_KEY_VALUE_PREFIX) !== false) {
                        System::clearRequestSession($reauestSessionKey);
                    }
                }
            }

            if (isset($options['command']) && $provider instanceof Import\DefaultTableProvider && ($count = $provider->getOtherIdCount()) > 0) {
                $options['command']->line('    - ' . exmtrans('custom_value.import.message.id_of_file_not_used', ['count' => $count]));
            }
        }

        if (count($refused) > 0) {
            if (isset($options['command'])) {
                $options['command']->error($this->notAllSaved($data_import_cnt, $refused));
            }
            return [
                'result' => false,
                'data_import_cnt' => $data_import_cnt,
            ];
        }

        return [
            'result' => true,
            'data_import_cnt' => $data_import_cnt,
        ];
    }

    // @phpstan-ignore-next-line
    public function import($datalist, $options = [])
    {
        // get target data and model list
        $sheets = [];
        $data_imports = [];

        foreach ($datalist as $table_name => &$data) {
            if ($table_name == Define::SETTING_SHEET_NAME) {
                continue;
            }

            // get setting info
            if (array_has($datalist, Define::SETTING_SHEET_NAME)) {
                $settings = $this->getImportTableSetting($datalist[Define::SETTING_SHEET_NAME], $table_name);
                $options['setting'] = $settings;
            }

            //$target_table = $data['custom_table'];
            $provider = $this->getProvider($table_name);
            if (!isset($provider)) {
                continue;
            }

            $sheets[$table_name] = [
                'provider' => $provider,
                'dataObject' => $provider->getDataObject($data, $options),
                'setting' => $options['setting'] ?? [],
            ];
        }

        // all sheets are read first: a child sheet may stand before the sheet of its parents
        $parent_provider = $sheets[$this->custom_table->table_name]['provider'] ?? null;
        foreach (array_keys($sheets) as $table_name) {
            $provider = $sheets[$table_name]['provider'];
            $dataObject = $this->pointToRecords($sheets[$table_name]['dataObject'], $table_name, $parent_provider, $sheets[$table_name]['setting'], $child_errors);
            // the rows of a sheet are not kept longer than they are needed
            unset($sheets[$table_name]);

            // validate data
            list($data_import, $error_data) = $provider->validateImportData($dataObject);
            $error_data = array_merge($this->takenIdErrors($provider, $dataObject), $child_errors, $error_data ?? []);

            // if has error data, return error data
            if (count($error_data) > 0) {
                return response([
                    'result' => false,
                    'toastr' => exmtrans('common.message.import_error'),
                    'errors' => ['import_error_message' => ['type' => 'input', 'message' => implode("\r\n", $error_data)]],
                ], 400);
            }
            $data_imports[] = [
                // a file with several sheets has a line 3 in each
                'sheet' => count($datalist) > 1 ? "$table_name:" : '',
                'table_name' => $table_name,
                'provider' => $provider,
                'data_import' => $data_import
            ];
        }

        // child rows of new records wait for them: only then it is known whether the parent is saved
        $isMain = fn ($data_import) => $data_import['table_name'] == $this->custom_table->table_name;
        if (count(array_filter($data_imports, fn ($data_import) => $isMain($data_import) && count($this->newIds($data_import['data_import'])) > 0)) > 0) {
            usort($data_imports, fn ($a, $b) => $isMain($b) <=> $isMain($a));
        }

        $saved = 0;
        $otherIds = 0;
        $refused = [];
        foreach ($data_imports as $data_import) {
            // execute imoport
            $provider = $data_import['provider'];
            try {
                $stopped = null;
                try {
                    $notSaved = $this->saveSheet($provider, $data_import['table_name'], $data_import['data_import'], $saved, function (string $message) use (&$stopped) {
                        $stopped = $message;
                    });
                } catch (\Throwable $ex) {
                    if ($stopped === null) {
                        throw $ex;
                    }
                    \Log::error($ex);
                    return response([
                        'result' => false,
                        'toastr' => exmtrans('common.message.import_error'),
                        'errors' => ['import_error_message' => ['type' => 'input', 'message' => $data_import['sheet'] . $stopped]],
                    ], 400);
                }
                $saved += count($data_import['data_import']) - count($notSaved);
                $otherIds += count(array_filter($data_import['data_import'], fn ($row) => ($row['other_id'] ?? false) && !isset($notSaved[$row['line']])));
                foreach ($notSaved as $line => $message) {
                    $refused[$data_import['sheet'] . $line] = $message;
                }
            } finally {
                // also when a row throws: earlier rows stay written
                if (is_object($provider) && method_exists($provider, 'afterImportData')) {
                    $provider->afterImportData();
                }
            }
        }

        $messages = $otherIds > 0 ? [exmtrans('custom_value.import.message.id_of_file_not_used', ['count' => $otherIds])] : [];
        if (count($refused) > 0) {
            return response([
                'result' => false,
                'toastr' => exmtrans('common.message.import_error'),
                'errors' => ['import_error_message' => ['type' => 'input', 'message' => implode("\r\n", array_merge([$this->notAllSaved($saved, $refused)], $messages))]],
            ], 400);
        }

        return [
            'result' => true,
            'toastr' => implode('<br />', array_merge([exmtrans('common.message.import_success')], $messages)),
        ] + (count($messages) > 0 ? ['toastrStay' => true] : []);
    }

    /**
     * The rows of a child sheet or of a sheet of n:n relations name their parent by its ID in the file. When the parent is
     * in the file too and was found by its key, they get the ID of that record. A parent named by another column (the sheet
     * of the settings) is the ID of a record already.
     *
     * @param array<int, mixed> $dataObject
     * @param string $table_name
     * @param mixed $parent_provider
     * @param array<mixed> $setting
     * @param array<int, string>|null $errors the child rows whose ID is another child row's
     * @return array<int, mixed>
     */
    protected function pointToRecords($dataObject, $table_name, $parent_provider, $setting, &$errors = null)
    {
        $errors = [];
        if ($table_name == $this->custom_table->table_name) {
            return $dataObject;
        }
        // null: the file has no sheet of the parents
        $parents = $parent_provider instanceof Import\DefaultTableProvider ? $parent_provider : null;
        $byId = count(array_filter($setting, function ($item) {
            return array_get($item, 'column_name') == Define::PARENT_ID_NAME && !is_nullorempty(array_get($item, 'target_column_name'));
        })) === 0;

        foreach ($dataObject as $line_no => &$row) {
            // the file of another site has the child IDs of that site: this one found a child row of ours. Its SUUID tells,
            // whatever the IDs of the parents are. Without a SUUID the sheet of the parents tells. In a file of the same site
            // the row is moved. (n:n relations have no model)
            $child = $row['model'] ?? null;
            $child = isset($child) && $child->exists ? $child : null;
            $suuid = strval($row['data']['suuid'] ?? '');
            $another = isset($child) && $suuid !== '' && $suuid !== strval($child->suuid);

            // a sheet of n:n relations has no parent_type
            if (isset($parents) && array_key_exists('parent_id', $row['data'])
                && ($row['data']['parent_type'] ?? $this->custom_table->table_name) == $this->custom_table->table_name) {
                $id = $row['data']['parent_id'];
                $new = $byId && $parents->isNewId($id);
                $row['data']['parent_id'] = $id = $byId ? $parents->idOfRecord($id) : $id;
                $another = $another || (isset($child) && ($new
                    || ($child->parent_id != $id && ($parents->hasOtherIdInFile($child->parent_id) || $parents->hasOtherIdInFile($id)))
                    || ($suuid === '' && ($parents->hasOtherSuuidInFile($child->parent_id) || $parents->hasOtherSuuidInFile($id)))));
            }
            if ($another) {
                $errors[] = sprintf(exmtrans('custom_value.import.import_error_format'), $line_no + 1, exmtrans('custom_value.import.message.child_id_of_another'));
            }
        }
        unset($row);
        return $dataObject;
    }

    /**
     * @param array<int, mixed> $rows
     * @return array<int, int> index of the row => ID in the file, of the new records
     */
    private function newIds(array $rows): array
    {
        return array_filter(array_map(fn ($row) => isset($row['model']) && !$row['model']->exists ? intval(array_get($row['data'], 'id')) : 0, $rows));
    }

    /**
     * Save the rows of a sheet. The child rows and n:n relations of a new parent that was not saved are not saved either:
     * they would be of no record.
     *
     * @param \Exceedone\Exment\Services\DataImportExport\Providers\Import\ProviderBase $provider
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, string> as saveRows()
     */
    private function saveSheet($provider, string $table_name, array $rows, int $before, \Closure $say): array
    {
        $isMain = $table_name == $this->custom_table->table_name;
        foreach ($isMain ? [] : $rows as $index => $row) {
            // a record of another table can have the same ID; n:n relations have no parent_type
            $type = $row['data']['parent_type'] ?? null;
            if ((is_nullorempty($type) || $type == $this->custom_table->table_name) && isset($this->parentsNotSaved[intval($row['data']['parent_id'] ?? 0)])) {
                $rows[$index]['not_saved'] = strval(exmtrans('custom_value.import.message.parent_not_saved'));
            }
        }
        $notSaved = $this->saveRows($provider, $rows, $before, $say);
        foreach ($isMain && count($notSaved) > 0 ? $this->newIds($rows) : [] as $index => $id) {
            if (isset($notSaved[$rows[$index]['line']])) {
                $this->parentsNotSaved[$id] = true;
            }
        }
        return $notSaved;
    }

    /**
     * @param mixed $provider
     * @param array<int, mixed> $rows
     * @return array<int, string>
     */
    private function takenIdErrors($provider, array $rows): array
    {
        return $provider instanceof Import\DefaultTableProvider ? $provider->takenIdErrors($rows) : [];
    }

    /**
     * filter only custom_table or relations datalist.
     */
    // @phpstan-ignore-next-line
    public function filterDatalist($datalist)
    {
        // get tablenames
        $table_names = [];
        if (isset($this->custom_table)) {
            $table_names[] = $this->custom_table->table_name;
        }

        foreach ($this->relations as $relation) {
            $table_names[] = $relation->getSheetName();
        }

        $table_names[] = Define::SETTING_SHEET_NAME;

        return collect($datalist)->filter(function ($data, $keyname) use ($table_names) {
            return in_array($keyname, $table_names);
        })->toArray();
    }

    /**
     * get provider
     */
    // @phpstan-ignore-next-line
    public function getProvider($keyname)
    {
        // get providers
        if ($keyname == $this->custom_table->table_name) {
            return new Import\DefaultTableProvider([
                'custom_table' => $this->custom_table,
                'primary_key' => $this->primary_key,
                'filter' => $this->filter,
            ]);
        } else {
            // get relations
            foreach ($this->relations as $relation) {
                if ($keyname != $relation->getSheetName()) {
                    continue;
                }
                if ($relation->relation_type == RelationType::MANY_TO_MANY) {
                    return new Import\RelationPivotTableProvider([
                        'relation' => $relation,
                    ]);
                } else {
                    return new Import\DefaultTableProvider([
                        'custom_table' => $relation->child_custom_table,
                        'primary_key' => 'id',
                        'filter' => $this->filter,
                    ]);
                }
            }
        }
    }

    // Import Modal --------------------------------------------------

    /**
     * get import modal endpoint. not contains "import" and "admin"
     */
    // @phpstan-ignore-next-line
    public function getImportEndpoint()
    {
        return url_join('data', $this->custom_table->table_name);
    }

    // @phpstan-ignore-next-line
    public function getImportHeaderViewName()
    {
        return $this->custom_table->table_view_name;
    }

    /**
     * get primary key list.
     */
    // @phpstan-ignore-next-line
    public function getPrimaryKeys()
    {
        // default list
        $keys = getTransArray(Define::CUSTOM_VALUE_IMPORT_KEY, "custom_value.import.key_options");

        // get columns where "unique" options is true.
        $columns = $this->custom_table
            ->custom_columns()
            ->whereIn('options->unique', ["1", 1])
            ->pluck('column_view_name', 'column_name')
            ->toArray();
        // add key name "value.";
        $val_columns = [];
        foreach ($columns as $column_key => $column_value) {
            $val_columns['value.'.$column_key] = $column_value;
        }

        // merge
        $keys = array_merge($keys, $val_columns);

        return $keys;
    }

    /**
     * set_import_modal_items. it sets at form footer
     */
    // @phpstan-ignore-next-line
    public function setImportModalItems(&$form)
    {
        $form->hidden('custom_table_name')->default($this->custom_table->table_name);
        $form->hidden('custom_table_suuid')->default($this->custom_table->suuid);
        $form->hidden('custom_table_id')->default($this->custom_table->id);

        return $this;
    }

    // @phpstan-ignore-next-line
    protected function getImportTableSetting($settingArray, $table_name)
    {
        if (count($settingArray) <= 2) {
            return [];
        }

        // get header
        $headers = $settingArray[0];

        $bodies = collect(array_slice($settingArray, 2))->filter(function ($setting) use ($table_name) {
            return count($setting) > 0 && $setting[0] == $table_name;
        })->toArray();

        $items = [];
        foreach ($bodies as $body) {
            $null_merge_array = collect(range(1, count($headers)))->map(function () {
                return null;
            })->toArray();
            $body = $body + $null_merge_array;
            $items[] = array_combine($headers, $body);
        }

        return $items;
    }
}
