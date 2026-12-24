<?php

namespace Exceedone\Exment\Database;

use Exceedone\Exment\Database\Query\Grammars\MySqlGrammar as QueryGrammar;
use Exceedone\Exment\Database\Schema\Grammars\MySqlGrammar as SchemaGrammar;
use Exceedone\Exment\Database\Schema\MySqlBuilder;
use Exceedone\Exment\Database\Query\Processors\MySqlProcessor;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Exceptions\BackupRestoreCheckException;
use Exceedone\Exment\Exceptions\BackupFailedException;
use Exceedone\Exment\Exceptions\RestoreFailedException;
use Illuminate\Database\Grammar;
use Illuminate\Database\MySqlConnection as BaseConnection;

class MySqlConnection extends BaseConnection implements ConnectionInterface
{
    use ConnectionTrait;

    /**
     * Run a statement. SQL a plugin wrote by hand that asks the JSON of a table for a value it does not keep there is
     * told of (PluginValueNotices); it runs as it is.
     *
     * @param string $query
     * @param array<mixed> $bindings
     * @return mixed
     */
    protected function run($query, $bindings, \Closure $callback)
    {
        \Exceedone\Exment\Services\Storage\PluginValueNotices::watch(strval($query));
        return parent::run($query, $bindings, $callback);
    }
    use MySqlClientTrait;

    // @phpstan-ignore-next-line
    protected static $isContainsColumnStatistics = null;

    /** @var bool|null */
    protected static $isContainsSetGtidPurged = null;

    /** The error output of the last dumpDatabase() (dumpErrorDetail()), told when it failed */
    protected string $lastDumpError = '';

    /**
     * The tables of a custom table (exm__) or of a relation (pivot__) that a table definition cut
     * short does not have, but the backup has their data and their table settings: made before
     * their data is loaded, like the table they are made from (table => custom_values or
     * custom_relation_values). Set by checkTablesNotInDefinition().
     *
     * @var array<string, string>
     */
    protected array $tablesToMake = [];

    /**
     * What the check before a restore found, for the log of the run: the definition (complete
     * or cut short), and each table it does not have with what is done (names and counts only).
     *
     * @var array<int, array<string, mixed>>
     */
    protected array $restoreChecks = [];

    /**
     * The tables made by the last restoreDatabase() (table => the table it was made like).
     *
     * @var array<string, string>
     */
    protected array $tablesMade = [];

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
     * @return int the exit code of mysqldump (0: done)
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
        // asked once, not for each table (each asked mysqldump --help again, ISS02943)
        $set_gtid = static::isContainsSetGtidPurged() ? ' --set-gtid-purged=OFF' : '';
        $command = sprintf(
            '%s %s %s %s %s --no-tablespaces --default-character-set=%s -h %s -u %s -P %s',
            $mysqldump,
            // the password: a file given when it runs (execClient), the first option
            static::DEFAULTS_ARGUMENT,
            // the TLS options of PDO (e.g. MYSQL_ATTR_SSL_CA), then the extra options of .env
            // (EXMENT_DB_DUMP_OPTIONS), e.g. for TLS
            static::clientArguments('dump_options'),
            $column_statistics,
            $set_gtid,
            escapeshellarg($charset),
            escapeshellarg($host),
            escapeshellarg($username),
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
            $command = sprintf('%s --comments -d %s', $command, implode(' ', $arguments));
        } else {
            $file = sprintf('%s.sql', path_join($tempDir, $table));
            $command = sprintf('%s --comments -t %s %s', $command, escapeshellarg($database), escapeshellarg($table));
        }
        // --comments (last, after the options of .env): mysqldump writes "-- Dump completed" at the
        // end, which tells that the file was written to the end (assertDumped())

        // the command holds the password: it is never written to a log.
        // The errors of mysqldump (e.g. a TLS error of the connection) are kept to be told (assertDumped()).
        $exitCode = static::execClient($command, '> ' . escapeshellarg($file), $errors, strval($password));
        $this->lastDumpError = strval($errors);

        return $exitCode;
    }

    /**
     * A dump that failed or wrote no file is not a backup: stop it.
     *
     * @throws BackupFailedException
     */
    protected function assertDumped(int $exitCode, string $file): void
    {
        if ($exitCode !== 0) {
            throw new BackupFailedException(static::withTlsHint(strval(exmtrans('backup.message.dump_failed', [
                'code' => $exitCode,
                'detail' => $this->lastDumpError,
            ])), $this->lastDumpError));
        }
        clearstatcache(true, $file);
        if (!is_file($file) || filesize($file) === 0) {
            throw new BackupFailedException(exmtrans('backup.message.dump_empty', [
                'file' => basename($file),
            ]));
        }
        // a dump that stopped part way although mysqldump ended with 0 (e.g. the connection was
        // cut, or a mysqldump of a server that ends 0 on an error): its file has no "-- Dump
        // completed" at the end. Before 7.2.9 such a file was kept, and the backup could not be
        // restored (the tables after that place were not in it)
        if (!static::isDefinitionComplete($file)) {
            throw new BackupFailedException(exmtrans('backup.message.dump_incomplete', [
                'file' => basename($file),
            ]));
        }
    }

    /**
     * Is Contains "set-gtid-purged" option (asked once)
     *
     * @return bool
     */
    protected static function isContainsSetGtidPurged(): bool
    {
        if (!is_null(static::$isContainsSetGtidPurged)) {
            return static::$isContainsSetGtidPurged;
        }
        $output = shell_exec(static::getMysqlDumpPath() . ' --help');

        return static::$isContainsSetGtidPurged = is_string($output) && strpos($output, '--set-gtid-purged') !== false;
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
     * Backup database
     *
     * @param string $tempDir dir path
     * @param callable|null $progress fn (array $info): void, after each table (ISS02943)
     * @return void
     */
    public function backupDatabase($tempDir, ?callable $progress = null)
    {
        // get all table list
        $tables = \Schema::getTableListing();
        $total = count($tables) + 1;

        // the number of tables first: the screen counts them from the start
        if (isset($progress)) {
            $progress(['total' => $total, 'start' => true]);
        }

        // export table definition
        $exitCode = $this->dumpDatabase($tempDir);
        $path = path_join($tempDir, config('exment.backup_info.def_file', 'table_definition.sql'));
        if (isset($progress)) {
            $progress(['total' => $total, 'table' => null, 'exit_code' => $exitCode, 'path' => $path]);
        }
        $this->assertDumped($exitCode, $path);

        // backup each table
        foreach ($tables as $name) {
            // the rows of the data imported again from elsewhere are left out (the definition is in it)
            if (!\Exceedone\Exment\Services\BackupRestore\Backup::backsUpData(strval($name))) {
                if (isset($progress)) {
                    $progress(['total' => $total, 'table' => $name, 'exit_code' => 0, 'rows' => 0, 'path' => null]);
                }
                continue;
            }
            if (stripos($name, 'exm__') === 0) {
                // backup table data which has virtual column
                $rows = $this->backupTable($tempDir, $name);
                $info = ['total' => $total, 'table' => $name, 'exit_code' => 0, 'rows' => $rows, 'path' => path_join($tempDir, $name . '.tsv')];
            } else {
                // backup table data with mysqldump
                $exitCode = $this->dumpDatabase($tempDir, $name);
                $info = ['total' => $total, 'table' => $name, 'exit_code' => $exitCode, 'path' => sprintf('%s.sql', path_join($tempDir, $name))];
            }
            if (isset($progress)) {
                $progress($info);
            }
            if (stripos($name, 'exm__') !== 0) {
                $this->assertDumped(intval($info['exit_code']), strval($info['path']));
            }
        }
    }

    /**
     * backup table data except virtual generated column.
     *
     * @param $tempDir
     * @param $table
     * @return int the rows written
     */
    // @phpstan-ignore-next-line
    protected function backupTable($tempDir, $table)
    {
        // create tsv file
        $file = new \SplFileObject(path_join($tempDir, $table . '.tsv'), 'w');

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
        $file->fwrite(static::tsvLine($outcols));

        $count = 0;
        // execute backup. contains soft deleted table. By the id (not an offset), so a large table is
        // not read again from its start for each part (ISS02943)
        \DB::table($table)->chunkById(1000, function ($rows) use ($file, $outcols, &$count) {
            foreach ($rows as $row) {
                $count++;
                $array = (array)$row;
                $row = array_map(function ($key) use ($array) {
                    return $array[$key];
                }, $outcols);
                // write detail data
                $file->fwrite(static::tsvLine($row));
            }
        }, 'id');

        return $count;
    }

    /**
     * The value of Backup's version file that tells a tsv writes NULL as the word NULL (importTsv()).
     */
    public const TSV_NULL_WORD = 'word';

    /**
     * One line of the tsv of a custom table, as importTsv() loads it with LOAD DATA
     * (FIELDS TERMINATED BY tab, OPTIONALLY ENCLOSED BY and ESCAPED BY '"').
     *
     * NULL is the bare word NULL and an empty string an empty field, so the two stay apart
     * (fputcsv wrote both as an empty field). A value that is the word NULL, or that has a tab,
     * a line break or a '"', is enclosed in '"' with each '"' doubled.
     *
     * @param array<int, mixed> $values
     */
    public static function tsvLine(array $values): string
    {
        return implode("\t", array_map(function ($value) {
            if (is_null($value)) {
                return 'NULL';
            }
            if (is_bool($value)) {
                $value = $value ? '1' : '0';
            }
            $value = strval($value);
            if (strcasecmp($value, 'NULL') === 0 || strpbrk($value, "\t\n\r\"") !== false) {
                return '"' . str_replace('"', '""', $value) . '"';
            }
            return $value;
        }, $values)) . "\n";
    }

    /**
     * Whether the tsv files of a folder write NULL as the word NULL (a backup made by tsvLine()):
     * Backup records it in its version file. Older backups and other folders write NULL as an
     * empty field, like an empty string.
     */
    protected function tsvWritesNullWord(string $dirFullPath): bool
    {
        $file = path_join($dirFullPath, \Exceedone\Exment\Model\Define::BACKUP_VERSION_FILE);
        if (!\File::exists($file)) {
            return false;
        }
        $json = json_decode(strval(\File::get($file)), true);
        return is_array($json) && ($json['tsv_null'] ?? null) === static::TSV_NULL_WORD;
    }


    /**
     * Restore database
     *
     * @param string $dirFullPath contains dir path
     * @param callable|null $progress fn (array $info): void, after each file (ISS02943)
     * @return void
     */
    public function restoreDatabase($dirFullPath, ?callable $progress = null)
    {
        // nothing is changed when the files or the client are not right
        $this->tablesMade = [];
        $this->checkRestore($dirFullPath);

        try {
            \DB::statement('SET FOREIGN_KEY_CHECKS=0;');

            // the mysql command, with the options of .env (EXMENT_DB_RESTORE_OPTIONS).
            // The command holds the password: it is never written to a log
            [$mysqlcmd, $password] = static::restoreClientCommand();

            // restore table definition
            $def = path_join($dirFullPath, config('exment.backup_info.def_file'));
            if (\File::exists($def)) {
                $backupTables = $this->getDefinitionTables($def);
                $complete = static::isDefinitionComplete($def);
                $this->removeViewDefiners($def);

                // a definition that did not load leaves the database half replaced: stopped here
                try {
                    static::importSqlFile($mysqlcmd, $def, $password);
                } catch (RestoreFailedException $e) {
                    if (isset($progress)) {
                        $progress(['table' => null, 'exit_code' => 1]);
                    }
                    throw $e;
                }
                \File::delete($def);

                $this->dropTablesNotInBackup($backupTables, $complete);
                // a definition cut short: the tables of the custom tables it does not have
                $this->makeTablesNotInDefinition();
                if (isset($progress)) {
                    $progress(['table' => null, 'exit_code' => 0]);
                }
            }

            // get insert sql file for each tables
            $files = array_filter(\File::files($dirFullPath), function ($file) {
                $filename = $file->getFilename();
                // ignore "view_" file. (Bug fix v3.6.7)
                return preg_match('/.+\.sql$/i', $filename) && !preg_match('/^view_.*/i', $filename);
            });

            foreach ($files as $file) {
                $table = $file->getBasename('.' . $file->getExtension());
                if (\Schema::hasTable($table)) {
                    \DB::table($table)->truncate();
                }

                $size = intval($file->getSize());
                $exitCode = 0;
                try {
                    static::importSqlFile($mysqlcmd, strval($file->getRealPath()), $password);
                } catch (RestoreFailedException $e) {
                    $exitCode = 1;
                    throw $e;
                } finally {
                    if (isset($progress)) {
                        $progress(['total' => count($files), 'table' => $table, 'exit_code' => $exitCode, 'bytes' => $size]);
                    }
                }
            }
        } finally {
            \DB::statement('SET FOREIGN_KEY_CHECKS=1;');
        }
    }


    /**
     * Whether a backup table definition file was written to the end ("-- Dump completed").
     *
     * A backup before 7.2.9 kept the file of a mysqldump that stopped: e.g. at a view the user
     * could not read without SHOW VIEW. The tables after that place (workflow_*) are not in the
     * file, while their data is in the backup.
     *
     * @param string $def table definition file path
     * @return bool
     */
    public static function isDefinitionComplete(string $def): bool
    {
        $size = is_file($def) ? filesize($def) : false;
        $handle = $size === false ? false : fopen($def, 'rb');
        if ($size === false || $handle === false) {
            return false;
        }
        fseek($handle, max(0, $size - 4096));
        $tail = strval(fread($handle, 4096));
        fclose($handle);

        return strpos($tail, '-- Dump completed') !== false;
    }

    /**
     * A table definition cut short: the data of each table it does not have must go into the
     * table the database has. Checked before anything is changed.
     *
     * The restore keeps those tables (and loads their data into them) instead of dropping them:
     * dropping them would lose the tables, and their data could not be loaded. When a table is not
     * there, or its columns are not the columns of the data, the restore is stopped here.
     *
     * @param string $dirFullPath the folder of the unzipped backup
     * @param string $def table definition file path
     * @return void
     * @throws RestoreFailedException nothing was restored
     */
    protected function checkTablesNotInDefinition(string $dirFullPath, string $def): void
    {
        $this->tablesToMake = [];
        $this->restoreChecks = [];
        $complete = static::isDefinitionComplete($def);
        $definedTables = \File::exists($def) ? $this->getDefinitionTables($def) : [];
        $this->restoreChecks[] = ['check' => 'definition', 'complete' => $complete, 'tables' => count($definedTables)];
        if ($complete) {
            return;
        }

        $defined = array_map('strtolower', $definedTables);
        foreach (\File::files($dirFullPath) as $file) {
            if (!preg_match('/^(.+)\.(sql|tsv)$/i', $file->getFilename(), $match)
                || preg_match('/^view_/i', $file->getFilename())
                || $file->getRealPath() === realpath($def)
                || in_array(strtolower($match[1]), $defined, true)) {
                continue;
            }
            $table = $match[1];
            $extension = strtolower($match[2]);
            $path = strval($file->getRealPath());

            if ($this->isDataOfTable($table, $path, $extension)) {
                $this->restoreChecks[] = ['check' => 'not in the definition', 'table' => $table, 'done' => 'loaded into the table there is'];
                continue;
            }

            // a table of a custom table or of a relation (a backup of an older version whose
            // mysqldump stopped half way, as before 7.2.9): made from the table settings the
            // backup has, like the table of its kind, when its data fits that table
            $like = $this->valueTableKind($table, $dirFullPath);
            if (isset($like) && $this->fitsTableOfDefinition($like, $def, $path, $extension)) {
                $this->tablesToMake[$table] = $like;
                $this->restoreChecks[] = ['check' => 'not in the definition', 'table' => $table, 'done' => 'made like ' . $like . ' (its table settings are in the backup)'];
                continue;
            }

            $this->restoreChecks[] = ['check' => 'not in the definition', 'table' => $table, 'done' => 'stopped: no table, no table settings in the backup, or other columns'];
            throw RestoreFailedException::nothingChanged(strval(exmtrans('backup.message.restore_definition_cut', ['table' => $table])));
        }
    }

    /**
     * What the check before the last restore found (names and counts only: never a value).
     *
     * @return array<int, array<string, mixed>>
     */
    public function restoreChecks(): array
    {
        return $this->restoreChecks;
    }

    /**
     * The tables the last restore made, as their table definition was not in the backup.
     *
     * @return array<string, string> table => the table it was made like
     */
    public function tablesMade(): array
    {
        return $this->tablesMade;
    }

    /**
     * The kind of a table of a custom table (exm__<suuid>: custom_values) or of a relation
     * (pivot__<suuid>_<suuid>: custom_relation_values) whose table settings are in the backup
     * (the data of custom_tables), or null.
     *
     * @param string $table
     * @param string $dirFullPath the folder of the unzipped backup
     * @return string|null
     */
    protected function valueTableKind(string $table, string $dirFullPath): ?string
    {
        if (preg_match('/^exm__([0-9a-z]+)$/i', $table, $m)) {
            $suuids = [$m[1]];
            $like = 'custom_values';
        } elseif (preg_match('/^pivot__([0-9a-z]+)_([0-9a-z]+)$/i', $table, $m)) {
            $suuids = [$m[1], $m[2]];
            $like = 'custom_relation_values';
        } else {
            return null;
        }

        $settings = path_join($dirFullPath, SystemTableName::CUSTOM_TABLE . '.sql');
        if (!\File::exists($settings)) {
            return null;
        }
        $data = \File::get($settings);
        foreach ($suuids as $suuid) {
            if (strpos($data, "'" . $suuid . "'") === false) {
                return null;
            }
        }

        return $like;
    }

    /**
     * Whether the data of a table goes into a table made like $like: the columns of $like in
     * the definition of the backup (its version), or in the database when the definition does
     * not have it.
     *
     * @param string $like custom_values or custom_relation_values
     * @param string $def table definition file path
     * @param string $path the data file
     * @param string $extension "sql" or "tsv"
     * @return bool
     */
    protected function fitsTableOfDefinition(string $like, string $def, string $path, string $extension): bool
    {
        $columns = $this->definitionColumns($def, $like);
        if (count($columns) === 0) {
            if (!\Schema::hasTable($like)) {
                return false;
            }
            $columns = collect(\Schema::getColumnDefinitions($like))->filter(function ($column) {
                return !boolval($column['virtual']);
            })->map(function ($column) {
                return strtolower($column['column_name']);
            })->values()->all();
        }

        if ($extension === 'tsv') {
            $file = new \SplFileObject($path, 'r');
            $file->setCsvControl("\t");
            $header = $file->fgetcsv();

            return is_array($header) && array_map(function ($name) {
                return strtolower(strval($name));
            }, $header) === $columns;
        }

        $insert = static::getFirstInsert($path);
        if ($insert === true) {
            return true;
        }
        if ($insert === false) {
            return false;
        }
        if (isset($insert['columns'])) {
            return count(array_diff($insert['columns'], $columns)) === 0;
        }

        return $insert['count'] === count($columns);
    }

    /**
     * The stored columns of a table in a table definition (CREATE TABLE of mysqldump), lower
     * cased, in their order; generated columns are left out. Empty when it is not there.
     *
     * @param string $def table definition file path
     * @param string $table
     * @return array<int, string>
     */
    protected function definitionColumns(string $def, string $table): array
    {
        if (!\File::exists($def)) {
            return [];
        }
        $quoted = preg_quote(str_replace('`', '``', $table), '/');
        if (!preg_match('/^CREATE TABLE (?:IF NOT EXISTS )?`' . $quoted . '` \((.*?)^\)/ms', \File::get($def), $m)) {
            return [];
        }

        $columns = [];
        // not '/\R/': without u it takes the byte 0x85 inside a character of UTF-8 (a Japanese comment)
        foreach (preg_split('/\r\n|\r|\n/', $m[1]) ?: [] as $line) {
            if (preg_match('/^\s*`((?:[^`]|``)+)`\s/', $line, $c) && stripos($line, ' GENERATED ALWAYS ') === false) {
                $columns[] = strtolower(str_replace('``', '`', $c[1]));
            }
        }

        return $columns;
    }

    /**
     * Make the tables a cut short definition does not have (tablesToMake), like the table of
     * their kind the definition has just made, before their data is loaded.
     *
     * @return void
     */
    protected function makeTablesNotInDefinition(): void
    {
        $this->tablesMade = [];
        foreach ($this->tablesToMake as $table => $like) {
            if (\Schema::hasTable($table)) {
                continue;
            }
            // the names are checked (valueTableKind()): letters, numbers and "_" only
            \DB::statement(sprintf('CREATE TABLE IF NOT EXISTS `%s%s` LIKE `%s%s`', $this->getTablePrefix(), $table, $this->getTablePrefix(), $like));
            $this->tablesMade[$table] = $like;
        }
    }

    /**
     * Whether the data file (.sql of mysqldump, or .tsv) goes into the table the database has.
     *
     * @param string $table
     * @param string $path
     * @param string $extension "sql" or "tsv"
     * @return bool
     */
    protected function isDataOfTable(string $table, string $path, string $extension): bool
    {
        if (!\Schema::hasTable($table)) {
            return false;
        }

        $columns = collect(\Schema::getColumnDefinitions($table));
        $all = $columns->map(function ($column) {
            return strtolower($column['column_name']);
        })->values()->all();
        $stored = $columns->filter(function ($column) {
            return !boolval($column['virtual']);
        })->map(function ($column) {
            return strtolower($column['column_name']);
        })->values()->all();

        // the tsv: the header has the columns, loaded in this order
        if ($extension === 'tsv') {
            $file = new \SplFileObject($path, 'r');
            $file->setCsvControl("\t");
            $header = $file->fgetcsv();

            return is_array($header) && array_map(function ($name) {
                return strtolower(strval($name));
            }, $header) === $stored;
        }

        $insert = static::getFirstInsert($path);
        // no data: nothing to load
        if ($insert === true) {
            return true;
        }
        if ($insert === false) {
            return false;
        }
        if (isset($insert['columns'])) {
            return count(array_diff($insert['columns'], $all)) === 0;
        }

        return $insert['count'] === count($all) || $insert['count'] === count($stored);
    }

    /**
     * The first INSERT of a data file of mysqldump: its columns (when it names them), and the
     * number of the values of its first row. The rows may be on lines of their own (MariaDB).
     *
     * @param string $path
     * @return array{columns: array<string>|null, count: int}|bool true: no INSERT, false: not read
     */
    protected static function getFirstInsert(string $path)
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }

        try {
            // the INSERT: from its line to "VALUES ("
            $text = null;
            while (($read = fgets($handle)) !== false) {
                if (is_null($text) && stripos($read, 'INSERT INTO ') !== 0) {
                    continue;
                }
                $text = strval($text) . $read;
                if (preg_match('/^INSERT INTO `(?:[^`]|``)+`\s*(?:\(([^)]*)\)\s*)?VALUES\s*\(/is', $text, $match)) {
                    break;
                }
                // not an INSERT mysqldump writes
                if (strlen($text) > 65536) {
                    return false;
                }
            }
            if (is_null($text)) {
                return true;
            }
            if (!isset($match[0])) {
                return false;
            }

            $columns = null;
            if (isset($match[1]) && $match[1] !== '') {
                preg_match_all('/`((?:[^`]|``)+)`/', $match[1], $names);
                $columns = array_map(function ($name) {
                    return strtolower(str_replace('``', '`', $name));
                }, $names[1]);
            }

            // the values of the first row: the commas outside of the strings and of the brackets
            $count = 1;
            $depth = 1;
            $quote = null;
            $escaped = false;
            $chunk = substr($text, strlen($match[0]));
            do {
                $length = strlen($chunk);
                for ($i = 0; $i < $length; $i++) {
                    $char = $chunk[$i];
                    if ($escaped) {
                        $escaped = false;
                        continue;
                    }
                    if (!is_null($quote)) {
                        if ($char === '\\') {
                            $escaped = true;
                        } elseif ($char === $quote) {
                            $quote = null;
                        }
                        continue;
                    }
                    if ($char === "'" || $char === '"') {
                        $quote = $char;
                    } elseif ($char === '(') {
                        $depth++;
                    } elseif ($char === ')') {
                        if (--$depth === 0) {
                            return ['columns' => $columns, 'count' => $count];
                        }
                    } elseif ($char === ',' && $depth === 1) {
                        $count++;
                    }
                }
            } while (($chunk = fgets($handle)) !== false);

            // the row does not end
            return false;
        } finally {
            fclose($handle);
        }
    }

    /**
     * Remove the DEFINER of the views in a backup table definition file.
     *
     * A backup of an older version has the views, with the user who made them as the DEFINER:
     * a database user without SET_USER_ID (SUPER) cannot make a view of another user, and the
     * restore stopped there. Without the DEFINER, the view is made by the user of the restore
     * (and made again after the restore: Restore::rebuildViews()).
     *
     * @param string $def table definition file path
     * @return void
     */
    protected function removeViewDefiners($def)
    {
        $contents = \File::get($def);
        $removed = preg_replace('#^/\*!50013 DEFINER=.*\*/\h*\R#m', '', $contents);
        if (is_string($removed) && $removed !== $contents) {
            \File::put($def, $removed);
        }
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
     * A table definition cut short (a backup before 7.2.9, isDefinitionComplete()) does not have
     * the tables after the place mysqldump stopped (workflow_*), while their data is in the
     * backup: nothing is dropped, and their data goes into them (checkTablesNotInDefinition()).
     *
     * @param array<string> $backupTables
     * @param bool $complete whether the table definition was written to the end
     * @return void
     */
    protected function dropTablesNotInBackup(array $backupTables, bool $complete = true)
    {
        // logged by Restore::execute(), after the log files of the backup are brought back
        if (!$complete) {
            return;
        }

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
     * The column names of the first line of a tsv written by backupTable().
     *
     * @return array<int, string> lower case; empty when the file cannot be read
     */
    protected function tsvHeaderColumns(string $path): array
    {
        $handle = @fopen($path, 'r');
        if ($handle === false) {
            return [];
        }
        $line = fgets($handle);
        fclose($handle);
        if ($line === false) {
            return [];
        }
        return array_map(function ($column) {
            return strtolower(trim(strval($column)));
        }, str_getcsv(rtrim($line, "\r\n"), "\t", '"', '"'));
    }

    /**
     * insert table data from backup tsv files.
     *
     * @param string $dirFullPath restore file path
     * @param callable|null $progress fn (array $info): void, after each file (ISS02943)
     */
    // @phpstan-ignore-next-line
    public function importTsv($dirFullPath, ?callable $progress = null)
    {
        // get tsv files in target folder
        /** @phpstan-ignore-next-line */
        $files = array_filter(\File::files($dirFullPath), function ($file) {
            return preg_match('/.+\.tsv$/i', $file);
        });

        // the tsv is written from the utf8mb4 connection: load it with the same charset.
        // 'UTF8' means utf8mb3, which turns every 4-byte character (emoji, rare kanji) into "?"
        $charset = config('database.connections.mysql.charset', 'utf8mb4');
        $nullWord = $this->tsvWritesNullWord(strval($dirFullPath));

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
                %s
                SET created_at = nullif(created_at, '0000-00-00 00:00:00'),
                    updated_at = nullif(updated_at, '0000-00-00 00:00:00'),
                    deleted_at = nullif(deleted_at, '0000-00-00 00:00:00'),
                    created_user_id = nullif(created_user_id, 0),
                    updated_user_id = nullif(updated_user_id, 0),
                    deleted_user_id = nullif(deleted_user_id, 0),
                    parent_id = nullif(parent_id, 0)
__EOT__;
                // The fields of the tsv are the columns of its header (backupTable() leaves the virtual columns out).
                // Without this list LOAD DATA maps the fields to ALL the columns of the table, the virtual ones
                // included: a virtual column that is not the last one (a converted table has column_xxx before
                // value_original and the typed columns) shifts every field after it. ISS00064 H-11
                $header = $this->tsvHeaderColumns($file->getPathName());
                $known = array_map('strtolower', \Schema::getColumnListing($table));
                // A tsv of an older backup writes NULL as an empty field, like an empty string. For the internal
                // columns of a converted table (value_original, the typed pcol_ columns) an empty field is not valid
                // JSON, an integer or a date: MySQL stops the restore (error 3140) after it emptied the table, MariaDB
                // (CHECK json_valid) drops the whole row without an error, and a number column stores 0. They are read
                // into a variable and set with nullif() (the column is converted before a SET that names the column
                // itself). A backup written by tsvLine() has NULL as the word NULL: an empty field is an empty string
                // and is kept as it is (a text column keeps '', not NULL).
                $fields = [];
                $sets = [];
                foreach ($header as $i => $column) {
                    if (!in_array($column, $known, true)) {
                        $fields[] = "@skipped{$i}";
                    } elseif (\Exceedone\Exment\Services\Storage\PhysicalNaming::isInternalAttribute($column)) {
                        $fields[] = "@internal{$i}";
                        $sets[] = $nullWord ? "`{$column}` = @internal{$i}" : "`{$column}` = nullif(@internal{$i}, '')";
                    } else {
                        $fields[] = "`{$column}`";
                    }
                }
                $columnList = empty($fields) ? '' : '(' . implode(', ', $fields) . ')';
                foreach ($sets as $set) {
                    $cmd .= ",\n                    {$set}";
                }
                $query = sprintf($cmd, addslashes($file->getPathName()), $table, $charset, $columnList);
                // a failure (e.g. local_infile is off) after the table was emptied: stopped midway
                $cnt = $this->loadTsvFile($query, $file->getPathName());

                if (isset($progress)) {
                    $progress(['total' => count($files), 'table' => $table, 'rows' => intval($cnt), 'bytes' => intval($file->getSize())]);
                }
            }
        } finally {
            \DB::statement('SET FOREIGN_KEY_CHECKS=1;');
        }
    }



    // @phpstan-ignore-next-line
    public function createView($viewName, $query)
    {
        $viewName = $this->getQueryGrammar()->wrapTable($viewName);
        // SQL SECURITY INVOKER: read with the rights of the reader, so the view does not break
        // when the database user who made it (its DEFINER) is gone (ISS03001, View\SystemViews)
        \DB::statement("
            CREATE OR REPLACE SQL SECURITY INVOKER VIEW $viewName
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
        // escapeshellarg neutralizes shell metacharacters ($(), backticks, ;, |, &)
        // and handles spaces, on both *nix (single quotes) and Windows (double quotes).
        return escapeshellarg($path);
    }

    // @phpstan-ignore-next-line
    protected static function getMysqlDumpPath()
    {
        $path = path_join_os(config('exment.backup_info.mysql_dir', ''), 'mysqldump');
        // escapeshellarg neutralizes shell metacharacters ($(), backticks, ;, |, &)
        // and handles spaces, on both *nix (single quotes) and Windows (double quotes).
        return escapeshellarg($path);
    }
}
