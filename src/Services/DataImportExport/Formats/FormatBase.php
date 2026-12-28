<?php

namespace Exceedone\Exment\Services\DataImportExport\Formats;

use Exceedone\Exment\Enums\ExportImportLibrary;
use Illuminate\Http\Request;

abstract class FormatBase
{
    // @phpstan-ignore-next-line
    protected $datalist;
    // @phpstan-ignore-next-line
    protected $filebasename;
    // @phpstan-ignore-next-line
    protected $downloadFilePath;
    // @phpstan-ignore-next-line
    protected $output_aszip;

    /**
     * Whether call background
     *
     * @var bool
     */
    protected $isBackground = false;

    // @phpstan-ignore-next-line
    protected $extension = '*';
    // @phpstan-ignore-next-line
    protected $accept_extension = '*';

    /**
     * File saved tmp directory path
     *
     * @var string
     */
    protected $tmpdir;

    /**
     * The values of the sheets read that are no date (see addNotDate()): sheet => [number of the record, message]
     *
     * @var array<string, array<int, array{0: int, 1: string}>>
     */
    protected $notDates = [];


    public function __destruct()
    {
        $this->deleteTmpDirectory();
    }

    // @phpstan-ignore-next-line
    public function datalist($datalist = [])
    {
        if (!func_num_args()) {
            return $this->datalist;
        }

        $this->datalist = $datalist;

        return $this;
    }

    // @phpstan-ignore-next-line
    public function filebasename($filebasename = [])
    {
        if (!func_num_args()) {
            return $this->filebasename;
        }

        $this->filebasename = $filebasename;

        return $this;
    }

    // @phpstan-ignore-next-line
    public function accept_extension()
    {
        return $this->accept_extension;
    }

    // @phpstan-ignore-next-line
    public function background()
    {
        $this->isBackground = true;
        return $this;
    }

    /**
     * is output aszip
     *
     * @param bool $output_aszip is false, always output as files
     * @return $this
     */
    public function output_aszip(bool $output_aszip)
    {
        $this->output_aszip = $output_aszip;
        return $this;
    }



    // @phpstan-ignore-next-line
    public function sendResponse()
    {
        $response = response()->download($this->getDownloadFilePath(), $this->getFileName(), $this->getDefaultHeaders());
        $response->send();

        // remove tmp directory
        $this->deleteTmpDirectory();
        exit;
    }


    // @phpstan-ignore-next-line
    public function saveAsFile($dirpath)
    {
        // move file tmp directory to $dirpath
        collect(\File::files($this->tmpdir()))->each(function ($file) use ($dirpath) {
            $filename = pathinfo($file, PATHINFO_BASENAME);
            \File::move($file, path_join($dirpath, $filename));
        });

        // remove tmp directory
        $this->deleteTmpDirectory();
    }

    /**
     * Get real file name, contains extension.
     * Even if csv and contains 2 files, return as csv, not zip.
     *
     * @param string $name
     * @return string
     */
    public function getRealFileName(string $name): string
    {
        return $name . '.' . $this->getFormat();
    }

    /**
     * Get file name for download
     *
     * @return string
     */
    public function getFileName(): string
    {
        $fileName = $this->filebasename;

        if (!$this->isBackground) {
            $fileName .= date('YmdHis');
        }
        $fileName .= ".";

        if ($this->isOutputAsZip()) {
            $fileName .= "zip";
        } else {
            $fileName .= $this->getFormat();
        }
        return $fileName;
    }


    /**
     * Get DownloadFilePath
     *
     * @return string
     */
    protected function getDownloadFilePath(): string
    {
        return $this->downloadFilePath;
    }

    /**
     * Get temp path
     *
     * @return string
     */
    protected function tmpdir(): string
    {
        if (!$this->tmpdir) {
            $this->tmpdir = \Exment::getTmpFolderPath('data');
        }

        return $this->tmpdir;
    }

    /**
     * Get temp file pathpath
     *
     * @return string
     */
    // @phpstan-ignore-next-line
    protected function getTmpFilePath($fileName): string
    {
        return path_join($this->tmpdir(), $fileName);
    }


    // @phpstan-ignore-next-line
    protected function getDefaultHeaders()
    {
        $filename = $this->getFileName();
        return [
            'Content-Type'        => 'application/force-download',
            'Content-disposition' => "attachment; filename*=UTF-8''". rawurlencode($filename),
        ];
    }


    /**
     * Get options for getdatatable or count
     *
     * @param array $options
     * @return array
     */
    // @phpstan-ignore-next-line
    public function getDataOptions(array $options)
    {
        return array_merge([
            'checkCount' => true, // whether checking count
            'page' => null, // if set, getting target page count
            'take' => null, // if set, taking data count
        ], $options);
    }

    /**
     * Note a value of an imported sheet that is no date, in a cell with the format of a date (20261224, which Excel shows
     * as "####"). Not in the two lines of headers, nor in a column without a name: they are not imported.
     *
     * @param array<int, array<mixed>> $data the rows read before this one
     * @param int $column_no from 0
     */
    protected function addNotDate(string $sheetName, array $data, int $column_no, string $value): void
    {
        $name = $data[0][$column_no] ?? null;
        if (count($data) < 2 || is_nullorempty($name)) {
            return;
        }
        $title = $data[1][$column_no] ?? null;
        $this->notDates[$sheetName][] = [
            count($data) - 1,
            exmtrans('custom_value.import.message.not_date', [
                'column_name' => (is_nullorempty($title) ? '' : $title) . '(' . preg_replace('/^value\./', '', $name) . ')',
                'value' => $value,
            ]),
        ];
    }

    /**
     * The errors of the values noted by addNotDate(), all of them, or null.
     *
     * @param array<string, mixed> $datalist the sheets that are imported => rows
     */
    public function notDateError(array $datalist): ?string
    {
        $errors = [];
        foreach (array_intersect_key($this->notDates, $datalist) as $sheetName => $notDates) {
            foreach ($notDates as [$row_no, $message]) {
                $errors[] = count($datalist) > 1
                    ? sprintf(exmtrans('custom_value.import.import_error_format_sheet'), $sheetName, $row_no, $message)
                    : sprintf(exmtrans('custom_value.import.import_error_format'), $row_no, $message);
            }
        }
        return count($errors) > 0 ? implode("\r\n", $errors) : null;
    }

    /**
     * The value of a number cell of an imported sheet, without the exponent PHP writes a small or a large float in:
     * a cell 0.00005 (an xlsx of the export, format "0.00000") is read as the float 5.0E-5, and its text "5.0E-5" was
     * refused by a decimal column ("数値を指定してください"). Its plain digits ("0.00005") instead, as PHP writes the
     * float (DecimalText::plain). Any other value (a text, an integer, a float without the exponent) as it is.
     *
     * @param mixed $value
     * @return mixed
     */
    public static function plainNumberCell($value)
    {
        if (is_float($value) && is_finite($value) && strpbrk(strval($value), 'eE') !== false) {
            return \Exceedone\Exment\Services\DecimalText::plain($value);
        }
        return $value;
    }

    /**
     * Get format class(SpOut\Xlsx, PhpSpreadSheet\Csv, ...)
     *
     * @param string|null $format
     * @param string $library
     * @param bool $isExport
     * @return FormatBase
     */
    public static function getFormatClass(?string $format, string $library, bool $isExport): FormatBase
    {
        if ($isExport) {
            if (!is_null($config = config('exment.export_library'))) {
                $library = isMatchString($config, 'SP_OUT') ? ExportImportLibrary::SP_OUT : ExportImportLibrary::PHP_SPREAD_SHEET;
            }
        } else {
            if (!is_null($config = config('exment.import_library'))) {
                $library = isMatchString($config, 'PHP_SPREAD_SHEET') ? ExportImportLibrary::PHP_SPREAD_SHEET : ExportImportLibrary::SP_OUT;
            }
        }

        switch ($format) {
            case 'excel':
            case 'xlsx':
                //return new PhpSpreadSheet\Xlsx();
                return isMatchString($library, ExportImportLibrary::SP_OUT) ? new SpOut\Xlsx() : new PhpSpreadSheet\Xlsx();
            default:
                //return new PhpSpreadSheet\Csv();
                return isMatchString($library, ExportImportLibrary::SP_OUT) ? new SpOut\Csv() : new PhpSpreadSheet\Csv();
        }
        // unreachable statement
//        return new PhpSpreadSheet\Xlsx();
    }


    /**
     * Create download file and return tmp download file path
     *
     * @param array $files
     * @return string
     */
    // @phpstan-ignore-next-line
    protected function createDownloadFile(array $files): string
    {
        // save as csv
        if (count($files) == 1) {
            $this->downloadFilePath = $files[0]['path'];
            return $this->downloadFilePath;
        }
        // save as zip
        else {
            $tmpdir = $this->tmpdir();

            $zip = new \ZipArchive();
            $zipfilename = short_uuid().'.zip';
            $zipfillpath = path_join($tmpdir, $zipfilename);
            $res = $zip->open($zipfillpath, \ZipArchive::CREATE);

            foreach ($files as $f) {
                $zip->addFile($f['path'], $f['name']);
            }
            $zip->close();

            $this->downloadFilePath = $zipfillpath;
            return $zipfillpath;
        }
    }

    /**
     * Get file, path, name, etc
     *
     * @param Request|\SplFileInfo|string $target
     * @return array [$path, $extension, $originalName];
     */
    // @phpstan-ignore-next-line
    protected function getFileInfo($target): array
    {
        // get file
        if ($target instanceof Request) {
            $file = $target->file('custom_table_file');
            $path = $file->getRealPath();
            $extension = $file->extension();
            $originalName = $file->getClientOriginalName();
        } elseif ($target instanceof \SplFileInfo) {
            $path = $target->getPathName();
            // @phpstan-ignore-next-line
            $extension = pathinfo($path)['extension'];
            $originalName = pathinfo($path, PATHINFO_BASENAME);
        } else {
            $path = $target;
            // @phpstan-ignore-next-line
            $extension = pathinfo($path)['extension'];
            $originalName = pathinfo($path, PATHINFO_BASENAME);
        }

        return [$path, $extension, $originalName, $file ?? null];
    }

    /**
     * delete tmp directory. Calls after response or file save.
     *
     * @return void
     */
    protected function deleteTmpDirectory()
    {
        if ($this->tmpdir && \File::exists($this->tmpdir)) {
            try {
                \File::deleteDirectory($this->tmpdir);
            } catch (\Exception $ex) {
            }
        }
    }


    /**
     * Whether a row has a value. A row of empty cells, of cells with spaces only (also wide and non-breaking ones, see
     * mbTrim()), or of formulas whose result is empty has none; a "0" is a value.
     *
     * @param array<mixed> $cells the trimmed values
     */
    protected static function hasValue(array $cells): bool
    {
        foreach ($cells as $value) {
            if (!is_nullorempty($value)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether an import skips a row: it has no value. Not the row after the names of the columns: that is the row of the
     * titles, also when nobody filled it in, or the first record would be taken for the titles.
     *
     * @param array<int, mixed> $data the rows read before it
     */
    protected static function skipsRow(array $data, bool $hasValue): bool
    {
        return !$hasValue && count($data) !== 1;
    }

    /**
     * Add a row of the file to the rows of an import. The first two rows (the names of the columns and their titles) have
     * the keys 0 and 1. The rows of data have their number in the file less 1, so that the rows skipped before them count:
     * key + 1 is the row as Excel shows it.
     *
     * @param array<int, mixed> $data
     * @param array<mixed> $cells
     * @param int $row_no the number in the file, from 1
     */
    protected static function addRow(array &$data, array $cells, int $row_no): void
    {
        $data[count($data) < 2 ? count($data) : $row_no - 1] = $cells;
    }

    /**
     * Whether this sheet row reads.
     *
     * @param integer $sheet_row_no
     * @param array $options
     * @return boolean
     */
    // @phpstan-ignore-next-line
    protected function isReadSheetRow(int $sheet_row_no, array $options = []): bool
    {
        // get options
        list($skip_excel_row_no) = [
            array_get($options, 'skip_excel_row_no'),
        ];

        // if has skip_excel_row_no option and $sheet_row_no is under $header_row,
        // this row has to skip, so return false;
        if (!is_null($skip_excel_row_no) && $sheet_row_no <= $skip_excel_row_no) {
            return false;
        }

        return true;
    }



    /**
     * create file
     * 1 sheet - 1 table data
     */
    // @phpstan-ignore-next-line
    abstract public function createFile();


    // @phpstan-ignore-next-line
    abstract public function getFormat();

    /**
     * whether this out is as zip.
     * This table is parent and contains relation 1:n or n:n.
     *
     * @return boolean
     */
    abstract protected function isOutputAsZip();
    // @phpstan-ignore-next-line
    abstract protected function createWriter($spreadsheet);
    // @phpstan-ignore-next-line
    abstract protected function createReader();
}
