<?php

namespace Exceedone\Exment\Database;

use Exceedone\Exment\Database\Query\Grammars\MySqlGrammar as QueryGrammar;
use Exceedone\Exment\Database\Schema\Grammars\MySqlGrammar as SchemaGrammar;
use Exceedone\Exment\Database\Schema\MySqlBuilder;
use Exceedone\Exment\Database\Query\Processors\MySqlProcessor;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Exceptions\BackupRestoreCheckException;
use Exceedone\Exment\Exceptions\BackupFailedException;
use Illuminate\Database\Grammar;
use Illuminate\Database\MySqlConnection as BaseConnection;

class MySqlConnection extends BaseConnection implements ConnectionInterface
{
    use ConnectionTrait;

    // @phpstan-ignore-next-line
    protected static $isContainsColumnStatistics = null;

    /**
     * Tables of the Laravel skeleton that Exment shares or may also create: never Exment's own,
     * so a restore keeps them even when the backup does not have them.
     */
    protected const FRAMEWORK_TABLES = [
        'migrations',
        'users',
        'password_reset_tokens',
        'password_resets',
        'sessions',
        'cache',
        'cache_locks',
        'jobs',
        'job_batches',
        'failed_jobs',
        'personal_access_tokens',
    ];

    /**
     * Get a schema builder instance for the connection.
     *
     * @return MySqlBuilder
     */
    public function getSchemaBuilder()
    {
        // @phpstan-ignore-next-line
        if (is_null($this->schemaGrammar)) {
            $this->useDefaultSchemaGrammar();
        }

        return new MySqlBuilder($this);
    }

    /**
     * Get the default schema grammar instance.
     *
     * @return Grammar|SchemaGrammar
     */
    protected function getDefaultSchemaGrammar()
    {
        return new SchemaGrammar($this);
    }

    /**
     * Get the default query grammar instance.
     *
     * @return Grammar|QueryGrammar
     */
    protected function getDefaultQueryGrammar()
    {
        return new QueryGrammar($this);
    }

    /**
     * Get the default post processor instance.
     *
     * @return MySqlProcessor
     */
    protected function getDefaultPostProcessor()
    {
        return new MySqlProcessor();
    }


    /**
     * dumpDatabase mysqldump for backup table definition or table data.
     *
     * @param string $tempDir backup target table (default:null)
     * @param string $table
     * @return void
     */
    protected function dumpDatabase($tempDir, $table = null)
    {
        // get table connect info
        $host = config('database.connections.mysql.host', '');
        $username = config('database.connections.mysql.username', '');
        $password = config('database.connections.mysql.password', '');
        $database = config('database.connections.mysql.database', '');
        $dbport = config('database.connections.mysql.port', '');
        $charset = config('database.connections.mysql.charset', 'utf8mb4');

        // mysqldump v8.0 or later, append "column-statistics=0" option
        // https://serverfault.com/questions/912162/mysqldump-throws-unknown-table-column-statistics-in-information-schema-1109
        $column_statistics = static::isContainsColumnStatistics() ? '--column-statistics=0' : '';

        $mysqldump = static::getMysqlDumpPath();
        $ls_output = strval(shell_exec($mysqldump . ' --help'));
        if (strpos($ls_output, '--set-gtid-purged') !== false) {
            $set_gtid = ' --set-gtid-purged=OFF';
        } else {
            $set_gtid = '';
        }
        $command = sprintf(
            '%s %s %s --no-tablespaces --default-character-set=%s -h %s -u %s --password=%s -P %s',
            $mysqldump,
            $column_statistics,
            $set_gtid,
            escapeshellarg($charset),
            escapeshellarg($host),
            escapeshellarg($username),
            escapeshellarg($password),
            escapeshellarg($dbport)
        );

        if ($table == null) {
            $file = path_join($tempDir, config('exment.backup_info.def_file', 'table_definition.sql'));
            // the tables only: the views (view_workflow_*) are made again after a restore
            // (Restore::rebuildViews()). Dumping a view needs the SHOW VIEW privilege, which the
            // database user may not have
            $arguments = array_map(function ($view) use ($database) {
                return escapeshellarg('--ignore-table=' . $database . '.' . $view);
            }, $this->getViewListing(strval($database)));
            $arguments[] = escapeshellarg($database);
            $command = sprintf('%s -d %s', $command, implode(' ', $arguments));
        } else {
            $file = sprintf('%s.sql', path_join($tempDir, $table));
            $command = sprintf('%s -t %s %s', $command, escapeshellarg($database), escapeshellarg($table));
        }

        // the errors of mysqldump (e.g. a TLS error of the connection) are kept to be told. The error
        // file is redirected first: the error of the shell when the dump file cannot be opened is
        // kept too
        $errorFile = static::dumpErrorFile();
        exec(sprintf('%s 2> %s > %s', $command, escapeshellarg($errorFile), escapeshellarg($file)), $output, $return_var);
        $errors = is_file($errorFile) ? strval(@file_get_contents($errorFile)) : '';
        @unlink($errorFile);

        if ($return_var !== 0) {
            throw new BackupFailedException(exmtrans('backup.message.cmd_check_error', [
                'cmd' => sprintf('mysqldump (exit code %d) %s', $return_var, static::dumpErrorDetail($errors, strval($password))),
            ]));
        }
        clearstatcache(true, $file);
        if (!is_file($file) || filesize($file) === 0) {
            throw new BackupFailedException(exmtrans('backup.message.cmd_check_error', [
                'cmd' => sprintf('mysqldump (%s: 0 byte)', basename($file)),
            ]));
        }
    }

    /**
     * A new file for the error output of a client command, in the temporary folder of the system.
     */
    protected static function dumpErrorFile(): string
    {
        $file = @tempnam(sys_get_temp_dir(), 'exment-dump-');
        return is_string($file) ? $file : path_join(sys_get_temp_dir(), 'exment-dump-' . bin2hex(random_bytes(8)));
    }

    /**
     * The error output of mysqldump / mysql to be shown: without the warning about the password on
     * the command line, without the password, and not too long.
     */
    public static function dumpErrorDetail(string $errors, ?string $password = null): string
    {
        $lines = collect(preg_split('/\r\n|\r|\n/', $errors) ?: [])
            ->map(function ($line) {
                return trim((string) $line);
            })
            ->filter(function ($line) {
                return $line !== '' && stripos($line, 'Using a password on the command line') === false;
            });

        $detail = $lines->implode(' ');
        // the argument of the password, as the command gives it
        $detail = (string) preg_replace('/--password=(\'[^\']*\'|"[^"]*"|\S*)/', '--password=***', $detail);
        // the password itself: a short one would also hide the words that hold its letters
        if (!is_null($password) && mb_strlen($password) >= 4) {
            $detail = str_replace($password, '***', $detail);
        }
        if (mb_strlen($detail) > 500) {
            $detail = mb_substr($detail, 0, 500) . '...';
        }
        return $detail;
    }

    /**
     * Get the views of the database.
     *
     * Read from information_schema.TABLES, which lists a view without the SHOW VIEW privilege.
     *
     * @param string $database
     * @return array<string>
     */
    protected function getViewListing(string $database): array
    {
        $rows = $this->selectFromWriteConnection(
            "select TABLE_NAME as view_name from information_schema.TABLES where TABLE_SCHEMA = ? and TABLE_TYPE = 'VIEW' order by TABLE_NAME",
            [$database]
        );

        return array_map(function ($row) {
            return strval(((array)$row)['view_name']);
        }, $rows);
    }

    /**
     * Is Contains "column-statistics" option
     *
     * @return bool
     */
    protected static function isContainsColumnStatistics()
    {
        if (!is_null(static::$isContainsColumnStatistics)) {
            return static::$isContainsColumnStatistics;
        }
        $mysqldump = static::getMysqlDumpPath();
        $command = sprintf(
            '%s --help',
            $mysqldump
        );
        exec($command, $output);

        static::$isContainsColumnStatistics = collect($output)->contains(function ($o) {
            return strpos($o, 'column-statistics') !== false;
        });

        return static::$isContainsColumnStatistics;
    }


    public function getDatabaseDriverName(): string
    {
        return 'MySQL';
    }


    /**
     * Check execute backup database
     *
     * @return bool
     * @throws BackupRestoreCheckException
     */
    public function checkBackup(): bool
    {
        $commands = [static::getMysqlDumpPath(), static::getMysqlPath()];
        foreach ($commands as $command) {
            $execCommand = "$command --version";
            exec($execCommand, $output, $return_var);

            if ($return_var != 0) {
                throw new BackupRestoreCheckException(exmtrans('backup.message.cmd_check_error', ['cmd' => $execCommand]));
            }
        }

        return true;
    }

    /**
     * Whether use unicode if search multiple column
     *
     * @return boolean
     */
    public function isUseUnicodeMultipleColumn(): bool
    {
        return false;
    }


    /**
     * Restore database
     *
     * @param string $tempDir dir path
     * @return void
     */
    public function backupDatabase($tempDir)
    {
        // export table definition
        $this->dumpDatabase($tempDir);

        // get all table list
        $tables = \Schema::getTableListing();

        // backup each table
        foreach ($tables as $name) {
            if (stripos($name, 'exm__') === 0) {
                // backup table data which has virtual column
                $this->backupTable($tempDir, $name);
            } else {
                // backup table data with mysqldump
                $this->dumpDatabase($tempDir, $name);
            }
        }
    }

    /**
     * backup table data except virtual generated column.
     *
     * @param $tempDir
     * @param $table
     * @return void
     */
    // @phpstan-ignore-next-line
    protected function backupTable($tempDir, $table)
    {
        // create tsv file
        $file = new \SplFileObject(path_join($tempDir, $table . '.tsv'), 'w');
        $file->setCsvControl("\t");

        // get column definition
        $columns = \Schema::getColumnDefinitions($table);

        // get output field name list (not virtual column)
        $outcols = [];
        foreach ($columns as $column) {
            if (!boolval($column['virtual'])) {
                $outcols[] = strtolower($column['column_name']);
            }
        }
        // write column header
        $file->fputcsv($outcols);

        // execute backup. contains soft deleted table
        \DB::table($table)->orderBy('id')->chunk(1000, function ($rows) use ($file, $outcols) {
            foreach ($rows as $row) {
                $array = (array)$row;
                $row = array_map(function ($key) use ($array) {
                    return $array[$key];
                }, $outcols);
                // write detail data
                $file->fputcsv($row);
            }
        });
    }


    /**
     * Restore database
     *
     * @param string $dirFullPath contains dir path
     * @return void
     * @throws BackupRestoreCheckException nothing was restored
     */
    public function restoreDatabase($dirFullPath)
    {
        // nothing is changed when the files are not right
        $this->checkRestore($dirFullPath);

        try {
            \DB::statement('SET FOREIGN_KEY_CHECKS=0;');

            // get table connect info
            $host = config('database.connections.mysql.host', '');
            $username = config('database.connections.mysql.username', '');
            $password = config('database.connections.mysql.password', '');
            $database = config('database.connections.mysql.database', '');
            $dbport = config('database.connections.mysql.port', '');
            $charset = config('database.connections.mysql.charset', 'utf8mb4');

            $mysqlcmd = sprintf(
                '%s --default-character-set=%s -h %s -u %s --password=%s -P %s %s',
                static::getMysqlPath(),
                escapeshellarg($charset),
                escapeshellarg($host),
                escapeshellarg($username),
                escapeshellarg($password),
                escapeshellarg($dbport),
                escapeshellarg($database)
            );

            // restore table definition
            $def = path_join($dirFullPath, config('exment.backup_info.def_file'));
            if (\File::exists($def)) {
                $backupTables = $this->getDefinitionTables($def);
                $cutShort = static::isDumpCutShort($def);

                $command = sprintf('%s < %s', $mysqlcmd, escapeshellarg($def));
                exec($command, $output, $return_var);
                \File::delete($def);

                // a definition that did not load leaves the database half replaced: keep the rest as it is.
                // A definition cut short (a user without SHOW VIEW: it stops at the first view) does not
                // have every table of the backup: they are kept, and their data are loaded into them
                if ($return_var == 0 && !$cutShort) {
                    $this->dropTablesNotInBackup($backupTables);
                }
            }

            // get insert sql file for each tables
            $files = array_filter(\File::files($dirFullPath), function ($file) {
                $filename = $file->getFilename();
                // ignore "view_" file. (Bug fix v3.6.7)
                return preg_match('/.+\.sql$/i', $filename) && !preg_match('/^view_.*/i', $filename);
            });

            foreach ($files as $file) {
                $command = sprintf('%s < %s', $mysqlcmd, escapeshellarg($file->getRealPath()));

                $table = $file->getBasename('.' . $file->getExtension());
                if (\Schema::hasTable($table)) {
                    \DB::table($table)->truncate();
                }

                exec($command);
            }
        } finally {
            \DB::statement('SET FOREIGN_KEY_CHECKS=1;');
        }
    }


    /**
     * Check the files of a backup before the database is changed. A backup whose mysqldump failed has
     * empty .sql files, or files with only the first lines of mysqldump: each table would be emptied,
     * and nothing loaded into it.
     *
     * @param string $dirFullPath the folder of the unzipped backup
     * @return void
     * @throws BackupRestoreCheckException nothing was restored
     */
    public function checkRestore($dirFullPath)
    {
        $files = array_filter(\File::files($dirFullPath), function ($file) {
            // as restoreDatabase(): the "view_" files are not loaded
            return preg_match('/.+\.(sql|tsv)$/i', $file->getFilename()) && !preg_match('/^view_.*\.sql$/i', $file->getFilename());
        });
        if (count($files) === 0) {
            // the files only: the database is not changed
            return;
        }

        $refuse = function (string $reason) {
            throw new BackupRestoreCheckException(exmtrans('backup.message.restore_file_error') . ' (' . $reason . ')');
        };
        $def = path_join($dirFullPath, config('exment.backup_info.def_file', 'table_definition.sql'));
        if (!\File::exists($def)) {
            $refuse(basename($def) . ': not found');
        }
        foreach ($files as $file) {
            if (strtolower($file->getExtension()) !== 'sql') {
                continue;
            }
            if ($file->getSize() === 0) {
                $refuse($file->getFilename() . ': 0 byte');
            }
            // the definition may stop at a view the user could not read: the tables before it are there
            $isDefinition = $file->getFilename() === basename($def);
            if ($isDefinition ? count($this->getDefinitionTables($def)) === 0 : static::isDumpCutShort($file->getPathname())) {
                $refuse($file->getFilename() . ': the dump is not complete');
            }
        }
    }

    /**
     * Whether a file of mysqldump or mariadb-dump stops before its end: its first lines have the name
     * of the program, but its last ones do not have "-- Dump completed". A file without comments
     * ("skip-comments") has neither, and is taken as it is.
     */
    public static function isDumpCutShort(string $path): bool
    {
        $handle = is_file($path) ? fopen($path, 'rb') : false;
        if ($handle === false) {
            return false;
        }
        $head = strval(fread($handle, 4096));
        fseek($handle, max(0, intval(filesize($path)) - 4096));
        $tail = strval(fread($handle, 4096));
        fclose($handle);

        return preg_match('/^-- (?:MySQL|MariaDB) dump /mi', $head) === 1 && strpos($tail, '-- Dump completed') === false;
    }

    /**
     * Get the table names a backup table definition file creates.
     *
     * @param string $def table definition file path
     * @return array<string>
     */
    protected function getDefinitionTables($def): array
    {
        preg_match_all('/^CREATE TABLE (?:IF NOT EXISTS )?`((?:[^`]|``)+)`/m', \File::get($def), $matches);

        return array_map(function ($table) {
            return str_replace('``', '`', $table);
        }, $matches[1]);
    }

    /**
     * Drop the Exment tables the backup does not have.
     *
     * Restore replaces only the tables in the backup, so an Exment table made after the backup
     * (a newer version's table, a custom table's exm__ table) would keep the data of the
     * database being replaced while the restored migrations table no longer records it:
     * line_account_links would link LINE accounts to user ids of other users, and
     * exment:update would fail to create the table again.
     *
     * Only tables Exment owns are dropped. A restore into a newer Laravel skeleton must not
     * remove the framework tables the backup predates (sessions, cache, jobs, ...): dropping
     * "sessions" takes the whole site down with HTTP 500, and exment:update cannot recover it.
     *
     * @param array<string> $backupTables
     * @return void
     */
    protected function dropTablesNotInBackup(array $backupTables)
    {
        foreach ($this->getTablesNotInBackup($backupTables, \Schema::getTableListing()) as $table) {
            \DB::statement('DROP TABLE IF EXISTS ' . $this->getQueryGrammar()->wrap($table));
        }
    }

    /**
     * Get the Exment-owned tables of the database the backup does not have.
     *
     * @param array<string> $backupTables tables the backup table definition creates
     * @param array<string> $tables tables the database has
     * @return array<string>
     */
    protected function getTablesNotInBackup(array $backupTables, array $tables): array
    {
        $backupTables = array_map('strtolower', $backupTables);

        // not a dump of an Exment database (empty or cut short): it cannot tell what to keep
        if (!in_array('custom_tables', $backupTables, true) || !in_array('migrations', $backupTables, true)) {
            return [];
        }

        $exmentTables = $this->getExmentTableNames();

        return array_values(array_filter($tables, function ($table) use ($backupTables, $exmentTables) {
            $table = strtolower($table);

            // keep the tables the backup restored, and every table Exment does not own
            // (framework tables the backup predates, and tables added outside Exment)
            return !in_array($table, $backupTables, true)
                && $this->isExmentOwnedTable($table, $exmentTables);
        }));
    }

    /**
     * Whether Exment owns this table (so it is safe to drop on restore).
     *
     * @param string $table lower-cased table name
     * @param array<string> $exmentTables lower-cased tables Exment's migrations create
     * @return bool
     */
    protected function isExmentOwnedTable(string $table, array $exmentTables): bool
    {
        // custom table data (exm__<suuid>) and relation pivot tables (pivot__<suuid>_<suuid>)
        if (strpos($table, 'exm__') === 0 || strpos($table, 'pivot__') === 0) {
            return true;
        }

        return in_array($table, $exmentTables, true);
    }

    /**
     * Get the lower-cased table names Exment's own migrations create.
     *
     * Read from the package migration files so the list follows the migrations instead of a
     * hand-kept copy. The migrations name a table either as a string or as a SystemTableName
     * constant, through Schema:: or a schema builder ($schema->create(...)): a table only one
     * of them finds would keep the replaced data after a restore.
     *
     * The framework tables Exment shares are excluded ("migrations", always restored from the
     * backup, and "password_reset_tokens", which Exment only creates when the host application
     * did not): a backup predating them must not take them away.
     *
     * @return array<string>
     */
    protected function getExmentTableNames(): array
    {
        $tables = [];

        foreach (\File::glob(path_join(exment_package_path(), 'database', 'migrations', '*.php')) as $file) {
            if (!preg_match_all('/(?:Schema::|->)create\(\s*(?:[\'"]([A-Za-z0-9_]+)[\'"]|SystemTableName::([A-Za-z0-9_]+))/', \File::get($file), $matches, PREG_SET_ORDER)) {
                continue;
            }

            foreach ($matches as $match) {
                // the group that did not match is empty or missing
                $name = $match[1] ?? '';
                if ($name !== '') {
                    $tables[] = strtolower($name);
                    continue;
                }

                $constant = SystemTableName::class . '::' . ($match[2] ?? '');
                if (defined($constant)) {
                    $tables[] = strtolower(strval(constant($constant)));
                }
            }
        }

        return array_values(array_diff(array_unique($tables), static::FRAMEWORK_TABLES));
    }


    /**
     * Whether the data of the custom tables (.tsv) of an unzipped backup can be loaded:
     * importTsv() uses LOAD DATA LOCAL INFILE, which the server (@@local_infile, off by default
     * since MySQL 8) and the client (PDO::MYSQL_ATTR_LOCAL_INFILE) both have to allow. Asked
     * before a restore changes anything, as it empties a table before it loads its data.
     *
     * @param string $dirFullPath the folder of the unzipped backup
     * @return void
     * @throws BackupRestoreCheckException nothing was restored
     */
    public function checkLocalInfile($dirFullPath)
    {
        $files = array_filter(\File::files($dirFullPath), function ($file) {
            return preg_match('/.+\.tsv$/i', $file->getFilename()) === 1;
        });
        if (count($files) === 0) {
            return;
        }

        $server = $this->isLocalInfileServer();
        if ($server && $this->isLocalInfileClient()) {
            return;
        }
        throw new BackupRestoreCheckException(
            strval(exmtrans($server ? 'backup.message.restore_local_infile_client' : 'backup.message.restore_local_infile_off'))
            . ' / ' . strval(exmtrans('backup.message.local_infile_hint'))
        );
    }

    /**
     * Whether the server allows LOAD DATA LOCAL INFILE.
     */
    protected function isLocalInfileServer(): bool
    {
        $row = (array) $this->selectOne('SELECT @@local_infile AS local_infile');
        return in_array(strtolower(strval(array_values($row)[0] ?? '')), ['1', 'on'], true);
    }

    /**
     * Whether this connection of PHP allows LOAD DATA LOCAL INFILE (Exment turns it on,
     * Initialize::initializeConfig()).
     */
    protected function isLocalInfileClient(): bool
    {
        if (!defined('PDO::MYSQL_ATTR_LOCAL_INFILE')) {
            return false;
        }
        $options = $this->getConfig('options');
        return is_array($options) && boolval($options[\PDO::MYSQL_ATTR_LOCAL_INFILE] ?? false);
    }

    /**
     * insert table data from backup tsv files.
     *
     * @param string $dirFullPath restore file path
     */
    // @phpstan-ignore-next-line
    public function importTsv($dirFullPath)
    {
        // get tsv files in target folder
        /** @phpstan-ignore-next-line */
        $files = array_filter(\File::files($dirFullPath), function ($file) {
            return preg_match('/.+\.tsv$/i', $file);
        });

        // the tsv is written from the utf8mb4 connection: load it with the same charset.
        // 'UTF8' means utf8mb3, which turns every 4-byte character (emoji, rare kanji) into "?"
        $charset = config('database.connections.mysql.charset', 'utf8mb4');

        try {
            \DB::statement('SET FOREIGN_KEY_CHECKS=0;');

            // load table data from tsv file
            foreach ($files as $file) {
                $table = $file->getBasename('.' . $file->getExtension());

                if (!\Schema::hasTable($table)) {
                    continue;
                }
                \DB::table($table)->truncate();

                $cmd = <<<__EOT__
                LOAD DATA local INFILE '%s'
                INTO TABLE %s
                CHARACTER SET '%s'
                FIELDS TERMINATED BY '\t'
                OPTIONALLY ENCLOSED BY '\"'
                ESCAPED BY '\"'
                LINES TERMINATED BY '\\n'
                IGNORE 1 LINES
                SET created_at = nullif(created_at, '0000-00-00 00:00:00'),
                    updated_at = nullif(updated_at, '0000-00-00 00:00:00'),
                    deleted_at = nullif(deleted_at, '0000-00-00 00:00:00'),
                    created_user_id = nullif(created_user_id, 0),
                    updated_user_id = nullif(updated_user_id, 0),
                    deleted_user_id = nullif(deleted_user_id, 0),
                    parent_id = nullif(parent_id, 0)
__EOT__;
                $query = sprintf($cmd, addslashes($file->getPathName()), $table, $charset);
                $cnt = \DB::connection()->getpdo()->exec($query);

                //return $cnt;
            }
        } finally {
            \DB::statement('SET FOREIGN_KEY_CHECKS=1;');
        }
    }



    // @phpstan-ignore-next-line
    public function createView($viewName, $query)
    {
        $viewName = $this->getQueryGrammar()->wrapTable($viewName);
        \DB::statement("
            CREATE OR REPLACE VIEW $viewName
            AS " . $query->toSql(), $query->getBindings());
    }

    // @phpstan-ignore-next-line
    public function dropView($viewName)
    {
        $viewName = $this->getQueryGrammar()->wrapTable($viewName);
        \DB::statement("DROP VIEW IF EXISTS " . $viewName);
    }


    // @phpstan-ignore-next-line
    protected static function getMysqlPath()
    {
        $path = path_join_os(config('exment.backup_info.mysql_dir', ''), 'mysql');
        // Quote path if it contains spaces (Windows compatibility)
        return (strpos($path, ' ') !== false) ? '"' . $path . '"' : $path;
    }

    // @phpstan-ignore-next-line
    protected static function getMysqlDumpPath()
    {
        $path = path_join_os(config('exment.backup_info.mysql_dir', ''), 'mysqldump');
        // Quote path if it contains spaces (Windows compatibility)
        return (strpos($path, ' ') !== false) ? '"' . $path . '"' : $path;
    }
}
