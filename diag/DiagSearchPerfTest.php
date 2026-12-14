<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Exceedone\Exment\Tests\TestTrait;

class DiagSearchPerfTest extends FeatureTestBase
{
    use TestTrait;
    use DatabaseTransactions;

    /** @var array<int, array{0: string, 1: float}> */
    private $queries = [];
    /** @var bool */
    private $listening = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
    }

    private function measure(string $label, string $url): void
    {
        $queries = &$this->queries;
        if (!$this->listening) {
            $this->listening = true;
            \DB::listen(function ($q) {
                $this->queries[] = [$q->sql, $q->time];
            });
        }
        $times = [];
        $counts = [];
        for ($i = 0; $i < 6; $i++) {
            $before = count($queries);
            $start = microtime(true);
            $response = $this->get($url);
            $times[] = round((microtime(true) - $start) * 1000, 1);
            $counts[] = count($queries) - $before;
            if ($i === 0) {
                $first = array_slice($queries, $before);
            }
            $status = $response->getStatusCode();
        }
        $out = "\n==== $label $url status=$status\n";
        $out .= "times(ms): " . implode(', ', $times) . "\n";
        $out .= "queries: " . implode(', ', $counts) . "\n";
        $grouped = [];
        foreach ($first as [$sql, $t]) {
            $norm = preg_replace('/\s+/', ' ', $sql);
            $grouped[$norm] = ($grouped[$norm] ?? 0) + 1;
        }
        arsort($grouped);
        foreach ($grouped as $sql => $n) {
            $out .= sprintf("  %3d x %s\n", $n, mb_substr($sql, 0, 400));
        }
        $last = array_slice($queries, -$counts[5]);
        $out .= "-- last run queries in order:\n";
        foreach ($last as [$sql, $t]) {
            $out .= "  " . mb_substr(preg_replace('/\s+/', ' ', $sql), 0, 300) . " [$t ms]\n";
        }
        fwrite(STDERR, $out);
        @file_put_contents(storage_path('logs/diag-search.log'), $out, FILE_APPEND);
    }

    public function testDiag(): void
    {
        $tableNames = CustomTable::all()->pluck('table_name')->implode(',');
        foreach (['admin' => TestDefine::TESTDATA_USER_LOGINID_ADMIN, 'user1' => TestDefine::TESTDATA_USER_LOGINID_USER1] as $who => $id) {
            $this->be(LoginUser::find($id));
            $this->measure("$who page", admin_url('search') . '?query=test');
            $this->measure("$who page-pjax", admin_url('search') . '?query=test&_pjax=%23pjax-container');
            $this->measure("$who header", admin_url('search/header') . '?query=test');
            $this->measure("$who lists", admin_url('search/lists') . '?query=test&table_names=' . $tableNames);
            $this->measure("$who dashboard", admin_url(''));
        }
        $this->assertTrue(true);
    }

    public function testProfile(): void
    {
        if (!class_exists(\ExcimerProfiler::class)) {
            fwrite(STDERR, "no excimer\n");
            $this->assertTrue(true);
            return;
        }
        $tableNames = CustomTable::all()->pluck('table_name')->implode(',');
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $urls = [
            'page' => admin_url('search') . '?query=test',
            'header' => admin_url('search/header') . '?query=test',
            'lists' => admin_url('search/lists') . '?query=test&table_names=' . $tableNames,
            'dashboard' => admin_url(''),
        ];
        foreach ($urls as $label => $url) {
            $this->get($url);
            $this->get($url);
            $prof = new \ExcimerProfiler();
            $prof->setPeriod(0.0002);
            $prof->setEventType(EXCIMER_CPU);
            $prof->start();
            $start = microtime(true);
            for ($i = 0; $i < 20; $i++) {
                $this->get($url);
            }
            $elapsed = (microtime(true) - $start) * 1000 / 20;
            $prof->stop();
            $log = $prof->flush();
            $self = [];
            $incl = [];
            $total = 0;
            foreach ($log as $entry) {
                $n = $entry->getEventCount();
                $total += $n;
                $trace = $entry->getTrace();
                $seen = [];
                foreach ($trace as $i => $frame) {
                    $name = (isset($frame['class']) ? $frame['class'] . '::' : '') . ($frame['function'] ?? basename($frame['file'] ?? '?'));
                    if (isset($frame['closure_line'])) {
                        $name = '{closure}' . basename($frame['file'] ?? '') . ':' . $frame['closure_line'];
                    }
                    if ($i === 0) {
                        $self[$name] = ($self[$name] ?? 0) + $n;
                    }
                    if (!isset($seen[$name])) {
                        $seen[$name] = true;
                        $incl[$name] = ($incl[$name] ?? 0) + $n;
                    }
                }
            }
            arsort($self);
            arsort($incl);
            $out = "\n#### PROFILE $label avg " . round($elapsed, 1) . " ms, samples $total\n-- self\n";
            foreach (array_slice($self, 0, 40, true) as $k => $v) {
                $out .= sprintf("  %5.1f%% %s\n", $v * 100 / max(1, $total), $k);
            }
            $out .= "-- inclusive (Exceedone / ExmentAdminCore / Illuminate)\n";
            $c = 0;
            foreach ($incl as $k => $v) {
                if (!preg_match('/Exceedone|ExmentAdminCore|Illuminate\\\\View|closure/', $k)) {
                    continue;
                }
                $out .= sprintf("  %5.1f%% %s\n", $v * 100 / max(1, $total), $k);
                if (++$c >= 120) {
                    break;
                }
            }
            @file_put_contents(storage_path('logs/diag-search.log'), $out, FILE_APPEND);
        }
        $this->assertTrue(true);
    }
}
