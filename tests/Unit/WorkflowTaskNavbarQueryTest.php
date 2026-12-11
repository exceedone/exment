<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Services\Workflow\WorkflowTaskService;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Exceedone\Exment\Tests\TestTrait;
use Illuminate\Support\Facades\DB;

/**
 * The navbar of the workflow tasks (webapi/workflowTaskPage) reads its COUNT and its newest rows
 * without a DISTINCT over the whole table (ISS03038). The work-user query the table is joined to
 * has one row per record already (a UNION of SELECT DISTINCT id), so the DISTINCT on top only made
 * the database sort every pending record of the table again: ~0.2 s for the COUNT and ~0.3 s for
 * the rows on a table of 100,000 records. The numbers and the rows are the same.
 *
 * REQUIRES the Exment test dataset (php artisan exment:inittest); skipped without workflow tasks.
 */
class WorkflowTaskNavbarQueryTest extends UnitTestBase
{
    use TestTrait;
    use DatabaseTransactions;

    protected function init(): void
    {
        if (!\Schema::hasTable('workflow_task_reads')) {
            $this->markTestSkipped('table workflow_task_reads is missing');
        }
        $login_user = LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_USER1);
        if (!isset($login_user)) {
            $this->markTestSkipped('run "php artisan exment:inittest" first');
        }
        $this->initAllTest();
        $this->be($login_user);
    }

    /**
     * @return array{0: mixed, 1: string[]} the result and the statements that read the work-user query
     */
    protected function workUserQueries(\Closure $call): array
    {
        $sqls = [];
        DB::listen(function ($query) use (&$sqls) {
            $sql = strtolower(str_replace(['`', '"', '[', ']'], '', $query->sql));
            if (str_contains($sql, 'workflow_values_wf')) {
                $sqls[] = $sql;
            }
        });
        try {
            return [$call(), $sqls];
        } finally {
            app('events')->forget(\Illuminate\Database\Events\QueryExecuted::class);
        }
    }

    public function testTheNavbarReadsWithoutDistinctOverTheTable(): void
    {
        $this->init();

        $tasks = (new WorkflowTaskService())->getTasks();
        if ($tasks->isEmpty()) {
            $this->markTestSkipped('no un-actioned workflow task for this user in the test dataset');
        }

        $service = new WorkflowTaskService();
        [$count, $countSqls] = $this->workUserQueries(fn () => $service->countAll());
        [$top, $topSqls] = $this->workUserQueries(fn () => $service->topPending());

        // the same numbers and rows as the list screen, which keeps its DISTINCT (getTasks())
        $this->assertSame($tasks->count(), $count, 'the count of the navbar and the list agree');
        $this->assertCount(min(WorkflowTaskService::NAVBAR_ITEM_COUNT, $tasks->count()), $top);
        $keys = $tasks->pluck('task_key')->all();
        $topKeys = $top->pluck('task_key')->all();
        $this->assertSame(count($topKeys), count(array_unique($topKeys)), 'no record twice');
        foreach ($topKeys as $key) {
            $this->assertContains($key, $keys);
        }
        // the newest first, as the list sorted by 更新日時
        $newest = $tasks->pluck('updated_at')->map(fn ($v) => strval($v))->all();
        rsort($newest);
        $this->assertSame(array_slice($newest, 0, count($topKeys)), $top->pluck('updated_at')->map(fn ($v) => strval($v))->sort()->reverse()->values()->all());

        // the shape: no DISTINCT on the statement itself (the work-user query inside keeps its own)
        $this->assertNotEmpty($countSqls);
        foreach ($countSqls as $sql) {
            $this->assertDoesNotMatchRegularExpression('/^select\s+count\(\s*distinct/', $sql, $sql);
        }
        $this->assertNotEmpty($topSqls);
        foreach ($topSqls as $sql) {
            $this->assertDoesNotMatchRegularExpression('/^select\s+distinct/', $sql, $sql);
        }
    }
}
