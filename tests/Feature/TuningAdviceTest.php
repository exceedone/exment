<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Middleware\TuningUsage;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Tuning\TuningAdvice;
use Exceedone\Exment\Services\Tuning\UsageMeter;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;

/**
 * The performance advice (ISS03041): the usage counted only while the feature is on, only the
 * route, the table, the view and the numbers, for this site; the page of the advice.
 */
class TuningAdviceTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /** @var array<mixed> the features before */
    protected $features;

    /** @var Carbon the "now" of the meter: today at 10:00, so the cache kept for KEEP_DAYS does not expire before the test reads it */
    protected $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->features = (array) System::features();
        $this->today = Carbon::today()->setTime(10, 0);
        UsageMeter::$now = $this->today->copy();
        UsageMeter::clear();
    }

    protected function tearDown(): void
    {
        UsageMeter::clear();
        UsageMeter::$now = null;
        System::features($this->features);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
        parent::tearDown();
    }

    protected function useFeature(bool $on): void
    {
        System::features(array_merge($this->features, [UsageMeter::FEATURE => ['enabled' => $on], Features::TUNING => ['enabled' => true]]));
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
    }

    /**
     * @param array<string, string> $parameters
     */
    protected function request(string $uri, string $pattern, array $parameters): Request
    {
        $request = Request::create($uri, 'GET');
        $route = new Route('GET', $pattern, []);
        $route->bind($request);
        foreach ($parameters as $name => $value) {
            $route->setParameter($name, $value);
        }
        $request->setRouteResolver(function () use ($route) {
            return $route;
        });
        return $request;
    }

    /**
     * Off, the meter reads the setting and nothing else: no query (the setting is read for the
     * request already), no listener of the queries, nothing kept.
     */
    public function testOffItDoesNothing(): void
    {
        $this->useFeature(false);
        Features::enabled(UsageMeter::FEATURE);
        $listeners = count(app('events')->getListeners(QueryExecuted::class));
        $queries = 0;
        \DB::listen(function () use (&$queries) {
            $queries++;
        });
        $listeners++;
        $request = $this->request('/data/information?view=0123456789abcdef0123', 'data/{tableKey}', ['tableKey' => 'information']);
        $response = (new TuningUsage())->handle($request, function () {
            return response('page');
        });
        $this->assertSame('page', $response->getContent());
        $this->assertSame(0, $queries, 'no query');
        $this->assertSame($listeners, count(app('events')->getListeners(QueryExecuted::class)), 'no listener added');
        $this->assertNull(\Cache::get(UsageMeter::dayKey($this->today)), 'nothing kept');
    }

    /**
     * On, it keeps the pattern of the route, the table and the view with the numbers: not the
     * query string, not the content. The key of the cache has the site in it.
     */
    public function testOnItKeepsTheRouteTheViewAndNumbersOnly(): void
    {
        $this->useFeature(true);
        $request = $this->request('/data/information?view=0123456789abcdef0123&query=secret-word', 'data/{tableKey}', ['tableKey' => 'information']);
        $next = function () {
            \DB::table('systems')->count();
            return response('page with secret-content');
        };
        (new TuningUsage())->handle($request, $next);
        (new TuningUsage())->handle($request, $next);

        $key = UsageMeter::dayKey($this->today);
        $this->assertStringContainsString(UsageMeter::site(), $key);
        $data = \Cache::get($key);
        $this->assertSame(["data/{tableKey}\tinformation\t0123456789abcdef0123"], array_keys($data));
        $row = $data["data/{tableKey}\tinformation\t0123456789abcdef0123"];
        $this->assertSame(2, $row['n']);
        $this->assertGreaterThanOrEqual(2, $row['q']);
        $kept = serialize($data);
        $this->assertStringNotContainsString('secret', $kept, 'no query string, no content');

        // another site (another APP_KEY): another key
        $site = UsageMeter::site();
        config(['app.key' => 'base64:' . base64_encode(str_repeat('x', 32))]);
        $this->assertNotSame($site, UsageMeter::site());
        $this->assertNull(\Cache::get(UsageMeter::dayKey($this->today)));
    }

    /**
     * A view that is not an id and a table that is not a name are not kept.
     */
    public function testOnlyIdsAreKept(): void
    {
        $request = $this->request('/data/x?view=<script>', 'data/{tableKey}', ['tableKey' => "a b'c"]);
        $this->assertSame("data/{tableKey}\t\t", UsageMeter::keyOf($request));
    }

    /**
     * The summary of the days kept: the most time in all first, the average, the 95th percent.
     */
    public function testTheSummary(): void
    {
        foreach ([80, 90, 120, 3000] as $ms) {
            UsageMeter::record("data/{tableKey}\tinformation\t", $ms, 10);
        }
        UsageMeter::$now = $this->today->copy()->subDay();
        UsageMeter::record("data/{tableKey}\tinformation\t", 110, 10);
        UsageMeter::record("dashboard\t\t", 50, 4);
        UsageMeter::record("slow\t\t", 9000, 50);
        // older than the days kept: not summed
        UsageMeter::$now = $this->today->copy()->subDays(36);
        UsageMeter::record("dashboard\t\t", 99999, 4);
        UsageMeter::$now = $this->today->copy();

        $summary = UsageMeter::summary();
        $this->assertSame(['slow', 'data/{tableKey}', 'dashboard'], array_column($summary, 'route'));
        $this->assertNull(array_shift($summary)['p95_ms'], 'over the last bucket (5 s)');
        $this->assertSame(5, $summary[0]['count']);
        $this->assertSame(680, $summary[0]['avg_ms']);
        $this->assertSame(10.0, floatval($summary[0]['avg_queries']));
        $this->assertSame(5000, $summary[0]['p95_ms'], 'the 95th percent: the bucket of 3 s (under 5 s)');
        $this->assertSame(100, $summary[1]['p95_ms']);
        $this->assertSame(1, $summary[1]['count']);
    }

    /**
     * Past MAX_KEYS a day, the others are counted together.
     */
    public function testTheOthersPastTheLimit(): void
    {
        for ($i = 0; $i < UsageMeter::MAX_KEYS + 3; $i++) {
            UsageMeter::record("page/$i\t\t", 10, 1);
        }
        $data = \Cache::get(UsageMeter::dayKey($this->today));
        $this->assertCount(UsageMeter::MAX_KEYS + 1, $data);
        $this->assertSame(3, $data[UsageMeter::OTHERS]['n']);
    }

    /**
     * The slow pages of the advice name the table.
     */
    public function testTheSlowPagesNameTheTable(): void
    {
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL);
        UsageMeter::record("data/{tableKey}\t{$table->table_name}\t", 400, 20);
        $pages = (new TuningAdvice())->slowPages();
        $this->assertSame(strval($table->table_view_name), $pages[0]['table_name']);
        $this->assertSame(1, $pages[0]['count']);
    }

    /**
     * The data not counted yet: the advice of the columns and the tables says so, not "none",
     * with a button that starts the job that counts it (back to the advice); counted, it is gone.
     */
    public function testTheDataNotCountedYet(): void
    {
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $ajax = ['X-Requested-With' => 'XMLHttpRequest'];
        $this->useFeature(true);
        $stats = System::tuning_data_stats();
        $launched = [];
        \Exceedone\Exment\Services\ScheduledJobs\ScheduledJobs::$launcher = function (string $line) use (&$launched) {
            $launched[] = $line;
        };
        \Exceedone\Exment\Services\ScheduledJobs\ScheduledJobs::$processAvailable = true;
        $this->freeCountLock();
        try {
            System::tuning_data_stats(null);
            System::clearCache();
            $page = $this->get(admin_urls('tuning', 'advice'), $ajax)->assertOk();
            $page->assertSee('id="tuning-advice-data-not-counted"', false)
                ->assertSee(exmtrans('tuning.advice.data_not_counted'))
                ->assertSee(exmtrans('tuning.advice.count_button'))
                ->assertSee('value="' . TuningAdvice::ACTION_COUNT . '"', false);
            $this->assertSame(2, substr_count(strval($page->getContent()), exmtrans('tuning.advice.data_not_counted_short')), 'the columns and the tables');

            // the button starts the job that counts (as php artisan exment:tuning-data), not "not found"
            $this->post(admin_urls('tuning', 'action'), ['action' => TuningAdvice::ACTION_COUNT], $ajax)->assertRedirect(admin_urls('tuning', 'advice'));
            $this->assertCount(1, $launched);
            $this->assertStringContainsString('exment:tuning-data', $launched[0]);
            $toastr = session('toastr');
            $this->assertNotNull($toastr);
            $this->assertSame(exmtrans('tuning.advice.count_started'), $toastr->first('message'));
            $this->assertStringNotContainsString(strval(exmtrans('scheduled_jobs.run_unavailable.not_found')), strval($toastr->first('message')));
            $this->freeCountLock();

            System::tuning_data_stats(['time' => time(), 'tables' => []]);
            System::clearCache();
            $this->get(admin_urls('tuning', 'advice'), $ajax)->assertOk()
                ->assertDontSee('id="tuning-advice-data-not-counted"', false)
                ->assertDontSee(exmtrans('tuning.advice.data_not_counted_short'));

            // off: the button is not there either
            $this->useFeature(false);
            $this->post(admin_urls('tuning', 'action'), ['action' => TuningAdvice::ACTION_COUNT])->assertStatus(404);
        } finally {
            \Exceedone\Exment\Services\ScheduledJobs\ScheduledJobs::$launcher = null;
            \Exceedone\Exment\Services\ScheduledJobs\ScheduledJobs::$processAvailable = null;
            $this->freeCountLock();
            System::tuning_data_stats($stats);
            System::clearCache();
        }
    }

    /**
     * The mutex of the job that counts is in the cache, not in the transaction of the test.
     */
    protected function freeCountLock(): void
    {
        $event = \Exceedone\Exment\Services\ScheduledJobs\ScheduledJobs::event(TuningAdvice::COUNT_JOB);
        if (isset($event)) {
            $event->mutex->forget($event);
        }
    }

    /**
     * The page: off, it is not there (also by its URL), and the tuning page has no link; on, it
     * shows the advice to a system administrator, and the tuning page links to it.
     */
    public function testThePage(): void
    {
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $ajax = ['X-Requested-With' => 'XMLHttpRequest'];
        $this->useFeature(false);
        $this->get(admin_urls('tuning', 'advice'), $ajax)->assertStatus(404);
        $this->get(admin_url('tuning'), $ajax)->assertOk()->assertDontSee('id="tuning-advice-link"', false);

        $this->useFeature(true);
        $this->get(admin_url('tuning'), $ajax)->assertOk()->assertSee('id="tuning-advice-link"', false);
        $page = $this->get(admin_urls('tuning', 'advice'), $ajax)->assertOk();
        $page->assertSee(exmtrans('tuning.advice.pages'))->assertSee('id="tuning-advice-indexes"', false);
    }
}
