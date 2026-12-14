<?php

/**
 * hybrid storage conversion test: put IsolatedConversionExecutionProvider (tests/Support of exment) into config/app.php of the
 * host application, once. Only for a test machine: without it, the conversion screen refuses every step.
 *
 *   php storage/iss64/register.php          add it (does nothing when it is there)
 *   php storage/iss64/register.php --remove take it out again
 */

$file = getcwd() . '/config/app.php';
$line = "        Exceedone\\Exment\\Tests\\Support\\IsolatedConversionExecutionProvider::class, // hybrid storage conversion test\n";
$s = file_get_contents($file);
if ($s === false) {
    fwrite(STDERR, "config/app.php not found: run this from the root of the host application\n");
    exit(1);
}
$has = strpos($s, 'IsolatedConversionExecutionProvider') !== false;

if (in_array('--remove', $argv, true)) {
    if ($has) {
        $s = preg_replace('/^.*IsolatedConversionExecutionProvider::class.*\n/m', '', $s);
        file_put_contents($file, $s);
    }
    echo "removed\n";
    exit(0);
}
if (!$has) {
    $count = 0;
    $s = preg_replace("/('providers'\\s*=>\\s*\\[\\s*\\n)/", '$1' . str_replace('\\', '\\\\', $line), $s, 1, $count);
    if ($count !== 1) {
        fwrite(STDERR, "'providers' => [ was not found in config/app.php: add this line in it by hand:\n$line");
        exit(1);
    }
    file_put_contents($file, $s);
}
echo "registered: " . trim($line) . "\n";
