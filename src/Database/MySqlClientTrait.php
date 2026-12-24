<?php

namespace Exceedone\Exment\Database;

use Exceedone\Exment\Exceptions\RestoreFailedException;

/**
 * The client commands of MySQL and MariaDB (mysqldump, mysql) for the backup and the restore:
 * their extra options from .env, their error output, and the checks before a restore.
 */
trait MySqlClientTrait
{
    /**
     * Put just after the name of mysql / mysqldump in a command: execClient() puts there the file
     * of the password (--defaults-extra-file), or nothing when there is no password.
     */
    public const DEFAULTS_ARGUMENT = '__EXMENT_MYSQL_DEFAULTS_FILE__';

    /**
     * The names of the TLS attributes of PDO for MySQL ("SSL_CA", ...), see pdoMysqlAttribute().
     */
    public const PDO_MYSQL_TLS_ATTRIBUTES = ['SSL_CA', 'SSL_CAPATH', 'SSL_CERT', 'SSL_KEY', 'SSL_CIPHER', 'SSL_VERIFY_SERVER_CERT'];

    /**
     * The extra options of a client command from .env, each one escaped:
     * EXMENT_DB_DUMP_OPTIONS (mysqldump, "dump_options") and EXMENT_DB_RESTORE_OPTIONS (mysql,
     * "restore_options"), e.g. "--ssl-mode=DISABLED" or "--defaults-extra-file=/path/my.cnf".
     *
     * @param string $key "dump_options" or "restore_options"
     */
    public static function clientOptions(string $key): string
    {
        return implode(' ', array_map('escapeshellarg', static::clientOptionList($key)));
    }

    /**
     * The extra options of a client command from .env, not escaped.
     *
     * @param string $key "dump_options" or "restore_options"
     * @return array<int, string>
     */
    protected static function clientOptionList(string $key): array
    {
        $value = config('exment.backup_info.' . $key);
        if (!is_string($value) || trim($value) === '') {
            return [];
        }
        return preg_split('/\s+/', trim($value)) ?: [];
    }

    /**
     * The output of --version of the client commands (mysqldump or mysql), asked once for each
     * command: whether it is the one of MariaDB, and its version.
     *
     * @var array<string, string>
     */
    protected static $clientVersionOutput = [];

    /**
     * The TLS options of PDO (the options of the connection of the database, as the connection
     * has them, e.g. MYSQL_ATTR_SSL_CA of .env) as the options of the client commands, each one
     * escaped, so that the client connects as PDO does:
     *
     * - MYSQL_ATTR_SSL_CA: --ssl-ca
     * - MYSQL_ATTR_SSL_CAPATH: --ssl-capath (the MariaDB client takes it only when it is built
     *   with OpenSSL)
     * - MYSQL_ATTR_SSL_CERT: --ssl-cert
     * - MYSQL_ATTR_SSL_KEY: --ssl-key
     * - MYSQL_ATTR_SSL_CIPHER: --ssl-cipher
     * - MYSQL_ATTR_SSL_VERIFY_SERVER_CERT (true or false, only when it is set): the client of
     *   MariaDB --ssl-verify-server-cert / --skip-ssl-verify-server-cert; the client of MySQL
     *   (8.0 or later, without --ssl-verify-server-cert) --ssl-mode=VERIFY_IDENTITY (with a CA) /
     *   --ssl-mode=REQUIRED (with another TLS option)
     *
     * When MYSQL_ATTR_SSL_VERIFY_SERVER_CERT is false, PDO does not check the server certificate at
     * all, even with a CA. The clients check the chain of the certificate with --ssl-ca or
     * --ssl-capath, even with --skip-ssl-verify-server-cert (MariaDB) or --ssl-mode=REQUIRED (MySQL):
     * so the CA is not given to them then (TLS is still used: --ssl of MariaDB, --ssl-mode=REQUIRED
     * of MySQL).
     *
     * When no TLS option is set, PDO connects without TLS. The client of MariaDB 11.4 or later uses
     * TLS by default and fails on a server without TLS ("SSL is required, but the server does not
     * support it"): it is given --skip-ssl, unless the options of .env have an option of TLS.
     *
     * The options of .env (EXMENT_DB_DUMP_OPTIONS, EXMENT_DB_RESTORE_OPTIONS) come after them, and
     * can change them (e.g. --ssl).
     *
     * @param string $key "dump_options" (mysqldump) or "restore_options" (mysql)
     */
    public static function sslOptions(string $key = 'dump_options'): string
    {
        $tls = static::pdoMysqlTlsOptions(static::clientPdoOptions());
        if (count($tls) === 0) {
            if (static::clientUsesTlsByDefault($key) && !static::hasTlsOption(static::clientOptionList($key))) {
                return escapeshellarg('--skip-ssl');
            }
            return '';
        }

        $verify = array_key_exists('SSL_VERIFY_SERVER_CERT', $tls)
            ? filter_var($tls['SSL_VERIFY_SERVER_CERT'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
            : null;

        $arguments = [];
        $files = [];
        foreach (['SSL_CA' => '--ssl-ca', 'SSL_CAPATH' => '--ssl-capath', 'SSL_CERT' => '--ssl-cert', 'SSL_KEY' => '--ssl-key', 'SSL_CIPHER' => '--ssl-cipher'] as $name => $option) {
            $value = $tls[$name] ?? null;
            if (!is_string($value) || trim($value) === '') {
                continue;
            }
            $files[$name] = $value;
            // PDO does not check the server certificate: the clients would check its chain with the CA
            if ($verify === false && in_array($name, ['SSL_CA', 'SSL_CAPATH'], true)) {
                continue;
            }
            $arguments[] = escapeshellarg($option . '=' . $value);
        }

        if (!is_null($verify)) {
            if (static::isMariaDBClient($key)) {
                if (!$verify && count($files) > 0) {
                    // PDO uses TLS (it has a TLS file or cipher), without the CA here
                    $arguments[] = escapeshellarg('--ssl');
                }
                $arguments[] = escapeshellarg($verify ? '--ssl-verify-server-cert' : '--skip-ssl-verify-server-cert');
            } elseif ($verify && (isset($files['SSL_CA']) || isset($files['SSL_CAPATH']))) {
                // the client of MySQL checks the name of the server only with a CA
                $arguments[] = escapeshellarg('--ssl-mode=VERIFY_IDENTITY');
            } elseif (!$verify && count($files) > 0) {
                // TLS without a check of the certificate, as PDO
                $arguments[] = escapeshellarg('--ssl-mode=REQUIRED');
            }
        }
        return implode(' ', $arguments);
    }

    /**
     * Whether the options (of .env) have an option of TLS (--ssl, --ssl-..., --skip-ssl...,
     * --tls-...): then the client is left as they set it.
     *
     * @param array<int, string> $options
     */
    protected static function hasTlsOption(array $options): bool
    {
        foreach ($options as $option) {
            if (preg_match('/^--(?:skip-|disable-|enable-)?(?:ssl|tls)(?:[-_=]|$)/i', $option) === 1) {
                return true;
            }
        }
        return false;
    }

    /**
     * The TLS attributes of PDO for MySQL that this PHP has: name ("SSL_CA") => attribute.
     *
     * @return array<string, int>
     */
    public static function pdoMysqlTlsAttributes(): array
    {
        $attributes = [];
        foreach (static::PDO_MYSQL_TLS_ATTRIBUTES as $name) {
            $attribute = static::pdoMysqlAttribute($name);
            if (!is_null($attribute)) {
                $attributes[$name] = $attribute;
            }
        }
        return $attributes;
    }

    /**
     * The TLS options that are set in the options of PDO: name ("SSL_CA") => value.
     *
     * A value set to false is set (e.g. MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => false); null, and an
     * empty file or cipher, is not set.
     *
     * @param mixed $options the options of PDO of a connection (attribute => value)
     * @return array<string, mixed>
     */
    public static function pdoMysqlTlsOptions($options): array
    {
        if (!is_array($options)) {
            return [];
        }
        $tls = [];
        foreach (static::pdoMysqlTlsAttributes() as $name => $attribute) {
            if (!array_key_exists($attribute, $options)) {
                continue;
            }
            $value = $options[$attribute];
            if (is_null($value) || ($name !== 'SSL_VERIFY_SERVER_CERT' && is_string($value) && trim($value) === '')) {
                continue;
            }
            $tls[$name] = $value;
        }
        return $tls;
    }

    /**
     * The options of PDO of the connection of the database: of the default connection when it is
     * a connection of MySQL or MariaDB (e.g. DB_CONNECTION=mariadb, with its own TLS options),
     * else of "mysql".
     *
     * @return array<mixed>
     */
    protected static function clientPdoOptions(): array
    {
        $name = config('database.default');
        if (!is_string($name) || !in_array(config("database.connections.{$name}.driver"), ['mysql', 'mariadb'], true)) {
            $name = 'mysql';
        }
        $options = config("database.connections.{$name}.options");
        return is_array($options) ? $options : [];
    }

    /**
     * The output of --version of the client command of $key, asked once for each command.
     *
     * @param string $key "dump_options" (mysqldump) or "restore_options" (mysql)
     */
    protected static function clientVersionOutput(string $key): string
    {
        $command = $key === 'restore_options' ? static::getMysqlPath() : static::getMysqlDumpPath();
        if (!array_key_exists($command, static::$clientVersionOutput)) {
            $output = [];
            exec($command . ' --version 2>&1', $output);
            static::$clientVersionOutput[$command] = implode("\n", $output);
        }
        return static::$clientVersionOutput[$command];
    }

    /**
     * Whether the client command of $key is the one of MariaDB (its --version says "MariaDB").
     *
     * @param string $key "dump_options" (mysqldump) or "restore_options" (mysql)
     */
    protected static function isMariaDBClient(string $key): bool
    {
        return stripos(static::clientVersionOutput($key), 'MariaDB') !== false;
    }

    /**
     * The version of MariaDB of the client command of $key (e.g. "11.8.9"), null when it is not
     * the one of MariaDB or the version is not found.
     *
     * The output of --version: "mysqldump from 11.8.9-MariaDB, client 10.19 for ..." (11.x),
     * "mysqldump  Ver 10.19 Distrib 10.11.6-MariaDB, for ..." (10.x).
     *
     * @param string $key "dump_options" (mysqldump) or "restore_options" (mysql)
     */
    public static function mariaDBClientVersion(string $key): ?string
    {
        if (preg_match('/(\d+\.\d+\.\d+)-MariaDB/i', static::clientVersionOutput($key), $match) === 1) {
            return $match[1];
        }
        return null;
    }

    /**
     * Whether the client command of $key uses TLS when it is given no option of TLS: the client of
     * MariaDB 11.4 or later.
     *
     * @param string $key "dump_options" (mysqldump) or "restore_options" (mysql)
     */
    public static function clientUsesTlsByDefault(string $key): bool
    {
        $version = static::mariaDBClientVersion($key);
        return !is_null($version) && version_compare($version, '11.4.0', '>=');
    }

    /**
     * The attribute of PDO for MySQL, e.g. "SSL_CA": Pdo\Mysql::ATTR_SSL_CA (PHP 8.4 or later)
     * or PDO::MYSQL_ATTR_SSL_CA. null when pdo_mysql is not loaded.
     */
    public static function pdoMysqlAttribute(string $name): ?int
    {
        foreach (['Pdo\\Mysql::ATTR_' . $name, 'PDO::MYSQL_ATTR_' . $name] as $constant) {
            if (defined($constant)) {
                return intval(constant($constant));
            }
        }
        return null;
    }

    /**
     * All the options of a client command, each one escaped: the TLS options of PDO
     * (sslOptions()), then the options of .env (clientOptions()), so that .env can change them.
     *
     * The options that mysql and mysqldump take only as the first ones (--defaults-file,
     * --defaults-extra-file, --no-defaults, --login-path, --no-login-paths, ...) stay first.
     *
     * @param string $key "dump_options" or "restore_options"
     */
    public static function clientArguments(string $key): string
    {
        $first = [];
        $rest = static::clientOptionList($key);
        while (count($rest) > 0 && preg_match('/^--(?:no-defaults$|print-defaults$|no-login-paths$|defaults-file=|defaults-extra-file=|defaults-group-suffix=|login-path=)/', $rest[0]) === 1) {
            $first[] = array_shift($rest);
        }

        $arguments = array_merge(array_map('escapeshellarg', $first), [static::sslOptions($key)], array_map('escapeshellarg', $rest));
        return implode(' ', array_filter($arguments, function ($argument) {
            return $argument !== '';
        }));
    }

    /**
     * Run a client command; its error output, without the password, is put in $errors.
     *
     * The error output goes to a file of the temporary folder of the system, redirected before
     * $redirect ("> file" or "< file"): the error of the shell opening that file is kept too.
     *
     * @param string $command the command (it holds the password: it is never written to a log)
     * @param string $redirect the redirect of the input or the output, "" for none
     * @param string|null $errors the error output (dumpErrorDetail())
     * @param string|null $password the password, masked in $errors
     * @return int the exit code
     */
    protected static function execClient(string $command, string $redirect, ?string &$errors = null, #[\SensitiveParameter] ?string $password = null): int
    {
        $errorFile = static::dumpErrorFile();
        // the password in a file of the user only, not on the command line (where the other users of
        // the server see it in the list of the processes, ISS00152); taken away after
        $defaults = null;
        if (str_contains($command, static::DEFAULTS_ARGUMENT)) {
            $defaults = is_nullorempty($password) ? null : static::defaultsFile(strval($password));
            $command = str_replace(static::DEFAULTS_ARGUMENT, isset($defaults) ? escapeshellarg('--defaults-extra-file=' . $defaults) : '', $command);
        }
        try {
            exec(sprintf('%s 2> %s%s', $command, escapeshellarg($errorFile), $redirect === '' ? '' : ' ' . $redirect), $output, $exitCode);
        } finally {
            if (isset($defaults)) {
                @unlink($defaults);
            }
        }
        $raw = is_file($errorFile) ? strval(@file_get_contents($errorFile)) : '';
        @unlink($errorFile);
        $errors = static::dumpErrorDetail($raw, $password);

        return intval($exitCode);
    }

    /**
     * A file of options of the MySQL clients with the password ("[client] password=..."), readable
     * by the user of PHP only (0600), in the temporary folder of the system. It must be the first
     * option of the command: DEFAULTS_ARGUMENT is put just after the name of the program.
     */
    protected static function defaultsFile(#[\SensitiveParameter] string $password): string
    {
        // the files left by a PHP stopped while a command ran (killed, out of time): an hour old
        foreach (glob(path_join(sys_get_temp_dir(), 'exment-my-*')) ?: [] as $old) {
            if (is_file($old) && @filemtime($old) < time() - 3600 && @fileowner($old) === @getmyuid()) {
                @unlink($old);
            }
        }
        $file = @tempnam(sys_get_temp_dir(), 'exment-my-');
        if (!is_string($file)) {
            $file = path_join(sys_get_temp_dir(), 'exment-my-' . bin2hex(random_bytes(8)));
        }
        @touch($file);
        @chmod($file, 0600);
        // the value in double quotes: a backslash, a double quote and the breaks escaped (the rules of the option files)
        file_put_contents($file, "[client]\npassword=\"" . addcslashes($password, "\\\"\n\r\t") . "\"\n");
        @chmod($file, 0600);
        return $file;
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
    public static function dumpErrorDetail(string $errors, #[\SensitiveParameter] ?string $password = null): string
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
     * Whether the error output says that the client and the server do not agree on TLS
     * (ERROR 2026, a self-signed certificate, "SSL is required").
     */
    public static function isTlsError(string $errors): bool
    {
        return preg_match('/\b(?:ERROR|error:?)\s*2026\b|self[- ]signed certificate|SSL is required|TLS\/SSL error|certificate verify failed/i', $errors) === 1;
    }

    /**
     * The message, and the hint about TLS when the error output is about it.
     */
    public static function withTlsHint(string $message, string $errors): string
    {
        if (!static::isTlsError($errors)) {
            return $message;
        }
        // a separator: the output of the client, then the hint
        return $message . ' / ' . strval(exmtrans('backup.message.tls_hint'));
    }

    /**
     * The mysql command of the restore (with the TLS options of PDO and EXMENT_DB_RESTORE_OPTIONS,
     * clientArguments()), and its password. The check of the connection (checkRestore()) uses it too.
     *
     * @return array{0: string, 1: string}
     */
    protected static function restoreClientCommand(): array
    {
        $host = config('database.connections.mysql.host', '');
        $username = config('database.connections.mysql.username', '');
        $password = strval(config('database.connections.mysql.password', ''));
        $database = config('database.connections.mysql.database', '');
        $dbport = config('database.connections.mysql.port', '');
        $charset = config('database.connections.mysql.charset', 'utf8mb4');

        $options = static::clientArguments('restore_options');
        $command = sprintf(
            '%s %s%s --default-character-set=%s -h %s -u %s -P %s %s',
            static::getMysqlPath(),
            // the password: a file given when it runs (execClient), the first option
            static::DEFAULTS_ARGUMENT,
            $options === '' ? '' : ' ' . $options,
            escapeshellarg($charset),
            escapeshellarg($host),
            escapeshellarg($username),
            escapeshellarg($dbport),
            escapeshellarg($database)
        );
        return [$command, $password];
    }

    /**
     * The .sql files a restore imports from the folder: the table definition first.
     *
     * @return array<int, string>
     */
    protected static function restoreSqlFiles(string $dirFullPath): array
    {
        $files = [];
        $def = path_join($dirFullPath, config('exment.backup_info.def_file', 'table_definition.sql'));
        if (\File::exists($def)) {
            $files[] = $def;
        }
        foreach (\File::files($dirFullPath) as $file) {
            $filename = $file->getFilename();
            // ignore "view_" file. (Bug fix v3.6.7)
            if (preg_match('/.+\.sql$/i', $filename) && !preg_match('/^view_.*/i', $filename) && $file->getRealPath() !== realpath($def)) {
                $files[] = strval($file->getRealPath());
            }
        }
        return $files;
    }

    /**
     * fn(): array{0: bool, 1: bool}|null — whether LOAD DATA LOCAL INFILE is allowed on the server
     * and on the client, in place of asking the database (tests).
     *
     * @var callable|null
     */
    protected static $localInfileResolver = null;

    public static function localInfileUsing(?callable $resolver): void
    {
        static::$localInfileResolver = $resolver;
    }

    /**
     * Whether LOAD DATA LOCAL INFILE (the data of the custom tables, importTsv()) is allowed:
     * on the server (@@local_infile) and on the client (PDO::MYSQL_ATTR_LOCAL_INFILE).
     *
     * @return array{0: bool, 1: bool} [server, client]
     */
    protected function localInfileEnabled(): array
    {
        if (!is_null(static::$localInfileResolver)) {
            $resolved = call_user_func(static::$localInfileResolver);
            if (is_array($resolved)) {
                return [boolval($resolved[0] ?? false), boolval($resolved[1] ?? false)];
            }
        }

        $server = false;
        try {
            $row = (array) $this->selectOne('SELECT @@local_infile AS local_infile');
            $value = strtolower(strval(array_values($row)[0] ?? ''));
            $server = in_array($value, ['1', 'on', 'true'], true);
        } catch (\Throwable $e) {
            $server = false;
        }

        // the option of PDO (off by default; Exment turns it on, Initialize::initializeConfig()):
        // of this connection, or of the settings of the connection
        $client = false;
        $localInfile = static::pdoMysqlAttribute('LOCAL_INFILE');
        if ($localInfile !== null) {
            foreach ([$this->getConfig('options'), config('database.connections.' . $this->getName() . '.options')] as $options) {
                if (is_array($options) && boolval($options[$localInfile] ?? false)) {
                    $client = true;
                }
            }
        }

        return [$server, $client];
    }

    /**
     * Whether an error of the database is about LOAD DATA LOCAL INFILE not being allowed.
     */
    public static function isLocalInfileError(string $message): bool
    {
        return preg_match('/\b3948\b|\b2068\b|local data is disabled|local_infile|LOAD DATA LOCAL INFILE file request rejected/i', $message) === 1;
    }

    /**
     * The message, and the hint about local_infile when the error is about it.
     */
    public static function withLocalInfileHint(string $message, string $error): string
    {
        if (!static::isLocalInfileError($error)) {
            return $message;
        }
        return $message . ' / ' . strval(exmtrans('backup.message.local_infile_hint'));
    }

    /**
     * Whether a file of mysqldump or mariadb-dump stops before its end: its first lines have the name
     * of the program, but its last ones do not have "-- Dump completed". A backup before 7.2.9 kept the
     * file of a mysqldump that failed (e.g. a user without LOCK TABLES: only the first lines are
     * there). A file without comments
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
     * Check a restore before the database is changed:
     * - the backup has something to restore, and a definition of the tables with its data
     * - every .sql file to import has data, and the data of a table are not cut short
     * - the mysql client connects (SELECT 1, with the options of the restore)
     * - LOAD DATA LOCAL INFILE is allowed, when there are data of the custom tables (.tsv)
     *
     * A backup of the files only (no data of the database) does not change the database: it is
     * not refused.
     *
     * @param string $dirFullPath the folder of the unzipped backup
     * @return void
     * @throws RestoreFailedException nothing was restored
     */
    public function checkRestore($dirFullPath)
    {
        $def = path_join($dirFullPath, config('exment.backup_info.def_file', 'table_definition.sql'));
        $contents = array_filter(\File::exists($dirFullPath) ? \File::allFiles($dirFullPath, true) : [], function ($file) {
            return $file->getFilename() !== \Exceedone\Exment\Model\Define::BACKUP_VERSION_FILE;
        });
        if (count($contents) === 0) {
            throw RestoreFailedException::nothingChanged(strval(exmtrans('backup.message.restore_backup_empty')));
        }

        $sqlFiles = static::restoreSqlFiles($dirFullPath);
        $tsvFiles = array_filter(\File::files($dirFullPath), function ($file) {
            return preg_match('/.+\.tsv$/i', $file->getFilename()) === 1;
        });
        if (count($sqlFiles) === 0 && count($tsvFiles) === 0) {
            // the files only: the database is not changed
            return;
        }
        if (!\File::exists($def)) {
            throw RestoreFailedException::nothingChanged(strval(exmtrans('backup.message.restore_no_definition', ['file' => basename($def)])));
        }

        foreach ($sqlFiles as $file) {
            clearstatcache(true, $file);
            if (!is_file($file) || filesize($file) === 0) {
                throw RestoreFailedException::nothingChanged(strval(exmtrans('backup.message.restore_empty_file', ['file' => basename($file)])));
            }
            // the data of a table cut short: the table would be emptied, and a part or none of its
            // rows loaded. The definition is checked on its own (checkTablesNotInDefinition())
            if ($file !== $def && static::isDumpCutShort($file)) {
                throw RestoreFailedException::nothingChanged(strval(exmtrans('backup.message.dump_incomplete', ['file' => basename($file)])));
            }
        }

        [$mysqlcmd, $password] = static::restoreClientCommand();
        $nul = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $exitCode = static::execClient(sprintf('%s -e %s', $mysqlcmd, escapeshellarg('SELECT 1')), '> ' . $nul, $errors, $password);
        if ($exitCode !== 0) {
            throw RestoreFailedException::nothingChanged(static::withTlsHint(strval(exmtrans('backup.message.restore_connect_failed', [
                'code' => $exitCode,
                'detail' => $errors,
            ])), strval($errors)));
        }

        // the data of the custom tables are loaded with LOAD DATA LOCAL INFILE
        if (count($tsvFiles) > 0) {
            [$server, $client] = $this->localInfileEnabled();
            if (!$server || !$client) {
                $reason = strval(exmtrans($server ? 'backup.message.restore_local_infile_client' : 'backup.message.restore_local_infile_off'));
                throw RestoreFailedException::nothingChanged($reason . ' / ' . strval(exmtrans('backup.message.local_infile_hint')));
            }
        }

        // a table definition cut short (a backup before 7.2.9): the data of the tables it does
        // not have must go into the tables there are
        $this->checkTablesNotInDefinition($dirFullPath, $def);
    }

    /**
     * A table definition cut short: the data of each table it does not have must go into the
     * table the database has (MySqlConnection).
     *
     * @throws RestoreFailedException nothing was restored
     */
    abstract protected function checkTablesNotInDefinition(string $dirFullPath, string $def): void;

    /**
     * Load one .tsv file with LOAD DATA LOCAL INFILE.
     *
     * @return int the rows loaded
     * @throws RestoreFailedException the database is changed already (midway)
     */
    protected function loadTsvFile(string $query, string $file): int
    {
        try {
            return intval($this->getPdo()->exec($query));
        } catch (\Throwable $e) {
            $error = static::dumpErrorDetail($e->getMessage(), strval(config('database.connections.mysql.password', '')));
            throw RestoreFailedException::midway(static::withLocalInfileHint(strval(exmtrans('backup.message.restore_load_failed', [
                'file' => basename($file),
                'detail' => $error,
            ])), $error));
        }
    }

    /**
     * Import one .sql file with the mysql client.
     *
     * @throws RestoreFailedException the database is changed already (midway)
     */
    protected static function importSqlFile(string $mysqlcmd, string $file, #[\SensitiveParameter] string $password): void
    {
        $exitCode = static::execClient($mysqlcmd, '< ' . escapeshellarg($file), $errors, $password);
        if ($exitCode !== 0) {
            throw RestoreFailedException::midway(static::withTlsHint(strval(exmtrans('backup.message.restore_import_failed', [
                'file' => basename($file),
                'code' => $exitCode,
                'detail' => $errors,
            ])), strval($errors)));
        }
    }
}
