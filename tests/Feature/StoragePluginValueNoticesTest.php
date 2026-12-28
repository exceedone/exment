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
        $this->assertNull(PluginValueNotices::textOf($plugin, []), 'it uses a table and says nothing, and no line was found');
        $this->assertStringContainsString(strval($table->table_view_name), strval(PluginValueNotices::textOf($plugin, $places)));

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

    /** The three answers, at the installation, when the settings are saved and at the update: nothing, a warning with the lines, "cannot be told". */
    public function testOnlyALineThatWasFoundMakesTheWarning(): void
    {
        $table = $this->table();
        $sql = "\$q->whereRaw(\"json_extract(value, '\$.a') = 1\");\n";
        $files = [
            'nothing' => ['Plugin.php' => "<?php\n\$code = \$this->custom_value->getValue('code');\n"],
            'found' => ['Plugin.php' => "<?php\n" . $sql],
            'unread' => ['Plugin.php' => "<?php\n", 'Huge.php' => "<?php\n" . $sql . str_repeat('x', PluginValueNotices::MAX_READ)],
            'both' => ['Plugin.php' => "<?php\n" . $sql, 'Huge.php' => "<?php\n" . str_repeat('x', PluginValueNotices::MAX_READ)],
        ];
        /** @var \ArrayObject<int, string> $told */
        $told = new \ArrayObject();
        \Illuminate\Support\Facades\Log::listen(function ($log) use ($told) {
            $told->append("$log->level $log->message");
        });
        $disk = \Illuminate\Support\Facades\Storage::disk(\Exceedone\Exment\Model\Define::DISKNAME_PLUGIN_LOCAL);
        foreach ($files as $case => $contents) {
            // it uses the table without the copy, and its config.json says nothing of it
            $plugin = new Plugin();
            $plugin->forceFill(['plugin_name' => 'ZzNotice' . $case, 'plugin_view_name' => 'ZzNotice' . $case, 'uuid' => \Illuminate\Support\Str::uuid()->toString(), 'author' => 'x', 'version' => '1', 'active_flg' => true]);
            $plugin->options = ['target_tables' => [$table->table_name]];
            $plugin->save();
            foreach ($contents as $file => $content) {
                $disk->put($plugin->getPath() . '/' . $file, $content);
            }
            try {
                $ways = [
                    'installed' => fn () => PluginValueNotices::warn($plugin, $disk->path($plugin->getPath())),
                    'settings' => fn () => PluginValueNotices::warn($plugin, null),
                    'update' => fn () => PluginValueNotices::ofTheSite(),
                ];
                foreach ($ways as $way => $run) {
                    $told->exchangeArray([]);
                    session()->forget(['warning', 'info']);
                    $texts = $run();
                    // (the scan has a line of its own for the files that were not read)
                    $of = array_values(array_filter($told->getArrayCopy(), fn ($line) => str_contains($line, 'ZzNotice' . $case) && !str_contains($line, 'the check of the plugin files')));
                    $page = $way === 'update' ? '' : view('admin::partials.alerts')->render();
                    $title = strval(exmtrans('plugin.value_notice.title', ['plugin' => 'ZzNotice' . $case]));
                    $milder = strval(exmtrans('plugin.value_notice.title_unread', ['plugin' => 'ZzNotice' . $case]));
                    if ($case === 'nothing') {
                        $this->assertSame([], $of, "$case, $way");
                        $this->assertNull(session('warning'), "$case, $way");
                        $this->assertNull(session('info'), "$case, $way");
                        $this->assertStringNotContainsString('ZzNotice' . $case, implode("\n", (array)$texts), "$case, $way");
                        continue;
                    }
                    $this->assertCount(1, $of, "$case, $way: " . implode("\n", $told->getArrayCopy()));
                    $this->assertStringStartsWith(($case === 'unread' ? "info [Exment] $milder" : "warning [Exment] $title") . "\n", $of[0], "$case, $way");
                    $said = [$of[0], $way === 'update' ? implode("\n", (array)$texts) : $page];
                    foreach ($said as $text) {
                        $this->assertSame($case !== 'unread', str_contains($text, 'Plugin.php:2'), "$case, $way");
                        $this->assertSame($case !== 'unread', str_contains($text, strval($table->table_view_name)), "$case, $way");
                        $this->assertSame($case !== 'found', str_contains($text, 'Huge.php'), "$case, $way");
                    }
                    if ($way !== 'update') {
                        $this->assertSame($case === 'unread', is_null(session('warning')), "$case, $way");
                        $this->assertSame($case !== 'unread', is_null(session('info')), "$case, $way");
                    }
                }
                // it says it is ready
                $plugin->options = ['target_tables' => [$table->table_name], PhysicalOnlyPlugins::READY_KEY => true];
                session()->forget(['warning', 'info']);
                PluginValueNotices::warn($plugin, $disk->path($plugin->getPath()));
                $this->assertNull(session('warning') ?? session('info'), "$case, ready");
            } finally {
                $disk->deleteDirectory($plugin->getPath());
                DB::table('plugins')->where('id', $plugin->id)->delete();
                session()->forget(['warning', 'info']);
                System::clearCache();
            }
        }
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
