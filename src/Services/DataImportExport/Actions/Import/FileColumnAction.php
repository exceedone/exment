<?php

namespace Exceedone\Exment\Services\DataImportExport\Actions\Import;

use Exceedone\Exment\Services\DataImportExport\Providers\Import;

/**
 * File column(image, file) import action
 */
class FileColumnAction implements ActionInterface
{
    use SavesRows;

    /**
     * File directory full path.
     *
     * @var string
     */
    protected $fileDirFullPath;

    /**
     * target custom table
     */
    // @phpstan-ignore-next-line
    protected $custom_table;

    // @phpstan-ignore-next-line
    public function __construct($args = [])
    {
        $this->custom_table = array_get($args, 'custom_table');
        $this->fileDirFullPath = array_get($args, 'fileDirFullPath');
    }


    // @phpstan-ignore-next-line
    public function importChunk($datalist, $options = [])
    {
        $messages = [];
        $data_import_cnt = 0;
        $refused = [];

        foreach ($datalist as $sheet => &$data) {
            $table_name = $this->custom_table->table_name;
            $provider = $this->getProvider($table_name);
            if (!isset($provider)) {
                continue;
            }

            $import_loop_count = 0;
            $take = $options['take'] ?? 1000;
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
                        $options['row_start'] ?? null,
                        $options['row_end'] ?? null
                    ));
                }

                // validate data
                list($data_import, $error_data) = $provider->validateImportData($dataObject);

                // if has error data, return error data
                if (is_array($error_data) && count($error_data) > 0) {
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

                $notSaved = $this->saveRows($provider, $data_import, $data_import_cnt, function (string $message) use ($options) {
                    if (isset($options['command'])) {
                        $options['command']->error($message);
                    }
                });
                foreach ($notSaved as $line => $message) {
                    // the lines are of one file; an xlsx file with several sheets says the sheet too
                    $refused[count($datalist) > 1 ? "$sheet:$line" : $line] = $message;
                }

                // $get_index++;
                $data_import_cnt += count($data_import) - count($notSaved);
                $table_import_cnt += count($data_import) - count($notSaved);
                $import_loop_count++;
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
    }

    /**
     * filter only custom_table or relations datalist.
     */
    // @phpstan-ignore-next-line
    public function filterDatalist($datalist)
    {
        return $datalist;
    }

    /**
     * get provider
     */
    // @phpstan-ignore-next-line
    public function getProvider($table_name)
    {
        return new Import\FileColumnProvider([
            'custom_table' => $this->custom_table,
            'fileDirFullPath' => $this->fileDirFullPath,
        ]);
    }
}
