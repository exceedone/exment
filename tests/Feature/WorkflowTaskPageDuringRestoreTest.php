<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\BackupRestore\BackupRuns;
use Exceedone\Exment\Services\Workflow\WorkflowTaskService;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * The workflow tasks of the navbar while a restore goes on (ISS02986): a browser left open polls
 * them on a timer while the restore drops the tables and makes them again. It answered 500 and
 * wrote errors in the log; it answers an empty badge now (200), and nothing is cached for later.
 *
 * A table is renamed away and back (that commits in MySQL): no DatabaseTransactions; tearDown
 * puts it back in any case.
 */
class WorkflowTaskPageDuringRestoreTest extends FeatureTestBase
{
    protected const AWAY = 'zz_iss2986_workflow_values';

    /** @var string|null the status file of the restore this test writes */
    protected $statusFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->putBack();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $this->forgetTheCache();
    }

    /** @var bool whether the test dropped view_workflow_start (made again in tearDown) */
    protected $viewDropped = false;

    protected function tearDown(): void
    {
        $this->putBack();
        if ($this->viewDropped) {
            $this->makeTheViewAgain();
        }
        if (isset($this->statusFile)) {
            @unlink($this->statusFile);
        }
        $this->forgetTheCache();
        parent::tearDown();
    }

    protected function putBack(): void
    {
        if (Schema::hasTable(static::AWAY) && !Schema::hasTable('workflow_values')) {
            Schema::rename(static::AWAY, 'workflow_values');
        }
    }

    protected function forgetTheCache(): void
    {
        System::clearRequestSession();
        $key = WorkflowTaskService::navbarCacheKey();
        if (isset($key)) {
            Cache::forget($key);
        }
    }

    /**
     * @return \Illuminate\Testing\TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    protected function poll(): \Illuminate\Testing\TestResponse
    {
        System::clearRequestSession();
        return $this->get(admin_url('webapi/workflowTaskPage'), ['X-Requested-With' => 'XMLHttpRequest']);
    }

    public function testATableMissingAnswersAnEmptyBadge(): void
    {
        // the admin has tasks in the test data
        $this->assertGreaterThanOrEqual(1, intval($this->poll()->assertOk()->json('count')));
        $this->forgetTheCache();

        Schema::rename('workflow_values', static::AWAY);
        $this->assertTrue(WorkflowTaskService::tablesMissing());
        $log = Log::spy();
        $this->poll()->assertOk()->assertJson(['count' => 0, 'items' => []]);
        $log->shouldNotHaveReceived('error');
        $log->shouldNotHaveReceived('critical');

        // nothing was cached: back, the tasks are there again at once
        Schema::rename(static::AWAY, 'workflow_values');
        $this->assertFalse(WorkflowTaskService::tablesMissing());
        $this->assertGreaterThanOrEqual(1, intval($this->poll()->assertOk()->json('count')));
    }

    public function testTheViewMissingAnswersAnEmptyBadge(): void
    {
        // what A15 saw: "Table '...view_workflow_start' doesn't exist" on the COUNT of the badge
        $this->assertGreaterThanOrEqual(1, intval($this->poll()->assertOk()->json('count')));
        $this->forgetTheCache();

        $this->viewDropped = true;
        \DB::statement('DROP VIEW IF EXISTS ' . SystemTableName::VIEW_WORKFLOW_START);
        $this->assertTrue(WorkflowTaskService::tablesMissing());
        $log = Log::spy();
        $this->poll()->assertOk()->assertJson(['count' => 0, 'items' => []]);
        $log->shouldNotHaveReceived('error');

        $this->makeTheViewAgain();
        $this->assertFalse(WorkflowTaskService::tablesMissing());
        $this->assertGreaterThanOrEqual(1, intval($this->poll()->assertOk()->json('count')));
    }

    protected function makeTheViewAgain(): void
    {
        \ExmentDB::createView(SystemTableName::VIEW_WORKFLOW_START, \Exceedone\Exment\Database\View\WorkflowStartView::createWorkflowStartView());
        $this->viewDropped = false;
    }

    public function testWhileARestoreGoesOnTheBadgeIsEmpty(): void
    {
        $uuid = (string)\Illuminate\Support\Str::uuid();
        BackupRuns::ensureLogDirectory();
        $this->statusFile = BackupRuns::statusPath($uuid);
        file_put_contents($this->statusFile, strval(json_encode(['uuid' => $uuid, 'kind' => 'restore', 'active' => true, 'progress' => 40])));
        $this->assertNotNull(BackupRuns::restoringStatus());

        $log = Log::spy();
        $this->poll()->assertOk()->assertJson(['count' => 0, 'items' => []]);
        $log->shouldNotHaveReceived('error');

        // over: the tasks again
        @unlink($this->statusFile);
        $this->statusFile = null;
        $this->assertGreaterThanOrEqual(1, intval($this->poll()->assertOk()->json('count')));
    }
}
