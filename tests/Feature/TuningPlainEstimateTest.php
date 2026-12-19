<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\SystemRequire\Tuning\DataStats;
use Exceedone\Exment\Services\SystemRequire\Tuning\SearchIndexTuning;
use Exceedone\Exment\Services\SystemRequire\Tuning\ViewUsage;
use Exceedone\Exment\Services\Tuning\PlainColumnEstimate;
use Exceedone\Exment\Services\Tuning\TuningAdvice;
use Exceedone\Exment\Services\Tuning\UsageMeter;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Artisan;

/**
 * The estimates of the advice "data in regular columns" (ISS03088): made by the job that counts
 * the data, kept with its counts, read by the advice page, the table settings page (a hint) and
 * exment:tuning --advice --json. The other pages read nothing of them.
 */
class TuningPlainEstimateTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /** @var array<mixed> the features before */
    protected $features;

    /** @var mixed the counted data before */
    protected $stats;

    protected function setUp(): void
    {
        parent::setUp();
        // EXMENT_TEST_FORCE_PHYSICAL_ONLY makes every table physical only and the conversion available: this file tests
        // the advice for a site whose conversion is off
        if (\Exceedone\Exment\Services\Storage\PhysicalOnlyDefault::forcedForTests()) {
            $this->markTestSkipped('every table is physical only (EXMENT_TEST_FORCE_PHYSICAL_ONLY)');
        }
        $this->initAllTest();
        $this->features = (array) System::features();
        $this->stats = System::tuning_data_stats();
        UsageMeter::clear();
    }

    protected function tearDown(): void
    {
        UsageMeter::clear();
        System::features($this->features);
        System::tuning_data_stats($this->stats);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
        parent::tearDown();
    }

    protected function useAdvice(bool $on): void
    {
        System::features(array_merge($this->features, [UsageMeter::FEATURE => ['enabled' => $on], Features::TUNING => ['enabled' => true]]));
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
    }

    protected function table(): CustomTable
    {
        // its columns: integer (no index), date (an index), text
        /** @var CustomTable $table */
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT);
        return $table;
    }

    /**
     * A column of the table read from a typed column after the conversion (number, date...), with
     * or without a search index, or one that stays in the JSON (text).
     */
    protected function column(?bool $typed, bool $indexed = false): ?CustomColumn
    {
        foreach ($this->table()->custom_columns_cache as $column) {
            if ($column->isMultipleEnabled()) {
                continue;
            }
            if ($typed === PlainColumnEstimate::readsTyped($column) && boolval($column->index_enabled) === $indexed) {
                return $column;
            }
        }
        return null;
    }

    /**
     * @return array{view_id: int, table_id: int, kind: string, use: string, column_id: int|null, column_table_id: int}
     */
    protected function condition(string $use, CustomColumn $column, int $viewId = 1): array
    {
        $tableId = intval($this->table()->id);
        return ['view_id' => $viewId, 'table_id' => $tableId, 'kind' => '0', 'use' => $use, 'column_id' => intval($column->id), 'column_table_id' => $tableId];
    }

    /**
     * The counted data of a large table (more rows than the advice asks), with the estimates.
     *
     * @return array<string, mixed>
     */
    protected function largeStats(int $time, bool $withEstimates = true): array
    {
        $table = $this->table();
        $stats = [
            'time' => $time,
            'tables' => [$table->table_name => [
                'rows' => SearchIndexTuning::LARGE_ROWS * 6, 'deleted' => 0, 'revisions' => 0,
                'data_bytes' => 300 * 1024 * 1024, 'index_bytes' => 20 * 1024 * 1024, 'previous_rows' => null, 'previous_time' => null,
            ]],
            'files' => ['count' => 0, 'bytes' => 0, 'bytes_partial' => false, 'orphans' => 0],
            'database' => ['bytes' => null],
        ];
        if ($withEstimates) {
            $stats[PlainColumnEstimate::KEY] = PlainColumnEstimate::collect($stats);
        }
        return $stats;
    }

    /**
     * The counted data of the large table with an estimate made from the conditions given (not
     * from the views of the test data).
     *
     * @param array<int, array{view_id: int, table_id: int, kind: string, use: string, column_id: int|null, column_table_id: int}> $conditions
     * @return array<string, mixed>
     */
    protected function statsWithConditions(array $conditions): array
    {
        $stats = $this->largeStats(time() - 600, false);
        $table = $this->table();
        $stats[PlainColumnEstimate::KEY] = [
            $table->table_name => PlainColumnEstimate::estimate($table, SearchIndexTuning::LARGE_ROWS * 6, 300 * 1024 * 1024, 20 * 1024 * 1024, $conditions, null),
        ];
        return $stats;
    }

    /**
     * @param array<string, mixed>|null $stats
     */
    protected function keep(?array $stats): void
    {
        System::tuning_data_stats($stats);
        System::clearCache();
        System::clearRequestSession();
    }

    /**
     * Only the typed columns of the table count; a filter or a sort by a column with a search
     * index already uses it; the text columns stay in the JSON. The gains are the documented bands.
     */
    public function testTheOperationsCountTheTypedColumnsOnly(): void
    {
        $table = $this->table();
        $typed = $this->column(true);
        $text = $this->column(false);
        $this->assertNotNull($typed, 'a number or date column without an index');
        $this->assertNotNull($text, 'a text column');

        $conditions = [
            $this->condition(ViewUsage::SORT, $typed),
            $this->condition(ViewUsage::FILTER, $typed, 2),
            $this->condition(ViewUsage::GROUP, $typed, 3),
            $this->condition(ViewUsage::FILTER, $text, 4),
            $this->condition(ViewUsage::SORT, $text, 4),
        ];
        $indexed = $this->column(true, true);
        $this->assertNotNull($indexed, 'a number or date column with an index');
        $conditions[] = $this->condition(ViewUsage::FILTER, $indexed, 5);
        $conditions[] = $this->condition(ViewUsage::SORT, $indexed, 5);
        $estimate = PlainColumnEstimate::estimate($table, 60000, 100 * 1024 * 1024, 10 * 1024 * 1024, $conditions, null);

        $this->assertSame(intval($table->id), $estimate['table_id']);
        $this->assertSame(60000, $estimate['rows']);
        $this->assertSame(3, $estimate['views'], 'the views 1-3 only: 4 uses text columns, 5 an index');
        foreach ([PlainColumnEstimate::AGGREGATE, PlainColumnEstimate::SORT, PlainColumnEstimate::RANGE] as $operation) {
            $this->assertSame([strval($typed->column_view_name)], $estimate['operations'][$operation]['columns'], $operation);
            $this->assertSame(PlainColumnEstimate::SPEEDUP[$operation], $estimate['operations'][$operation]['speedup']);
        }

        // no view of a typed column: no gain told
        $none = PlainColumnEstimate::estimate($table, 60000, null, null, [$this->condition(ViewUsage::FILTER, $text)], null);
        $this->assertSame([PlainColumnEstimate::AGGREGATE => null, PlainColumnEstimate::SORT => null, PlainColumnEstimate::RANGE => null], $none['operations']);
        $this->assertSame(0, $none['views']);
        // no size from the database: the factor only
        $this->assertNull($none['size']['bytes']);
        $this->assertNull($none['size']['after_bytes']);
        $this->assertSame(PlainColumnEstimate::SIZE_FACTOR, $none['size']['factor']);

        // the size: the data twice (the JSON is kept), the indexes once
        $this->assertSame(110 * 1024 * 1024, $estimate['size']['bytes']);
        $this->assertSame(210 * 1024 * 1024, $estimate['size']['after_bytes']);
        $this->assertFalse($estimate['rate_measured']);
    }

    /**
     * The time: from the general band, or from the speed measured on this site (up to twice as
     * long), whole minutes, at least 1.
     */
    public function testTheMinutes(): void
    {
        // 60,000 rows at 1,000 to 200 rows a second: 1 to 5 minutes
        $this->assertSame([1, 5], PlainColumnEstimate::minutes(60000, null));
        $this->assertSame([1, 1], PlainColumnEstimate::minutes(10, null));
        // 600,000 rows at 500 rows a second: 20 minutes, up to 40
        $this->assertSame([20, 40], PlainColumnEstimate::minutes(600000, 500.0));
        $this->assertSame(exmtrans('tuning.advice.estimate_minutes', ['low' => '20', 'high' => '40']), PlainColumnEstimate::minutesText([20, 40]));
        $this->assertSame(exmtrans('tuning.advice.estimate_speedup', ['low' => '1.5', 'high' => '3']), PlainColumnEstimate::speedupText([1.5, 3.0]));
        $this->assertSame('1.5 GB', PlainColumnEstimate::bytesText(1536 * 1024 * 1024));
        $this->assertSame('300 MB', PlainColumnEstimate::bytesText(300 * 1024 * 1024 + 12345));
        $this->assertSame(exmtrans('tuning.advice.ago_minutes', ['count' => 5]), PlainColumnEstimate::agoText(1000, 1000 + 5 * 60 + 30));
        $this->assertSame(exmtrans('tuning.advice.ago_hours', ['count' => 3]), PlainColumnEstimate::agoText(1000, 1000 + 3 * 3600));
        $this->assertSame(exmtrans('tuning.advice.ago_days', ['count' => 2]), PlainColumnEstimate::agoText(1000, 1000 + 2 * 86400));
    }

    /**
     * The speed of the conversions done on this site: only with enough rows of both the backfill
     * and the verification; each row is written once and verified once.
     */
    public function testTheMeasuredSpeed(): void
    {
        $this->assertNull(PlainColumnEstimate::measuredRate(), 'no conversion done');
        $tableId = intval($this->table()->id);
        $run = function (string $kind, int $rows, int $seconds) use ($tableId) {
            \DB::table('custom_table_storage_runs')->insert([
                'custom_table_id' => $tableId, 'kind' => $kind, 'generation' => 1, 'status' => 'completed', 'result' => 'passed',
                'counts' => json_encode(['rows' => $rows]),
                'started_at' => '2026-12-01 10:00:00', 'finished_at' => date('Y-m-d H:i:s', strtotime('2026-12-01 10:00:00') + $seconds),
            ]);
        };
        $run('backfill', 10000, 20);
        $this->assertNull(PlainColumnEstimate::measuredRate(), 'no verification measured');
        $run('verify', 10000, 5);
        // 2 ms + 0.5 ms a row: 400 rows a second
        $this->assertEqualsWithDelta(400.0, PlainColumnEstimate::measuredRate(), 0.001);
    }

    /**
     * The job that counts the data keeps the estimates; the advice reads them (the JSON of the
     * command too), with when they were counted, and without the link while the conversion is off.
     */
    public function testTheAdviceJson(): void
    {
        $stats = DataStats::collect();
        $this->assertArrayHasKey(PlainColumnEstimate::KEY, $stats, 'kept by the job');

        $this->keep($this->largeStats(time() - 600));
        $advice = (new TuningAdvice([]))->toArray(time());
        foreach (['counted', 'data_counted', 'data_counted_at', 'data_counted_minutes_ago', 'slow_pages', 'indexes', 'regular_columns', 'old_data', 'settings'] as $key) {
            $this->assertArrayHasKey($key, $advice);
        }
        $this->assertTrue($advice['data_counted']);
        $this->assertSame(10, $advice['data_counted_minutes_ago']);
        $regular = $advice['regular_columns'];
        $this->assertSame('estimates', $regular['estimates_are']);
        $this->assertSame(PlainColumnEstimate::SPEEDUP, $regular['speedup_bands']);
        $this->assertFalse($regular['conversion_reachable'], 'off at first');
        $rows = array_values(array_filter($regular['tables'], function ($row) {
            return $row['table_id'] === intval($this->table()->id);
        }));
        $this->assertCount(1, $rows);
        $row = $rows[0];
        $this->assertNull($row['conversion_url'], 'no link while the conversion page is off');
        $this->assertSame(SearchIndexTuning::LARGE_ROWS * 6, $row['estimate']['rows']);
        $this->assertSame([1, 5], $row['estimate']['minutes']);
        $this->assertSame(320 * 1024 * 1024, $row['estimate']['size']['bytes']);
        $this->assertSame(620 * 1024 * 1024, $row['estimate']['size']['after_bytes']);
        $this->assertSame([PlainColumnEstimate::AGGREGATE, PlainColumnEstimate::SORT, PlainColumnEstimate::RANGE], array_keys($row['estimate']['operations']));

        // the command prints the same, as JSON only
        $this->assertSame(0, Artisan::call('exment:tuning', ['--advice' => true, '--json' => true]));
        $json = json_decode(trim(Artisan::output()), true);
        $this->assertIsArray($json, 'JSON only');
        $this->assertSame('estimates', $json['regular_columns']['estimates_are']);
        $this->assertSame($row['estimate']['minutes'], array_values(array_filter($json['regular_columns']['tables'], function ($r) {
            return $r['table_id'] === intval($this->table()->id);
        }))[0]['estimate']['minutes']);

        // in words
        $this->assertSame(0, Artisan::call('exment:tuning', ['--advice' => true]));
        $text = Artisan::output();
        $this->assertStringContainsString(strval($this->table()->table_view_name), $text);
        $this->assertStringContainsString(PlainColumnEstimate::minutesText([1, 5]), $text);
        // "60,000 rows", not the header of the column after the number
        $this->assertStringContainsString('(' . exmtrans('tuning.advice.rows_count', ['count' => number_format(SearchIndexTuning::LARGE_ROWS * 6)]) . ')', $text);
        $this->assertStringNotContainsString(number_format(SearchIndexTuning::LARGE_ROWS * 6) . ' ' . exmtrans('tuning.advice.rows') . ')', $text);

        // the report as JSON
        $this->assertSame(0, Artisan::call('exment:tuning', ['--json' => true]));
        $report = json_decode(trim(Artisan::output()), true);
        $this->assertIsArray($report['items'] ?? null);
        $this->assertNotEmpty($report['items']);
    }

    /**
     * The advice page shows the estimates with when they were counted; not counted, it says so.
     */
    public function testTheAdvicePage(): void
    {
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $ajax = ['X-Requested-With' => 'XMLHttpRequest'];
        $this->useAdvice(true);
        $this->keep($this->largeStats(time() - 600));
        $page = $this->get(admin_urls('tuning', 'advice'), $ajax)->assertOk();
        $page->assertSee('id="tuning-advice-estimate-note"', false)
            ->assertSee('data-table-id="' . $this->table()->id . '"', false)
            ->assertSee(PlainColumnEstimate::minutesText([1, 5]))
            ->assertSee(exmtrans('tuning.advice.ago_minutes', ['count' => 10]))
            ->assertSee('id="tuning-advice-conversion-off"', false)
            ->assertDontSee('class="tuning-advice-conversion-link"', false);
    }

    /**
     * The table settings page has the hint for a system administrator while the advice is on and
     * suggests the table; not otherwise.
     */
    public function testTheHintOfTheTableSettings(): void
    {
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $ajax = ['X-Requested-With' => 'XMLHttpRequest'];
        $url = admin_urls('table', $this->table()->id, 'edit');
        $typed = $this->column(true);
        $this->assertNotNull($typed);
        $this->keep($this->statsWithConditions([$this->condition(ViewUsage::SORT, $typed)]));

        $this->useAdvice(false);
        $this->get($url, $ajax)->assertOk()->assertDontSee('id="tuning-plain-hint"', false);

        $this->useAdvice(true);
        $this->get($url, $ajax)->assertOk()->assertSee('id="tuning-plain-hint"', false)
            ->assertSee(admin_urls('tuning', 'advice'), false)
            ->assertSee(exmtrans('tuning.advice.table_hint_link'))
            ->assertSee(exmtrans('tuning.advice.header'));

        // almost no change expected (no view uses a typed column): no hint, not "recommended"
        $this->keep($this->statsWithConditions([]));
        $this->assertNull(PlainColumnEstimate::hintFor($this->table()));
        $this->get($url, $ajax)->assertOk()->assertDontSee('id="tuning-plain-hint"', false);

        // another table: no hint
        /** @var CustomTable $other */
        $other = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL);
        $this->get(admin_urls('table', $other->id, 'edit'), $ajax)->assertOk()->assertDontSee('id="tuning-plain-hint"', false);
    }

    /**
     * A list of the data reads nothing of the estimates: the same queries with or without them,
     * none of the conversion runs.
     */
    public function testTheListMakesNoMoreQueries(): void
    {
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $ajax = ['X-Requested-With' => 'XMLHttpRequest'];
        $this->useAdvice(true);
        $url = admin_url('data/' . $this->table()->table_name);
        $this->get($url, $ajax)->assertOk();

        $with = $this->listQueries($url, $ajax, $this->largeStats(time()));
        $without = $this->listQueries($url, $ajax, $this->largeStats(time(), false));
        $this->assertSame(count($without), count($with), 'the same queries with the estimates kept');
        foreach ($with as $sql) {
            $this->assertStringNotContainsString('custom_table_storage_runs', $sql);
        }
    }

    /**
     * The queries of one request of a list, with the counted data kept so.
     *
     * @param array<string, string> $headers
     * @param array<string, mixed>|null $stats
     * @return array<int, string>
     */
    protected function listQueries(string $url, array $headers, ?array $stats): array
    {
        $this->keep($stats);
        \DB::enableQueryLog();
        \DB::flushQueryLog();
        $this->get($url, $headers)->assertOk();
        $log = array_map(function ($query) {
            return strval($query['query']);
        }, \DB::getQueryLog());
        \DB::disableQueryLog();
        return $log;
    }

    /** A text of Exment in a language ('' when it is not a text). */
    protected function langText(string $key, string $locale): string
    {
        $text = \Lang::get('exment::exment.' . $key, [], $locale);
        return is_string($text) ? $text : '';
    }

    /**
     * The same name of the advice in every language: the title of the page, the feature, the
     * hint of the table settings.
     */
    public function testOneNameInEveryLanguage(): void
    {
        foreach (array_keys(\Exceedone\Exment\Enums\SystemLocale::getLocaleOptions()) as $locale) {
            $name = $this->langText('tuning.advice.header', $locale);
            $this->assertSame($name, $this->langText('feature.features.tuning_advice', $locale), $locale);
            foreach (['table_hint', 'table_hint_link'] as $key) {
                $text = mb_strtolower($this->langText('tuning.advice.' . $key, $locale));
                $this->assertStringContainsString(mb_strtolower($name), $text, "$locale $key");
            }
        }
    }

    /**
     * The settings left as at first: the result and the fix apart, the fix with its lines (in a
     * pre on the page, escaped), its comments in the language of the site.
     */
    public function testTheFixKeepsItsLines(): void
    {
        $item = new \Exceedone\Exment\Services\SystemRequire\Tuning\QueueTuning();
        $fix = strval($item->getFixText());
        $this->assertStringContainsString("QUEUE_CONNECTION=database\n", $fix);
        $this->assertStringContainsString('# ' . exmtrans('tuning.fix_comment.worker') . "\n", $fix);
        $this->assertStringNotContainsString('tuning.fix_comment', $fix, 'translated');

        $advice = new TuningAdvice([]);
        foreach (array_merge($advice->settings(), $advice->oldData()) as $row) {
            $this->assertArrayHasKey('fix', $row);
            if (isset($row['fix'])) {
                $this->assertStringNotContainsString($row['fix'], $row['text'], 'the fix apart from the text');
            }
        }

        // every comment of the fixes translated in every language
        foreach (array_keys(\Exceedone\Exment\Enums\SystemLocale::getLocaleOptions()) as $locale) {
            foreach (['redis_extension', 'worker', 'cron_instead', 'nginx_fallback', 'owner_vendor', 'web_group', 'config_cached', 'crontab', 'cron_php', 'rds_parameter_group', 'seconds', 'log_db_connection'] as $key) {
                $this->assertTrue(\Lang::hasForLocale('exment::exment.tuning.fix_comment.' . $key, $locale), "$locale $key");
            }
        }
    }

    /**
     * The table of the regular columns fits its box: fixed columns that wrap, in a responsive box.
     */
    public function testTheTableFits(): void
    {
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $this->useAdvice(true);
        $this->keep($this->largeStats(time() - 600));
        $page = strval($this->get(admin_urls('tuning', 'advice'), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->getContent());
        $this->assertStringContainsString('<div class="table-responsive" id="tuning-advice-regular-columns-table">', $page);
        $this->assertStringContainsString('table-layout: fixed; width: 100%', $page);
        $this->assertStringContainsString(exmtrans('tuning.advice.estimate_size_kept'), $page);
    }
}
