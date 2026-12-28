<?php

/**
 * Helpers of the workflow "upgrade-from-73" (.github/workflows/upgrade-from-73.yml): a real site of
 * Exment 7.3 is upgraded to this checkout with the documented steps, and looked at before and after.
 *
 * Run from the root of the installed site (the boilerplate):
 *
 *   php site.php seed                          a custom table "upgrade_check" with a few rows (run on 7.3)
 *   php site.php saml-setting                  a login setting of SAML, not active (leg saml, run on 7.3)
 *   php site.php snapshot <file.json>          the versions, the rows of every table, the rows of upgrade_check
 *   php site.php compare <before> <after> <summary.md>
 *                                              what changed between two snapshots; exit 1 when data is lost
 *   php site.php http <folder> <label> <summary.md>
 *                                              the login page, a real login (admin of the test data), then
 *                                              pages of the site as that user, through Laravel's HTTP kernel
 *                                              (no web server). Redirects are followed. exit 1 when a page
 *                                              does not answer 200
 *
 * The code runs on Exment 7.3 (before the upgrade) and on 8.0 (after): only what both have is used.
 * Each request runs in a PHP process of its own ("php site.php step ..."), as on a web server; the
 * approach is the one of exceedone/exment-plugins .github/ci/install-smoke/smoke.php.
 */

const UP_TABLE = 'upgrade_check';
const UP_ROWS = 5;
const UP_ADMIN_USER = 'admin';      // the administrator of Exment's test data (exment:inittest)
const UP_ADMIN_PASSWORD = 'adminadmin';
const UP_MAX_REDIRECTS = 5;
const UP_STEP_SECONDS = 300;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$mode = $argv[1] ?? '';
switch ($mode) {
    case 'seed':
        up_boot_console();
        exit(up_seed());
    case 'saml-setting':
        up_boot_console();
        exit(up_saml_setting());
    case 'snapshot':
        up_boot_console();
        exit(up_snapshot(strval($argv[2] ?? '')));
    case 'compare':
        exit(up_compare(strval($argv[2] ?? ''), strval($argv[3] ?? ''), strval($argv[4] ?? '')));
    case 'http':
        exit(up_http(strval($argv[2] ?? ''), strval($argv[3] ?? ''), strval($argv[4] ?? '')));
    case 'step':
        up_step(strval($argv[2] ?? ''), strval($argv[3] ?? ''));
        exit(0);
}
fwrite(STDERR, "usage: php site.php seed | saml-setting | snapshot <file> | compare <before> <after> <summary> | http <folder> <label> <summary>\n");
exit(2);

// =====================================================================================================
// the site (Exment is loaded)
// =====================================================================================================

/** @return \Illuminate\Foundation\Application */
function up_app()
{
    require 'vendor/autoload.php';

    return require 'bootstrap/app.php';
}

function up_boot_console(): void
{
    $app = up_app();
    $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
}

/**
 * A login setting of SAML that is not active: a site whose SAML login exists but is not used now.
 */
function up_saml_setting(): int
{
    \Illuminate\Support\Facades\DB::table('login_settings')->insert([
        'login_view_name' => 'SAML of the 7.3 site',
        'login_type' => 'saml',
        'active_flg' => 0,
    ]);
    echo "a login setting of SAML, not active\n";

    return 0;
}

/**
 * A custom table with a few rows, made the way Exment's test data makes its tables.
 */
function up_seed(): int
{
    $logged = \Illuminate\Support\Facades\Auth::guard('admin')->attempt(['username' => UP_ADMIN_USER, 'password' => UP_ADMIN_PASSWORD]);
    if (!$logged) {
        fwrite(STDERR, "the administrator of the test data cannot log in\n");

        return 1;
    }

    $table = \Exceedone\Exment\Model\CustomTable::create([
        'table_name' => UP_TABLE,
        'table_view_name' => 'Upgrade check',
        'options' => ['search_enabled' => 1],
    ]);
    \Exceedone\Exment\Model\System::clearRequestSession();

    $columns = [
        ['title', \Exceedone\Exment\Enums\ColumnType::TEXT, ['required' => '1', 'index_enabled' => '1']],
        ['amount', \Exceedone\Exment\Enums\ColumnType::INTEGER, []],
        ['day', \Exceedone\Exment\Enums\ColumnType::DATE, ['index_enabled' => '1']],
        ['done', \Exceedone\Exment\Enums\ColumnType::YESNO, []],
        ['note', \Exceedone\Exment\Enums\ColumnType::TEXTAREA, []],
    ];
    foreach ($columns as [$name, $type, $options]) {
        \Exceedone\Exment\Model\CustomColumn::create([
            'custom_table_id' => $table->id,
            'column_name' => $name,
            'column_view_name' => $name,
            'column_type' => $type,
            'options' => $options,
        ]);
    }
    \Exceedone\Exment\Model\System::clearRequestSession();

    for ($i = 1; $i <= UP_ROWS; $i++) {
        $value = $table->getValueModel();
        $value->setValue('title', "row $i of the 7.3 site");
        $value->setValue('amount', $i * 1000);
        $value->setValue('day', sprintf('2026-01-%02d', $i));
        $value->setValue('done', $i % 2);
        $value->setValue('note', "日本語のメモ $i\nsecond line");
        $value->save();
    }

    \Exceedone\Exment\Model\Menu::create([
        'parent_id' => 0,
        'order' => 0,
        'title' => UP_TABLE,
        'icon' => 'fa-table',
        'uri' => UP_TABLE,
        'menu_type' => 'table',
        'menu_name' => UP_TABLE,
        'menu_target' => $table->id,
    ]);

    echo 'custom table ' . UP_TABLE . ' (' . getDBTableName($table) . '): ' . UP_ROWS . " rows\n";

    return 0;
}

/**
 * The versions, the number of rows of every table of the database, and the rows of upgrade_check.
 */
function up_snapshot(string $file): int
{
    if ($file === '') {
        return 2;
    }
    $counts = [];
    $rows = \Illuminate\Support\Facades\DB::select("SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' ORDER BY table_name");
    foreach ($rows as $row) {
        $name = strval(((array) $row)['t'] ?? ((array) $row)['T'] ?? '');
        if ($name === '') {
            continue;
        }
        $counts[$name] = \Illuminate\Support\Facades\DB::table($name)->count();
    }

    $table = \Exceedone\Exment\Model\CustomTable::getEloquent(UP_TABLE);
    $values = [];
    $physical = null;
    if (isset($table)) {
        $physical = getDBTableName($table);
        $model = getModelName(UP_TABLE);
        foreach ($model::query()->withoutGlobalScopes()->orderBy('id')->get() as $value) {
            $data = (array) $value->value;
            ksort($data);
            $values[] = ['id' => $value->id, 'value' => $data];
        }
    }

    $snapshot = [
        'exment' => strval(\Exment::getExmentCurrentVersion()),
        'exment_package' => strval(\Composer\InstalledVersions::getPrettyVersion('exceedone/exment')),
        'laravel' => app()->version(),
        'php' => PHP_VERSION,
        'table' => $physical,
        'values' => $values,
        'custom_tables' => \Exceedone\Exment\Model\CustomTable::query()->count(),
        'custom_columns' => \Exceedone\Exment\Model\CustomColumn::query()->count(),
        'counts' => $counts,
    ];
    file_put_contents($file, json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    echo 'Exment ' . $snapshot['exment'] . ' (' . $snapshot['exment_package'] . '), Laravel ' . $snapshot['laravel'] . ', PHP ' . PHP_VERSION . "\n";
    echo count($counts) . ' tables, ' . array_sum($counts) . ' rows; ' . UP_TABLE . ': ' . count($values) . " rows\n";

    return 0;
}

// =====================================================================================================
// two snapshots (plain PHP)
// =====================================================================================================

function up_compare(string $beforeFile, string $afterFile, string $summaryFile): int
{
    $before = json_decode(strval(@file_get_contents($beforeFile)), true);
    $after = json_decode(strval(@file_get_contents($afterFile)), true);
    if (!is_array($before) || !is_array($after)) {
        fwrite(STDERR, "a snapshot is missing\n");

        return 2;
    }
    $problems = [];

    // the custom table made before the upgrade: the same rows with the same values
    if (count($before['values']) !== UP_ROWS) {
        $problems[] = UP_TABLE . ' had ' . count($before['values']) . ' rows before the upgrade, ' . UP_ROWS . ' expected (the harness)';
    }
    if (count($after['values']) !== count($before['values'])) {
        $problems[] = UP_TABLE . ': ' . count($before['values']) . ' rows before, ' . count($after['values']) . ' after';
    } elseif ($after['values'] != $before['values']) {
        $problems[] = UP_TABLE . ': the values of the rows changed';
        echo "before:\n" . json_encode($before['values'], JSON_UNESCAPED_UNICODE) . "\nafter:\n" . json_encode($after['values'], JSON_UNESCAPED_UNICODE) . "\n";
    }
    if ($before['table'] !== $after['table']) {
        $problems[] = UP_TABLE . ': the table of the data was ' . strval($before['table']) . ', now ' . strval($after['table']);
    }

    // every table: none is gone; the tables of the custom data (exm__...) and of the users keep their rows
    $changed = [];
    foreach ($before['counts'] as $name => $count) {
        if (!array_key_exists($name, $after['counts'])) {
            $changed[] = [$name, $count, 'gone'];
            if (strpos($name, 'exm__') === 0) {
                $problems[] = "the table $name ($count rows) is gone";
            }
            continue;
        }
        $now = $after['counts'][$name];
        if ($now !== $count) {
            $changed[] = [$name, $count, $now];
            if ($now < $count && (strpos($name, 'exm__') === 0 || $name === 'login_users')) {
                $problems[] = "the table $name had $count rows, now $now";
            }
        }
    }
    $new = array_values(array_diff(array_keys($after['counts']), array_keys($before['counts'])));
    $custom = array_filter(array_keys($before['counts']), function ($name) {
        return strpos($name, 'exm__') === 0;
    });

    $lines = [];
    $lines[] = '| | Before | After |';
    $lines[] = '|---|---|---|';
    $lines[] = '| Exment | ' . $before['exment'] . ' | ' . $after['exment'] . ' |';
    $lines[] = '| Laravel | ' . $before['laravel'] . ' | ' . $after['laravel'] . ' |';
    $lines[] = '| Tables | ' . count($before['counts']) . ' | ' . count($after['counts']) . ' |';
    $lines[] = '| Rows in the tables of custom data (' . count($custom) . ' tables `exm__...`) | ' . up_sum($before['counts'], $custom) . ' | ' . up_sum($after['counts'], $custom) . ' |';
    $lines[] = '| Rows of `' . UP_TABLE . '` (made before the upgrade) | ' . count($before['values']) . ' | ' . count($after['values']) . ($after['values'] == $before['values'] ? ' (same values)' : ' (**values changed**)') . ' |';
    $lines[] = '| Custom tables / custom columns | ' . $before['custom_tables'] . ' / ' . $before['custom_columns'] . ' | ' . $after['custom_tables'] . ' / ' . $after['custom_columns'] . ' |';
    $lines[] = '';
    $lines[] = '<details><summary>Tables whose number of rows changed (' . count($changed) . '), new tables (' . count($new) . ')</summary>';
    $lines[] = '';
    $lines[] = '| Table | Before | After |';
    $lines[] = '|---|---|---|';
    foreach ($changed as [$name, $was, $now]) {
        $lines[] = "| `$name` | $was | $now |";
    }
    foreach ($new as $name) {
        $lines[] = "| `$name` | (new) | " . $after['counts'][$name] . ' |';
    }
    $lines[] = '';
    $lines[] = '</details>';
    $lines[] = '';
    foreach ($problems as $problem) {
        $lines[] = '- **NG** ' . $problem;
    }
    $text = implode("\n", $lines) . "\n";
    echo $text;
    if ($summaryFile !== '') {
        file_put_contents($summaryFile, $text, FILE_APPEND);
    }
    foreach ($problems as $problem) {
        echo "::error::$problem\n";
    }

    return count($problems) > 0 ? 1 : 0;
}

/**
 * @param array<string, int> $counts
 * @param array<int, string> $names
 */
function up_sum(array $counts, array $names): int
{
    $sum = 0;
    foreach ($names as $name) {
        $sum += intval($counts[$name] ?? 0);
    }

    return $sum;
}

// =====================================================================================================
// the pages (the driver is plain PHP; each request is a process of its own)
// =====================================================================================================

function up_http(string $outDir, string $label, string $summaryFile): int
{
    if ($outDir === '') {
        return 2;
    }
    if (!is_dir($outDir)) {
        mkdir($outDir, 0777, true);
    }
    $state = ['out' => $outDir, 'cookies' => [], 'n' => 0, 'csrf' => ''];
    $problems = [];
    $rows = [];

    $info = up_child($state, ['step' => 'urls']);
    if (!isset($info['urls'])) {
        echo '::error::the site does not start: ' . up_died($info) . "\n";

        return 1;
    }
    $urls = (array) $info['urls'];
    echo "Exment {$info['exment']}, Laravel {$info['laravel']}\n";

    // 1. the login page, not logged in
    $chain = up_get($state, strval($urls['login']));
    $rows[] = ['the login page (not logged in)', up_chain_text($chain)];
    if (up_chain_status($chain) !== 200) {
        $problems[] = 'the login page: ' . up_chain_text($chain) . up_exception_text(end($chain) ?: []);
    }

    // 2. the login form, as a browser sends it
    $post = up_request($state, 'POST', strval($urls['login']), ['username' => UP_ADMIN_USER, 'password' => UP_ADMIN_PASSWORD]);
    $status = intval($post['status'] ?? 0);
    $to = strval($post['location'] ?? '');
    $rows[] = ['the login (POST, ' . UP_ADMIN_USER . ')', ($status ?: up_died($post)) . ($to !== '' ? ' -> ' . up_path($to) : '')];
    if ($status < 300 || $status >= 400 || strpos($to, 'auth/login') !== false) {
        $problems[] = 'the login: ' . ($status ?: up_died($post)) . ($to !== '' ? ' -> ' . up_path($to) : '') . up_exception_text($post);
    }

    // 3. the pages, logged in: 200, and not sent back to the login page
    foreach ((array) $info['pages'] as $name => $url) {
        $chain = up_get($state, strval($url));
        $last = end($chain) ?: [];
        $rows[] = [$name, up_chain_text($chain) . (isset($last['title']) ? ' "' . $last['title'] . '"' : '')];
        if (up_chain_status($chain) !== 200) {
            $problems[] = "$name: " . up_chain_text($chain) . up_exception_text($last);
        } elseif (strpos(strval($last['url'] ?? ''), 'auth/login') !== false) {
            $problems[] = "$name: sent to the login page (" . up_chain_text($chain) . ')';
        } elseif (isset($last['needs']) && $last['needs'] !== '' && empty($last['found'])) {
            $problems[] = "$name: the page does not show \"" . $last['needs'] . '"';
        }
    }

    $lines = [];
    $lines[] = "#### Pages $label (Exment {$info['exment']}, Laravel {$info['laravel']})";
    $lines[] = '';
    $lines[] = '| Page | Answer |';
    $lines[] = '|---|---|';
    foreach ($rows as [$name, $answer]) {
        $lines[] = '| ' . up_cell($name) . ' | ' . up_cell($answer) . ' |';
    }
    $lines[] = '';
    foreach ($problems as $problem) {
        $lines[] = '- **NG** ' . up_cell(mb_strimwidth($problem, 0, 900, '…'));
    }
    $text = implode("\n", $lines) . "\n";
    echo $text;
    if ($summaryFile !== '') {
        file_put_contents($summaryFile, $text . "\n", FILE_APPEND);
    }
    foreach ($problems as $problem) {
        echo '::error::' . str_replace(["\r", "\n"], ' ', mb_strimwidth($problem, 0, 900, '…')) . "\n";
    }

    return count($problems) > 0 ? 1 : 0;
}

/**
 * GET a URL and follow its redirects (inside the site).
 *
 * @param array<string, mixed> $state
 * @return array<int, array<string, mixed>> the answers, the last one last
 */
function up_get(array &$state, string $url): array
{
    $chain = [];
    for ($i = 0; $i <= UP_MAX_REDIRECTS; $i++) {
        $answer = up_request($state, 'GET', $url, []);
        $answer['url'] = $url;
        $chain[] = $answer;
        $status = intval($answer['status'] ?? 0);
        $location = strval($answer['location'] ?? '');
        if ($status < 300 || $status >= 400 || $location === '') {
            break;
        }
        $host = parse_url($location, PHP_URL_HOST);
        if (is_string($host) && $host !== parse_url($url, PHP_URL_HOST)) {
            break;
        }
        $url = $location;
    }

    return $chain;
}

/**
 * @param array<string, mixed> $state
 * @param array<string, mixed> $params
 * @return array<string, mixed>
 */
function up_request(array &$state, string $method, string $url, array $params): array
{
    if ($method !== 'GET') {
        $params['_token'] = $state['csrf'];
    }
    $answer = up_child($state, ['step' => 'request', 'method' => $method, 'url' => $url, 'params' => $params, 'cookies' => $state['cookies']]);
    foreach ((array) ($answer['cookies'] ?? []) as $key => $value) {
        $state['cookies'][$key] = $value;
    }
    if (isset($answer['csrf'])) {
        $state['csrf'] = $answer['csrf'];
    }

    return $answer;
}

/**
 * One step in a process of its own.
 *
 * @param array<string, mixed> $state
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function up_child(array &$state, array $input): array
{
    $n = ++$state['n'];
    $in = sprintf('%s/step-%03d-in.json', $state['out'], $n);
    $out = sprintf('%s/step-%03d-out.json', $state['out'], $n);
    file_put_contents($in, json_encode($input, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    $command = 'timeout ' . UP_STEP_SECONDS . ' ' . escapeshellarg(PHP_BINARY) . ' -d memory_limit=1024M ' . escapeshellarg(__FILE__)
        . ' step ' . escapeshellarg($in) . ' ' . escapeshellarg($out) . ' 2>&1';
    $lines = [];
    $code = 0;
    exec($command, $lines, $code);
    $answer = is_file($out) ? json_decode(strval(file_get_contents($out)), true) : null;
    if (!is_array($answer)) {
        $answer = ['died' => 'the step wrote no result (exit code ' . $code . ')'];
    }
    if ($code !== 0 && !isset($answer['died'])) {
        $answer['died'] = 'exit code ' . $code;
    }
    $answer['output'] = mb_strimwidth(trim(implode("\n", array_slice($lines, -15))), 0, 1500, '…');

    return $answer;
}

/** @param array<int, array<string, mixed>> $chain */
function up_chain_status(array $chain): int
{
    $last = end($chain) ?: [];

    return intval($last['status'] ?? 0);
}

/** @param array<int, array<string, mixed>> $chain */
function up_chain_text(array $chain): string
{
    $parts = [];
    foreach ($chain as $i => $answer) {
        $status = isset($answer['status']) ? strval($answer['status']) : up_died($answer);
        $parts[] = $i === 0 ? $status : up_path(strval($answer['url'] ?? '')) . ' ' . $status;
    }

    return implode(' -> ', $parts);
}

/** @param array<string, mixed> $answer */
function up_died(array $answer): string
{
    $text = 'no answer: ' . strval($answer['died'] ?? 'the process ended');
    if (strval($answer['output'] ?? '') !== '') {
        $text .= ' | ' . preg_replace('/\s+/', ' ', strval($answer['output']));
    }

    return mb_strimwidth($text, 0, 600, '…');
}

/** @param array<string, mixed> $answer */
function up_exception_text(array $answer): string
{
    $e = $answer['exception'] ?? null;
    if (!is_array($e)) {
        return '';
    }

    return ' | ' . $e['class'] . ': ' . mb_strimwidth(strval($e['message']), 0, 400, '…') . ' (' . $e['file'] . ':' . $e['line'] . ')';
}

function up_path(string $url): string
{
    $path = strval(parse_url($url, PHP_URL_PATH));
    $query = parse_url($url, PHP_URL_QUERY);

    return ($path === '' ? '/' : $path) . (is_string($query) && $query !== '' ? '?' . $query : '');
}

function up_cell(string $text): string
{
    return str_replace(['|', "\r", "\n"], ['\\|', ' ', ' '], $text);
}

// =====================================================================================================
// a step (Exment is loaded)
// =====================================================================================================

function up_step(string $inFile, string $outFile): void
{
    $input = json_decode(strval(file_get_contents($inFile)), true);
    $result = ['died' => 'the process ended before the step was over'];
    $done = false;

    // also when the page ends the process (exit) or PHP stops on a fatal error
    register_shutdown_function(function () use (&$result, &$done, $outFile) {
        if (!$done) {
            $last = error_get_last();
            if (is_array($last)) {
                $result['died'] = 'PHP stopped: ' . $last['message'] . ' (' . $last['file'] . ':' . $last['line'] . ')';
            }
        }
        file_put_contents($outFile, json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    });

    try {
        if (($input['step'] ?? '') === 'request') {
            $result = up_step_request(up_app(), $input);
        } else {
            up_boot_console();
            $result = up_step_urls();
        }
    } catch (\Throwable $e) {
        $result = ['died' => get_class($e) . ': ' . $e->getMessage(), 'exception' => up_exception($e)];
    }
    $done = true;
}

function up_short(string $path): string
{
    $base = getcwd() ?: '';
    $real = realpath($base) ?: $base;
    foreach ([$real, $base] as $root) {
        if ($root !== '' && strpos($path, $root . '/') === 0) {
            return substr($path, strlen($root) + 1);
        }
    }

    return $path;
}

/** @return array<string, mixed> */
function up_exception(\Throwable $e): array
{
    $trace = [];
    foreach (array_slice($e->getTrace(), 0, 12) as $frame) {
        $trace[] = up_short(strval($frame['file'] ?? '?')) . ':' . ($frame['line'] ?? '?') . ' ' . ($frame['class'] ?? '') . ($frame['type'] ?? '') . ($frame['function'] ?? '');
    }

    return [
        'class' => get_class($e),
        'message' => mb_strimwidth($e->getMessage(), 0, 1000, '…'),
        'file' => up_short($e->getFile()),
        'line' => $e->getLine(),
        'trace' => $trace,
    ];
}

/**
 * The addresses asked: the login page, and pages of the site for a logged-in administrator.
 *
 * @return array<string, mixed>
 */
function up_step_urls(): array
{
    $pages = [
        'the first page (dashboard)' => admin_url(''),
        'the data of ' . UP_TABLE . ' (list)' => admin_url('data/' . UP_TABLE),
        'the data of custom_value_edit_all (list, test data)' => admin_url('data/custom_value_edit_all'),
        'the custom tables (settings)' => admin_url('table'),
        'the system settings' => admin_url('system'),
    ];
    $table = \Exceedone\Exment\Model\CustomTable::getEloquent(UP_TABLE);
    if (isset($table)) {
        $model = getModelName(UP_TABLE);
        $first = $model::query()->withoutGlobalScopes()->orderBy('id')->first();
        if (isset($first)) {
            $pages['a row of ' . UP_TABLE . ' (the page of the data)'] = admin_url('data/' . UP_TABLE . '/' . $first->id);
        }
    }

    return [
        'exment' => strval(\Exment::getExmentCurrentVersion()),
        'laravel' => app()->version(),
        'urls' => ['login' => admin_url('auth/login')],
        'pages' => $pages,
    ];
}

/**
 * One request through Laravel's HTTP kernel, with the cookies of the requests before (the session).
 *
 * @param \Illuminate\Foundation\Application $app
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function up_step_request($app, array $input): array
{
    // a web request, not a command (Application::runningInConsole)
    $_ENV['APP_RUNNING_IN_CONSOLE'] = 'false';
    $_SERVER['APP_RUNNING_IN_CONSOLE'] = 'false';

    $request = \Illuminate\Http\Request::create(
        strval($input['url']),
        strval($input['method']),
        (array) ($input['params'] ?? []),
        (array) ($input['cookies'] ?? []),
        [],
        ['HTTP_ACCEPT' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8', 'HTTP_ACCEPT_LANGUAGE' => 'ja', 'HTTP_USER_AGENT' => 'exment-upgrade-from-73']
    );
    $kernel = $app->make(\Illuminate\Contracts\Http\Kernel::class);
    $response = $kernel->handle($request);

    $result = [
        'status' => $response->getStatusCode(),
        'location' => $response->headers->get('Location'),
        'content_type' => strval($response->headers->get('Content-Type')),
        'cookies' => [],
    ];
    foreach ($response->headers->getCookies() as $cookie) {
        $result['cookies'][$cookie->getName()] = $cookie->getValue();
    }
    if ($request->hasSession()) {
        $result['csrf'] = $request->session()->token();
    }
    if (isset($response->exception) && $response->exception instanceof \Throwable) {
        $result['exception'] = up_exception($response->exception);
    }
    $body = strval($response->getContent());
    $result['bytes'] = strlen($body);
    if (preg_match('#<title>(.*?)</title>#is', $body, $m) === 1) {
        $result['title'] = mb_strimwidth(trim(html_entity_decode($m[1])), 0, 80, '…');
    }
    // the list of upgrade_check shows the rows made on 7.3
    if (preg_match('#/data/' . UP_TABLE . '/?$#', strval(parse_url(strval($input['url']), PHP_URL_PATH))) === 1 && $response->getStatusCode() === 200) {
        $result['needs'] = 'row 1 of the 7.3 site';
        $result['found'] = strpos($body, $result['needs']) !== false;
    }

    try {
        $kernel->terminate($request, $response);
    } catch (\Throwable $e) {
        $result['status'] = 500;
        $result['exception'] = up_exception($e);
    }

    return $result;
}
