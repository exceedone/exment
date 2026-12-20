<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\ConversionEligibility;
use Exceedone\Exment\Services\Storage\StuckInitialization;
use Exceedone\Exment\Services\Storage\TableStorage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Releases new user tables left in the storage state "initializing" by a creation that stopped (pre-release 8.0
 * builds did not release them): such a table refuses every row (503) for ever. A released table is a JSON table that
 * takes rows again; its empty typed columns are dropped when the conversion is offered (else they stay, never read).
 * Kept in the storage history.
 *
 *  - without table names and without --all: only lists the initializing user tables, stuck or not;
 *  - with table names or --all: releases the stuck ones. A table counts as stuck when its last storage change is older
 *    than --older-than minutes (default 10): one being initialized by another request right now is left alone. A
 *    table named explicitly with --force is released even when its last change is recent;
 *  - --dry-run: says what would be released, changes nothing;
 *  - system tables are never touched; in production a release needs --force.
 */
class StorageReleaseCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'exment:storage-release
        {table?* : table names or ids}
        {--all : every stuck initializing user table}
        {--older-than=10 : minutes since the last storage change after which an initializing table counts as stuck}
        {--dry-run : only show what would be released}
        {--force : run in production; a table named explicitly is released even when its last change is recent}';

    /**
     * @var string
     */
    protected $description = 'Release user tables left in the storage state "initializing" (they refuse all data) back to JSON tables.';

    public function handle(): int
    {
        if (!TableStorage::installed()) {
            $this->error('the storage columns are not installed (run the migrations)');
            return 1;
        }
        $minutes = $this->option('older-than');
        if (!is_numeric($minutes) || intval($minutes) < 0) {
            $this->error('--older-than must be a number of minutes (0 or more)');
            return 1;
        }
        $minutes = intval($minutes);
        $names = array_values(array_filter((array)$this->argument('table'), function ($n) {
            return is_string($n) && $n !== '';
        }));
        $all = boolval($this->option('all'));
        $dryRun = boolval($this->option('dry-run'));
        $force = boolval($this->option('force'));

        if (count($names) === 0 && !$all) {
            return $this->listOnly($minutes);
        }
        if (app()->environment('production') && !$dryRun && !$force) {
            $this->error('production: run it with --force (take a backup of the database first)');
            return 1;
        }

        $failed = 0;
        $targets = [];
        if (count($names) > 0) {
            foreach ($names as $name) {
                $table = CustomTable::query()->where(ctype_digit($name) ? 'id' : 'table_name', ctype_digit($name) ? intval($name) : $name)->first();
                if (!($table instanceof CustomTable)) {
                    $this->error("  {$name}: no table");
                    $failed++;
                    continue;
                }
                $targets[] = [$table, true];
            }
        } else {
            foreach (StuckInitialization::initializingTables() as $table) {
                if (!StuckInitialization::isStuck($table, $minutes)) {
                    // --all leaves a table that may be initializing now alone (not an error)
                    $this->line("  {$table->table_name} (id {$table->id}): skipped, its last storage change (" . $this->lastChange($table) . ") is within {$minutes} min");
                    continue;
                }
                $targets[] = [$table, false];
            }
        }
        if (count($targets) === 0 && $failed === 0) {
            $this->info('no stuck initializing user table');
            return 0;
        }

        foreach ($targets as [$table, $named]) {
            $reason = $this->releaseTable($table, $named && $force, $minutes, $dryRun);
            if ($reason !== null) {
                $failed++;
            }
        }
        System::clearCache();
        return $failed > 0 ? 1 : 0;
    }

    /** Lists the initializing user tables, and how to release the stuck ones. */
    private function listOnly(int $minutes): int
    {
        $tables = StuckInitialization::initializingTables();
        if (count($tables) === 0) {
            $this->info('no initializing user table');
            return 0;
        }
        $stuck = 0;
        foreach ($tables as $table) {
            $isStuck = StuckInitialization::isStuck($table, $minutes);
            $stuck += $isStuck ? 1 : 0;
            $this->line("  {$table->table_name} (id {$table->id}): initializing, last change " . $this->lastChange($table)
                . ($isStuck ? ", stuck (older than {$minutes} min)" : ', recent (may be initializing now)'));
        }
        if ($stuck > 0) {
            $this->info('release them with: php artisan exment:storage-release --all (or name the tables; --dry-run to see first)');
        }
        return 0;
    }

    /**
     * @return string|null why the table was not released, null when it was (or would be, --dry-run)
     */
    private function releaseTable(CustomTable $table, bool $forced, int $minutes, bool $dryRun): ?string
    {
        System::clearCache();
        $name = "{$table->table_name} (id {$table->id})";
        if (ConversionEligibility::isSystemTable($table)) {
            return $this->refused($name, 'a system table is never released here');
        }
        if (!StuckInitialization::isInitializing($table)) {
            $storage = TableStorage::fresh($table);
            return $this->refused($name, "the state is {$storage->mode()}/{$storage->state()}, not json/initializing");
        }
        if (!$forced && !StuckInitialization::isStuck($table, $minutes)) {
            return $this->refused($name, 'its last storage change (' . $this->lastChange($table) . ") is within {$minutes} min: it may be initializing now (name it with --force to release it anyway)");
        }
        if ($dryRun) {
            $this->line("  {$name}: would be released to JSON (dry run: nothing changed)");
            return null;
        }
        $generation = TableStorage::fresh($table)->generation();
        try {
            $result = StuckInitialization::release($table, $this->actor(), $generation, ['by' => 'exment:storage-release']);
        } catch (\Throwable $ex) {
            Log::error('storage: exment:storage-release failed', ['table_id' => $table->id, 'exception' => $ex]);
            return $this->refused($name, 'error: ' . get_class($ex) . ': ' . $ex->getMessage());
        }
        if ($result === null) {
            return $this->refused($name, 'its state changed meanwhile: nothing was done');
        }
        Log::info('storage: exment:storage-release', ['table_id' => $table->id, 'result' => $result]);
        $this->info("  {$name}: released to JSON" . ($result === StuckInitialization::RELEASED_CANCELLED
            ? ' (its empty typed columns were dropped)'
            : ' (the state only; its typed columns stay, never read)'));
        return null;
    }

    private function refused(string $name, string $reason): string
    {
        $this->error("  {$name}: NOT released: {$reason}");
        return $reason;
    }

    private function lastChange(CustomTable $table): string
    {
        $last = StuckInitialization::lastChange($table);
        return $last === null ? 'unknown' : $last->toDateTimeString();
    }

    private function actor(): ?int
    {
        $id = \Exment::getUserId();
        return $id === null ? null : intval($id);
    }
}
