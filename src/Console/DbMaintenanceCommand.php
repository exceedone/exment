<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\Services\DbMaintenance\DbMaintenance;
use Exceedone\Exment\Services\DbMaintenance\DbMaintenanceException;
use Exceedone\Exment\Services\Features;
use Illuminate\Console\Command;

/**
 * The upkeep of the database (ISS02989).
 *
 *   php artisan exment:db-maintenance status                       -- the tables, the biggest first
 *   php artisan exment:db-maintenance analyze [--table=a,b]         -- refresh the statistics (all: no --table)
 *   php artisan exment:db-maintenance optimize --table=a [--without-backup]
 *   php artisan exment:db-maintenance scheduled                    -- the plan of the tuning page, at its hour (every hour)
 *
 * Compacting copies the table and makes it again: run it when few people use Exment.
 */
class DbMaintenanceCommand extends Command
{
    use CommandTrait;

    /**
     * @var string
     */
    protected $signature = 'exment:db-maintenance
                            {action : status, analyze, optimize or scheduled}
                            {--table= : The tables, separated by commas (status, analyze; optimize: one)}
                            {--without-backup : Compact even when no backup of the last days succeeded}';

    /**
     * @var string
     */
    protected $description = 'The upkeep of the database: the sizes of the tables, refresh their statistics, compact a table.';

    public function __construct()
    {
        parent::__construct();
        $this->initExmentCommand();
    }

    public function handle(): int
    {
        $action = strval($this->argument('action'));
        $tables = array_values(array_filter(array_map('trim', explode(',', strval($this->option('table'))))));
        try {
            switch ($action) {
                case 'status':
                    $all = DbMaintenance::tables();
                    $names = $tables;
                    $shown = count($names) > 0 ? array_values(array_filter($all, function ($t) use ($names) {
                        return in_array($t['name'], $names, true);
                    })) : array_slice($all, 0, 50);
                    foreach ($shown as $t) {
                        $this->line(sprintf('%-40s %12s rows %12s  free %12s  stats %s%s', $t['name'], number_format($t['rows']), DbMaintenance::mb($t['bytes']), DbMaintenance::mb($t['free']), $t['analyzed_at'] ?? '-', $t['compactable'] ? '  (can be compacted)' : ''));
                    }
                    $this->line(count($all) . ' tables, ' . DbMaintenance::mb(array_sum(array_column($all, 'bytes'))) . ', ' . DbMaintenance::mb(array_sum(array_column($all, 'free'))) . ' free');
                    return 0;
                case 'analyze':
                    $done = DbMaintenance::analyze($tables, null, 'command');
                    $this->info('statistics refreshed: ' . count($done) . ' tables');
                    return 0;
                case 'optimize':
                    if (count($tables) !== 1) {
                        $this->error('one --table');
                        return 1;
                    }
                    $preview = DbMaintenance::preview($tables[0]);
                    $this->line('compacting ' . $preview['table'] . ' (' . DbMaintenance::mb($preview['bytes']) . ', about ' . $preview['seconds'] . ' s; the table is copied: it needs ' . DbMaintenance::mb($preview['needs']) . ' free)');
                    $result = DbMaintenance::optimize($tables[0], null, boolval($this->option('without-backup')), 'command');
                    $this->info($result['table'] . ': ' . DbMaintenance::mb($result['before']) . ' -> ' . DbMaintenance::mb($result['after']) . ' in ' . $result['seconds'] . ' s');
                    return 0;
                case 'scheduled':
                    // the hourly job: nothing while the feature is off or no plan is set
                    if (!Features::allowed(DbMaintenance::FEATURE)) {
                        return 0;
                    }
                    foreach (DbMaintenance::runPlan() as $line) {
                        $this->line($line);
                    }
                    return 0;
                default:
                    $this->error('status, analyze, optimize or scheduled');
                    return 1;
            }
        } catch (DbMaintenanceException $e) {
            $this->error($e->text());
            return 1;
        }
    }
}
