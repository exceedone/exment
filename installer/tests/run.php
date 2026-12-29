<?php
// The installer for rental servers (ISS02961): its pure parts. Plain PHP, no network, no database.
//
//   php installer/tests/run.php
require __DIR__ . '/../exment-installer.php';

$fail = 0;
function ok($cond, $label)
{
    global $fail;
    echo ($cond ? 'ok   ' : 'FAIL ') . $label . "\n";
    if (!$cond) {
        $fail++;
    }
}

// --- the server
ok(exi_detect_host('/home/xs123/example.com/public_html', 'sv1234.xserver.jp') === 'xserver', 'Xserver by the host name');
ok(exi_detect_host('/home/xs123/example.com/public_html/exment', 'web1') === 'xserver', 'Xserver by the folder');
ok(exi_detect_host('/home/user/www/exment', 'www123.sakura.ne.jp') === 'sakura', 'Sakura');
ok(exi_detect_host('/home/user/www', 'host') === 'sakura', 'Sakura by the folder');
ok(exi_detect_host('/var/www/html', 'myhost') === 'other', 'another server');

// --- PHP
ok(exi_php_range('v7.3.0', null) === array('8.2', '8.5'), '7.3 needs PHP 8.2 to 8.4');
// the security support of PHP: a warning from 120 days before its end
ok(exi_php_support_ends('8.2.30') === '2026-12-31', 'PHP 8.2: its support ends on 2026-12-31');
ok(exi_php_support_ends('8.4.1') === '2028-12-31', 'PHP 8.4: 2028-12-31');
ok(exi_php_support_ends('9.0.0') === null, 'a PHP not known: nothing said');
ok(exi_php_support_ending('2026-12-31', '2026-12-01') === true, 'a month before its end: warned');
ok(exi_php_support_ending('2026-12-31', '2027-02-01') === true, 'after its end: warned');
ok(exi_php_support_ending('2027-12-31', '2026-12-01') === false, 'a year before its end: not warned');
foreach (array('ja', 'en', 'de', 'es', 'ko', 'vi', 'zh_CN') as $l) {
    $texts = exi_texts();
    ok(isset($texts[$l]['check_php_support'], $texts[$l]['check_php_support_ends'], $texts[$l]['check_php_support_fix']), 'the words of the warning in ' . $l);
}
ok(exi_php_range('v7.2.8', null) === array('8.1', '8.5'), '7.2 needs PHP 8.1 to 8.4');
ok(exi_php_range('v8.0.0', array('php' => array('8.3', '8.6'))) === array('8.3', '8.6'), 'the manifest may say it');
ok(exi_php_range('v7.2.8', array('php_min' => '8.2')) === array('8.2', '8.5'), 'php_min of exment.json (the libraries of the zip)');
ok(exi_php_range('v7.2.8', array('php_min' => 'x')) === array('8.1', '8.5'), 'a php_min that is not a version is not used');

ok(exi_platform_php("if (!(PHP_VERSION_ID >= 80300)) {") === '8.3.0', 'the PHP of the libraries (platform_check.php)');
ok(exi_platform_php("<?php // nothing") === null, 'no PHP in platform_check.php');

ok(exi_admin_prefix("APP_NAME=Exment\n") === 'admin', 'the pages of Exment: /admin by default');
ok(exi_admin_prefix("ADMIN_ROUTE_PREFIX=\n") === '', 'no prefix');
ok(exi_admin_prefix("ADMIN_ROUTE_PREFIX=\"exm/\"\n") === 'exm', 'another prefix');

// --- the .env of the site
$env = "APP_NAME=Exment\nAPP_ENV=local\nAPP_KEY=base64:SHIPPEDKEY=\nAPP_DEBUG=true\nAPP_URL=http://localhost\n";
$site = exi_env_for_site($env, str_repeat('k', 32));
ok(strpos($site, 'APP_KEY=base64:' . base64_encode(str_repeat('k', 32)) . "\n") !== false, 'a key of its own');
ok(strpos($site, 'SHIPPEDKEY') === false, 'not the key of the zip');
ok(strpos($site, "APP_ENV=production\n") !== false && strpos($site, "APP_DEBUG=false\n") !== false, 'production, no debug');
ok(substr_count($site, 'APP_KEY=') === 1 && strpos($site, "APP_URL=http://localhost\n") !== false, 'the other lines stay');
ok(exi_env_set("A=1\n", 'B', '$2y') === "A=1\nB=\$2y\n", 'a value added (a "$" stays as it is)');

// --- the manifest
$good = array('version' => 'v7.2.8', 'file' => 'exment_v7_2_8.zip', 'size' => 69478320, 'sha256' => str_repeat('a', 64), 'url' => 'https://exment.net/downloads/ja/exment_v7_2_8.zip');
ok(exi_manifest_problem($good, 'exment.net', false) === null, 'the manifest of exment.net');
ok(exi_manifest_problem('x', 'exment.net', false) === 'not_json', 'not JSON');
ok(exi_manifest_problem(array_merge($good, array('url' => 'https://evil.example/exment.zip')), 'exment.net', false) === 'url', 'another host');
ok(exi_manifest_problem(array_merge($good, array('url' => 'https://exment.net.evil.example/x.zip')), 'exment.net', false) === 'url', 'a host that only starts like it');
ok(exi_manifest_problem(array_merge($good, array('url' => 'http://exment.net/downloads/ja/exment.zip')), 'exment.net', false) === 'url', 'not https');
ok(exi_manifest_problem(array_merge($good, array('url' => 'http://exment.net/downloads/ja/exment.zip')), 'exment.net', true) === null, 'http only when the local settings allow it (tests)');
ok(exi_manifest_problem(array_merge($good, array('sha256' => 'abc')), 'exment.net', false) === 'sha256', 'no sha256');
ok(exi_manifest_problem(array_merge($good, array('size' => 10)), 'exment.net', false) === 'size', 'a size too small');
ok(exi_manifest_problem(array_merge($good, array('version' => '7.x')), 'exment.net', false) === 'version', 'a version that is not one');
ok(exi_manifest_problem(array_merge($good, array('url' => 'https://exment.net/downloads/ja/exment.php')), 'exment.net', false) === 'url', 'not a zip');

// --- the entries of the zip
ok(exi_entry_path('exment/app/Http/Kernel.php', 'exment/') === 'app/Http/Kernel.php', 'a file of the app');
ok(exi_entry_path('exment/', 'exment/') === '', 'the folder itself');
ok(exi_entry_path('exment/../../public_html/x.php', 'exment/') === null, '".." is refused');
ok(exi_entry_path('exment/a/./b', 'exment/') === null, '"." is refused');
ok(exi_entry_path('other/x.php', 'exment/') === null, 'outside the folder of the release');
ok(exi_entry_path('exment//etc/passwd', 'exment/') === null, 'an absolute path');
ok(exi_entry_path('exment/C:/x', 'exment/') === null, 'a drive of Windows');
ok(exi_entry_path("exment/a\0b", 'exment/') === null, 'a NUL');
ok(exi_entry_path('exment/a\\..\\b', 'exment/') === null, 'a backslash');

// --- the folder
ok(exi_in_the_way(array('.', '..', 'exment-installer.php', 'exment-installer-key.php', '.exment-installer', 'index.html', '.htaccess')) === array(), 'a new folder of a server');
ok(exi_in_the_way(array('.', '..', 'exment-installer.php', 'index.php', 'wp-config.php')) === array('index.php', 'wp-config.php'), 'a site already there');

// --- where the app goes
$yes = function ($path) {
    return true;
};
$no = function ($path) {
    return false;
};
ok(exi_app_dir('/home/u/example.com/public_html', '/home/u/example.com/public_html', $yes) === array('/home/u/example.com/exment', true), 'next to public_html');
ok(exi_app_dir('/home/u/example.com/public_html/t721', '/home/u/example.com/public_html', $yes) === array('/home/u/example.com/exment_t721', true), 'a folder of public_html');
ok(exi_app_dir('/home/u/example.com/public_html/a b', '/home/u/example.com/public_html', $yes) === array('/home/u/example.com/exment_a_b', true), 'a name of a folder made safe');
ok(exi_app_dir('/home/u/www/site', '/home/u/www/site', $yes) === array('/home/u/exment_site', true), 'a domain on a folder of www: outside www');
ok(exi_app_dir('/home/u/www/exment', '/home/u/www/exment', $yes) === array('/home/u/exment_exment', true), 'also when that folder is named exment');
ok(exi_app_dir('/home/u/www/site/a', '/home/u/www/site', $yes) === array('/home/u/exment_site_a', true), 'a folder of such a domain');
ok(exi_app_dir('/home/u/example.com/public_html/sub', '/home/u/example.com/public_html/sub', $yes) === array('/home/u/example.com/exment_sub', true), 'a subdomain on a folder of public_html: outside public_html');
ok(exi_app_dir('/var/www/html', '/var/www/html', $yes) === array('/var/www/exment', true), 'other servers: next to the folder of the site, as before');
ok(exi_app_dir('/usr/home/u/www/site', '/usr/home/u/www/site', $yes) === array('/usr/home/u/exment_site', true), 'the same when the home is under /usr');
ok(exi_app_dir('/virtual/u/public_html/example.com', '/virtual/u/public_html/example.com', $yes) === array('/virtual/u/exment_example_com', true), 'the folders of the domains in one public_html');
ok(exi_app_dir('/home/users/2/u/web/site', '/home/users/2/u/web/site', $yes) === array('/home/users/2/u/exment_site', true), 'a deeper home, with a folder "web"');
ok(exi_app_dir('/home/u/www', '/home/u/www', $no) === array('/home/u/exment', false), 'outside cannot be written: not put anywhere');
ok(exi_app_dir('/home/u/www', '', $yes) === array('', false), 'no public folder known: not put anywhere');
ok(exi_app_dir('/var/www/html/site', '/var/www/html/site', $yes) === array('/var/www/exment_site', true), 'a domain on a folder of /var/www/html: outside it');
ok(exi_app_dir('/var/www/vhosts/example.com/httpdocs/site', '/var/www/vhosts/example.com/httpdocs/site', $yes) === array('/var/www/vhosts/example.com/exment_site', true), 'Plesk: outside httpdocs');
ok(exi_app_dir('/var/www/vhosts/example.com/httpdocs', '/var/www/vhosts/example.com/httpdocs', $yes) === array('/var/www/vhosts/example.com/exment', true), 'Plesk: next to httpdocs, as before');
ok(exi_place_problem(null, '/home/u/exment', true) === null, 'a new install goes on');
ok(exi_place_problem('/home/u/exment', '/home/u/exment', true) === null, 'an install begun goes on');
ok(exi_place_problem(null, '/home/u/exment', false) === array('place_public', '/home/u'), 'only the public folder: it stops');
ok(exi_place_problem('/home/u/www/exment', '/home/u/exment_site', true) === array('place_moved', '/home/u/www/exment'), 'begun by an earlier installer in a folder open to the web: it stops');
ok(exi_place_problem('/home/u/www/exment-app', '/home/u/exment', false) === array('place_moved', '/home/u/www/exment-app'), 'the same for the folder inside');

// --- the PHP of 8.0
ok(exi_php_range('v8.0.0', array('php_min' => '8.3')) === array('8.3', '8.6'), '8.0 takes PHP 8.5 too');
ok(exi_php_range('v8.0.0', null) === array('8.3', '8.6'), '8.0 needs PHP 8.3 to 8.5');
ok(exi_php_range('v7.3.24', array('php_min' => '8.2')) === array('8.2', '8.5'), '7.3 does not take PHP 8.5');

// --- start again: the app of an earlier installer in a folder open to the web
$base = str_replace('\\', '/', sys_get_temp_dir()) . '/exi' . uniqid();
$site = $base . '/home/u/public_html/site';
$old = $base . '/home/u/public_html/exment';
$begin = function ($step) use ($site, $old) {
    exi_remove($old);
    foreach (array($old . '/storage/app', $site . '/.exment-installer') as $folder) {
        is_dir($folder) || mkdir($folder, 0755, true);
    }
    file_put_contents($old . '/.env', "APP_KEY=\nDB_DATABASE=laravel\n");
    exi_save($site, array('step' => $step, 'app_dir' => $old));
};
$_SERVER['DOCUMENT_ROOT'] = $site;
foreach (array('extract', 'place', 'db') as $step) {
    $begin($step);
    ok(exi_place_moved(exi_state($site)) === 'place_moved', $step . ': start again');
    exi_restart($site);
    ok(!is_dir($old) && exi_state($site)['app_dir'] === null, $step . ': the app is deleted, nothing is left to say');
}
foreach (array("EXMENT_INITIALIZE=1\n", "EXMENT_INITIALIZE=\"true\"\n", null) as $done) {
    $begin('db');
    $done === null ? touch($old . '/storage/app/.exment_installed') : file_put_contents($old . '/.env', $done, FILE_APPEND);
    ok(exi_place_moved(exi_state($site)) === 'place_in_use', 'set up already: it is moved, not deleted');
    exi_restart($site);
    ok(is_file($old . '/.env') && exi_state($site)['app_dir'] === $old && exi_state($site)['step'] === 'db', 'set up already: start again deletes nothing');
}
$begin('db');
file_put_contents($old . '/.env', "EXMENT_INITIALIZE=0\n");
ok(!exi_in_use($old), 'not set up yet');
// what could not be deleted is named until it is gone
exi_save($site, array('step' => 'check', 'app_dir' => $old));
ok(exi_place_moved(exi_state($site)) === 'place_left' && exi_state($site)['app_dir'] === $old, 'what is left is named');
exi_remove($old);
ok(exi_state($site)['app_dir'] === null, 'deleted by hand: the install can begin');
unset($_SERVER['DOCUMENT_ROOT']);
exi_remove($base);

// --- index.php
$original = "<?php\n\nuse Illuminate\\Http\\Request;\n\nif (file_exists(\$maintenance = __DIR__.'/../storage/framework/maintenance.php')) {\n    require \$maintenance;\n}\n\nrequire __DIR__.'/../vendor/autoload.php';\n\n\$app = require_once __DIR__.'/../bootstrap/app.php';\n\n\$app->handleRequest(Request::capture());\n";
$index = exi_index_php($original, "/home/u/ex'ample.com/exment/");
ok(strpos($index, "\$exmentApp = '/home/u/ex\\'ample.com/exment';") !== false, 'the folder of the app, quoted');
ok(strpos($index, "__DIR__.'/../") === false, 'nothing is read from ../');
ok(strpos($index, "require \$exmentApp.'/vendor/autoload.php';") !== false, 'the autoloader of the app');
ok(strpos($index, "\$app->usePublicPath(__DIR__);") !== false, 'the public files are here');
$lint = tempnam(sys_get_temp_dir(), 'exi');
file_put_contents($lint, $index);
exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($lint) . ' 2>&1', $out, $code);
unlink($lint);
ok($code === 0, 'the index.php made is PHP');

// --- the texts: the same keys in every language
$texts = exi_texts();
ok(array_keys($texts) === array('ja', 'en', 'de', 'es', 'ko', 'vi', 'zh_CN'), '7 languages');
foreach ($texts as $code => $words) {
    $mine = array_keys($words);
    $en = array_keys($texts['en']);
    sort($mine);
    sort($en);
    ok($mine === $en, $code . ': the keys of en');
    foreach (array('db_xserver', 'db_sakura', 'db_other') as $k) {
        ok(count($words[$k]) === count($texts['en'][$k]), $code . ' ' . $k . ': as many lines');
    }
    foreach ($words as $k => $v) {
        if (is_string($v) && is_string($texts['en'][$k])) {
            ok(substr_count($v, '%s') === substr_count($texts['en'][$k], '%s'), $code . ' ' . $k . ': as many %s');
        }
    }
}
ok(exi_accept_lang('ja,en-US;q=0.9', exi_langs()) === 'ja', 'Accept-Language: ja');
ok(exi_accept_lang('zh-CN,zh;q=0.9', exi_langs()) === 'zh_CN', 'Accept-Language: zh-CN');
ok(exi_accept_lang('fr-FR,de;q=0.8', exi_langs()) === 'de', 'Accept-Language: the first the installer has');
ok(exi_accept_lang('', exi_langs()) === 'en', 'Accept-Language: none');

echo $fail === 0 ? "\nall ok\n" : "\n$fail failed\n";
exit($fail === 0 ? 0 : 1);
