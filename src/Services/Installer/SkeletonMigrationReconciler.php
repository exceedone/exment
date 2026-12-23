<?php

namespace Exceedone\Exment\Services\Installer;

use Illuminate\Database\Migrations\Migrator;

/**
 * Lets exment:update run on a database that came from an older Laravel skeleton.
 *
 * Laravel 11+ ships its default migrations as 0001_01_01_* (users, cache, jobs...), while a
 * v6 (Laravel 10) database already has those tables under the 2014_* / 2019_* names. After
 * restoring a v6 backup into a fresh v7 install, `migrate` would try to create `users` again
 * and stop before any Exment migration.
 *
 * For each pending 0001_01_01_* migration of the application that finds at least one of its
 * tables already there, the migration is run on its own with the existing tables skipped:
 * the missing tables (sessions, jobs...) are created and the migration is recorded as run.
 * A migration whose tables all are missing is left to `migrate` as usual.
 *
 * The same for the other names the skeleton had (2014_* users, 2019_* failed_jobs, personal_access_tokens, jobs...): a
 * backup of an older version imported over the database without emptying it leaves the tables the newer one made, and the
 * migrations say they are to be made. For the tables of TABLES only, when the migration does nothing but create them, and
 * when each table that is there has every column the migration makes. One without a column stops the update before
 * anything is changed (SkeletonTableException). A migration of anybody else is never touched.
 */
class SkeletonMigrationReconciler
{
    /**
     * File name prefix of the Laravel 11+ skeleton migrations.
     */
    public const PREFIX = '0001_01_01_';

    /** The tables of the Laravel skeleton. */
    public const TABLES = ['users', 'password_reset_tokens', 'password_resets', 'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'personal_access_tokens'];

    /**
     * @var Migrator
     */
    protected $migrator;

    /**
     * @var string directory of the application migrations
     */
    protected $path;

    /**
     * @var array<string> the tables handled whatever the name of the migration is
     */
    protected $tables;

    /**
     * @param array<string>|null $tables TABLES, others for the tests
     */
    public function __construct(Migrator $migrator, ?string $path = null, ?array $tables = null)
    {
        $this->migrator = $migrator;
        $this->path = $path ?? database_path('migrations');
        $this->tables = $tables ?? static::TABLES;
    }

    /**
     * Run the pending skeleton migrations whose tables partly or fully exist.
     *
     * @return array<string, array<string>> migration name => tables it created
     * @throws SkeletonTableException a table of the skeleton without a column of its migration; nothing is changed then
     */
    public function reconcile(): array
    {
        if (!$this->migrator->repositoryExists()) {
            return [];
        }

        $ran = $this->migrator->getRepository()->getRan();
        $schema = \DB::connection($this->migrator->getConnection())->getSchemaBuilder();

        $todo = [];
        foreach ($this->migrator->getMigrationFiles([$this->path]) as $name => $file) {
            if (in_array($name, $ran, true)) {
                continue;
            }

            $tables = $this->getCreatedTables($file);
            $missing = array_values(array_filter($tables, fn ($table) => !$schema->hasTable($table)));
            // nothing known, or nothing there yet: a normal migrate creates it
            if (empty($tables) || count($missing) === count($tables)) {
                continue;
            }
            if (!str_starts_with($name, static::PREFIX) && !$this->onlyCreatesKnownTables($name, $file, $tables, $missing, $schema)) {
                continue;
            }
            $todo[$name] = [$file, $missing];
        }

        // every table was looked at: nothing is changed when one of them stops the update
        $result = [];
        foreach ($todo as $name => [$file, $missing]) {
            $this->runSkippingExistingTables($file, $schema);
            $result[$name] = $missing;
        }

        return $result;
    }

    /**
     * Whether a migration of another name makes tables of the skeleton and nothing else, and the ones that are there have its
     * columns.
     *
     * @param array<string> $tables the tables it creates
     * @param array<string> $missing the ones that are not there
     * @param \Illuminate\Database\Schema\Builder $schema
     */
    protected function onlyCreatesKnownTables(string $name, string $file, array $tables, array $missing, $schema): bool
    {
        if (count(array_diff($tables, $this->tables)) > 0) {
            return false;
        }
        $wanted = $this->columnsOf($name, $file, $schema);
        if ($wanted === null) {
            return false;
        }
        foreach (array_diff($tables, $missing) as $table) {
            $lacks = array_diff(array_map('strtolower', $wanted[$table] ?? []), array_map('strtolower', $schema->getColumnListing($table)));
            if (count($lacks) > 0) {
                throw new SkeletonTableException("The table $table is in the database, but not as the migration $name makes it: it has no "
                    . implode(', ', $lacks) . '. Nothing was changed. If no other program uses the table, rename it (for example to '
                    . $table . '_old) and run exment:update again; if it is yours, take the migration out of ' . $this->path . '.');
            }
        }
        return true;
    }

    /**
     * The columns of the tables a migration creates, read without changing the database; null when it does something else.
     *
     * @param \Illuminate\Database\Schema\Builder $schema
     * @return array<string, array<int, string>>|null
     */
    protected function columnsOf(string $name, string $file, $schema): ?array
    {
        $recorder = new RecordTablesSchema($schema);
        $app = app();
        $app->instance('db.schema', $recorder);
        try {
            // a statement of the migration itself is not run either
            $queries = $schema->getConnection()->pretend(function () use ($name, $file): void {
                $migration = require_once $file;
                if (!is_object($migration)) {
                    // a class (Laravel 8 and older), or the file was read before
                    $class = \Illuminate\Support\Str::studly(implode('_', array_slice(explode('_', $name), 4)));
                    $migration = class_exists($class, false) ? new $class() : require $file;
                }
                if (is_object($migration) && method_exists($migration, 'up')) {
                    $migration->up();
                }
            });
        } catch (\Throwable $ex) {
            return null;
        } finally {
            $app->forgetInstance('db.schema');
        }
        return $recorder->onlyCreates && count($queries) === 0 && count($recorder->tables) > 0 ? $recorder->tables : null;
    }

    /**
     * Get the table names a migration file creates with Schema::create().
     *
     * @return array<string>
     */
    public function getCreatedTables(string $file): array
    {
        preg_match_all('/Schema::create\(\s*[\'"]([^\'"]+)[\'"]/', (string) file_get_contents($file), $matches);

        return array_values(array_unique($matches[1]));
    }

    /**
     * Run one migration while Schema::create() leaves the existing tables as they are.
     *
     * @param \Illuminate\Database\Schema\Builder $schema
     */
    protected function runSkippingExistingTables(string $file, $schema): void
    {
        $app = app();
        $app->instance('db.schema', new SkipExistingTablesSchema($schema));

        try {
            $this->migrator->run([$file]);
        } finally {
            // back to the binding of DatabaseServiceProvider
            $app->forgetInstance('db.schema');
        }
    }
}
