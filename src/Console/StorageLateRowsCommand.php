<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\Storage\LateRows;
use Exceedone\Exment\Services\Storage\TableStorage;
use Illuminate\Console\Command;

/**
 * Looks for the rows a save wrote in the form of before a conversion, after the table was converted, and writes them in the
 * form of now (Services\Storage\LateRows). Exment does it by itself after a conversion; this command does it now, for every
 * table that was converted once or for the one named. --due (the schedule): only the tables whose time has come.
 *
 * Best run when few people work: who has such a record open while it is written is told on saving that somebody updated it,
 * and saves again (what was entered stays on the screen; the data is right).
 */
class StorageLateRowsCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'exment:storage-late-rows
        {table? : table name or id (without it: every converted table)}
        {--due : only the tables whose time has come (the schedule)}
        {--seconds=600 : stop after this time; the next run goes on}';

    /**
     * @var string
     */
    protected $description = 'Write the rows that were saved in the old form while a table was converted to typed columns in the new form (hybrid storage). Best run when few people work: who has such a record open is told on saving that somebody updated it, and has to save again (what was entered stays on the screen).';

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
        $busy = array_filter(LateRows::busy(), fn ($id) => $only === null || (int)$only->id === $id);
        foreach ($busy as $id) {
            $minutes = intval(ceil(LateRows::lockSeconds($seconds) / 60));
            $this->warn(strval(CustomTable::getEloquent($id)->table_name ?? $id) . ": not looked at: another run is working on it, or was stopped in the middle. Wait about {$minutes} minutes and run it again");
        }
        if (count($busy) === 0 && LateRows::due()) {
            $this->line('not all rows were reached: run it again');
        }
        return 0;
    }
}
