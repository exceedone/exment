<?php

/**
 * hybrid storage conversion test: writes to iss64_main / iss64_child through the Exment API every second while the
 * conversion runs, and writes every request to a log (JSON lines) that check.php replays.
 *
 * Run from the root of the host application, in the php container (a second terminal, leave it running):
 *   php storage/iss64/loop.php --base=http://web/api --log=storage/iss64/loop-a.jsonl
 * Options:
 *   --base=URL       the API: http://web/api in the container (ADMIN_ROUTE_PREFIX empty), http://web/admin/api with "admin"
 *   --log=FILE       the log (appended; one line per request)
 *   --worker=N/M     with M loops at once: this one touches only the ids with id % M == N (default 0/1)
 *   --seconds=S      stop after S seconds (default: until storage/iss64/STOP exists or Ctrl+C)
 *   --no-delete      no deletes (for the measurements of item 6)
 * Stop: touch storage/iss64/STOP (every loop stops at the end of its tick), or Ctrl+C (the log is written line by line).
 *
 * One tick (about 1 second):
 *   2 updates of rows just ahead of the running backfill / verification (custom_table_storage_runs.checkpoint_id),
 *   2 updates of random rows, 1 update of a "hot" row (10 rows updated again and again),
 *   1 insert into iss64_main, 1 insert and 1 update in iss64_child,
 *   1 delete (to the trash) of a row without children, every 20th tick 1 complete delete (?force=1) of a row it trashed,
 *   every 15th tick a file into f_file, 2 reads (one row, a list of 20): their time only.
 * It reads the database only for the checkpoint (no writes outside the API).
 */

$base = getcwd();
require $base . '/vendor/autoload.php';
$app = require $base . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$opt = getopt('', ['base:', 'log:', 'worker::', 'seconds::', 'no-delete']);
$API = rtrim($opt['base'] ?? 'http://web/api', '/');
$LOG = $opt['log'] ?? ($base . '/storage/iss64/loop-' . date('Ymd-His') . '.jsonl');
[$W, $M] = array_map('intval', explode('/', $opt['worker'] ?? '0/1') + [0, 1]);
$SECONDS = isset($opt['seconds']) ? intval($opt['seconds']) : 0;
$NO_DELETE = isset($opt['no-delete']);
$DIR = $base . '/storage/iss64';
$STOP = $DIR . '/STOP';

$info = json_decode((string)@file_get_contents($DIR . '/setup.json'), true);
if (!is_array($info)) {
    fwrite(STDERR, "storage/iss64/setup.json not found: run setup.php first\n");
    exit(1);
}
$KEY = trim((string)@file_get_contents($DIR . '/api_key.txt'));
if ($KEY === '') {
    fwrite(STDERR, "storage/iss64/api_key.txt is empty\n");
    exit(1);
}
@unlink($STOP);

$main = $info['tables']['iss64_main'];
$childT = $info['tables']['iss64_child'];
$parentMax = (int)$info['parent_max_id'];
$refIds = $info['ref_ids'];
$userIds = $info['user_ids'];

$mine = function (int $id) use ($W, $M) {
    return $id % $M === $W;
};
$rand = function (int $lo, int $hi) use ($mine) {
    for ($i = 0; $i < 50; $i++) {
        $id = mt_rand($lo, $hi);
        if ($mine($id)) {
            return $id;
        }
    }
    return null;
};
mt_srand(crc32($LOG) ^ getmypid());

$log = fopen($LOG, 'a');
$seq = 0;
$stats = ['n' => 0, 'err' => 0, 'ms' => []];

/** A time with milliseconds, as the checker reads it: 2026-12-10 12:34:56.789 */
function ts(float $t): string
{
    return date('Y-m-d H:i:s', (int)$t) . sprintf('.%03d', (int)(($t - floor($t)) * 1000));
}

/** One request; returns [http status (0 = no answer), body, ms]. */
function call(string $method, string $url, ?array $body, string $key): array
{
    $ch = curl_init($url);
    $headers = ['Authorization: Bearer ' . $key, 'Accept: application/json'];
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 120,
        CURLOPT_CONNECTTIMEOUT => 10,
    ]);
    $t = microtime(true);
    $res = curl_exec($ch);
    $ms = (int)round((microtime(true) - $t) * 1000);
    $code = $res === false ? 0 : (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = $res === false ? curl_error($ch) : null;
    curl_close($ch);
    return [$code, $res === false ? $err : $res, $ms];
}

$write = function (array $entry) use ($log, &$seq, &$stats, $W, $M) {
    $entry = ['seq' => ++$seq, 'worker' => "$W/$M"] + $entry;
    fwrite($log, json_encode($entry, JSON_UNESCAPED_UNICODE) . "\n");
    fflush($log);
    $stats['n']++;
    $stats['ms'][] = $entry['ms'];
    if (!($entry['http'] >= 200 && $entry['http'] < 300)) {
        $stats['err']++;
    }
};

$req = function (string $op, string $table, ?int $id, string $method, string $url, ?array $body, ?array $sent = null) use ($KEY, $write) {
    $t0 = microtime(true);
    [$code, $res, $ms] = call($method, $url, $body, $KEY);
    $entry = [
        't0' => ts($t0),
        't1' => ts(microtime(true)),
        'ms' => $ms, 'op' => $op, 'table' => $table, 'id' => $id, 'http' => $code,
    ];
    if ($sent !== null) {
        $entry['sent'] = $sent;
    }
    $decoded = is_string($res) ? json_decode($res, true) : null;
    if ($op === 'insert' && $code >= 200 && $code < 300 && is_array($decoded)) {
        $entry['id'] = isset($decoded['id']) ? (int)$decoded['id'] : null;
    }
    if (!($code >= 200 && $code < 300)) {
        $entry['err'] = mb_substr(is_string($res) ? $res : '', 0, 300);
    }
    $write($entry);
    return [$code, $entry['id']];
};

$mainValue = function (bool $full) use ($refIds, $userIds) {
    $all = [
        't_text' => 'loop-' . bin2hex(random_bytes(4)),
        't_area' => "loop\n" . mt_rand(),
        'n_int' => strval(mt_rand(-100000, 100000)),
        'n_dec' => rtrim(rtrim(sprintf('%.2f', mt_rand(-100000, 100000) / 100), '0'), '.'),
        'd_date' => sprintf('2027-%02d-%02d', mt_rand(1, 12), mt_rand(1, 28)),
        'd_dt' => sprintf('2027-%02d-%02d %02d:%02d:00', mt_rand(1, 12), mt_rand(1, 28), mt_rand(0, 23), mt_rand(0, 59)),
        's_sel' => ['A', 'B', 'C', 'D'][mt_rand(0, 3)],
        's_multi' => array_values(array_filter(['A', 'B', 'C', 'D'], function () {
            return mt_rand(0, 1) === 1;
        })),
        'yn' => strval(mt_rand(0, 1)),
        'u_user' => strval($userIds[mt_rand(0, count($userIds) - 1)]),
        'r_ref' => strval($refIds[mt_rand(0, count($refIds) - 1)]),
    ];
    if ($all['n_dec'] === '-0' || $all['n_dec'] === '') {
        $all['n_dec'] = '0';
    }
    if ($full) {
        return $all;
    }
    // a part: 1 to 4 columns, sometimes emptied
    $keys = array_keys($all);
    shuffle($keys);
    $part = [];
    foreach (array_slice($keys, 0, mt_rand(1, 4)) as $k) {
        $part[$k] = mt_rand(0, 9) === 0 && $k !== 's_multi' ? null : $all[$k];
    }
    return $part;
};

$checkpoint = function () use ($main) {
    $run = DB::table('custom_table_storage_runs')->where('custom_table_id', $main['id'])->where('status', 'running')->orderByDesc('id')->first();
    return $run ? (int)$run->checkpoint_id : null;
};

$hot = [];
foreach (DB::table($main['db'])->whereNull('deleted_at')->where('id', '>', $parentMax)->orderByDesc('id')->limit(200)->pluck('id') as $id) {
    if (count($hot) < 10 && $mine((int)$id)) {
        $hot[] = (int)$id;
    }
}
$myTrash = [];
$myInserts = [];
$deleted = [];
$started = time();
$lastReport = time();
$tick = 0;

echo "loop $W/$M → $API, log $LOG (stop: touch storage/iss64/STOP)\n";
while (true) {
    $tick++;
    $tickStart = microtime(true);
    $maxId = max((int)$main['max_id'], $myInserts ? max($myInserts) : 0);

    // updates just ahead of the running conversion
    $cp = $checkpoint();
    if ($cp !== null) {
        for ($i = 0; $i < 2; $i++) {
            $id = $rand($cp + 1, $cp + 1000);
            if ($id !== null && !isset($deleted[$id])) {
                $v = $mainValue(mt_rand(0, 1) === 1);
                $req('update', 'iss64_main', $id, 'PUT', "$API/data/iss64_main/$id", ['value' => $v], $v);
            }
        }
    }
    // random and hot updates
    for ($i = 0; $i < 2; $i++) {
        $id = $rand((int)$main['min_id'], $maxId);
        if ($id !== null && !isset($deleted[$id])) {
            $v = $mainValue(mt_rand(0, 2) === 0);
            $req('update', 'iss64_main', $id, 'PUT', "$API/data/iss64_main/$id", ['value' => $v], $v);
        }
    }
    if ($hot) {
        $id = $hot[mt_rand(0, count($hot) - 1)];
        $v = $mainValue(false);
        $req('update', 'iss64_main', $id, 'PUT', "$API/data/iss64_main/$id", ['value' => $v], $v);
    }
    // a file
    if ($tick % 15 === 0) {
        $id = $rand($parentMax + 1, $maxId);
        if ($id !== null && !isset($deleted[$id])) {
            $name = "loop$tick.txt";
            $req('update', 'iss64_main', $id, 'PUT', "$API/data/iss64_main/$id",
                ['value' => ['f_file' => ['name' => $name, 'base64' => base64_encode("loop file $tick\n")]]], ['f_file' => '*file*']);
        }
    }
    // insert
    $v = $mainValue(true);
    [$code, $newId] = $req('insert', 'iss64_main', null, 'POST', "$API/data/iss64_main", ['value' => $v], $v);
    if ($newId) {
        $myInserts[] = $newId;
    }
    // child: insert under a parent that is never deleted, update one
    $pid = mt_rand((int)$main['min_id'], $parentMax);
    $cv = ['c_text' => 'loopc-' . bin2hex(random_bytes(3)), 'c_int' => strval(mt_rand(0, 1000)), 'c_date' => sprintf('2027-%02d-%02d', mt_rand(1, 12), mt_rand(1, 28))];
    $req('insert', 'iss64_child', null, 'POST', "$API/data/iss64_child", ['parent_type' => 'iss64_main', 'parent_id' => $pid, 'value' => $cv], $cv + ['__parent_id' => $pid]);
    $cid = $rand((int)$childT['min_id'], (int)$childT['max_id']);
    if ($cid !== null) {
        $cv = ['c_int' => strval(mt_rand(0, 1000))];
        $req('update', 'iss64_child', $cid, 'PUT', "$API/data/iss64_child/$cid", ['value' => $cv], $cv);
    }
    // delete: to the trash, a row without children (ids above the parents), not a hot row
    if (!$NO_DELETE) {
        $id = $rand($parentMax + 1, $maxId);
        if ($id !== null && !isset($deleted[$id]) && !in_array($id, $hot, true)) {
            [$code] = $req('delete', 'iss64_main', $id, 'DELETE', "$API/data/iss64_main/$id", null);
            $deleted[$id] = true;
            if ($code >= 200 && $code < 300) {
                $myTrash[] = $id;
            }
        }
        if ($tick % 20 === 0 && $myTrash) {
            $id = array_shift($myTrash);
            $req('force_delete', 'iss64_main', $id, 'DELETE', "$API/data/iss64_main/$id?force=1", null);
        }
    }
    // reads (time only)
    $id = mt_rand((int)$main['min_id'], $maxId);
    $req('read', 'iss64_main', $id, 'GET', "$API/data/iss64_main/$id", null);
    $req('list', 'iss64_main', null, 'GET', "$API/data/iss64_main?count=20&page=" . mt_rand(1, 100), null);

    if (time() - $lastReport >= 10) {
        sort($stats['ms']);
        $n = count($stats['ms']);
        $p95 = $n ? $stats['ms'][(int)floor(($n - 1) * 0.95)] : 0;
        $max = $n ? $stats['ms'][$n - 1] : 0;
        echo date('H:i:s') . " requests {$stats['n']}, not 2xx {$stats['err']}, last 10 s: p95 {$p95} ms, max {$max} ms, checkpoint " . ($cp ?? '-') . "\n";
        $stats['ms'] = [];
        $lastReport = time();
    }
    if (file_exists($STOP) || ($SECONDS > 0 && time() - $started >= $SECONDS)) {
        break;
    }
    $rest = 1.0 - (microtime(true) - $tickStart);
    if ($rest > 0) {
        usleep((int)($rest * 1000000));
    }
}
fclose($log);
echo "stopped: {$stats['n']} requests, not 2xx {$stats['err']} (log $LOG)\n";
