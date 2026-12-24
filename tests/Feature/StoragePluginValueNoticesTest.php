<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\PhysicalOnlyPlugins;
use Exceedone\Exment\Services\Storage\PluginValueNotices;
use Exceedone\Exment\Services\Storage\PluginTableStorage;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;
use Illuminate\Support\Facades\DB;

/**
 * The warning of a plugin whose own SQL may find no value on a table in typed columns only (PluginValueNotices): when it
 * is installed or its settings are saved, and at the end of exment:update.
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
        \File::put($folder . '/Plugin.php', "<?php\n\$q->whereRaw(\"json_extract(value, '\$.a') = 1\");\n");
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

    /** The plugins a site has when it is updated: told by the command, one that is ready or not active is not. */
    public function testThePluginsOfTheSiteAreToldAtTheUpdate(): void
    {
        $this->table();
        $made = [];
        foreach (['ZzNoticeF' => [], 'ZzNoticeG' => [PhysicalOnlyPlugins::READY_KEY => true], 'ZzNoticeH' => [], 'ZzNoticeI' => []] as $name => $options) {
            $plugin = new Plugin();
            $plugin->forceFill(['plugin_name' => $name, 'plugin_view_name' => $name, 'uuid' => \Illuminate\Support\Str::uuid()->toString(), 'author' => 'x', 'version' => '1', 'active_flg' => $name !== 'ZzNoticeH']);
            $plugin->options = $options;
            $plugin->save();
            $made[] = $plugin;
            // the last one has no files here
            if ($name !== 'ZzNoticeI') {
                \Illuminate\Support\Facades\Storage::disk(\Exceedone\Exment\Model\Define::DISKNAME_PLUGIN_LOCAL)->put($plugin->getPath() . '/Plugin.php', "<?php\n\$q->whereRaw(\"json_extract(value, '\$.a') = 1\");\n");
            }
        }
        try {
            $texts = implode("\n", PluginValueNotices::ofTheSite());
            $this->assertStringContainsString('ZzNoticeF', $texts);
            $this->assertStringContainsString('Plugin.php:2', $texts);
            foreach (['ZzNoticeG', 'ZzNoticeH', 'ZzNoticeI'] as $name) {
                $this->assertStringNotContainsString($name, $texts);
            }
            $this->assertSame([], PluginValueNotices::ofTheSite(-1.0), 'no time left: it stops');
        } finally {
            foreach ($made as $plugin) {
                \Illuminate\Support\Facades\Storage::disk(\Exceedone\Exment\Model\Define::DISKNAME_PLUGIN_LOCAL)->deleteDirectory($plugin->getPath());
                DB::table('plugins')->where('id', $plugin->id)->delete();
            }
            System::clearCache();
        }
    }
}
