<?php

namespace Exceedone\Exment\Database;

use Exceedone\Exment\Database\Query\Grammars\MySqlGrammar as QueryGrammar;
use Exceedone\Exment\Database\Schema\Grammars\MySqlGrammar as SchemaGrammar;
use Exceedone\Exment\Database\Schema\MySqlBuilder;
use Exceedone\Exment\Database\Query\Processors\MySqlProcessor;
use Exceedone\Exment\Exceptions\BackupRestoreCheckException;
use Exceedone\Exment\Exceptions\BackupFailedException;
use Exceedone\Exment\Services\BackupRestore\BackupLog;
use Illuminate\Database\Grammar;
use Illuminate\Database\MySqlConnection as BaseConnection;

class MySqlConnection extends BaseConnection implements ConnectionInterface
{
    use ConnectionTrait;

    // @phpstan-ignore-next-line
    protected static $isContainsColumnStatistics = null;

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
        return $this->withTablePrefix(new SchemaGrammar());
    }

    /**
     * Get the default query grammar instance.
     *
     * @return Grammar|QueryGrammar
     */
    protected function getDefaultQueryGrammar()
    {
        return $this->withTablePrefix(new QueryGrammar());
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
        $ls_output = shell_exec($mysqldump . ' --help');
        // @phpstan-ignore-next-line
        if (strpos($ls_output, '--set-gtid-purged') !== false) {
            $set_gtid = ' --set-gtid-purged=OFF';
        } else {
            $set_gtid = '';
        }
        $command = sprintf(
            '%s %s %s --no-tablespaces --comments --default-character-set=%s -h %s -u %s --password=%s -P %s',
            $mysqldump,
            $column_statistics,
            $set_gtid,
            escapeshellarg(strval($charset)),
            // quoted: a password with a space or a quote is given as it is (and masked as a whole)
            escapeshellarg(strval($host)),
            escapeshellarg(strval($username)),
            escapeshellarg(strval($password)),
            escapeshellarg(strval($dbport))
        );

        if ($table == null) {
            $file = path_join($tempDir, config('exment.backup_info.def_file', 'table_definition.sql'));
            // the tables only, not the views (as 7.2.9): a view whose definer is gone, or that the
            // user may not SHOW, stopped mysqldump here (ISS03024). The views are made again after
            // a restore (Restore::rebuildViews())
            $ignore = array_map(function ($view) use ($database) {
                return escapeshellarg('--ignore-table=' . $database . '.' . $view);
            }, $this->getViewListing(strval($database)));
            $command = sprintf('%s -d %s %s', $command, implode(' ', $ignore), escapeshellarg(strval($database)));
        } else {
            $file = sprintf('%s.sql', path_join($tempDir, $table));
            $command = sprintf('%s -t %s %s', $command, escapeshellarg(strval($database)), escapeshellarg(strval($table)));
        }

        // the error output of mysqldump goes to a file of its own, to be told when it fails
        $errorFile = $file . '.err';
        exec(sprintf('%s > %s 2> %s', $command, escapeshellarg($file), escapeshellarg($errorFile)), $output, $exitCode);
        $errors = is_file($errorFile) ? trim(strval(file_get_contents($errorFile))) : '';
        @unlink($errorFile);
        clearstatcache(true, $file);
        $size = is_file($file) ? intval(filesize($file)) : 0;
        $completed = static::isDumpCompleted($file);

        $log = BackupLog::current();
        if (isset($log)) {
            $log->info('mysqldump', [
                'target' => $table ?? '(definition)',
                'command' => BackupLog::mask($command),
                'exit_code' => $exitCode,
                'bytes' => $size,
                'dump_completed' => $completed,
                'errors' => $errors === '' ? null : mb_substr(BackupLog::mask($errors), 0, 2000),
            ]);
        }

        // a mysqldump that failed (e.g. no SHOW VIEW for a view, a broken view, a lost connection),
        // wrote nothing, or stopped before the end: the backup fails, nothing half is kept
        $name = basename($file);
        if ($exitCode !== 0) {
            throw new BackupFailedException(exmtrans('backup.message.dump_failed', [
                'file' => $name,
                'code' => $exitCode,
                'detail' => mb_substr(BackupLog::mask($errors), 0, 500),
            ]));
        }
        if ($size === 0) {
            throw new BackupFailedException(exmtrans('backup.message.dump_empty', ['file' => $name]));
        }
        if (!$completed) {
            throw new BackupFailedException(exmtrans('backup.message.dump_incomplete', ['file' => $name]));
        }
    }

    /**
     * Whether a file of mysqldump was written to the end: mysqldump writes "-- Dump completed" last.
     *
     * @param string $file
     * @return bool
     */
    /**
     * The views of the database, from information_schema.TABLES (listed without the SHOW VIEW
     * privilege).
     *
     * @return array<int, string>
     */
    public function getViewListing(string $database): array
    {
        try {
            $rows = $this->selectFromWriteConnection(
                "select TABLE_NAME as view_name from information_schema.TABLES where TABLE_SCHEMA = ? and TABLE_TYPE = 'VIEW' order by TABLE_NAME",
                [$database]
            );
        } catch (\Throwable $e) {
            return [];
        }
        return array_map(function ($row) {
            return strval(((array) $row)['view_name']);
        }, $rows);
    }

    /**
     * The views that cannot be read now: their DEFINER is not in the database, or a table they
     * read is gone (ISS03024).
     *
     * @return array<int, array{view: string, definer: string}>
     */
    public function unreadableViews(): array
    {
        try {
            $rows = $this->selectFromWriteConnection(
                'select TABLE_NAME as view_name, DEFINER as definer from information_schema.VIEWS where TABLE_SCHEMA = ? order by TABLE_NAME',
                [strval(config('database.connections.mysql.database', ''))]
            );
        } catch (\Throwable $e) {
            return [];
        }
        $bad = [];
        foreach ($rows as $row) {
            $row = (array) $row;
            $view = strval($row['view_name'] ?? '');
            if ($view === '') {
                continue;
            }
            try {
                $this->select('select 1 from ' . $this->getQueryGrammar()->wrapTable($view) . ' limit 0');
            } catch (\Throwable $e) {
                $bad[] = ['view' => $view, 'definer' => strval($row['definer'] ?? '')];
            }
        }
        return $bad;
    }

    public static function isDumpCompleted(string $file): bool
    {
        $size = is_file($file) ? filesize($file) : false;
        $handle = $size === false ? false : fopen($file, 'rb');
        if ($size === false || $handle === false) {
            return false;
        }
        fseek($handle, max(0, $size - 4096));
        $tail = strval(fread($handle, 4096));
        fclose($handle);

        return strpos($tail, '-- Dump completed') !== false;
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
            if ($isDefinition ? preg_match('/^CREATE TABLE /m', \File::get($def)) !== 1 : static::isDumpCutShort($file->getPathname())) {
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
        $head = is_file($path) ? strval(file_get_contents($path, false, null, 0, 4096)) : '';

        return preg_match('/^-- (?:MySQL|MariaDB) dump /mi', $head) === 1 && !static::isDumpCompleted($path);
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

        // get all table list (not the views: their data is in their tables)
        $views = $this->getViewListing(strval(config('database.connections.mysql.database', '')));
        $tables = array_values(array_diff(\Schema::getTableListing(), $views));

        $log = BackupLog::current();
        if (isset($log)) {
            $def = path_join($tempDir, config('exment.backup_info.def_file', 'table_definition.sql'));
            preg_match_all('/^CREATE TABLE /m', strval(@file_get_contents($def)), $created);
            $log->info('tables', ['in the database' => count($tables), 'in the definition' => count($created[0])]);
        }

        // backup each table
        $written = 0;
        foreach ($tables as $name) {
            if (stripos($name, 'exm__') === 0) {
                // backup table data which has virtual column
                $this->backupTable($tempDir, $name);
            } else {
                // backup table data with mysqldump
                $this->dumpDatabase($tempDir, $name);
            }
            $written++;
        }

        if (isset($log)) {
            $log->info('data written', ['tables' => $written]);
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
        $count = 0;
        \DB::table($table)->orderBy('id')->chunk(1000, function ($rows) use ($file, $outcols, &$count) {
            foreach ($rows as $row) {
                $count++;
                $array = (array)$row;
                $row = array_map(function ($key) use ($array) {
                    return $array[$key];
                }, $outcols);
                // write detail data
                $file->fputcsv($row);
            }
        });

        $log = BackupLog::current();
        if (isset($log)) {
            $file->fflush();
            $log->info('tsv', ['table' => $table, 'rows' => $count, 'bytes' => intval(@filesize($file->getPathname()))]);
        }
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
                escapeshellarg(strval($charset)),
                $host,
                $username,
                $password,
                $dbport,
                $database
            );

            // restore table definition
            $def = path_join($dirFullPath, config('exment.backup_info.def_file'));
            if (\File::exists($def)) {
                $command = sprintf('%s < %s', $mysqlcmd, $def);
                exec($command);
                \File::delete($def);
            }

            // get insert sql file for each tables
            $files = array_filter(\File::files($dirFullPath), function ($file) {
                $filename = $file->getFilename();
                // ignore "view_" file. (Bug fix v3.6.7)
                return preg_match('/.+\.sql$/i', $filename) && !preg_match('/^view_.*/i', $filename);
            });

            foreach ($files as $file) {
                $command = sprintf('%s < %s', $mysqlcmd, $file->getRealPath());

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
        // 'UTF8' means utf8mb3, which has no 4-byte character (emoji, rare kanji)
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
        return path_join_os(config('exment.backup_info.mysql_dir', ''), 'mysql');
    }

    // @phpstan-ignore-next-line
    protected static function getMysqlDumpPath()
    {
        return path_join_os(config('exment.backup_info.mysql_dir', ''), 'mysqldump');
    }
}
