<?php

/**
 * hybrid storage conversion test: make the test tables and data (100,000 rows), and an API key.
 *
 * Run from the root of the host application (exment-boilerplate), as www-data, in the php container:
 *   php storage/iss64/setup.php [--rows=100000] [--children=20000] [--ref=200]
 *
 * Makes:
 *   iss64_ref    200 rows (the table that r_ref points to)
 *   iss64_main   --rows rows, every column type below, 1 % in the trash, some odd values
 *   iss64_child  1:n child of iss64_main (the first --children parents: 1 child, every 4th: 2), 1 % in the trash
 * and writes storage/iss64/setup.json (names, ids) and storage/iss64/api_key.txt (the key, mode 600).
 *
 * Only on a test site: APP_ENV=testing (or ISS64_ALLOW=1) and a database whose name contains "test". Refuses when the tables exist.
 * The rows are inserted with SQL while the tables are JSON (as old data and imports are): fast, and the odd values
 * (a number in a text form, "", a date with a time...) are the ones the conversion keeps in value_original.
 */

$base = getcwd();
require $base . '/vendor/autoload.php';
$app = require $base . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\RelationType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Illuminate\Support\Facades\DB;

ini_set('memory_limit', '2G');

$opt = getopt('', ['rows::', 'children::', 'ref::']);
$ROWS = intval($opt['rows'] ?? 100000);
$CHILD_PARENTS = intval($opt['children'] ?? 20000);
$REF_ROWS = intval($opt['ref'] ?? 200);
$OUT = $base . '/storage/iss64';
@mkdir($OUT, 0775, true);

function out(string $s): void
{
    echo '[' . date('H:i:s') . '] ' . $s . PHP_EOL;
}

function fail(string $s): void
{
    fwrite(STDERR, 'NG: ' . $s . PHP_EOL);
    exit(1);
}

// ---- safety: a test site only
$conn = config('database.connections.' . config('database.default'));
if (!app()->environment('testing') && getenv('ISS64_ALLOW') !== '1') {
    fail('APP_ENV is not testing (with the switch EXMENT_STORAGE_CONVERSION_ENABLED instead: run with ISS64_ALLOW=1)');
}
if (stripos((string)($conn['database'] ?? ''), 'test') === false) {
    fail('the database name does not contain "test": ' . ($conn['database'] ?? ''));
}
foreach (['iss64_ref', 'iss64_main', 'iss64_child'] as $name) {
    if (CustomTable::getEloquent($name)) {
        fail("table $name exists. Start again from exment:inittest (it wipes the database).");
    }
}
out('driver=' . ($conn['driver'] ?? '?') . ' database=' . ($conn['database'] ?? '?'));

// ---- tables and columns
function makeTable(string $name): CustomTable
{
    $table = CustomTable::create([
        'table_name' => $name,
        'table_view_name' => $name,
        'options' => ['search_enabled' => 1],
    ]);
    System::clearRequestSession();
    \Illuminate\Database\Eloquent\Relations\Relation::morphMap([$name => ltrim(getModelName($table, true), '\\')]);
    return $table;
}

function makeColumn(CustomTable $table, string $name, string $type, array $options = []): CustomColumn
{
    return CustomColumn::create([
        'custom_table_id' => $table->id,
        'column_name' => $name,
        'column_view_name' => $name,
        'column_type' => $type,
        'options' => $options,
    ]);
}

$ref = makeTable('iss64_ref');
makeColumn($ref, 'name', ColumnType::TEXT, ['index_enabled' => '1']);

$main = makeTable('iss64_main');
$mainColumns = [
    ['t_text', ColumnType::TEXT, ['index_enabled' => '1']],
    ['t_area', ColumnType::TEXTAREA, []],
    ['n_int', ColumnType::INTEGER, []],
    ['n_dec', ColumnType::DECIMAL, []],
    ['d_date', ColumnType::DATE, ['index_enabled' => '1']],
    ['d_dt', ColumnType::DATETIME, []],
    ['s_sel', ColumnType::SELECT, ['select_item' => "A\r\nB\r\nC\r\nD"]],
    ['s_multi', ColumnType::SELECT, ['select_item' => "A\r\nB\r\nC\r\nD", 'multiple_enabled' => '1']],
    ['yn', ColumnType::YESNO, []],
    ['u_user', ColumnType::USER, []],
    ['r_ref', ColumnType::SELECT_TABLE, ['select_target_table' => $ref->id, 'index_enabled' => '1']],
    ['f_file', ColumnType::FILE, []],
];
foreach ($mainColumns as [$n, $t, $o]) {
    makeColumn($main, $n, $t, $o);
}

$child = makeTable('iss64_child');
makeColumn($child, 'c_text', ColumnType::TEXT, []);
makeColumn($child, 'c_int', ColumnType::INTEGER, []);
makeColumn($child, 'c_date', ColumnType::DATE, []);
CustomRelation::create([
    'parent_custom_table_id' => $main->id,
    'child_custom_table_id' => $child->id,
    'relation_type' => RelationType::ONE_TO_MANY,
]);
System::clearCache();
out('tables made: iss64_ref=' . $ref->id . ' iss64_main=' . $main->id . ' iss64_child=' . $child->id);

$dbRef = getDBTableName($ref);
$dbMain = getDBTableName($main);
$dbChild = getDBTableName($child);

$userTable = CustomTable::getEloquent(SystemTableName::USER);
$userIds = DB::table(getDBTableName($userTable))->whereNull('deleted_at')->orderBy('id')->pluck('id')->map(function ($v) {
    return (int)$v;
})->all();
if (count($userIds) === 0) {
    fail('no users');
}

// ---- rows
function suuid(): string
{
    return substr(bin2hex(random_bytes(10)), 0, 20);
}

function insertRows(string $db, array $rows): void
{
    foreach (array_chunk($rows, 1000) as $chunk) {
        DB::table($db)->insert($chunk);
    }
}

$now = date('Y-m-d H:i:s');
$row = function (array $value, ?int $parentId = null, ?string $parentType = null, bool $trashed = false) use ($now) {
    return [
        'suuid' => suuid(),
        'parent_id' => $parentId,
        'parent_type' => $parentType,
        'value' => json_encode($value, JSON_UNESCAPED_UNICODE),
        'created_user_id' => 1,
        'updated_user_id' => 1,
        'created_at' => $now,
        'updated_at' => $now,
        'deleted_at' => $trashed ? $now : null,
        'deleted_user_id' => $trashed ? 1 : null,
    ];
};

mt_srand(64);
$rows = [];
for ($i = 1; $i <= $REF_ROWS; $i++) {
    $rows[] = $row(['name' => "ref-$i"]);
}
insertRows($dbRef, $rows);
$refIds = DB::table($dbRef)->orderBy('id')->pluck('id')->map(function ($v) {
    return (int)$v;
})->all();
out("iss64_ref: " . count($refIds) . " rows");

/** A canonical decimal text: no trailing zeros, no trailing point. */
function dec(string $s): string
{
    if (strpos($s, '.') === false) {
        return $s;
    }
    $s = rtrim(rtrim($s, '0'), '.');
    return $s === '-0' ? '0' : $s;
}

$odd = [];
$count = function (string $what) use (&$odd) {
    $odd[$what] = ($odd[$what] ?? 0) + 1;
};
$pick = function (array $a) {
    return $a[mt_rand(0, count($a) - 1)];
};

$t0 = microtime(true);
$batch = [];
$trashedMain = 0;
for ($i = 0; $i < $ROWS; $i++) {
    $v = [
        't_text' => "text-$i",
        't_area' => "line1 $i\nline2",
        'n_int' => strval(mt_rand(-100000, 100000)),
        'n_dec' => dec(sprintf('%.2f', mt_rand(-1000000, 1000000) / 100)),
        'd_date' => sprintf('20%02d-%02d-%02d', mt_rand(0, 30), mt_rand(1, 12), mt_rand(1, 28)),
        'd_dt' => sprintf('20%02d-%02d-%02d %02d:%02d:%02d', mt_rand(0, 30), mt_rand(1, 12), mt_rand(1, 28), mt_rand(0, 23), mt_rand(0, 59), mt_rand(0, 59)),
        's_sel' => $pick(['A', 'B', 'C', 'D']),
        's_multi' => array_values(array_filter(['A', 'B', 'C', 'D'], function () {
            return mt_rand(0, 1) === 1;
        })),
        'yn' => strval(mt_rand(0, 1)),
        'u_user' => strval($pick($userIds)),
        'r_ref' => strval($pick($refIds)),
    ];
    // odd values (kept in value_original by the conversion; the L5 report counts them)
    if ($i % 97 === 0) { $v['n_int'] = (int)$v['n_int']; $count('n_int number (json_type)'); }
    elseif ($i % 83 === 0) { $v['n_int'] = ''; $count('n_int "" (empty)'); }
    elseif ($i % 61 === 0) { $v['n_int'] = '12345678901234567890'; $count('n_int 20 digits (out_of_range)'); }
    if ($i % 89 === 0) { $v['n_dec'] = '1.50'; $count('n_dec "1.50" (text_form)'); }
    if ($i % 79 === 0) { $v['d_date'] = '2026-01-02 03:04:05'; $count('d_date with a time (text_form)'); }
    if ($i % 71 === 0) { unset($v['d_dt']); $count('d_dt absent'); }
    elseif ($i % 67 === 0) { $v['d_dt'] = '2026-02-30 10:00:00'; $count('d_dt 2/30 (invalid)'); }
    if ($i % 73 === 0) { $v['t_text'] = null; $count('t_text null'); }
    elseif ($i % 53 === 0) { $v['t_text'] = "テスト🍣 $i"; $count('t_text 4-byte character'); }
    elseif ($i % 47 === 0) { $v['t_text'] = "trail $i "; $count('t_text trailing space'); }
    if ($i % 59 === 0) { $v['yn'] = (int)$v['yn']; $count('yn number (json_type)'); }
    if ($i % 43 === 0) { $v['s_multi'] = []; $count('s_multi []'); }
    if ($i % 41 === 0) { $v['r_ref'] = (int)$v['r_ref']; $count('r_ref number (json_type)'); }
    $trashed = ($i % 100 === 7);
    $trashedMain += $trashed ? 1 : 0;
    $batch[] = $row($v, null, null, $trashed);
    if (count($batch) >= 1000) {
        insertRows($dbMain, $batch);
        $batch = [];
    }
}
insertRows($dbMain, $batch);
$batch = [];
$mainMin = (int)DB::table($dbMain)->min('id');
$mainMax = (int)DB::table($dbMain)->max('id');
out(sprintf('iss64_main: %d rows (trash %d), id %d..%d, %.1f s', $ROWS, $trashedMain, $mainMin, $mainMax, microtime(true) - $t0));

// children: parents are the first CHILD_PARENTS ids of iss64_main that are not in the trash
$parents = DB::table($dbMain)->whereNull('deleted_at')->orderBy('id')->limit($CHILD_PARENTS)->pluck('id')->map(function ($v) {
    return (int)$v;
})->all();
$parentMax = end($parents);
$k = 0;
$trashedChild = 0;
foreach ($parents as $n => $pid) {
    $times = ($n % 4 === 0) ? 2 : 1;
    for ($j = 0; $j < $times; $j++, $k++) {
        $v = ['c_text' => "child-$k", 'c_int' => strval(mt_rand(0, 1000)), 'c_date' => sprintf('2026-%02d-%02d', mt_rand(1, 12), mt_rand(1, 28))];
        $trashed = ($k % 100 === 7);
        $trashedChild += $trashed ? 1 : 0;
        $batch[] = $row($v, $pid, 'iss64_main', $trashed);
        if (count($batch) >= 1000) {
            insertRows($dbChild, $batch);
            $batch = [];
        }
    }
}
insertRows($dbChild, $batch);
$childMin = (int)DB::table($dbChild)->min('id');
$childMax = (int)DB::table($dbChild)->max('id');
out("iss64_child: $k rows (trash $trashedChild), id $childMin..$childMax, parents up to iss64_main id $parentMax");

// files: 50 rows get a real file (the rest of f_file is empty)
$files = 0;
try {
    $ids = DB::table($dbMain)->whereNull('deleted_at')->where('id', '>', $parentMax)->orderBy('id')->limit(50)->pluck('id');
    foreach ($ids as $id) {
        $file = \Exceedone\Exment\Model\File::storeAs(\Exceedone\Exment\Enums\FileType::CUSTOM_VALUE_COLUMN, "iss64 file of row $id\n", 'iss64_main', "row$id.txt");
        $path = path_join($file->local_dirname, $file->local_filename);
        $value = json_decode((string)DB::table($dbMain)->where('id', $id)->value('value'), true);
        $value['f_file'] = $path;
        DB::table($dbMain)->where('id', $id)->update(['value' => json_encode($value, JSON_UNESCAPED_UNICODE)]);
        $files++;
    }
} catch (\Throwable $e) {
    out('WARN files not made (' . get_class($e) . ': ' . $e->getMessage() . '). The loop still sends files through the API.');
}
out("files: $files rows");

// ---- API key (the feature "api_keys" on, a key of admin with value_read / value_write)
$keyPlain = null;
try {
    $features = json_decode((string)json_encode(System::features() ?? []), true) ?: [];
    $features['api_keys'] = ['enabled' => true, 'role_groups' => null, 'menu' => true];
    System::features($features);
    System::clearCache();
    [$key, $keyPlain] = \Exceedone\Exment\Services\UserApiKeys::create(1, 'iss64 loop', ['value_read', 'value_write'], null, null, null, null, 1, null);
    file_put_contents($OUT . '/api_key.txt', $keyPlain);
    @chmod($OUT . '/api_key.txt', 0600);
    out('API key: storage/iss64/api_key.txt (' . substr($keyPlain, 0, 8) . '...)');
} catch (\Throwable $e) {
    out('WARN the API key was not made (' . get_class($e) . ': ' . $e->getMessage() . '). Make one on the page "API キー" (value_read, value_write) and put it in storage/iss64/api_key.txt');
}

$info = [
    'made_at' => date('c'),
    'driver' => $conn['driver'] ?? null,
    'database' => $conn['database'] ?? null,
    'tables' => [
        'iss64_ref' => ['id' => $ref->id, 'db' => $dbRef],
        'iss64_main' => ['id' => $main->id, 'db' => $dbMain, 'min_id' => $mainMin, 'max_id' => $mainMax, 'rows' => $ROWS, 'trashed' => $trashedMain],
        'iss64_child' => ['id' => $child->id, 'db' => $dbChild, 'min_id' => $childMin, 'max_id' => $childMax, 'rows' => $k, 'trashed' => $trashedChild],
    ],
    'parent_max_id' => $parentMax,
    'ref_ids' => $refIds,
    'user_ids' => $userIds,
    'odd_values' => $odd,
];
file_put_contents($OUT . '/setup.json', json_encode($info, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
out('odd values (the L5 report of the conversion shows about these numbers, plus what the loop adds):');
foreach ($odd as $what => $n) {
    out("  $what: $n");
}
out('done: storage/iss64/setup.json');
