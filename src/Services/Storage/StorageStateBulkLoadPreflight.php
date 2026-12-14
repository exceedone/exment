<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Exceptions\BulkLoadRejectedException;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\BulkLoad\BulkLoadContext;
use Exceedone\Exment\Services\BulkLoad\BulkLoadPreflight;

/**
 * Production BulkLoadPreflight from Stage B block 1 (replaces AllowAllBulkLoadPreflight).
 *
 * exment:bulkinsert writes the JSON "value" only and bypasses every event (02 §11.5, §15.4, W4), so it is refused
 * for a table whose storage is not plain JSON. A restore (DROP/TRUNCATE + load of the whole database, metadata
 * included) loads the typed columns and value_original as well (the tsv holds them), so it is refused only while a
 * table is in the middle of a conversion (§15.7 guard), or when the backup holds as JSON only a table that reads
 * physical now. With every table in JSON it allows everything, exactly as before. State is read fresh; before the
 * storage migration every table is JSON.
 */
class StorageStateBulkLoadPreflight implements BulkLoadPreflight
{
    public function check(BulkLoadContext $context): void
    {
        if ($context->operation() === BulkLoadContext::OPERATION_BULK_INSERT) {
            $table = CustomTable::getEloquent((string)($context->target()['table_name'] ?? ''));
            if (!$table) {
                return; // the command reports an unknown table itself, as before
            }
            $storage = TableStorage::fresh($table);
            if (!$storage->isJson()) {
                throw new BulkLoadRejectedException("bulkinsert refused: table {$table->table_name} storage is {$storage->mode()}/{$storage->state()}, bulk loads write JSON only");
            }
            return;
        }

        if ($context->operation() === BulkLoadContext::OPERATION_RESTORE) {
            // a table in the middle of a conversion changes its schema and its data: wait for it. A table settled on
            // physical reading is restored like any other: the backup holds its typed columns and value_original, and
            // the load reads them (MySqlConnection::importTsv, by the header of the tsv).
            $ids = TableStorage::inConversionTableIds();
            if (!empty($ids)) {
                throw new BulkLoadRejectedException('restore refused: tables in storage conversion (custom_tables.id ' . implode(', ', $ids) . '); return them to JSON first (screen storage_conversion: rollback, cancel, cleanup, deprovision; these steps run even when the conversion is unavailable)');
            }
            $this->checkBackupOfPhysicalTables($context);
        }
    }

    /**
     * A table that reads physical now, and a backup that holds the table as JSON only (made before the conversion): the
     * tsv has no value_original and no typed column, so the load would empty the typed columns and the table would keep
     * them next to a definition (custom_tables, from the same backup) that says JSON. That is refused here, before
     * anything is written; the table goes back to JSON first. The tsv of a table that is not in the backup is not touched.
     */
    protected function checkBackupOfPhysicalTables(BulkLoadContext $context): void
    {
        $directory = (string)($context->source()['directory'] ?? '');
        $inBackup = (array)($context->backup()['tables'] ?? []);
        if ($directory === '' || empty($inBackup)) {
            return;
        }
        $stale = [];
        foreach (TableStorage::physicalReadTableIds() as $id) {
            $table = CustomTable::getEloquent($id);
            if (!$table) {
                continue;
            }
            $db = getDBTableName($table);
            if (!in_array($db, $inBackup, true)) {
                continue;
            }
            $path = rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . $db . '.tsv';
            $handle = is_file($path) ? @fopen($path, 'r') : false;
            if ($handle === false) {
                continue; // a dump in sql form, or no tsv: nothing to read here
            }
            $line = fgets($handle);
            fclose($handle);
            $header = array_map(function ($column) {
                return strtolower(trim((string)$column));
            }, str_getcsv(rtrim((string)$line, "\r\n"), "\t", '"', '"'));
            if (!in_array(PhysicalNaming::VALUE_ORIGINAL, $header, true)) {
                $stale[] = (int)$table->id;
            }
        }
        if (!empty($stale)) {
            throw new BulkLoadRejectedException('restore refused: the backup holds tables as JSON only that read physical columns now (custom_tables.id ' . implode(', ', $stale) . '); return them to JSON first (screen storage_conversion: rollback, cancel, cleanup, deprovision), or restore a backup made after the conversion');
        }
    }
}
