<?php

/**
 * Exit code 0 when the guards of IsolatedConversionExecutionProvider pass for the host application in
 * the current directory and environment, 1 when they do not. Prints the driver, host name, port and
 * database (never a credential). run-storage-tests.sh runs it first: without it, a job whose guards fail
 * would see every conversion test skip itself and look green.
 *
 * Usage, from the root of the host application: php vendor/exceedone/exment/tests/Support/storage-guard-check.php
 */
require getcwd() . '/vendor/autoload.php';
$app = require getcwd() . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$c = config('database.connections.' . config('database.default'));
echo 'driver=' . ($c['driver'] ?? '?') . ' host=' . ($c['host'] ?? '?') . ' port=' . ($c['port'] ?? '?') . ' database=' . ($c['database'] ?? '?')
    . ' env=' . $app->environment() . PHP_EOL;

if (!class_exists(Exceedone\Exment\Tests\Support\IsolatedConversionExecutionProvider::class)) {
    echo 'IsolatedConversionExecutionProvider is not autoloadable (autoload-dev of exment)' . PHP_EOL;
    exit(1);
}
if (Exceedone\Exment\Tests\Support\IsolatedConversionExecutionProvider::guardsPass($app)) {
    echo 'the guards pass' . PHP_EOL;
    exit(0);
}
echo 'the guards do NOT pass: EXMENT_TEST_ENABLE_CONVERSION=1, APP_ENV=testing, a loopback host or one named in EXMENT_TEST_CONVERSION_HOSTS, '
    . 'EXMENT_TEST_CONVERSION_DATABASE equal to the database and containing "test"' . PHP_EOL;
exit(1);
