<?php

namespace Exceedone\Exment\Services\DataImportExport\Formats;

use Exceedone\Exment\Compat\OpenSpout\Common\Entity\Cell;
use Exceedone\Exment\Compat\OpenSpout\Common\Entity\Row;

/**
 * The CSV file of an export, as Exment has written it (7.3 and before, PhpSpreadsheet):
 *
 * - UTF-8, no BOM ("export_append_csv_bom" adds it)
 * - every field enclosed in double quotes, a double quote doubled
 * - the comma, and the line ending of the server (PHP_EOL)
 *
 * openspout writes a BOM and encloses only the fields that need it (fputcsv); a system that
 * reads the files of Exment may need them as they were, so the export with openspout
 * (EXMENT_EXPORT_LIBRARY=SP_OUT, the operation log) writes through this class, with the same
 * methods as the writer of openspout (openToFile, addRow, close).
 *
 * The operation log export writes the BOM always, as 7.3 did (spout added it).
 */
class CsvFileWriter
{
    public const DELIMITER = ',';
    public const ENCLOSURE = '"';
    public const LINE_ENDING = PHP_EOL;
    public const BOM = "\xEF\xBB\xBF";

    /** @var resource|null */
    protected $handle;

    /** @var bool|null whether to write the BOM; null: the setting (useBom) */
    protected $bom;

    public function __construct(?bool $bom = null)
    {
        $this->bom = $bom;
    }

    /**
     * Whether the export writes the BOM (the setting "export_append_csv_bom", off at first).
     */
    public static function useBom(): bool
    {
        return boolval(config('exment.export_append_csv_bom', false));
    }

    public function openToFile(string $path): void
    {
        $this->close();
        $handle = fopen($path, 'wb');
        if ($handle === false) {
            throw new \RuntimeException('Cannot open the file to write the CSV.');
        }
        $this->handle = $handle;
        if ($this->bom ?? static::useBom()) {
            fwrite($this->handle, static::BOM);
        }
    }

    /**
     * @param Row|array<int, mixed> $row
     */
    public function addRow($row): void
    {
        if (!isset($this->handle)) {
            throw new \RuntimeException('The CSV file is not open.');
        }
        $values = $row instanceof Row ? array_map(fn (Cell $cell) => $cell->getValue(), $row->getCells()) : $row;
        fwrite($this->handle, static::line($values));
    }

    public function close(): void
    {
        if (isset($this->handle)) {
            fclose($this->handle);
            $this->handle = null;
        }
    }

    /**
     * One line: every field enclosed, with the line ending.
     *
     * @param array<int, mixed> $values
     */
    public static function line(array $values): string
    {
        $fields = [];
        foreach ($values as $value) {
            $text = static::text($value);
            $fields[] = static::ENCLOSURE . str_replace(static::ENCLOSURE, static::ENCLOSURE . static::ENCLOSURE, $text) . static::ENCLOSURE;
        }
        return implode(static::DELIMITER, $fields) . static::LINE_ENDING;
    }

    /**
     * A value as text, as PhpSpreadsheet writes it (TRUE / FALSE, a date and time as Y-m-d H:i:s).
     *
     * @param mixed $value
     */
    protected static function text($value): string
    {
        if (is_null($value)) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? 'TRUE' : 'FALSE';
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }
        if ($value instanceof \DateInterval) {
            return $value->format('%H:%I:%S');
        }
        if (is_scalar($value) || $value instanceof \Stringable) {
            return strval($value);
        }
        return strval(json_encode($value, JSON_UNESCAPED_UNICODE));
    }
}
