<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\LogManagement\LogCatalog;
use Exceedone\Exment\Services\TemplateImportExport\TemplateImporter;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;

/**
 * The system performance log (ISS00155) is one of the logs of the log management: its days kept,
 * and the old rows deleted each night with the other logs. Empty or 0 keeps them all (as before).
 */
class PerformanceLogRetentionTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        if (is_null(LogCatalog::performanceLogTable())) {
            (new TemplateImporter())->importSystemLogsTemplate();
        }
        System::log_retention_performance_log(null);
        System::clearCache();
    }

    protected function tearDown(): void
    {
        System::log_retention_performance_log(null);
        System::clearCache();
        parent::tearDown();
    }

    /**
     * @return array{0: int, 1: int} the ids of an old row and of a new one
     */
    protected function rows(string $table): array
    {
        $old = DB::table($table)->insertGetId(['suuid' => substr(md5(uniqid('', true)), 0, 20), 'value' => '{}', 'created_at' => Carbon::now()->subDays(40), 'updated_at' => Carbon::now()->subDays(40)]);
        $new = DB::table($table)->insertGetId(['suuid' => substr(md5(uniqid('', true)), 0, 20), 'value' => '{}', 'created_at' => Carbon::now()->subDays(2), 'updated_at' => Carbon::now()->subDays(2)]);
        return [$old, $new];
    }

    public function testKeptAsBeforeUnlessItsDaysAreSet(): void
    {
        $table = LogCatalog::performanceLogTable();
        $this->assertNotNull($table);
        [$old, $new] = $this->rows(strval($table));

        // nothing set: kept
        $types = LogCatalog::types();
        $this->assertArrayHasKey('performance_log', $types);
        $this->assertNull($types['performance_log']['retention_days']);
        $this->assertArrayNotHasKey('performance_log', LogCatalog::prune());
        $this->assertTrue(DB::table(strval($table))->where('id', $old)->exists());

        // 0: kept too
        System::log_retention_performance_log(0);
        System::clearCache();
        $this->assertNull(LogCatalog::types()['performance_log']['retention_days']);

        // 30 days: the old row goes, the new one stays
        System::log_retention_performance_log(30);
        System::clearCache();
        $this->assertSame(30, LogCatalog::types()['performance_log']['retention_days']);
        $deleted = LogCatalog::prune();
        $this->assertSame(1, $deleted['performance_log'] ?? null);
        $this->assertFalse(DB::table(strval($table))->where('id', $old)->exists());
        $this->assertTrue(DB::table(strval($table))->where('id', $new)->exists());
    }

    public function testThePageOfTheLogManagement(): void
    {
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $html = strval($this->get(admin_url('log_management'))->assertOk()->getContent());
        $this->assertStringContainsString('name="log_retention_performance_log"', $html);

        $this->post(admin_urls('log_management', 'setting'), ['log_retention_performance_log' => '60', 'operation_log_scope' => \Exceedone\Exment\Services\LogManagement\LogSettings::operationLogScope()]);
        System::clearCache();
        $this->assertSame(60, intval(System::log_retention_performance_log()));
        $this->post(admin_urls('log_management', 'setting'), ['log_retention_performance_log' => '', 'operation_log_scope' => \Exceedone\Exment\Services\LogManagement\LogSettings::operationLogScope()]);
        System::clearCache();
        $this->assertNull(System::log_retention_performance_log());
    }
}
