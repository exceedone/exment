<?php
/**
 * ISS00064: the report of bench_all.sh / bench_run.sh. Reads bench-<way>-<size>.jsonl and writes
 * a Markdown table per size: per page, the median ms of the warm runs (run 2 and later; run 1 is
 * cold, after cache:clear) of each way, the SQL count, and each way against A (JSON, no index).
 * Also the times of the seed and the conversion and the size of the table (bench-*.steps.txt).
 *
 *   php bench_report.php bench-*.jsonl > bench-report.md
 *
 * Plain PHP: no Laravel needed (it can run on any machine with the files).
 */

$files = array_slice($argv, 1);
if (count($files) === 0) {
    fwrite(STDERR, "usage: php bench_report.php bench-*.jsonl\n");
    exit(1);
}

$median = function (array $v): ?float {
    if (count($v) === 0) {
        return null;
    }
    sort($v);
    $n = count($v);
    return $n % 2 ? $v[intdiv($n, 2)] : ($v[$n / 2 - 1] + $v[$n / 2]) / 2;
};

// $data[size][page][way] = ['ms' => [...], 'cold' => float, 'sql' => int, 'bad' => int]
$data = [];
$steps = [];
foreach ($files as $file) {
    if (!preg_match('/bench-([A-D])-([0-9a-z]+)\.jsonl$/', $file, $m)) {
        continue;
    }
    [, $way, $size] = $m;
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $j = json_decode($line, true);
        if (!is_array($j) || !is_array($j['r'] ?? null)) {
            $data[$size][$j['name'] ?? '?'][$way]['bad'] = ($data[$size][$j['name'] ?? '?'][$way]['bad'] ?? 0) + 1;
            continue;
        }
        $page = $j['name'];
        $cell = &$data[$size][$page][$way];
        $cell['bad'] = ($cell['bad'] ?? 0) + (($j['r']['status'] ?? 0) >= 400 ? 1 : 0);
        if ((int)$j['run'] === 1) {
            $cell['cold'] = (float)$j['r']['ms'];
        } else {
            $cell['ms'][] = (float)$j['r']['ms'];
        }
        $cell['sql'] = (int)($j['r']['sql'] ?? 0);
        unset($cell);
    }
    $stepFile = preg_replace('/\.jsonl$/', '.steps.txt', $file);
    if (is_file($stepFile)) {
        $s = file_get_contents($stepFile);
        $steps[$size][$way] = [
            'seed' => preg_match('/^seed: (\d+) s/m', $s, $x) ? $x[1] . ' s' : '-',
            'convert' => preg_match('/^convert: (\d+) s/m', $s, $x) ? $x[1] . ' s' : '-',
            'mb' => preg_match('/^table_mb: (.+)$/m', $s, $x) ? $x[1] : '-',
        ];
    }
}

$ways = ['A' => 'A JSON', 'B' => 'B JSON+index', 'C' => 'C plain', 'D' => 'D plain+index'];
$out = "# ISS00064: JSON or plain columns, with or without indexes\n\n";
$out .= "Median ms of the warm runs (run 1, cold, in brackets); x = against A. Lower is better. ! = an error status.\n";
foreach ($data as $size => $pages) {
    $present = array_values(array_filter(array_keys($ways), fn ($w) => array_reduce($pages, fn ($c, $p) => $c || isset($p[$w]), false)));
    $out .= "\n## $size rows\n\n";
    if (isset($steps[$size])) {
        $out .= "| | " . implode(' | ', array_map(fn ($w) => $ways[$w], $present)) . " |\n|---|" . str_repeat('---|', count($present)) . "\n";
        foreach (['seed' => 'seed', 'convert' => 'conversion', 'mb' => 'table size (MB)'] as $k => $label) {
            $out .= "| $label | " . implode(' | ', array_map(fn ($w) => $steps[$size][$w][$k] ?? '-', $present)) . " |\n";
        }
        $out .= "\n";
    }
    $out .= "| page | " . implode(' | ', array_map(fn ($w) => $ways[$w], $present)) . " | SQL (A / D) |\n|---|" . str_repeat('---:|', count($present)) . "---|\n";
    foreach ($pages as $page => $byWay) {
        $base = isset($byWay['A']['ms']) ? $median($byWay['A']['ms']) : null;
        $cells = [];
        foreach ($present as $w) {
            $c = $byWay[$w] ?? null;
            $med = $c && isset($c['ms']) ? $median($c['ms']) : null;
            if ($med === null) {
                $cells[] = '-';
                continue;
            }
            $txt = sprintf('%.0f (%.0f)', $med, $c['cold'] ?? 0);
            if ($w !== 'A' && $base) {
                $txt .= sprintf(' x%.2f', $med / $base);
            }
            if (($c['bad'] ?? 0) > 0) {
                $txt .= ' !';
            }
            $cells[] = $txt;
        }
        $sql = ($byWay['A']['sql'] ?? '-') . ' / ' . ($byWay['D']['sql'] ?? '-');
        $out .= "| $page | " . implode(' | ', $cells) . " | $sql |\n";
    }
}
echo $out;
