<?php

namespace Exceedone\Exment\Services\BackupRestore;

/**
 * Whether the database of a backup can be brought to this version after a restore (migrate and
 * exment:update). Checked before anything is changed, from the rows of the table "migrations" the
 * backup carries (its file "migrations.sql"): they say how far the schema of the backup went.
 *
 * - A backup of Exment 5.0 or later (Exment 6.x and 7.x included, with or without the file of
 *   the versions) is brought to this version by the restore.
 * - A backup of Exment 4.x or older does not have the migration of 5.0 (PHP 8): its data was
 *   written for PHP 7 and Laravel 6 or older, and was never tried on this version. It is refused,
 *   with the steps: restore it into Exment 6.2 or 7.x first, update there, back up again.
 * - A backup whose definition has the tables of Exment but not the rows of "migrations" (a file
 *   taken out of the zip, or a dump not made by Exment) cannot be brought to this version: migrate
 *   would make every table again over the restored ones. It is refused.
 */
class BackupCompatibility
{
    /**
     * The migration of Exment 5.0.0 (the data for PHP 8): every database of 5.0 or later has it.
     */
    public const MINIMUM_MIGRATION = '2022_06_17_133748_patch_php8';

    /** The oldest line of Exment whose backups are restored into this version. */
    public const MINIMUM_VERSION = '5.0';

    /**
     * The name of the file with the rows of the table of the migrations in a backup.
     */
    public static function migrationsFile(): string
    {
        $prefix = '';
        try {
            $prefix = strval(\DB::getTablePrefix());
        } catch (\Throwable $e) {
            // no connection: no prefix
        }
        return $prefix . 'migrations.sql';
    }

    /**
     * The names of the migrations in the rows of a dump of the table of the migrations
     * (INSERT INTO `migrations` VALUES (1,'2018_04_27_021034_create_table_define',1),...).
     *
     * @return array<int, string>
     */
    public static function migrationsIn(string $sql): array
    {
        preg_match_all("/'(\\d{4}_\\d{2}_\\d{2}_\\d{6}_[A-Za-z0-9_]+)'/", $sql, $m);
        return array_values(array_unique($m[1]));
    }

    /**
     * Why the database of a backup cannot be brought to this version, null when it can (or when
     * the backup has no database: a backup of the files only).
     *
     * @param bool $hasDefinition whether the backup has the definition of the tables
     * @param string|null $migrationsSql the text of its file of the migrations, null when it has none
     * @param \Closure|null $definition fn (): string, the text of the definition, read only when the
     *                     migrations are not there (whether it has the tables of Exment); null: it has
     */
    public static function problem(bool $hasDefinition, ?string $migrationsSql, ?\Closure $definition = null): ?string
    {
        if (!$hasDefinition) {
            return null;
        }
        $migrations = is_null($migrationsSql) ? [] : static::migrationsIn($migrationsSql);
        if (count($migrations) === 0) {
            // a definition without the tables of Exment (a part of a database): not told here
            if (isset($definition) && !static::definesExmentTables(strval($definition()))) {
                return null;
            }
            return strval(exmtrans('backup.message.restore_no_migrations', ['file' => static::migrationsFile()]));
        }
        if (!in_array(static::MINIMUM_MIGRATION, $migrations, true)) {
            return strval(exmtrans('backup.message.restore_too_old', [
                'minimum' => static::MINIMUM_VERSION,
                'newest' => static::newest($migrations) ?? '-',
            ]));
        }
        return null;
    }

    /**
     * Whether a table definition makes the tables of Exment (custom_tables), as mysqldump writes it.
     */
    public static function definesExmentTables(string $definition): bool
    {
        $prefix = '';
        try {
            $prefix = strval(\DB::getTablePrefix());
        } catch (\Throwable $e) {
        }
        return preg_match('/^CREATE TABLE (?:IF NOT EXISTS )?`' . preg_quote($prefix . 'custom_tables', '/') . '`/mi', $definition) === 1;
    }

    /**
     * The newest migration of a list (by its name, which begins with its date), null for none.
     *
     * @param array<int, string> $migrations
     */
    public static function newest(array $migrations): ?string
    {
        if (count($migrations) === 0) {
            return null;
        }
        sort($migrations, SORT_STRING);
        return strval(end($migrations));
    }

    /**
     * The same check on a backup zip, without extracting it. Null when it can be restored, or when
     * the zip cannot tell (the restore checks the extracted files again).
     */
    public static function problemOfZip(\ZipArchive $zip): ?string
    {
        $def = strval(config('exment.backup_info.def_file', 'table_definition.sql'));
        $hasDefinition = $zip->locateName($def) !== false;
        if (!$hasDefinition) {
            return null;
        }
        $sql = $zip->getFromName(static::migrationsFile());
        return static::problem(true, is_string($sql) ? $sql : null, function () use ($zip, $def) {
            $text = $zip->getFromName($def);
            return is_string($text) ? $text : '';
        });
    }
}
