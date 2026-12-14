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
}
