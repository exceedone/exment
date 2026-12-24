<?php

/**
 * Make the database of the storage tests as it was when it was initialised, from a dump of it (seconds, where
 * exment:inittest takes one to two minutes). Run by run-storage-tests.sh from the root of the host application:
 *
 *   php vendor/exceedone/exment/tests/Support/restore-test-database.php DUMP.sql
 *
 * The database is dropped. Only the one of EXMENT_TEST_CONVERSION_DATABASE, in the environment "testing", with "test"
 * in its name; MySQL and MariaDB. The dump is made with the program of the database itself (mysqldump of MySQL for
 * MySQL: the one of MariaDB writes the values of generated columns, which MySQL refuses).
 */
$dump = strval($argv[1] ?? '');
$fail = function (string $message): never {
    fwrite(STDERR, "restore-test-database: $message\n");
    exit(1);
};
if (!is_file($dump) || filesize($dump) < 1000) {
    $fail("there is no dump $dump");
}
$root = getcwd();
if (!is_file($root . '/vendor/autoload.php') || !is_file($root . '/bootstrap/app.php')) {
    $fail('run it from the root of the application');
}
require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$name = strval(config('database.default'));
$config = (array)config("database.connections.$name");
$database = strval($config['database'] ?? '');
if (!app()->environment('testing') || $database !== strval(getenv('EXMENT_TEST_CONVERSION_DATABASE')) || !str_contains($database, 'test')) {
    $fail("refused for the database '$database'");
}
if (!in_array($config['driver'] ?? '', ['mysql', 'mariadb'], true)) {
    $fail('MySQL and MariaDB only');
}

$quoted = '`' . str_replace('`', '``', $database) . '`';
$pdo = Illuminate\Support\Facades\DB::connection()->getPdo();
$pdo->exec("DROP DATABASE $quoted");
$pdo->exec("CREATE DATABASE $quoted");

$client = trim(strval(shell_exec('command -v mysql || command -v mariadb')));
if ($client === '') {
    $fail('there is no mysql or mariadb client');
}
$isMariaDb = stripos(strval(shell_exec(escapeshellarg($client) . ' --version')), 'mariadb') !== false;
$options = tempnam(sys_get_temp_dir(), 'rtd');
file_put_contents($options, "[client]\nhost=\"{$config['host']}\"\nport={$config['port']}\nuser=\"{$config['username']}\"\npassword=\"{$config['password']}\"\n"
    . ($isMariaDb ? "skip-ssl\n" : "ssl-mode=DISABLED\n"));
chmod($options, 0600);
try {
    passthru(escapeshellarg($client) . ' --defaults-extra-file=' . escapeshellarg($options) . ' ' . escapeshellarg($database) . ' < ' . escapeshellarg($dump), $code);
} finally {
    unlink($options);
}
exit($code === 0 ? 0 : 1);
