<?php
/**
 * composer.json of a site fixed as "php artisan exment:update" fixes it before it runs composer
 * (SiteUpgrade::changes() and apply() of this checkout), without Laravel: the classes of Composer
 * come from the composer that runs the check (its phar).
 *
 *   php tests/composer-upgrade/fix.php <the checkout of Exment> <composer.json>
 */
if ($argc < 3) {
    fwrite(STDERR, "usage: php fix.php <exment> <composer.json>\n");
    exit(2);
}
[, $exment, $file] = $argv;

$composer = trim(strval(shell_exec('command -v composer')));
$composer = is_link($composer) ? strval(realpath($composer)) : $composer;
// a file without the extension .phar: loaded under its own alias (composer.phar)
\Phar::loadPhar($composer);
$autoload = 'phar://composer.phar/vendor/autoload.php';
/** @phpstan-ignore-next-line the file is in the phar of composer */
require $autoload;

spl_autoload_register(function ($class) use ($exment) {
    $prefix = 'Exceedone\\Exment\\';
    if (strncmp($class, $prefix, strlen($prefix)) === 0) {
        $path = $exment . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($path)) {
            require $path;
        }
    }
});

$contents = strval(file_get_contents($file));
$json = json_decode($contents, true);
if (!is_array($json)) {
    fwrite(STDERR, "$file cannot be read as JSON\n");
    exit(1);
}
$changes = \Exceedone\Exment\Services\Update\SiteUpgrade::changes($json);
foreach ($changes as $change) {
    echo '  ', \Exceedone\Exment\Services\Update\SiteUpgrade::describe($change), "\n";
}
$new = \Exceedone\Exment\Services\Update\SiteUpgrade::apply($contents, $changes);
if (!is_string($new)) {
    fwrite(STDERR, "the changes could not be applied\n");
    exit(1);
}
file_put_contents($file, $new);
// once more: nothing left to change
$again = \Exceedone\Exment\Services\Update\SiteUpgrade::changes(json_decode($new, true));
if (count($again) > 0) {
    fwrite(STDERR, 'still to change after the fix: ' . json_encode($again) . "\n");
    exit(1);
}
echo count($changes), " change(s) written\n";
