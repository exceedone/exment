<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\SchemaColumns;
use Exceedone\Exment\Services\Storage\DdlLockTimeout;
use Exceedone\Exment\Services\Storage\PhysicalSchemaManager;
use Exceedone\Exment\Services\Storage\PhysicalTextSearch;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The typed text columns (pcol_<suuid> of a text, select, email, file... column) of the tables with typed columns brought
 * to the collation that gives the result of the JSON side (D-6 O-6, rule R1: PhysicalTextSearch::collationFor): the
 * utf8mb4 version of the collation of the column's generated index column, or of the server's default for utf8mb3. A
 * table converted before was created with the default of the table (utf8mb4_unicode_ci), which also matches
 * full-width and half-width letters, hiragana and katakana and the voiced marks.
 *
 * Runs only when invoked; it is needed before exment.storage_text_on_pcol is turned on for a table converted before
 * (until then such a table keeps reading the JSON shadow for its text columns with the search index:
 * PhysicalTextSearch::ready). One ALTER TABLE per table (MySQL / MariaDB copy the table: it takes time on a large
 * table), with the short lock wait of the conversion (a busy table: run it again later). Safe to run again: a column
 * that has the collation already is left as it is. --dry-run only shows the statements. MySQL and MariaDB only.
 * It also brings the text cells whose JSON is null to exment.storage_json_null_as_text, one row at a time
 * (PhysicalTextSearch::writeJsonNullRows): on, written as the text 'null'; off, the cells the setting wrote so (marked in
 * value_original) back to NULL - a text "null" typed by a user is left as it is.
 */
class StorageTextCollationCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'exment:storage-text-collation {table?* : table names or ids (default: every table with typed columns)} {--dry-run : only show what would be done}';

    /**
     * @var string
     */
    protected $description = 'Bring the collation of the typed text columns (hybrid storage) to the one that compares as the JSON side (D-6). Best run when nobody uses the table, or during maintenance (especially on a site that runs plugins).';

    public function handle(): int
    {
        if (!in_array(PhysicalSchemaManager::driverFamily(), ['mysql', 'mariadb'], true)) {
            $this->error('MySQL and MariaDB only: SQL Server keeps the text columns on the JSON side');
            return 1;
        }
        $names = array_map('strval', (array)$this->argument('table'));
        /** @var array<int, CustomTable> $tables */
        $tables = [];
        if (empty($names)) {
            $tables = CustomTable::query()->orderBy('id')->get()->all();
        } else {
            foreach ($names as $name) {
                $table = CustomTable::getEloquent(ctype_digit($name) ? intval($name) : $name);
                if (!($table instanceof CustomTable)) {
                    $this->error("no table: {$name}");
                    return 1;
                }
                $tables[] = $table;
            }
        }

        $dry = boolval($this->option('dry-run'));
        $failed = 0;
        $changedTables = 0;
        foreach ($tables as $table) {
            if (!SchemaColumns::hasTable(getDBTableName($table))) {
                continue;
            }
            $changes = PhysicalTextSearch::collationChanges($table);
            $sql = PhysicalTextSearch::alterCollationSql($table, $changes);
            $jsonNulls = PhysicalTextSearch::jsonNullRows($table);
            if ($sql === null && empty($jsonNulls)) {
                continue;
            }
            $this->info("table {$table->table_name} (id {$table->id})");
            foreach ($changes as $c) {
                $this->line("  {$c['column']}: {$c['staging_column']} {$c['has']} -> {$c['wants']}");
            }
            foreach ($jsonNulls as $name => $ids) {
                $this->line("  {$name}: " . count($ids) . ' cell(s) whose JSON is null to write ' . (PhysicalTextSearch::jsonNullAsText()
                    ? "as the text 'null' (exment.storage_json_null_as_text on)" : "back as NULL (exment.storage_json_null_as_text off)"));
            }
            if ($dry) {
                if ($sql !== null) {
                    $this->line("  {$sql}");
                }
                continue;
            }
            $started = microtime(true);
            if ($sql !== null) {
                try {
                    DdlLockTimeout::run(function () use ($sql) {
                        DB::statement($sql);
                    });
                } catch (\Illuminate\Database\QueryException $ex) {
                    $failed++;
                    $this->error('  refused (' . PhysicalSchemaManager::dbErrorCode($ex) . ')' . (DdlLockTimeout::isLockWait($ex) ? ': the table is in use, run the command again later' : ''));
                    continue;
                }
            }
            $written = PhysicalTextSearch::writeJsonNullRows($table);
            // the typed text columns of the search index are read from now on (ready): their index too, else the search
            // keeps the generated column (PhysicalTextSearch::key) - a table made with the switch off has none
            foreach (app(\Exceedone\Exment\Services\Storage\StorageAutoIndexer::class)->ensureSearchIndexes($table) as $column => $outcome) {
                if ($outcome !== 'present') {
                    $this->line("  index of {$column}: {$outcome}");
                }
            }
            $changedTables++;
            $this->line('  done (' . number_format(microtime(true) - $started, 1) . ' s' . ($written > 0 ? ", {$written} cell(s) written" : '') . ')');
            Log::info('storage: exment:storage-text-collation', ['table_id' => $table->id, 'columns' => array_column($changes, 'staging_column'), 'json_null_cells' => $written]);
        }
        if ($dry) {
            $this->info('dry run: nothing changed');
        } else {
            $this->info("done: {$changedTables} table(s) changed" . ($failed > 0 ? ", {$failed} refused" : ''));
        }
        return $failed > 0 ? 1 : 0;
    }
}
