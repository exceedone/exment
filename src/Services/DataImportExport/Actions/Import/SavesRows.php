<?php

namespace Exceedone\Exment\Services\DataImportExport\Actions\Import;

use Exceedone\Exment\Exceptions\StorageConversionException;

/**
 * The rows of an import, saved one by one. The rows before one that fails stay saved, so it is said how many they are and
 * which rows are not saved: the file can be put right, and nothing is imported twice.
 */
trait SavesRows
{
    /**
     * @param \Exceedone\Exment\Services\DataImportExport\Providers\Import\ProviderBase $provider
     * @param array<int, array<string, mixed>> $rows
     * @param int $before how many rows were saved before these
     * @param \Closure(string): void|null $say what is told before an error that stops the import
     * @return array<int, string> the rows that were refused, the others are saved: line in the file => message
     */
    private function saveRows(\Exceedone\Exment\Services\DataImportExport\Providers\Import\ProviderBase $provider, array $rows, int $before = 0, ?\Closure $say = null): array
    {
        $refused = [];
        $saved = $before;
        foreach ($rows as $index => $row) {
            $line = intval($row['line'] ?? $index + 1);
            try {
                if (method_exists($provider, 'dataProcessing')) {
                    $row['data'] = $provider->dataProcessing(array_get($row, 'data'));
                }
                if (isset($row['not_saved'])) {
                    throw new StorageConversionException($row['not_saved']);
                }
                $provider->importData($row);
                $saved++;
            } catch (StorageConversionException $ex) {
                // this row only: its table is being converted, or the row cannot be written as it is
                $refused[$line] = sprintf(strval(exmtrans('custom_value.import.import_error_format')), $line, $ex->reason());
                \Log::error($ex);
            } catch (\Throwable $ex) {
                if ($say !== null && !($ex instanceof \Illuminate\Http\Exceptions\HttpResponseException)) {
                    $say(strval(exmtrans('command.import.stopped', strval($line), strval($saved))));
                }
                throw $ex;
            }
        }
        return $refused;
    }

    /**
     * @param array<int|string, string> $refused
     */
    private function notAllSaved(int $saved, array $refused): string
    {
        $lines = implode(', ', array_slice(array_keys($refused), 0, 1000)) . (count($refused) > 1000 ? ' ...' : '');
        return strval(exmtrans('command.import.not_all', strval($saved), strval(count($refused)), $lines)) . "\r\n" . implode("\r\n", array_slice($refused, 0, 20));
    }
}
