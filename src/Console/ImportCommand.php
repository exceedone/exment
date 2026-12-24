<?php

namespace Exceedone\Exment\Console;

use Illuminate\Console\Command;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Services\DataImportExport;

class ImportCommand extends Command
{
    use CommandTrait;
    use ImportTrait;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'exment:import {dir}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Import Exment data';

    /**
     * full path stored bulk insert files.
     *
     * @var string|null
     */
    protected $directory;

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();

        $this->initExmentCommand();
    }

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle()
    {
        $resultCode = 0;
        try {
            // get target directory (argument)
            $dir = $this->argument("dir");

            // check if parameter directory include separater
            if (preg_match('/[\\\\\/]/', $dir)) {
                throw new \Exception('parameter directory error : ' . $dir);
            }

            // get directory full path
            $this->directory = storage_path(path_join('app', 'import', $dir));

            // get all csv file names in target directory
            $files = $this->getFiles('csv,xlsx');

            // The zip of an export of all data has the file "##setting##.csv": the settings of the
            // import (which column of another table a value points to), not a table. The import of
            // the zip from the screen reads it as the settings of the csv files beside it; so here.
            // (It was taken for a table whose name has "#", and the whole import stopped on it.)
            $settingFile = null;
            foreach ($files as $key => $file) {
                if (file_ext_strip($file->getFileName()) !== Define::SETTING_SHEET_NAME) {
                    continue;
                }
                if (strtolower(strval(file_ext($file->getFileName()))) === 'csv') {
                    $settingFile = $file->getRealPath();
                }
                unset($files[$key]);
            }

            // The zip of an export "with comments" has the file "comment.csv": the comments of the
            // exported rows, for reading only. The import of the zip from the screen ignores it; so here.
            $files = $this->withoutCommentsOfExport($files);
            // numbered from 1 as counted: the files taken out above left holes in the keys, and
            // the numbers said "2" and "3" of 2 files
            $files = array_values($files);

            $this->line(exmtrans('command.import.file_count').count($files));

            foreach ($files as $index => $file) {
                $file_name = $file->getFileName();

                // continue prefix '~' file
                if (strpos($file_name, '~') !== false) {
                    continue;
                }

                $this->line(($index + 1) . exmtrans('command.import.file_info', $file_name));

                $format = file_ext($file_name);
                $custom_table = $this->getTableFromFile($file_name);
                if (!isset($custom_table)) {
                    $this->error(exmtrans('command.import.error_info') . exmtrans('command.import.error_table', $file_name));
                    $resultCode = 1;
                    continue;
                }

                $service = (new DataImportExport\DataImportExportService())
                    ->filebasename($custom_table->table_name)
                    ->importAction(new DataImportExport\Actions\Import\CustomTableAction(
                        [
                            'custom_table' => $custom_table,
                        ]
                    ))
                    ->format($format);

                // Execute import. Show message executes in service.
                $result = $service->importBackground($this, $file_name, $file->getRealPath(), [
                    'checkCount' => false,  // whether checking count
                    'take' => 100,          // if set, taking data count
                    // the settings of the csv files (an xlsx file has its own sheet of settings)
                    'setting_file' => strtolower(strval($format)) === 'csv' ? $settingFile : null,
                ]);

                if (boolval($result['result'] ?? true)) {
                    $this->line(($index + 1) . exmtrans('command.import.success_message', $file_name, array_get($result, 'data_import_cnt')));
                } else {
                    // the reason was told; the next file may still be read
                    $resultCode = 1;
                }
            }
        } catch (\Exception $e) {
            \Log::error($e);
            $this->error($e->getMessage());
            return -1;
        }

        return $resultCode;
    }

    /**
     * The files without the "comment.csv" of an export with comments (Providers\Export\CommentProvider).
     *
     * That file was read as the rows of the system table "comment", and every row of it was reported
     * as an error (the table "comment" takes no parent on import). A "comment.csv" of the table
     * "comment" itself ("exment:export comment") has the column "deleted_at" and not "created_user",
     * and is read as before.
     *
     * @param array<int, \SplFileInfo> $files
     * @return array<int, \SplFileInfo>
     */
    protected function withoutCommentsOfExport(array $files): array
    {
        foreach ($files as $key => $file) {
            $file_name = $file->getFileName();
            if (file_ext_strip($file_name) !== SystemTableName::COMMENT
                || strtolower(strval(file_ext($file_name))) !== 'csv') {
                continue;
            }
            $path = $file->getRealPath();
            if (is_string($path) && $this->isCommentsOfExport($path)) {
                unset($files[$key]);
            }
        }
        return $files;
    }

    /**
     * Whether the csv file has the columns of the comments of an export (the first row: the names
     * of the columns, with "created_user" and "updated_user" in place of "deleted_at").
     */
    protected function isCommentsOfExport(string $path): bool
    {
        $handle = fopen($path, 'r');
        if ($handle === false) {
            return false;
        }
        try {
            $line = fgets($handle);
        } finally {
            fclose($handle);
        }
        if (!is_string($line)) {
            return false;
        }
        // the BOM of the setting "export_append_csv_bom"
        if (strncmp($line, "\xEF\xBB\xBF", 3) === 0) {
            $line = substr($line, 3);
        }
        $names = array_map(function ($name) {
            return trim(strval($name));
        }, str_getcsv($line, ',', '"', ''));

        return in_array('created_user', $names, true)
            && in_array('updated_user', $names, true)
            && !in_array('deleted_at', $names, true);
    }
}
