<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\NotifyNavbar;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\PhysicalOnlyPlugins;
use Exceedone\Exment\Services\Storage\PluginValueNotices;
use Exceedone\Exment\Services\Storage\PluginTableStorage;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * A plugin whose own SQL asks the JSON of a table without the copy for a single-valued column is told of: the log and
 * the bell of the administrators, once a day, and the query runs as it is (PluginValueNotices). And the warning of a
 * plugin that is installed or given its tables.
 *
 * ISOLATED test database only; NOT transactional (creates tables, runs DDL).
 */
class StoragePluginValueNoticesTest extends FeatureTestBase
{
    use IsolatedStorageFixture;

    /** @var string|null */
    private static $name;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolatedStorageSetUp();
        config(['queue.default' => 'sync']);
        foreach (range('A', 'L') as $letter) {
            foreach (['seen', 'unknown'] as $kind) {
                Cache::forget('exment_plugin_value_notice_' . $kind . '_ZzNotice' . $letter . '_' . date('Ymd'));
            }
        }
        PluginValueNotices::forget();
    }

    /** A table in typed columns only, with one row. */
    private function table(): CustomTable
    {
        if (self::$name === null) {
            $name = 'hyb_pvn_' . strtolower(\Illuminate\Support\Str::random(6));
            $table = $this->newTable($name, [['code', ColumnType::TEXT, []], ['tags', ColumnType::SELECT, ['select_item' => "a\nb", 'multiple_enabled' => '1']]]);
            $this->toPhysicalRead($table);
            DB::table('custom_tables')->where('id', $table->id)->update(['storage_state' => StorageState::CLEANED]);
            self::$name = $name;
        }
        $this->isolatedStorageSetUp();
        System::clearCache();
        $table = CustomTable::getEloquent(self::$name);
        DB::table(getDBTableName($table))->delete();
        $table->getValueModel()->setValue(['code' => 'A-1', 'tags' => ['a']])->save();
        return $table;
    }

    /**
     * A class of a plugin with one method that runs $body with $db, the name of the value table.
     *
     * @return \Closure(string): mixed runs it
     */
    private function plugin(string $name, string $body): \Closure
    {
        $file = storage_path("app/zz_$name.php");
        file_put_contents($file, "<?php\nnamespace App\\Plugins\\$name;\nclass Plugin\n{\n    public function run(string \$db)\n    {\n        return $body;\n    }\n}\n");
        require $file;
        unlink($file);
        $class = "App\\Plugins\\$name\\Plugin";
        /** @var callable(string): mixed $run */
        $run = [new $class(), 'run'];
        return fn (string $db) => $run($db);
    }

    /** @return array<int, string> the bodies in the bell about a plugin */
    private function bell(string $plugin): array
    {
        return NotifyNavbar::withoutGlobalScopes()->where('notify_subject', 'like', "%$plugin%")->orderBy('id')->pluck('notify_body')->map(fn ($b) => strval($b))->all();
    }

    public function testSqlOfAPluginOnTheJsonIsToldOnce(): void
    {
        $table = $this->table();
        $db = getDBTableName($table);
        $plugin = $this->plugin('ZzNoticeA', "\\DB::table(\$db)->whereRaw(\"json_unquote(json_extract(`value`, '\$.\\\"code\\\"')) = ?\", ['A-1'])->count()");
        $this->assertSame(0, $plugin($db), 'the query runs as it is written');
        $bell = $this->bell('ZzNoticeA');
        $administrators = count(\Exceedone\Exment\Services\PluginDistribution\AdminNotices::administrators());
        $this->assertGreaterThan(0, $administrators);
        $this->assertCount($administrators, $bell);
        $this->assertStringContainsString('zz_ZzNoticeA.php:7', $bell[0]);
        $this->assertStringContainsString('code', $bell[0]);

        $plugin($db);
        PluginValueNotices::forget();
        $plugin($db);
        $this->assertCount($administrators, $this->bell('ZzNoticeA'), 'once a day');
    }

    public function testAnUpsertOfTheWholeValueIsTold(): void
    {
        $table = $this->table();
        $this->plugin('ZzNoticeB', "\\DB::table(\$db)->upsert([['id' => 9000, 'suuid' => 'zz', 'value' => '{\"code\":\"u\"}']], ['id'])")(getDBTableName($table));
        $this->assertNotEmpty($this->bell('ZzNoticeB'));
    }

    /** The table behind a subquery is not known to the query builder: its path is not translated, so it is told of. */
    public function testAPathOnASubqueryIsTold(): void
    {
        $table = $this->table();
        $this->assertSame(0, $this->plugin('ZzNoticeF', "\\DB::query()->fromSub(\\DB::table(\$db), 's')->where('value->code', 'A-1')->count()")(getDBTableName($table)));
        $this->assertNotEmpty($this->bell('ZzNoticeF'));
    }

    /** A query on two tables: the table in front of `value` says which one is asked. */
    public function testATableWithJsonInTheSameQueryIsNotTold(): void
    {
        $table = $this->table();
        $json = $this->newTable('hyb_pvj_' . strtolower(\Illuminate\Support\Str::random(6)), [['code', ColumnType::TEXT, []]]);
        $other = getDBTableName($json);
        DB::table($other)->insert(['suuid' => 'j1', 'value' => '{"code":"A-1"}']);
        $db = getDBTableName($table);
        $join = "\\DB::table(\$db . ' as a')->crossJoin('$other as b')";
        $path = fn (string $of) => "whereRaw(\"json_unquote(json_extract({$of}value, '\\$.code')) = 'A-1'\")->count()";
        $this->assertSame(1, $this->plugin('ZzNoticeG', "[{$join}->where('b.value->code', 'A-1')->count(), {$join}->" . $path('b.') . '][1]')($db));
        $this->assertSame([], $this->bell('ZzNoticeG'), 'the table with JSON is asked');
        $this->assertSame(0, $this->plugin('ZzNoticeH', "{$join}->" . $path('a.'))($db));
        $this->assertNotEmpty($this->bell('ZzNoticeH'), 'the table without the copy is asked');
        // not said which: the other table may be meant
        $this->plugin('ZzNoticeI', "\\DB::select(\"select 1 from \$db where id in (select id from $other where json_extract(value, '\\$.code') = 'A-1')\")")($db);
        $this->assertSame([], $this->bell('ZzNoticeI'));
    }

    /** Nothing is written to the cache in the transaction of the plugin (a cache in the same database). */
    public function testInATransactionTheCacheAndTheBellComeAfterTheCommit(): void
    {
        $db = getDBTableName($this->table());
        \Schema::dropIfExists('zz_notice_cache');
        \Schema::create('zz_notice_cache', function ($table) {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->integer('expiration');
        });
        $default = config('cache.default');
        config(['cache.stores.zz_notice' => ['driver' => 'database', 'table' => 'zz_notice_cache', 'connection' => null], 'cache.default' => 'zz_notice']);
        $levels = [];
        DB::listen(function ($query) use (&$levels) {
            if (str_contains($query->sql, 'zz_notice_cache') && str_contains(strval(json_encode($query->bindings)), 'plugin_value_notice')) {
                $levels[] = DB::transactionLevel();
            }
        });
        try {
            $plugin = $this->plugin('ZzNoticeJ', "\\DB::table(\$db)->whereRaw(\"json_extract(value, '\\$.code') = 'A-1'\")->count()");
            DB::beginTransaction();
            $plugin($db);
            $this->assertSame([], $levels, 'the cache is not asked in the transaction');
            DB::rollBack();
            $this->assertSame([], $levels);
            $this->assertSame([], $this->bell('ZzNoticeJ'), 'rolled back: nothing told');

            DB::transaction(function () use ($plugin, $db, &$levels) {
                $plugin($db);
                $plugin($db);
                $this->assertSame([], $levels, 'the cache is not asked in the transaction');
            });
            $this->assertNotEmpty($levels);
            $this->assertSame(1, DB::table('zz_notice_cache')->where('key', 'like', '%plugin_value_notice%')->count());
            $this->assertNotEmpty($this->bell('ZzNoticeJ'), 'told after the commit, also after the rollback before');
        } finally {
            config(['cache.default' => $default]);
            \Schema::dropIfExists('zz_notice_cache');
        }
    }

    /** A cache that does not answer: the query and the upsert of the plugin run. */
    public function testABrokenCacheDoesNotStopThePlugin(): void
    {
        $db = getDBTableName($this->table());
        $default = config('cache.default');
        config(['cache.stores.zz_broken' => ['driver' => 'database', 'table' => 'zz_no_such_table', 'connection' => null], 'cache.default' => 'zz_broken']);
        try {
            $this->assertSame(0, $this->plugin('ZzNoticeK', "\\DB::table(\$db)->whereRaw(\"json_extract(value, '\\$.code') = 'A-1'\")->count()")($db));
            $this->assertSame(1, $this->plugin('ZzNoticeL', "\\DB::table(\$db)->upsert([['id' => 9001, 'suuid' => 'zz', 'value' => '{\"code\":\"u\"}']], ['id'])")($db));
        } finally {
            config(['cache.default' => $default]);
        }
    }

    public function testWhatFindsItsValuesIsNotTold(): void
    {
        $table = $this->table();
        $this->plugin('ZzNoticeC', "[\\DB::table(\$db)->where('value->code', 'A-1')->orderBy('value->code')->count(), \\DB::table(\$db)->whereJsonContains('value->tags', 'a')->count(),"
            . " \\DB::table(\$db)->where('value->no_column', 'x')->count(), \\DB::table(\$db)->update(['value->code' => 'A-2']), \\DB::table(\$db)->insert(['suuid' => 'zz2', 'value' => '{\"code\":\"i\"}']), \\DB::table('custom_tables')->whereRaw(\"json_extract(options, '\$.x') = 1\")->count()]")(getDBTableName($table));
        $this->assertSame([], $this->bell('ZzNoticeC'));

        // the SQL of Exment itself is not looked into
        DB::table(getDBTableName($table))->whereRaw("json_extract(`value`, '$.\"code\"') is not null")->count();
        $this->assertSame([], $this->bell('StoragePluginValueNoticesTest'));
    }

    public function testTheWarningOfAPluginThatIsInstalled(): void
    {
        $table = $this->table();
        $plugin = new Plugin();
        $plugin->forceFill(['plugin_name' => 'ZzNoticeD', 'plugin_view_name' => 'Notice D', 'uuid' => 'zz-notice-d']);
        $plugin->options = [];
        $this->assertNull(PluginValueNotices::textOf($plugin, []), 'nothing found, no table');

        $places = array_map(fn ($i) => "Plugin.php:$i", range(1, 12));
        $text = strval(PluginValueNotices::textOf($plugin, $places));
        $this->assertStringContainsString('Plugin.php:1, Plugin.php:2', $text);
        $this->assertStringNotContainsString('Plugin.php:11', $text);

        $plugin->options = ['target_tables' => [$table->table_name]];
        $this->assertTrue(PhysicalOnlyPlugins::usesTable($plugin, $table));
        $this->assertStringContainsString(strval($table->table_view_name), strval(PluginValueNotices::textOf($plugin, [])));

        $plugin->options = ['target_tables' => [$table->table_name], PhysicalOnlyPlugins::READY_KEY => true];
        $this->assertNull(PluginValueNotices::textOf($plugin, $places), 'it says it is ready');

        $plugin->options = [];
        $this->assertFalse(PhysicalOnlyPlugins::usesTable($plugin, $table));
        $made = clone $table;
        $made->setOption(PluginTableStorage::CREATOR_OPTION, 'ZZ-notice-d');
        $this->assertTrue(PhysicalOnlyPlugins::usesTable($plugin, $made), 'a table it created');
    }

    public function testTheWarningIsShownAndNeverStops(): void
    {
        $this->table();
        $folder = storage_path('app/zz_notice_folder');
        \File::makeDirectory($folder, 0755, true, true);
        \File::put($folder . '/Plugin.php', "<?php\n\$a = json_decode(\$row->value, true);\n");
        $plugin = new Plugin();
        $plugin->forceFill(['plugin_name' => 'ZzNoticeE', 'plugin_view_name' => '<b>E</b>', 'uuid' => 'zz-notice-e']);
        $plugin->options = [];
        PluginValueNotices::warn($plugin, $folder);
        \File::deleteDirectory($folder);
        $this->assertNotNull(session('warning'));
        $shown = view('admin::partials.alerts')->render();
        $this->assertStringContainsString('Plugin.php:2<br />', $shown);
        $this->assertStringContainsString('&lt;b&gt;E&lt;/b&gt;', $shown);
        $this->assertStringNotContainsString('<b>E', $shown);
        session()->forget('warning');
        PluginValueNotices::warn($plugin, $folder);
        $this->assertNull(session('warning'), 'no folder: nothing to tell');
    }
}
