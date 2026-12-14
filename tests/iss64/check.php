<?php

/**
 * hybrid storage conversion test: the checks. Written apart from the conversion code (it reads the tables with plain queries and
 * has its own rules for the typed columns), so it does not trust what it checks.
 *
 * Run from the root of the host application, in the php container:
 *   php storage/iss64/check.php snapshot                      before the loop: the rows as they are (files snap-*.jsonl)
 *   php storage/iss64/check.php check --log=A [--log=B ...]   after: old form vs new form, and the rows vs snapshot + logs
 *   php storage/iss64/check.php sql [--table=iss64_main]      print the SQL (MySQL 8 / MariaDB) of "old form vs new form"
 *   php storage/iss64/check.php latency --log=A [--from="2026-12-10 10:00:00"] [--to=...] [--slow=3000]
 * Options: --table=NAME (default iss64_main and iss64_child), --show=20 (how many ids to print per finding).
 * Exit code: 0 when no NG, 1 with an NG.
 */

$base = getcwd();
require $base . '/vendor/autoload.php';
$app = require $base . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

ini_set('memory_limit', '3G');

$mode = $argv[1] ?? '';
$args = array_slice($argv, 2);
$opt = ['log' => [], 'table' => [], 'from' => null, 'to' => null, 'slow' => 3000, 'show' => 20];
foreach ($args as $a) {
    if (!preg_match('/^--([a-z]+)=(.*)$/s', $a, $m)) {
        fwrite(STDERR, "unknown argument $a\n");
        exit(2);
    }
    if (is_array($opt[$m[1]] ?? null)) {
        $opt[$m[1]][] = $m[2];
    } else {
        $opt[$m[1]] = $m[2];
    }
}
$DIR = $base . '/storage/iss64';
$tables = $opt['table'] ?: ['iss64_main', 'iss64_child'];
$NG = 0;
$WARN = 0;

function say(string $s): void
{
    echo $s . PHP_EOL;
}
function ng(string $s): void
{
    global $NG;
    $NG++;
    say('NG    ' . $s);
}
function warn(string $s): void
{
    global $WARN;
    $WARN++;
    say('WARN  ' . $s);
}
function ok(string $s): void
{
    say('OK    ' . $s);
}

// ------------------------------------------------------------------ the table and its typed columns (own rules)

const TYPED = [
    'text' => 'text', 'textarea' => 'text', 'editor' => 'text', 'url' => 'text', 'email' => 'text',
    'select' => 'text', 'select_valtext' => 'text', 'auto_number' => 'text', 'boolean' => 'text',
    'file' => 'text', 'image' => 'text',
    'integer' => 'int', 'select_table' => 'int', 'user' => 'int', 'organization' => 'int', 'yesno' => 'int',
    'decimal' => 'decimal', 'currency' => 'decimal',
    'date' => 'date', 'datetime' => 'datetime', 'time' => 'time',
];
const MULTIPLE_TYPES = ['select', 'select_valtext', 'select_table', 'user', 'organization', 'file', 'image'];

function meta(string $name): array
{
    $t = DB::table('custom_tables')->where('table_name', $name)->first();
    if (!$t) {
        throw new RuntimeException("table $name not found");
    }
    $db = 'exm__' . $t->suuid;
    $cols = [];
    foreach (DB::table('custom_columns')->where('custom_table_id', $t->id)->orderBy('id')->get() as $c) {
        $options = json_decode((string)$c->options, true) ?: [];
        $multi = in_array($c->column_type, MULTIPLE_TYPES, true) && in_array((string)($options['multiple_enabled'] ?? ''), ['1', 'true'], true);
        $cols[$c->column_name] = [
            'name' => $c->column_name,
            'type' => $c->column_type,
            'multi' => $multi,
            'kind' => $multi ? null : (TYPED[$c->column_type] ?? null),
            'pcol' => 'pcol_' . $c->suuid,
        ];
    }
    $hasStorage = Schema::hasColumn('custom_tables', 'storage_state');
    $physical = Schema::hasColumn($db, 'value_original');
    $typed = [];
    foreach ($cols as $n => $c) {
        if ($c['kind'] !== null) {
            if ($physical && !Schema::hasColumn($db, $c['pcol'])) {
                throw new RuntimeException("$name: typed column {$c['pcol']} of $n is missing");
            }
            $typed[$n] = $c;
        }
    }
    return [
        'id' => (int)$t->id, 'name' => $name, 'db' => $db, 'cols' => $cols, 'typed' => $typed, 'physical' => $physical,
        'state' => $hasStorage ? $t->storage_state : 'json', 'mode' => $hasStorage ? $t->storage_mode : 'json',
        'generation' => $hasStorage ? (int)$t->storage_generation : 0,
    ];
}

/** A typed value as the new form shows it (a string), independent of Exment's renderer. */
function render(string $kind, $v): ?string
{
    if ($v === null) {
        return null;
    }
    if ($v instanceof DateTimeInterface) {
        $v = $v->format('Y-m-d H:i:s');
        if ($kind === 'time') {
            $v = substr($v, 11);
        }
    }
    $v = (string)$v;
    switch ($kind) {
        case 'text':
            return $v;
        case 'int':
            return strval((int)$v);
        case 'decimal':
            if (strncmp($v, '.', 1) === 0) {
                $v = '0' . $v;
            } elseif (strncmp($v, '-.', 2) === 0) {
                $v = '-0' . substr($v, 1);
            }
            if (strpos($v, '.') !== false) {
                $v = rtrim(rtrim($v, '0'), '.');
            }
            return $v === '-0' ? '0' : $v;
        case 'date':
            return substr($v, 0, 10);
        case 'datetime':
            return substr($v, 0, 19);
        case 'time':
            return substr($v, 0, 8);
    }
    throw new InvalidArgumentException($kind);
}

/** Keys sorted at every level, nulls removed at the top: the same text for the same values. */
function canon($v): string
{
    $sort = function ($x) use (&$sort) {
        if (is_array($x)) {
            if (array_keys($x) !== range(0, count($x) - 1)) {
                ksort($x, SORT_STRING);
            }
            return array_map($sort, $x);
        }
        return $x;
    };
    if (is_array($v)) {
        $v = array_filter($v, function ($x) {
            return $x !== null;
        });
    }
    return json_encode($sort($v), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
}

/** A loose form for "last write wins": "", [], null are empty; numbers in a canonical text; lists sorted. */
/**
 * Yes/no is never empty and its JSON may be "0" or 0: Exment rewrites it on its own paths (the trash path
 * writes the number; a null sent by the loop stays 0). Both sides of a comparison go through this.
 */
function ynLoose($v): string
{
    if ($v === null || $v === '' || $v === false || $v === []) {
        return '0';
    }
    return strval(intval(is_bool($v) ? ($v ? 1 : 0) : $v));
}

/** The JSON value of a row with its yes/no columns made comparable (a missing yes/no is 0). */
function ynRow($v, array $cols): array
{
    $v = is_array($v) ? $v : [];
    foreach ($cols as $n => $c) {
        if (($c['type'] ?? null) === 'yesno' && empty($c['multi'])) {
            $v[$n] = ynLoose($v[$n] ?? null);
        }
    }
    return $v;
}

function norm($v)
{
    if ($v === null || $v === '' || $v === []) {
        return null;
    }
    if (is_bool($v)) {
        return $v ? '1' : '0';
    }
    if (is_int($v)) {
        $v = (string)$v;
    } elseif (is_float($v)) {
        $v = json_encode($v);
    }
    if (is_array($v)) {
        if (array_keys($v) !== range(0, count($v) - 1)) {
            return canon($v);
        }
        $a = array_values(array_filter(array_map('norm', $v), function ($x) {
            return $x !== null;
        }));
        sort($a, SORT_STRING);
        return $a ? $a : null;
    }
    $v = (string)$v;
    if (preg_match('/^(-?)0*(\d+?)(?:\.(\d*?)0*)?$/', $v, $m) && preg_match('/^-?\d+(\.\d+)?$/', $v)) {
        $s = $m[1] . $m[2] . (isset($m[3]) && $m[3] !== '' ? '.' . $m[3] : '');
        return $s === '-0' ? '0' : $s;
    }
    return $v;
}

/** Every row of a table, in id order, a part at a time (the trash included). */
function rows(array $t, bool $withTyped): Generator
{
    $select = ['id', 'deleted_at', 'parent_id', 'value'];
    if ($withTyped && $t['physical']) {
        $select[] = 'value_original';
        foreach ($t['typed'] as $c) {
            $select[] = $c['pcol'];
        }
    }
    $last = 0;
    while (true) {
        $part = DB::table($t['db'])->select($select)->where('id', '>', $last)->orderBy('id')->limit(2000)->get();
        if ($part->isEmpty()) {
            return;
        }
        foreach ($part as $r) {
            $last = (int)$r->id;
            yield $r;
        }
    }
}

/** Old form (the JSON) vs new form (typed column / value_original) of one row: [hash json, hash new, columns that differ]. */
function compareRow(array $t, $r): array
{
    $json = json_decode((string)$r->value, true);
    $json = is_array($json) ? $json : [];
    $orig = $r->value_original === null ? [] : (json_decode((string)$r->value_original, true) ?: []);
    $old = [];
    $new = [];
    $diff = [];
    foreach ($t['cols'] as $n => $c) {
        $o = array_key_exists($n, $json) ? $json[$n] : null;
        $old[$n] = $o;
        if ($c['kind'] === null) {
            $new[$n] = $o; // a list (multiple) and types without a typed column stay in the JSON
            continue;
        }
        $typed = ((array)$r)[$c['pcol']];
        if (array_key_exists($n, $orig)) {
            $p = $orig[$n];
        } else {
            $p = render($c['kind'], $typed);
        }
        $new[$n] = $p;
        if (json_encode($o) !== json_encode($p)) {
            $diff[] = $n;
        }
    }
    foreach (array_keys($orig) as $k) {
        if (!isset($t['typed'][$k])) {
            $diff[] = "value_original.$k";
        }
    }
    return [md5(canon($old)), md5(canon($new)), $diff];
}

function hashTail(string $md5): int
{
    return intval(hexdec(substr($md5, 0, 13)));
}

function readLogs(array $files): array
{
    $all = [];
    foreach ($files as $f) {
        $h = fopen($f, 'r');
        if (!$h) {
            throw new RuntimeException("log $f not found");
        }
        $line = 0;
        $run = 0;
        $lastSeq = 0;
        while (($s = fgets($h)) !== false) {
            $line++;
            $e = json_decode($s, true);
            if (!is_array($e)) {
                warn("log $f line $line is not JSON (the last line of a stopped loop may be cut): skipped");
                continue;
            }
            $e['file'] = basename($f);
            // the order the loop wrote it: seq, which starts again at 1 when a loop is started again on the same
            // log (it appends); "run" counts those starts
            $run += (isset($e['seq']) && (int)$e['seq'] <= $lastSeq) ? 1 : 0;
            $lastSeq = (int)($e['seq'] ?? $line);
            $e['run'] = $run;
            $all[] = $e;
        }
        fclose($h);
    }
    // In write order (seq), never by time: the clock of a container can go back (it went back 0.6 s and an older
    // write was taken as the last one: a false NG). A loop writes its rows only (ids split by --worker), so the
    // order between two logs does not matter; within one log, seq is the order the requests were made and answered.
    usort($all, function ($a, $b) {
        return [$a['file'], $a['run'], (int)($a['seq'] ?? 0)] <=> [$b['file'], $b['run'], (int)($b['seq'] ?? 0)];
    });
    return $all;
}

function isOk(array $e): bool
{
    return $e['http'] >= 200 && $e['http'] < 300;
}
function isUnknown(array $e): bool
{
    return $e['http'] === 0 || $e['http'] >= 500;
}

// ------------------------------------------------------------------ modes

if ($mode === 'snapshot') {
    @mkdir($DIR, 0775, true);
    foreach ($tables as $name) {
        $t = meta($name);
        $file = "$DIR/snap-$name.jsonl";
        $h = fopen($file, 'w');
        $n = 0;
        $trash = 0;
        foreach (rows($t, false) as $r) {
            fwrite($h, json_encode(['id' => (int)$r->id, 'del' => $r->deleted_at !== null, 'parent_id' => $r->parent_id === null ? null : (int)$r->parent_id, 'v' => $r->value], JSON_UNESCAPED_UNICODE) . "\n");
            $n++;
            $trash += $r->deleted_at !== null ? 1 : 0;
        }
        fclose($h);
        say(sprintf('%s: %d rows (trash %d), state %s/%s → %s', $name, $n, $trash, $t['mode'], $t['state'], $file));
    }
    exit(0);
}

if ($mode === 'sql') {
    $name = $opt['table'][0] ?? 'iss64_main';
    $t = meta($name);
    $q = function (string $id) {
        return '`' . str_replace('`', '``', $id) . '`';
    };
    $path = function (string $n) {
        return "'$.\"" . str_replace(["'", '"'], ["''", '\\"'], $n) . "\"'";
    };
    $b = function (string $x) {
        return "CAST($x AS BINARY)";
    };
    $cell = function (string $x) use ($b) {
        return "CASE WHEN $x IS NULL OR JSON_TYPE($x) = 'NULL' THEN " . $b("'~'")
            . " WHEN JSON_TYPE($x) IN ('INTEGER', 'UNSIGNED INTEGER', 'DOUBLE', 'DECIMAL') THEN " . $b("CONCAT('n:', CAST(CAST(JSON_UNQUOTE($x) AS DECIMAL(65,20)) AS CHAR))")
            . " WHEN JSON_TYPE($x) = 'STRING' THEN " . $b("CONCAT('s:', JSON_UNQUOTE($x))")
            . " ELSE " . $b("CONCAT(LOWER(JSON_TYPE($x)), ':', CAST($x AS CHAR))") . " END";
    };
    $render = function (string $kind, string $p) {
        switch ($kind) {
            case 'text': return $p;
            case 'int': return "CAST($p AS CHAR)";
            case 'decimal': return "TRIM(TRAILING '.' FROM TRIM(TRAILING '0' FROM CAST($p AS CHAR)))";
            case 'date': return "DATE_FORMAT($p, '%Y-%m-%d')";
            case 'datetime': return "DATE_FORMAT($p, '%Y-%m-%d %H:%i:%s')";
            case 'time': return "TIME_FORMAT($p, '%H:%i:%s')";
        }
        throw new InvalidArgumentException($kind);
    };
    $old = [];
    $new = [];
    foreach ($t['typed'] as $n => $c) {
        $jv = "JSON_EXTRACT(`value`, {$path($n)})";
        $ov = "JSON_EXTRACT(`value_original`, {$path($n)})";
        $p = $q($c['pcol']);
        $old[] = "  /* $n */ " . $cell($jv);
        $new[] = "  /* $n */ CASE WHEN `value_original` IS NOT NULL AND JSON_CONTAINS_PATH(`value_original`, 'one', {$path($n)}) THEN " . $cell($ov)
            . " WHEN $p IS NULL THEN " . $b("'~'") . " ELSE " . $b("CONCAT('s:', {$render($c['kind'], $p)})") . " END";
    }
    $inner = "SELECT id, deleted_at,\n MD5(CONCAT_WS('|',\n" . implode(",\n", $old) . "\n )) AS h_json,\n MD5(CONCAT_WS('|',\n" . implode(",\n", $new) . "\n )) AS h_new\nFROM " . $q($t['db']);
    say("-- $name ($t[db]), typed columns: " . implode(', ', array_keys($t['typed'])) . " (lists and other keys are JSON in both forms)");
    say("-- 1. the whole table: diff_rows = 0 and all_json = all_new");
    say("SELECT COUNT(*) AS total_rows, SUM(deleted_at IS NOT NULL) AS trashed_rows, SUM(h_json <> h_new) AS diff_rows,");
    say("       BIT_XOR(CAST(CONV(LEFT(h_json, 15), 16, 10) AS UNSIGNED)) AS all_json,");
    say("       BIT_XOR(CAST(CONV(LEFT(h_new, 15), 16, 10) AS UNSIGNED)) AS all_new");
    say("FROM (\n$inner\n) x;");
    say("");
    say("-- 2. the rows that differ (ids only)");
    say("SELECT id FROM (\n$inner\n) x WHERE h_json <> h_new ORDER BY id LIMIT 20;");
    exit(0);
}

if ($mode === 'latency') {
    if (!$opt['log']) {
        fwrite(STDERR, "--log= is needed\n");
        exit(2);
    }
    $by = [];
    $slow = [];
    foreach (readLogs($opt['log']) as $e) {
        if (($opt['from'] && $e['t0'] < $opt['from']) || ($opt['to'] && $e['t0'] > $opt['to'])) {
            continue;
        }
        $k = $e['op'] . ' ' . $e['table'];
        $by[$k]['ms'][] = $e['ms'];
        $by[$k]['bad'] = ($by[$k]['bad'] ?? 0) + (isOk($e) ? 0 : 1);
        if ($e['ms'] >= (int)$opt['slow']) {
            $slow[] = $e;
        }
    }
    say(sprintf('%-24s %7s %8s %8s %8s %8s', 'request', 'count', 'p50 ms', 'p95 ms', 'max ms', 'not 2xx'));
    ksort($by);
    foreach ($by as $k => $s) {
        sort($s['ms']);
        $n = count($s['ms']);
        say(sprintf('%-24s %7d %8d %8d %8d %8d', $k, $n, $s['ms'][(int)floor(($n - 1) * 0.5)], $s['ms'][(int)floor(($n - 1) * 0.95)], $s['ms'][$n - 1], $s['bad']));
    }
    say(count($slow) . " requests took {$opt['slow']} ms or more" . ($slow ? ':' : ''));
    foreach (array_slice($slow, 0, 50) as $e) {
        say("  {$e['t0']} {$e['ms']} ms {$e['op']} {$e['table']} " . ($e['id'] ?? '') . " http {$e['http']}" . (isset($e['err']) ? ' ' . mb_substr($e['err'], 0, 120) : ''));
    }
    exit(0);
}

if ($mode !== 'check') {
    fwrite(STDERR, "usage: php check.php snapshot|check|sql|latency [--log=...] [--table=...]\n");
    exit(2);
}

// ------------------------------------------------------------------ check

$logs = $opt['log'] ? readLogs($opt['log']) : [];
if (!$logs) {
    warn('no --log: only "old form vs new form" and the snapshot are checked');
}
$show = (int)$opt['show'];

foreach ($tables as $name) {
    $t = meta($name);
    say('');
    say("==== $name ($t[db]) state {$t['mode']}/{$t['state']} generation {$t['generation']}");

    // A. the runs of the conversion (what the product says)
    if (Schema::hasTable('custom_table_storage_runs')) {
        foreach (['backfill', 'verify'] as $kind) {
            $run = DB::table('custom_table_storage_runs')->where('custom_table_id', $t['id'])->where('kind', $kind)->orderByDesc('id')->first();
            if (!$run) {
                say("      $kind: no run");
                continue;
            }
            $pending = DB::table('custom_table_storage_pending_rows')->where('run_id', $run->id)->count();
            say("      $kind run {$run->id}: generation {$run->generation} status {$run->status} result " . ($run->result ?? '-') . " pending $pending checkpoint {$run->checkpoint_id}/" . ($run->boundary_id ?? '-') . " {$run->started_at} → " . ($run->finished_at ?? '-'));
            say("        counts " . (string)$run->counts);
        }
        $last = DB::table('custom_table_storage_runs')->where('custom_table_id', $t['id'])->where('kind', 'verify')->orderByDesc('id')->first();
        if ($t['state'] === 'physical_read') {
            if ($last && (int)$last->generation === $t['generation'] && $last->status === 'completed' && $last->result === 'passed') {
                ok('the verification after the switch passed (the product)');
            } else {
                warn('no passed verification after the switch: press "検証を開始・再開する" on the screen and check again');
            }
        }
    }

    // B. old form vs new form, row by row
    $final = [];
    $count = 0;
    $trash = 0;
    $diffRows = [];
    $xJson = 0;
    $xNew = 0;
    foreach (rows($t, true) as $r) {
        $count++;
        $trash += $r->deleted_at !== null ? 1 : 0;
        $final[(int)$r->id] = ['del' => $r->deleted_at !== null, 'parent_id' => $r->parent_id === null ? null : (int)$r->parent_id, 'v' => $r->value];
        if ($t['physical']) {
            [$hj, $hn, $diff] = compareRow($t, $r);
            $xJson ^= hashTail($hj);
            $xNew ^= hashTail($hn);
            if ($diff) {
                $diffRows[(int)$r->id] = $diff;
            }
        }
    }
    say("      rows $count (trash $trash)");
    if (!$t['physical']) {
        warn("$name has no typed columns yet (not provisioned): old form vs new form not checked");
    } elseif ($diffRows) {
        ng(sprintf('%s: %d rows differ between the JSON and the typed columns (whole-table hash json %x / new %x)', $name, count($diffRows), $xJson, $xNew));
        foreach (array_slice($diffRows, 0, $show, true) as $id => $cols) {
            say("        id $id: " . implode(', ', $cols));
        }
    } else {
        ok(sprintf('%s: all %d rows, the JSON = the typed columns + value_original (whole-table hash %x = %x)', $name, $count, $xJson, $xNew));
    }

    // C. snapshot + logs → what the rows must be
    $snapFile = "$DIR/snap-$name.jsonl";
    if (!is_file($snapFile)) {
        warn("no snapshot $snapFile: rows vs logs not checked");
        continue;
    }
    $exp = [];
    $h = fopen($snapFile, 'r');
    while (($s = fgets($h)) !== false) {
        $e = json_decode($s, true);
        $exp[$e['id']] = ['exists' => true, 'del' => $e['del'], 'parent_id' => $e['parent_id'], 'snap' => $e['v'], 'touched' => false, 'unknown' => false, 'sent' => []];
    }
    fclose($h);
    $snapCount = count($exp);
    $snapTrash = count(array_filter($exp, function ($e) {
        return $e['del'];
    }));
    $c = ['insert' => 0, 'insert_unknown' => 0, 'update' => 0, 'update_refused' => 0, 'delete' => 0, 'force_delete' => 0, 'force_of_trash' => 0, 'unknown' => 0];
    foreach ($logs as $e) {
        if ($e['table'] !== $name || in_array($e['op'], ['read', 'list'], true)) {
            continue;
        }
        $id = $e['id'] ?? null;
        if (isUnknown($e)) {
            $c['unknown']++;
            if ($e['op'] === 'insert') {
                $c['insert_unknown']++;
            } elseif ($id !== null && isset($exp[$id])) {
                $exp[$id]['unknown'] = true;
            }
            continue;
        }
        if (!isOk($e)) {
            if ($e['op'] === 'update') {
                $c['update_refused']++;
            }
            continue; // 4xx: refused, nothing changes
        }
        switch ($e['op']) {
            case 'insert':
                $c['insert']++;
                if ($id === null) {
                    ng("$name: an insert answered 2xx without an id in its answer ({$e['t0']}): the loop could not read the new id");
                    $c['insert_unknown']++;
                    break;
                }
                $sent = $e['sent'];
                $parent = $sent['__parent_id'] ?? null;
                unset($sent['__parent_id']);
                $exp[$id] = ['exists' => true, 'del' => false, 'parent_id' => $parent, 'snap' => null, 'touched' => true, 'unknown' => false, 'sent' => [], 'inserted' => true];
                foreach ($t['cols'] as $n => $col) {
                    $exp[$id]['sent'][$n] = norm($sent[$n] ?? null);
                }
                break;
            case 'update':
                $c['update']++;
                if (!isset($exp[$id]) || !$exp[$id]['exists']) {
                    ng("$name id $id: an update answered 2xx for a row that is not there ({$e['t0']})");
                    break;
                }
                $exp[$id]['touched'] = true;
                foreach ($e['sent'] as $n => $v) {
                    $exp[$id]['sent'][$n] = $v === '*file*' ? '*file*' : norm($v);
                }
                break;
            case 'delete':
                $c['delete']++;
                if (isset($exp[$id])) {
                    $exp[$id]['del'] = true;
                    // the trash path saves the row again and Exment normalises its values (yes/no, numbers):
                    // a row the loop trashed is not "untouched" (a separate issue of the trash path)
                    $exp[$id]['trashed'] = true;
                }
                break;
            case 'force_delete':
                $c['force_delete']++;
                if (isset($exp[$id])) {
                    $c['force_of_trash'] += $exp[$id]['del'] ? 1 : 0;
                    $exp[$id]['exists'] = false;
                }
                break;
        }
    }
    say(sprintf('      snapshot %d rows (trash %d); loop: insert %d (+%d no answer), update %d (refused %d), delete %d, complete delete %d, no answer %d',
        $snapCount, $snapTrash, $c['insert'], $c['insert_unknown'], $c['update'], $c['update_refused'], $c['delete'], $c['force_delete'], $c['unknown']));

    // D. counts
    $wantCount = $snapCount + $c['insert'] - $c['force_delete'];
    if ($count === $wantCount) {
        ok("$name: rows $count = snapshot $snapCount + inserts {$c['insert']} - complete deletes {$c['force_delete']}");
    } elseif ($count > $wantCount && $count <= $wantCount + $c['insert_unknown']) {
        warn("$name: rows $count, expected $wantCount; the difference is within the inserts without an answer ({$c['insert_unknown']})");
    } else {
        ng("$name: rows $count, expected $wantCount (snapshot $snapCount + inserts {$c['insert']} - complete deletes {$c['force_delete']}; inserts without an answer {$c['insert_unknown']})");
    }

    // E. row by row: last write wins
    $miss = [];
    $back = [];
    $extra = [];
    $delWrong = [];
    $parentWrong = [];
    $untouchedChanged = [];
    $sentWrong = [];
    $otherChanged = [];
    foreach ($exp as $id => $e) {
        $f = $final[$id] ?? null;
        if (!$e['exists']) {
            if ($f !== null && !$e['unknown']) {
                $back[] = $id;
            }
            continue;
        }
        if ($f === null) {
            if (!$e['unknown']) {
                $miss[] = $id;
            }
            continue;
        }
        if ($e['unknown']) {
            continue;
        }
        if ($f['del'] !== $e['del']) {
            $delWrong[] = $id;
        }
        if (($e['parent_id'] ?? null) !== null && $f['parent_id'] !== $e['parent_id']) {
            $parentWrong[] = $id;
        }
        if (!$e['touched']) {
            if (!empty($e['trashed'])) {
                continue;
            }
            if ($f['v'] !== $e['snap'] && canon(ynRow(json_decode((string)$f['v'], true), $t['cols'])) !== canon(ynRow(json_decode((string)$e['snap'], true), $t['cols']))) {
                $untouchedChanged[] = $id;
            }
            continue;
        }
        $now = json_decode((string)$f['v'], true) ?: [];
        $before = isset($e['inserted']) ? [] : (json_decode((string)$e['snap'], true) ?: []);
        foreach ($t['cols'] as $n => $col) {
            $yn = $col['type'] === 'yesno' && !$col['multi'];
            $got = $yn ? ynLoose($now[$n] ?? null) : norm($now[$n] ?? null);
            if (array_key_exists($n, $e['sent'])) {
                $want = $yn && $e['sent'][$n] !== '*file*' ? ynLoose($e['sent'][$n]) : $e['sent'][$n];
                $good = $want === '*file*' ? is_string($got) && $got !== '' : $got === $want;
                if (!$good) {
                    $sentWrong[$id][] = $n;
                }
            } elseif (!isset($e['inserted']) && $got !== ($yn ? ynLoose($before[$n] ?? null) : norm($before[$n] ?? null))) {
                $otherChanged[$id][] = $n;
            }
        }
    }
    foreach ($final as $id => $f) {
        if (!isset($exp[$id])) {
            $extra[] = $id;
        }
    }
    $list = function (array $ids) use ($show) {
        $keys = array_keys($ids) === range(0, count($ids) - 1) ? $ids : array_map(function ($id, $cols) {
            return "$id(" . implode(',', $cols) . ')';
        }, array_keys($ids), $ids);
        return implode(' ', array_slice($keys, 0, $show)) . (count($ids) > $show ? ' ...' : '');
    };
    $miss ? ng("$name: rows that must be there are missing: " . count($miss) . ' — ' . $list($miss)) : ok("$name: no row is missing");
    $back ? ng("$name: completely deleted rows are back: " . count($back) . ' — ' . $list($back)) : ok("$name: no completely deleted row came back");
    if ($extra) {
        $msg = "$name: rows that neither the snapshot nor the log has: " . count($extra) . ' — ' . $list($extra);
        count($extra) <= $c['insert_unknown'] ? warn($msg . ' (inserts without an answer: ' . $c['insert_unknown'] . ')') : ng($msg);
    } else {
        ok("$name: no unknown row");
    }
    $delWrong ? ng("$name: trash state differs from the log: " . count($delWrong) . ' — ' . $list($delWrong)) : ok("$name: the trash is as the log says");
    $parentWrong ? ng("$name: parent_id differs: " . count($parentWrong) . ' — ' . $list($parentWrong)) : ok("$name: parent_id as expected");
    $untouchedChanged ? ng("$name: rows the loop never touched changed: " . count($untouchedChanged) . ' — ' . $list($untouchedChanged)) : ok("$name: the rows the loop never touched are as in the snapshot");
    $sentWrong ? ng("$name: the last value the loop wrote is not there: " . count($sentWrong) . ' — ' . $list($sentWrong)) : ok("$name: every written row has the last value the loop wrote");
    if ($otherChanged) {
        warn("$name: an update changed columns it did not send (Exment's own rules on save? look at a few): " . count($otherChanged) . ' — ' . $list($otherChanged));
    }
    $unknownRows = count(array_filter($exp, function ($e) {
        return $e['unknown'];
    }));
    if ($unknownRows) {
        warn("$name: $unknownRows rows had a request without an answer (http 0 / 5xx): their values were not checked");
    }
}

say('');
say("RESULT: NG $NG, WARN $WARN");
exit($NG > 0 ? 1 : 0);
