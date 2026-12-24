<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\Storage\LateRows;
use Exceedone\Exment\Services\Storage\ReferenceCells;
use Exceedone\Exment\Services\Storage\TableStorage;
use Illuminate\Console\Command;

/**
 * Looks for the rows a save wrote in the form of before a conversion, after the table was converted, and writes them in the
 * form of now (Services\Storage\LateRows). Exment does it by itself after a conversion; this command does it now, for every
 * table that was converted once or for the one named. --due (the schedule): only the tables whose time has come.
 * --references: only the references given as "1.0", which a release candidate of 8.0 left without an id in the typed column
 * (Services\Storage\ReferenceCells); exment:update does it too. It may be run again: what is written is not looked at.
 */
class StorageLateRowsCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'exment:storage-late-rows
        {table? : table name or id (without it: every converted table)}
        {--due : only the tables whose time has come (the schedule)}
        {--references : only the references written as "1.0" that have no id in the typed column yet: written (MySQL and MariaDB)}
        {--seconds=600 : stop after this time; the next run goes on}';

    /**
     * @var string
     */
    protected $description = 'Write the rows that were saved in the old form while a table was converted to typed columns in the new form (hybrid storage).';

    public function handle(): int
    {
        if (!TableStorage::installed()) {
            $this->error('the storage columns are not installed (run the migrations)');
            return 1;
        }
        $seconds = max(1.0, floatval($this->option('seconds')));
        if (boolval($this->option('due'))) {
            LateRows::lookDue($seconds);
            return 0;
        }
        $only = null;
        $name = strval($this->argument('table'));
        if ($name !== '') {
            $only = CustomTable::getEloquent(ctype_digit($name) ? intval($name) : $name);
            if (!($only instanceof CustomTable)) {
                $this->error("no table: {$name}");
                return 1;
            }
        }
        if (boolval($this->option('references'))) {
            return $this->fillReferences($seconds, $only);
        }
        $this->info(LateRows::lookAll($seconds, $only) . ' rows were written in the form of now');
        foreach (LateRows::left() as $id => $left) {
            $table = CustomTable::getEloquent($id);
            if ($only === null || (int)$only->id === $id) {
                if ($left['count'] > 0) {
                    $this->warn(strval($table->table_name ?? $id) . ": {$left['count']} rows differ in some columns and are left (ids " . implode(', ', $left['ids']) . '; columns ' . implode(', ', $left['columns']) . ')');
                }
                if ($left['failed'] > 0) {
                    $this->warn(strval($table->table_name ?? $id) . ": {$left['failed']} rows could not be written and are left (ids " . implode(', ', $left['failed_ids']) . '; the log has the kind of each error)');
                }
            }
        }
        if (LateRows::due()) {
            $this->line('not all rows were reached: run it again');
        }
        return 0;
    }

    private function fillReferences(float $seconds, ?CustomTable $only): int
    {
        if (!ReferenceCells::supported()) {
            $this->error('not done on this database (MySQL and MariaDB only)');
            return 1;
        }
        $end = microtime(true) + $seconds;
        $all = true;
        $cells = $only === null ? ReferenceCells::fillAll($seconds, $all) : ReferenceCells::fill($only, $end, $all);
        $this->info($cells . ' references were given the id of their typed column');
        if (!$all) {
            $this->line('not all rows were reached: run it again');
        }
        return 0;
    }
}
