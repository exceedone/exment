<?php

namespace Exceedone\Exment\Services\DataImportExport;

use Exceedone\Exment\Exceptions\InvalidZipEntryException;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\PluginType;
use Exceedone\Exment\Enums\ExportImportLibrary;
use Exceedone\Exment\ColumnItems\ParentItem;
use Exceedone\Exment\Form\Widgets\ModalForm;
use Exceedone\Exment\Services\DataImportExport\Formats\FormatBase;
use Exceedone\Exment\Services\DataImportExport\Formats\SpOut\SpOut;
use Exceedone\Exment\Exceptions\ExportTooLargeException;
use Exceedone\Exment\Services\DataImportExport\Formats\SpOut\Xlsx;
use Exceedone\Exment\Services\UserTimezone;
use Exceedone\Exment\Services\DataImportExport\Providers\Import\ImportParentLookup;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Validator;

/**
 */
trait DataImportExportServiceTrait
{
    // @phpstan-ignore-next-line
    public static $queryName = '_export_';

    /**
     * csv or excel format string (xlsx, csv)
     */
    // @phpstan-ignore-next-line
    protected $format;

    /**
     * file base name
     */
    // @phpstan-ignore-next-line
    protected $filebasename;

    /**
     * import action.
     */
    // @phpstan-ignore-next-line
    protected $importAction;

    /**
     * export action.
     */
    // @phpstan-ignore-next-line
    protected $exportAction;

    /**
     * view export action.
     */
    // @phpstan-ignore-next-line
    protected $viewExportAction;

    /**
     * plugin export action.
     */
    // @phpstan-ignore-next-line
    protected $pluginExportAction;

    // @phpstan-ignore-next-line
    public function __construct($args = [])
    {
        $this->format = static::getFormat($args);

        if (array_has($args, 'grid')) {
            $this->setGrid(array_get($args, 'grid'));
        }
    }

    // @phpstan-ignore-next-line
    public function format($format = null)
    {
        if (!func_num_args()) {
            return $this->format;
        }

        $this->format = static::getFormat($format);

        return $this;
    }

    // @phpstan-ignore-next-line
    public function filebasename($filebasename = null)
    {
        if (!func_num_args()) {
            return $this->filebasename;
        }

        $this->filebasename = $filebasename;

        return $this;
    }

    // @phpstan-ignore-next-line
    protected static function getFormat($args = []): string
    {
        if ($args instanceof FormatBase) {
            return $args->getFormat();
        }

        if ($args instanceof UploadedFile) {
            $format = $args->extension();
            if ($args->getClientMimeType() === "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet") {
                $format = "xlsx";
            }
        } elseif (is_string($args)) {
            $format = $args;
        } elseif (array_has($args, 'format')) {
            $format = array_get($args, 'format');
        } else {
            $format = app('request')->input('format');
        }

        if (is_null($format)) {
            $format = 'xlsx';
        }

        return $format;
    }

    protected function getFormatClass(string $library, bool $isExport): FormatBase
    {
        if ($isExport) {
            if ($this->exportAction && method_exists($this->exportAction, 'getFormatClass')) {
                // @phpstan-ignore-next-line
                return $this->exportAction->getFormatClass($this->format, $library);
            }
        } else {
            if ($this->importAction && method_exists($this->importAction, 'getFormatClass')) {
                // @phpstan-ignore-next-line
                return $this->importAction->getFormatClass($this->format, $library);
            }
        }

        return FormatBase::getFormatClass($this->format, $library, $isExport);
    }

    // @phpstan-ignore-next-line
    public function importAction($importAction)
    {
        $this->importAction = $importAction;

        return $this;
    }

    // @phpstan-ignore-next-line
    public function exportAction($exportAction)
    {
        $this->exportAction = $exportAction;

        return $this;
    }

    // @phpstan-ignore-next-line
    public function viewExportAction($viewExportAction)
    {
        $this->viewExportAction = $viewExportAction;

        return $this;
    }

    // @phpstan-ignore-next-line
    public function pluginExportAction($pluginExportAction)
    {
        $this->pluginExportAction = $pluginExportAction;

        return $this;
    }

    /**
     * execute export
     */
    public function export()
    {
        \Exment::setTimeLimitLong();

        $formatObj = $this->getFormatClass(ExportImportLibrary::PHP_SPREAD_SHEET, true);

        // get export action type
        $action = request()->get('action');

        if ($action == 'plugin_export' && isset($this->pluginExportAction)) {
            return $this->pluginExportAction->execute();
        }

        try {
            // a file in the Excel format too large to be made: not started, the list tells why
            $this->checkExportSize(
                ($action == 'view_export' && isset($this->viewExportAction)) ? $this->viewExportAction : $this->exportAction,
                $formatObj
            );

            // the date and times in the time zone of the site, or of the user when chosen (ISS02835).
            // The rows are read while the file is written (exportDatalist), so the file is made inside.
            $files = UserTimezone::runData(request()->get('timezone') === 'user', function () use ($action, $formatObj) {
                if ($action == 'view_export' && isset($this->viewExportAction)) {
                    $datalist = $this->exportDatalist($this->viewExportAction);
                } else {
                    $datalist = $this->exportDatalist($this->exportAction);
                }

                return $formatObj
                    ->datalist($datalist)
                    ->filebasename(convert_to_valid_filename($this->exportAction->filebasename()))
                    ->createFile();
            });

            /** @phpstan-ignore-next-line  */
            $formatObj->sendResponse($files);
        } finally {
            // also after a refusal or an exception: the process can go on with other work
            ExportMemory::end();
        }
    }

    /**
     * Stop an export in the Excel format before it starts, when the data is too large for it.
     *
     * The xlsx of PhpSpreadsheet is made in memory, every cell of every row, before it is saved: a
     * very large table stops on the memory limit of PHP, and the user got an error page instead
     * of a file. The size is known before the rows are read (the ids of the rows are read first,
     * ExportBatchReader), so it is checked here: more than "exment.export_xlsx_max_cells" cells
     * (the rows x the columns of the first sheet; 0: no limit) is not started. More rows than a
     * sheet of Excel holds is not started either, with any writer. CSV is not checked: it is
     * written a batch of rows at a time.
     *
     * Not checked when the size is not known before (the current page, a summary, an action of
     * its own).
     *
     * @param mixed $exportAction
     * @throws ExportTooLargeException
     */
    protected function checkExportSize($exportAction, FormatBase $formatObj): void
    {
        if (!in_array($formatObj->getFormat(), ['xlsx', 'excel'], true)) {
            return;
        }
        if (!($formatObj instanceof SpOut)) {
            ExportMemory::start();
        }
        if (!is_object($exportAction) || !method_exists($exportAction, 'estimateSize')) {
            return;
        }
        $size = $exportAction->estimateSize();
        if (!is_array($size)) {
            return;
        }
        [$rows, $columns] = [intval($size[0] ?? 0), intval($size[1] ?? 0)];
        $cells = $rows * $columns;

        // made in memory (PhpSpreadsheet): the limit of the site. The writer of openspout
        // (EXMENT_EXPORT_LIBRARY=SP_OUT) writes the rows as they come, and is not limited here.
        $max = static::xlsxMaxCells();
        $inMemory = !($formatObj instanceof SpOut);
        $overCells = $inMemory && $max > 0 && $cells > $max;

        if (!$overCells && $rows <= ExportTooLargeException::XLSX_MAX_ROWS) {
            return;
        }

        $message = strval(exmtrans('custom_value.export_xlsx_too_large', [
            'rows' => number_format($rows),
            'columns' => number_format($columns),
            'excel_rows' => number_format(ExportTooLargeException::XLSX_MAX_ROWS),
        ]));
        // how to raise the limit: to who can (an administrator, a command), and only when it is the limit of the site
        $user = \Exment::user();
        if ($overCells && $rows <= ExportTooLargeException::XLSX_MAX_ROWS && (is_null($user) || $user->isAdministrator())) {
            $message .= "\n" . strval(exmtrans('custom_value.export_xlsx_too_large_admin', ['max' => number_format($max)]));
        }

        throw new ExportTooLargeException($message, $rows, $columns, method_exists($exportAction, 'exportTableName') ? $exportAction->exportTableName() : null, $inMemory ? $max : 0);
    }

    /**
     * The cells of an xlsx export for each MB of the memory limit of PHP: more than the most that can be made, so only
     * an export that is sure to stop on the limit is refused. What a cell needs depends on the data: measured with
     * 512M and 1G, 1,250 to 1,800 cells for each MB with numbers and choices, 570 to 680 with texts of 200
     * characters, 1,650 to 2,000 with most of the columns empty.
     */
    public const XLSX_CELLS_PER_MB = 2200;

    /**
     * The most cells of an xlsx export made in memory ("exment.export_xlsx_max_cells"; 0: no limit). Not set: from
     * the memory limit of PHP (XLSX_CELLS_PER_MB for each MB: 2,252,800 for 1G), no limit when PHP has none.
     */
    public static function xlsxMaxCells(): int
    {
        $setting = config('exment.export_xlsx_max_cells');
        if (!is_null($setting) && $setting !== '') {
            return max(0, intval($setting));
        }
        $bytes = static::memoryLimitBytes(strval(ini_get('memory_limit')));
        if ($bytes <= 0) {
            return 0;
        }
        return intval(floor($bytes / 1048576 * static::XLSX_CELLS_PER_MB));
    }

    /**
     * The bytes of a memory_limit of PHP ("1G", "512M", "-1"): 0 for no limit.
     */
    public static function memoryLimitBytes(string $limit): int
    {
        $limit = trim($limit);
        if ($limit === '' || intval($limit) <= 0) {
            return 0;
        }
        $number = intval($limit);
        switch (strtolower(substr($limit, -1))) {
            case 'g':
                return $number * 1073741824;
            case 'm':
                return $number * 1048576;
            case 'k':
                return $number * 1024;
            default:
                return $number;
        }
    }

    /**
     * The sheets of an export. An action that can give its rows one at a time (datalistLazy: the
     * data of a table, a view) gives them while the file is written, a batch of records after
     * the other; the others give them all, as before.
     *
     * @param mixed $exportAction
     * @return mixed
     */
    protected function exportDatalist($exportAction)
    {
        if (is_object($exportAction) && method_exists($exportAction, 'datalistLazy')) {
            return $exportAction->datalistLazy();
        }
        return $exportAction->datalist();
    }

    /**
     * @param Request $request
     * @return mixed|void error message or success message etc...
     */
    public function import($request)
    {
        \Exment::setTimeLimitLong();

        /** @var Xlsx $formatObj */
        $formatObj = $this->getFormatClass(ExportImportLibrary::SP_OUT, false);

        // validate request
        if (($errors = $this->validateRequest($request)) !== true) {
            return [
                'result' => false,
                //'toastr' => exmtrans('common.message.import_error'),
                'errors' => $errors,
            ];
        }

        if ($request instanceof Request) {
            $import_plugin = $request->get('import_plugin');
            if (isset($import_plugin)) {
                return $this->customImport($import_plugin, $request->file('custom_table_file'), $request->get('custom_table_id'));
            }
        }

        $formatObj->filebasename($this->filebasename);

        // get table data
        try {
            $datalist = $formatObj->getDataTable($request);
        } catch (InvalidZipEntryException $ex) {
            // a refused zip is a user mistake, not a server fault: show it in the modal
            // instead of letting the exception turn into a blank 500.
            return [
                'result' => false,
                'toastr' => exmtrans('common.message.import_error'),
                'errors' => ['import_error_message' => ['type' => 'input', 'message' => $ex->getMessage()]],
            ];
        }

        // if over count, return over length
        if (is_int($datalist)) {
            return [
                'result' => false,
                'toastr' => exmtrans('common.message.import_error'),
                'errors' => ['import_error_message' => ['type' => 'input', 'message' => exmtrans('error.import_max_row_count', [
                    'count' => config('exment.import_max_row_count', 1000),
                ])]],
            ];
        }

        // filter data
        $datalist = $this->importAction->filterDatalist($datalist);
        if (!is_null($error = $formatObj->notDateError($datalist))) {
            return [
                'result' => false,
                'toastr' => exmtrans('common.message.import_error'),
                'errors' => ['import_error_message' => ['type' => 'input', 'message' => $error]],
            ];
        }

        if (count($datalist) == 0 || (count($datalist) == 1 && array_has($datalist, Define::SETTING_SHEET_NAME))) {
            return [
                'result' => false,
                'toastr' => exmtrans('common.message.import_error'),
                'errors' => ['import_error_message' => ['type' => 'input', 'message' => exmtrans('error.failure_import_file')]],
            ];
        }
        if (!is_null($error = $this->emptyTitlesError($datalist))) {
            return [
                'result' => false,
                'toastr' => exmtrans('common.message.import_error'),
                'errors' => ['import_error_message' => ['type' => 'input', 'message' => $error]],
            ];
        }

        // the date and times of the file in the time zone of the site, or of the user when chosen (ISS02835)
        $asUser = request()->get('import_timezone') === 'user';
        $response = UserTimezone::runData($asUser, function () use ($datalist) {
            return $this->importAction->import($datalist);
        });

        return $response;
    }


    /**
     * The error of a file whose row of titles, the one after the names of the columns, is empty: the first record would be
     * taken for the titles, or the titles further down for a record. The readers give that row also when it has no value.
     * A file without any record is imported as before (there is nothing to import).
     *
     * @param array<string, mixed> $datalist sheet or file => rows
     * @return string|null
     */
    protected function emptyTitlesError(array $datalist): ?string
    {
        $errors = [];
        foreach ($datalist as $name => $rows) {
            if (is_array($rows) && count($rows) > 2 && count(array_filter($rows[1], fn ($value) => !is_nullorempty($value))) === 0) {
                $errors[] = "$name: " . exmtrans('error.import_titles_empty');
            }
        }
        return count($errors) > 0 ? implode("\r\n", $errors) : null;
    }

    /**
     * @param string $file_path
     * @param array  $options
     * @return array error message or success message etc...
     */
    // @phpstan-ignore-next-line
    public function importBackground(\Illuminate\Console\Command $command, $file_name, $file_path, array $options = [])
    {
        \Exment::setTimeLimitLong();

        $formatObj = $this->getFormatClass(ExportImportLibrary::SP_OUT, false);
        $formatObj
            ->background()
            ->filebasename($this->filebasename);

        // append loop option
        $options['file_name'] = $file_name;
        $options['command'] = $command;

        // get table data
        /** @var Xlsx $formatObj */
        $datalist = $formatObj->getDataTable($file_path, $options);
        // filter data
        $datalist = $this->importAction->filterDatalist($datalist);
        if (!is_null($error = $formatObj->notDateError($datalist))) {
            $command->error($error);
            return [
                'result' => false,
            ];
        }

        if (count($datalist) == 0) {
            $command->error(exmtrans('error.failure_import_file'));
            return [
                'result' => false,
            ];
        }

        // the settings of the import given as a file beside the data ("##setting##.csv" of the zip
        // of an export): the same rows as the sheet of settings the import from the screen reads
        $settingFile = array_get($options, 'setting_file');
        if (is_string($settingFile) && $settingFile !== '' && !array_key_exists(Define::SETTING_SHEET_NAME, $datalist)) {
            $datalist[Define::SETTING_SHEET_NAME] = $this->readSettingFile($settingFile);
        }

        if (!is_null($error = $this->emptyTitlesError($datalist))) {
            $command->error($error);
            return [
                'result' => false,
            ];
        }

        $result = $this->importAction->importChunk($datalist, $options);

        if (boolval(array_get($result, 'result'))) {
            return [
                'result' => true,
                'data_import_cnt' => array_get($result, 'data_import_cnt', 0),
            ];
        } else {
            return [
                'result' => false,
            ];
        }
    }

    /**
     * The rows of a csv file of import settings ("##setting##.csv").
     *
     * @return array<mixed>
     */
    protected function readSettingFile(string $path): array
    {
        $formatObj = FormatBase::getFormatClass('csv', ExportImportLibrary::SP_OUT, false);
        $formatObj
            ->background()
            ->filebasename(Define::SETTING_SHEET_NAME);

        /** @var Xlsx $formatObj the formats have getDataTable() */
        $datalist = $formatObj->getDataTable($path, ['checkCount' => false]);
        $rows = is_array($datalist) ? ($datalist[Define::SETTING_SHEET_NAME] ?? null) : null;

        return is_array($rows) ? $rows : [];
    }

    /**
     * execute export background
     */
    // @phpstan-ignore-next-line
    public function exportBackground(array $options = [])
    {
        \Exment::setTimeLimitLong();
        $formatObj = $this->getFormatClass(ExportImportLibrary::PHP_SPREAD_SHEET, true);

        try {
            // a file in the Excel format too large to be made: not started (the command prints why)
            $this->checkExportSize($this->exportAction, $formatObj);

            $datalist = $this->exportDatalist($this->exportAction);

            $files = $formatObj
                ->output_aszip(false)
                ->background()
                ->datalist($datalist)
                ->filebasename($this->filebasename() ?? $this->exportAction->filebasename())
                ->createFile();

            // the rows are read while the file is written: the count is known now
            $datacount = $this->exportAction->getCount();

            if ($datacount == 0 && boolval(array_get($options, 'breakIfEmpty', false))) {
                return [
                    'status' => 1,
                    'message' => exmtrans('common.message.notfound'),
                ];
            }

            /** @phpstan-ignore-next-line */
            $formatObj->saveAsFile($options['dirpath'], $files);

            return [
                'status' => 0,
                'message' => exmtrans('command.export.success_message', $options['dirpath']),
                'dirpath' => $options['dirpath'],
            ];
        } finally {
            // also after a refusal or an exception: the process can go on with other work
            ExportMemory::end();
        }
    }

    /**
     * import data by custom logic
     * @param int|string $import_plugin
     * @param mixed $file
     */
    // @phpstan-ignore-next-line
    protected function customImport($import_plugin, $file, $custom_table_id = null)
    {
        $plugin = Plugin::find($import_plugin);
        $options = ['file' => $file];
        if (isset($custom_table_id)) {
            $custom_table = CustomTable::getEloquent($custom_table_id);
            $options['custom_table'] = $custom_table;
        }
        $batch = $plugin->getClass(PluginType::IMPORT, $options);
        // an import: the records the plugin saves do not ask the Web-APIs for each
        $result = \Exceedone\Exment\Services\Lookup\InvoiceCheck::batch(function () use ($batch) {
            return $batch->execute();
        });
        if (gettype($result) == 'boolean') {
            if ($result === false) {
                return [
                    'result' => false,
                    'toastr' => exmtrans('common.message.import_error')
                ];
            } else {
                return [
                    'result' => true,
                    'toastr' => exmtrans('common.message.import_success')
                ];
            }
        } else {
            return $result;
        }
    }

    /**
     * @param Request $request
     * @return array|boolean
     */
    // @phpstan-ignore-next-line
    public function validateRequest($request)
    {
        $formatObj = $this->getFormatClass(ExportImportLibrary::PHP_SPREAD_SHEET, false);

        if (!($request instanceof Request)) {
            return true;
        }
        //validate
        $rules = [
            'custom_table_file' => 'required|file',
            'select_primary_key' => 'required',
        ];

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            return $validator->errors()->messages();
        }

        // file validation.
        // (↑"$rules" always error by mimes because uploaded by ajax??)
        $file = $request->file('custom_table_file');
        $validator = Validator::make(
            [
                'file'      => $file,
                // @phpstan-ignore-next-line
                'custom_table_file' => strtolower($file->getClientOriginalExtension()),
            ],
            [
                'file'          => 'required',
                'custom_table_file'      => 'required|in:'.$formatObj->accept_extension(),
            ],
            [
                'custom_table_file' => \Lang::get('validation.mimes')
            ]
        );
        if ($validator->fails()) {
            // return errors as custom_table_file.
            /** @phpstan-ignore-next-line */
            return $validator->getMessages();
        }

        return true;
    }

    /**
     * Import Modal
     *
     * @param array $pluginlist
     * @return \Symfony\Component\HttpFoundation\Response
     */
    // @phpstan-ignore-next-line
    public function getImportModal($pluginlist = null)
    {
        // create form fields
        $form = new ModalForm();

        $fileOption = array_merge(
            Define::FILE_OPTION(),
            [
                'showPreview' => false,
                'dropZoneEnabled' => false,
            ]
        );

        // import formats
        $formats = [];
        // check config value
        if (!boolval(config('exment.export_import_export_disabled_csv', false))) {
            $formats['csv'] = 'csv';
            $formats['zip'] = 'zip';
        }
        if (!boolval(config('exment.export_import_export_disabled_excel', false))) {
            $formats['excel'] = 'xlsx';
        }

        /** @phpstan-ignore-next-line */
        $form->descriptionHtml('<span class="red">' . exmtrans('common.help.import_max_row_count', [
            'count' => config('exment.import_max_row_count', 1000),
            'manual' => \getManualUrl('data_bulk_insert')
        ]) . '</span>')
        ->setWidth(8, 3);

        /** @phpstan-ignore-next-line */
        $form->action(admin_urls($this->importAction->getImportEndpoint(), 'import'))
            ->file('custom_table_file', exmtrans('custom_value.import.import_file'))
            ->rules('mimes:' . implode(',', array_keys($formats)))->setWidth(8, 3)->addElementClass('custom_table_file')
            ->options($fileOption)
            ->required()
            ->removable()
            ->attribute(['accept' => collect(array_values($formats))->map(function ($format) {
                return '.' . $format;
            })->implode(',')])
            ->help(exmtrans('custom_value.import.help.custom_table_file', implode(',', array_values($formats))) . array_get($fileOption, 'maxFileSizeHelp'));

        // get import primary key list
        $form->select('select_primary_key', exmtrans('custom_value.import.primary_key'))
            ->options($this->importAction->getPrimaryKeys())
            ->default('id')
            ->setWidth(8, 3)
            ->required()
            ->config('allowClear', false)
            ->addElementClass('select_primary_key')
            ->help(exmtrans('custom_value.import.help.primary_key'));

        if (!empty($pluginlist)) {
            $form->select('import_plugin', exmtrans('custom_value.import.import_plugin'))
            ->options($pluginlist)
            ->setWidth(8, 3)
            ->help(exmtrans('custom_value.import.help.import_plugin'));
        }

        // the time zone of the date and times of the file, when the user has another one than the site (ISS02835)
        if (UserTimezone::differs()) {
            $form->select('import_timezone', exmtrans('custom_value.import.import_timezone'))
                ->options([
                    'site' => exmtrans('custom_value.import.timezone_site', ['timezone' => UserTimezone::site()]),
                    'user' => exmtrans('custom_value.import.timezone_user', ['timezone' => UserTimezone::user()]),
                ])
                ->default('site')
                ->disableClear()
                ->setWidth(8, 3)
                ->help(exmtrans('custom_value.import.help.import_timezone'));
        }

        $form->hidden('select_action')->default('stop');
        // $form->select('select_action', exmtrans('custom_value.import.error_flow'))
        //     ->options(getTransArray(Define::CUSTOM_VALUE_IMPORT_ERROR, "custom_value.import.error_options"))
        //     ->default('stop')
        //     ->setWidth(8, 3)
        //     ->addElementClass('select_action')
        //     ->help(exmtrans('custom_value.import.help.error_flow'));

        $form->textarea('import_error_message', exmtrans('custom_value.import.import_error_message'))
            ->attribute(['readonly' => true])
            ->setWidth(8, 3)
            ->rows(4)
            ->addElementClass('import_error_message')
            ->help(exmtrans('custom_value.import.help.import_error_message'));

        $this->importAction->setImportModalItems($form);

        return getAjaxResponse([
            'body'  => $form->render(),
            'script' => $form->getScript(),
            'title' => exmtrans('common.import') . ' - ' . $this->importAction->getImportHeaderViewName()
        ]);
    }

    /**
     * get primary key list.
     *
     * @param CustomTable $custom_table
     * @return array
     */
    // @phpstan-ignore-next-line
    protected static function getPrimaryKeys($custom_table)
    {
        // default list
        $keys = getTransArray(Define::CUSTOM_VALUE_IMPORT_KEY, "custom_value.import.key_options");

        // get columns where "unique" and index enabled options is true.
        $columns = $custom_table
            ->custom_columns()
            ->indexEnabled()
            ->where('options->unique', "1")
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
     * Replace custom value's data array. For import. Calling custom_value import, API POST, API PUT
     *
     * @param \Illuminate\Support\Collection $custom_columns
     * @param array $data
     * @param array $options
     * @return array
     */
    // @phpstan-ignore-next-line
    public static function processCustomValue($custom_columns, $data, $options = [])
    {
        foreach ($data as $key => &$value) {
            if (boolval(array_get($options, 'onlyValue')) || strpos($key, "value.") !== false) {
                $new_key = str_replace('value.', '', $key);
                // get target column
                /** @var CustomColumn|null $target_column */
                $target_column = $custom_columns->first(function ($custom_column) use ($new_key) {
                    return array_get($custom_column, 'column_name') == $new_key;
                });
                if (!isset($target_column)) {
                    continue;
                }

                // convert target key's id
                if (isset($value)) {
                    if (ColumnType::isMultipleEnabled(array_get($target_column, 'column_type'))
                        && boolval(array_get($target_column, 'options.multiple_enabled'))) {
                        $value = explode(",", $value);
                    }

                    // an import in the time zone of the user: the date and times to the time zone of the site (ISS02835)
                    if (UserTimezone::dataAsUser() && array_get($target_column, 'column_type') == ColumnType::DATETIME) {
                        $value = UserTimezone::formatFromUser($value);
                    }

                    if (array_has($options, 'setting')) {
                        $s = collect($options['setting'])->filter(function ($s) use ($key) {
                            return isset($s['target_column_name']) && $s['column_name'] == $key;
                        })->first();
                    }
                    if (isset($target_column->column_item)) {
                        $target_table = isset($target_column->select_target_table) ? $target_column->select_target_table : $target_column->custom_table_cache;
                        static::getImportColumnValue($data, $key, $value, $target_column->column_item, $target_column->column_item->label(), $s ?? null, $target_table, $options);
                    }
                }
            } elseif ($key == Define::PARENT_ID_NAME && isset($value)) {
                // convert target key's id
                if (array_has($options, 'setting')) {
                    $s = collect($options['setting'])->filter(function ($s) {
                        return isset($s['target_column_name']) && $s['column_name'] == Define::PARENT_ID_NAME;
                    })->first();
                }

                $target_table = CustomTable::getEloquent(array_get($data, 'parent_type'));
                $lookup = array_get($options, 'parentLookup');
                if ($lookup instanceof ImportParentLookup && isset($target_table)) {
                    // one ParentItem per parent table instead of one (with a CustomRelation query) per row
                    $parent_item = $lookup->parentItem($target_table);
                    if (isset($s)) {
                        $s['parent_lookup'] = $lookup;
                    }
                } elseif (isset($target_table)) {
                    $parent_item = ParentItem::getItem($target_table);
                } else {
                    // missing / unknown parent_type: nothing to look up here, the row validation refuses it (validateValue)
                    $parent_item = null;
                }
                if (isset($parent_item)) {
                    static::getImportColumnValue($data, $key, $value, $parent_item, $target_table->table_view_name, $s ?? null, $target_table, $options);
                }
            }
        }
        return $data;
    }

    /**
     * get column import value. if error, set message
     *
     * @return void
     */
    // @phpstan-ignore-next-line
    protected static function getImportColumnValue(&$data, $key, &$value, $column_item, $column_view_name, $setting, $target_table, $options = [])
    {
        $setting = $setting ?? [];
        $options = array_merge(
            [
                'errorCallback' => null,
                'datalist' => null,
            ],
            $options
        );

        if (method_exists($column_item, 'getKeyAndIdList')) {
            // @phpstan-ignore-next-line
            $datalist = $column_item->getKeyAndIdList($options['datalist'], array_get($setting, 'target_column_name'));
            if (!is_nullorempty($datalist)) {
                $setting['datalist'] = $datalist;
            }
        }

        $base_value = $value;
        $importValue = $column_item->getImportValue($value, $setting);

        if (!isset($importValue)) {
            return;
        }

        // if skip column, remove from data, and return
        if (boolval(array_get($importValue, 'skip'))) {
            array_forget($data, $key);
            return;
        }

        // if not found, set error
        if (!boolval(array_get($importValue, 'result'))) {
            $message = isset($importValue['message']) ? $importValue['message'] : exmtrans('validation.not_has_custom_value', [
                'attribute' => $column_view_name,
                'value' => is_array($base_value) ? implode(exmtrans('common.separate_word'), $base_value) : $base_value,
                'table_view_name' => $target_table->table_view_name
            ]);

            if (isset($options['errorCallback'])) {
                $options['errorCallback']($message, $key);
            }
        }
        $value = array_get($importValue, 'value');
    }
}
