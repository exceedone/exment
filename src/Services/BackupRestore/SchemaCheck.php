<?php

namespace Exceedone\Exment\Services\BackupRestore;

use Exceedone\Exment\Enums\SystemTableName;

/**
 * After a restore: the tables of Exment's migrations that the migrations table says were made,
 * but that the database does not have.
 *
 * It happens when a backup carries the record of a migration without its table (the database
 * of the backup once had a newer version, then an older one was put on it), or when a migration
 * stopped half way. `migrate` then skips the migration and the table stays missing: the backup
 * page itself could not open (backup_runs). The record of such a migration is taken away so that
 * `migrate` makes the table again; a table still missing after that ends the restore as failed.
 */
class SchemaCheck
{
    /**
     * Forget what this process knows of the schema: the database was replaced (a restore) or is
     * about to be migrated. Some answers are kept for the whole process because the columns are
     * never dropped while it runs (TableStorage::installed()); a restore of an older backup does
     * drop them, and a migration of that older schema (2026_06_29_000001_create_line_flex_template_table
     * on a backup of 6.2) would then read the columns of the hybrid storage before the migration
     * that adds them ("Unknown column custom_tables.storage_mode").
     */
    public static function forgetProcessCaches(): void
    {
        \Exceedone\Exment\Services\Storage\TableStorage::forgetInstalled();
        \Exceedone\Exment\Services\AccountSuspensions::forgetColumns();
        \Exceedone\Exment\Services\AiVia::reset();
        // the database was replaced or migrated (a restore by the mysql client is not seen by the connection)
        \Exceedone\Exment\Services\SchemaColumns::changed();
        \Exceedone\Exment\Model\System::clearCache();
    }

    /**
     * The tables each migration of Exment makes in up(), less the tables a migration drops or
     * renames in up() (they are not expected to be there).
     *
     * @return array<string, array<int, string>> migration name => lower-cased tables
     */
    public static function migrationTables(): array
    {
        $made = [];
        $gone = [];
        foreach (\File::glob(path_join(exment_package_path(), 'database', 'migrations', '*.php')) ?: [] as $file) {
            $up = static::upBody(strval(\File::get($file)));
            $name = basename($file, '.php');
            foreach (static::namesIn('/(?:Schema::|->)create\(\s*(?:[\'"]([A-Za-z0-9_]+)[\'"]|SystemTableName::([A-Za-z0-9_]+))/', $up) as $table) {
                $made[$name][] = $table;
            }
            foreach (static::namesIn('/(?:Schema::|->)(?:dropIfExists|drop|rename)\(\s*(?:[\'"]([A-Za-z0-9_]+)[\'"]|SystemTableName::([A-Za-z0-9_]+))/', $up) as $table) {
                $gone[] = $table;
            }
        }
        $out = [];
        foreach ($made as $name => $tables) {
            $tables = array_values(array_diff(array_unique($tables), $gone, ['migrations', 'users', 'password_reset_tokens']));
            if (count($tables) > 0) {
                $out[$name] = $tables;
            }
        }
        return $out;
    }

    /**
     * The migrations recorded as run whose tables are not in the database.
     *
     * @return array<string, array<int, string>> migration name => the missing tables
     */
    public static function missing(): array
    {
        if (!\Schema::hasTable('migrations')) {
            return [];
        }
        $ran = array_flip(\DB::table('migrations')->pluck('migration')->map(fn ($m) => strval($m))->all());
        $existing = array_flip(array_map('strtolower', \Schema::getTableListing()));
        $out = [];
        foreach (static::migrationTables() as $name => $tables) {
            if (!isset($ran[$name])) {
                continue;
            }
            $missing = array_values(array_filter($tables, fn ($t) => !isset($existing[$t])));
            if (count($missing) > 0) {
                $out[$name] = $missing;
            }
        }
        return $out;
    }

    /**
     * Take away the record of the migrations whose tables are all missing (so that `migrate`
     * runs them again), and of the later migrations that change only those tables (a column
     * added to it: the table made again needs it too). A migration that made other tables still
     * there, or that changes other tables too, is left as it is.
     *
     * @param array<string, array<int, string>> $missing as missing()
     * @return array<int, string> the migrations forgotten
     */
    public static function forget(array $missing): array
    {
        $tables = static::migrationTables();
        $forgotten = [];
        $remade = [];
        foreach ($missing as $name => $gone) {
            if (count(array_diff($tables[$name] ?? [], $gone)) > 0) {
                continue;
            }
            $forgotten[] = $name;
            $remade = array_merge($remade, $gone);
        }
        if (count($forgotten) === 0) {
            return [];
        }
        $first = min($forgotten);
        foreach (static::migrationChanges() as $name => $changed) {
            if ($name > $first && count($changed) > 0 && count(array_diff($changed, $remade)) === 0) {
                $forgotten[] = $name;
            }
        }
        $forgotten = array_values(array_unique($forgotten));
        sort($forgotten);
        \DB::table('migrations')->whereIn('migration', $forgotten)->delete();
        return $forgotten;
    }

    /**
     * The tables each migration of Exment changes in up() (Schema::table), lower-cased.
     *
     * @return array<string, array<int, string>> migration name => tables
     */
    public static function migrationChanges(): array
    {
        $out = [];
        foreach (\File::glob(path_join(exment_package_path(), 'database', 'migrations', '*.php')) ?: [] as $file) {
            $up = static::upBody(strval(\File::get($file)));
            $tables = static::namesIn('/(?:Schema::|->)table\(\s*(?:[\'"]([A-Za-z0-9_]+)[\'"]|SystemTableName::([A-Za-z0-9_]+))/', $up);
            $out[basename($file, '.php')] = array_values(array_unique($tables));
        }
        ksort($out);
        return $out;
    }

    /**
     * Before migrate, after a restore: the migrations of the application, not of Exment (the
     * default ones of the Laravel skeleton: users, cache, jobs...), not recorded as run while the
     * tables they make are there already. A backup of an older Exment (v6) has its own record of
     * those tables under other names (2014_10_12_000000_create_users_table), so `migrate` would
     * stop at "Base table or view already exists" (0001_01_01_000000_create_users_table).
     *
     * - all its tables there: recorded as run (what it makes is there);
     * - only empty tables in its way: they are dropped, and the migration makes them again (the
     *   "users" of Laravel is not used by Exment, and is empty);
     * - a table with rows in its way (failed_jobs or jobs of v6, kept by Exment's own migration):
     *   set aside under another name (`kept`), so that the migration makes all of its tables; after
     *   migrate, putBackKept() drops the empty one the migration made and puts the table with its
     *   rows back. No row is lost and nobody has to run a command. When a table cannot be set aside,
     *   it is told (`conflicts`), as before.
     *
     * @return array{recorded: array<int, string>, dropped: array<int, string>, kept: array<string, string>, conflicts: array<string, array<int, string>>}
     */
    public static function settleAppMigrations(): array
    {
        $out = ['recorded' => [], 'dropped' => [], 'kept' => [], 'conflicts' => []];
        if (!\Schema::hasTable('migrations')) {
            return $out;
        }
        $ran = array_flip(\DB::table('migrations')->pluck('migration')->map(fn ($m) => strval($m))->all());
        $existing = array_flip(array_map('strtolower', \Schema::getTableListing()));
        $package = rtrim(str_replace('\\', '/', strval(realpath(path_join(exment_package_path(), 'database', 'migrations')))), '/');
        $batch = intval(\DB::table('migrations')->max('batch')) + 1;
        foreach (static::appMigrationFiles() as $name => $file) {
            if (isset($ran[$name]) || str_starts_with(str_replace('\\', '/', strval(realpath($file))), $package . '/')) {
                continue;
            }
            $up = static::upBody(strval(\File::get($file)));
            $made = array_values(array_unique(static::namesIn('/(?:Schema::|->)create\(\s*(?:[\'"]([A-Za-z0-9_]+)[\'"]|SystemTableName::([A-Za-z0-9_]+))/', $up)));
            $there = array_values(array_filter($made, fn ($t) => isset($existing[$t])));
            if (count($there) === 0) {
                continue;
            }
            if (count($there) === count($made)) {
                \DB::table('migrations')->insert(['migration' => $name, 'batch' => $batch]);
                $out['recorded'][] = $name;
                continue;
            }
            $full = array_values(array_filter($there, fn ($t) => \DB::table($t)->limit(1)->count() > 0));
            if (count($full) > 0) {
                // the tables with rows set aside for the migration, put back after migrate
                $aside = static::setAside($full);
                if ($aside === null) {
                    $out['conflicts'][$name] = $full;
                    continue;
                }
                $out['kept'] += $aside;
            }
            foreach (array_diff($there, $full) as $table) {
                \Schema::dropIfExists($table);
                $out['dropped'][] = $table;
            }
        }
        return $out;
    }

    /**
     * Tables with rows renamed out of the way of a migration of the application (a short unique
     * name, within the length MySQL allows). Null, with nothing renamed, when one cannot be.
     *
     * @param array<int, string> $tables
     * @return array<string, string>|null table => the name it is kept under
     */
    protected static function setAside(array $tables): ?array
    {
        $aside = [];
        try {
            foreach ($tables as $table) {
                $kept = substr('exm_kept_' . $table, 0, 40) . '_' . substr(bin2hex(random_bytes(4)), 0, 8);
                \Schema::rename($table, $kept);
                $aside[$table] = $kept;
            }
            return $aside;
        } catch (\Throwable $e) {
            static::putBackKept($aside);
            return null;
        }
    }

    /**
     * After migrate (whether it went through or not): the tables set aside by settleAppMigrations()
     * back under their names, with their rows; the empty table the migration made in their place is
     * dropped. A table that cannot be put back stays under its kept name, in the result.
     *
     * @param array<string, string> $kept table => the name it is kept under
     * @return array<string, string> the tables left under their kept names
     */
    public static function putBackKept(array $kept): array
    {
        $left = [];
        foreach ($kept as $table => $name) {
            try {
                if (!\Schema::hasTable($name)) {
                    continue;
                }
                \Schema::dropIfExists($table);
                \Schema::rename($name, $table);
            } catch (\Throwable $e) {
                $left[$table] = $name;
            }
        }
        return $left;
    }

    /**
     * The migration files `migrate` runs: the folder of the application and the paths registered
     * (packages), name => file.
     *
     * @return array<string, string>
     */
    protected static function appMigrationFiles(): array
    {
        $migrator = app('migrator');
        $paths = array_merge([database_path('migrations')], $migrator->paths());
        return $migrator->getMigrationFiles($paths);
    }

    /**
     * The text of up() (else the whole file).
     */
    protected static function upBody(string $source): string
    {
        $start = strpos($source, 'function up');
        if ($start === false) {
            return $source;
        }
        $end = strpos($source, 'function down', $start);
        return $end === false ? substr($source, $start) : substr($source, $start, $end - $start);
    }

    /**
     * @return array<int, string> lower-cased
     */
    protected static function namesIn(string $pattern, string $text): array
    {
        if (!preg_match_all($pattern, $text, $matches, PREG_SET_ORDER)) {
            return [];
        }
        $out = [];
        foreach ($matches as $match) {
            $name = $match[1] ?? '';
            if ($name === '') {
                $constant = SystemTableName::class . '::' . ($match[2] ?? '');
                $name = defined($constant) ? strval(constant($constant)) : '';
            }
            if ($name !== '') {
                $out[] = strtolower($name);
            }
        }
        return $out;
    }
}
