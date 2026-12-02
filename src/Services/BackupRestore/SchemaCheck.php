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
     * runs them again). A migration that made other tables still there is left as it is.
     *
     * @param array<string, array<int, string>> $missing as missing()
     * @return array<int, string> the migrations forgotten
     */
    public static function forget(array $missing): array
    {
        $tables = static::migrationTables();
        $forgotten = [];
        foreach ($missing as $name => $gone) {
            if (count(array_diff($tables[$name] ?? [], $gone)) > 0) {
                continue;
            }
            \DB::table('migrations')->where('migration', $name)->delete();
            $forgotten[] = $name;
        }
        return $forgotten;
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
