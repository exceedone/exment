<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\PhysicalOnlyPlugins;
use Exceedone\Exment\Services\Storage\PluginTableNames;
use Exceedone\Exment\Services\Storage\PluginTableStorage;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * The tables of a plugin on a site from 7.3 have no record of the plugin that created them (created_by_plugin): the files
 * of the plugin say that it uses them (PluginTableNames). exment:storage-clean leaves such a table as it is while the
 * plugin does not declare "storage_physical_only_ready", and the page of the conversion warns.
 *
 * ISOLATED test database only; NOT transactional (creates tables, runs DDL).
 */
class StoragePluginTablesTest extends FeatureTestBase
{
    use IsolatedStorageFixture;

    /** @var array<int, Plugin> */
    private $made = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolatedStorageSetUp();
        config(['queue.default' => 'sync']);
        // the plugins of the test site: none of them here
        DB::table('plugins')->where('active_flg', 1)->update(['active_flg' => 9]);
        PluginTableNames::forget();
    }

    protected function tearDown(): void
    {
        foreach ($this->made as $plugin) {
            Storage::disk(Define::DISKNAME_PLUGIN_LOCAL)->deleteDirectory($plugin->getPath());
            DB::table('plugins')->where('id', $plugin->id)->delete();
        }
        DB::table('plugins')->where('active_flg', 9)->update(['active_flg' => 1]);
        PluginTableNames::forget();
        System::clearCache();
        parent::tearDown();
    }

    /** A table that reads its typed columns and keeps the JSON copy, with one row. */
    private function table(string $name): CustomTable
    {
        $table = $this->newTable($name, [['code', ColumnType::TEXT, []]]);
        $this->toPhysicalRead($table);
        $table = $this->fresh($name);
        $table->getValueModel()->setValue(['code' => 'A-1'])->save();
        return $table;
    }

    private function fresh(string $name): CustomTable
    {
        System::clearCache();
        System::clearRequestSession();
        $table = CustomTable::getEloquent($name);
        $this->assertInstanceOf(CustomTable::class, $table);
        return $table;
    }

    /**
     * @param array<string, string>|null $files null: none on this server
     * @param array<string, mixed> $options
     */
    private function plugin(string $name, ?array $files, array $options = []): Plugin
    {
        $plugin = new Plugin();
        $plugin->forceFill(['plugin_name' => $name, 'plugin_view_name' => $name, 'uuid' => \Illuminate\Support\Str::uuid()->toString(), 'author' => 'x', 'version' => '1', 'active_flg' => 1]);
        $plugin->options = $options;
        $plugin->save();
        $this->made[] = $plugin;
        foreach ($files ?? [] as $file => $text) {
            Storage::disk(Define::DISKNAME_PLUGIN_LOCAL)->put($plugin->getPath() . '/' . $file, $text);
        }
        PluginTableNames::forget();
        return $plugin;
    }

    /**
     * @param array<string, mixed> $options
     * @return array{0: int, 1: string}
     */
    private function clean(array $options): array
    {
        System::clearCache();
        System::clearRequestSession();
        $code = Artisan::call('exment:storage-clean', $options);
        return [$code, Artisan::output()];
    }

    private function state(string $name): string
    {
        return TableStorage::fresh($this->fresh($name))->state();
    }

    public function testTheTablesOfAPluginWithoutARecordKeepTheirCopy(): void
    {
        $x = strtolower(\Illuminate\Support\Str::random(5));
        [$template, $prefixed, $named, $free] = ["ppt_issue_$x", "ab_ppt_wiki_$x", "ppt_ticket_$x", "ppo_order_$x"];
        foreach ([$template, $prefixed, $named, $free] as $name) {
            $this->assertNull($this->table($name)->getOption(PluginTableStorage::CREATOR_OPTION), 'as on a site from 7.3');
        }
        $this->plugin('ZzTablesA', [
            'templates/portal/config.json' => strval(json_encode(['custom_tables' => [['table_name' => $template], ['table_name' => "ppt_wiki_$x"]]])),
            'Names.php' => "<?php\nclass Names { const T_TICKET = '$named'; }\n",
        ]);

        // the one of the template: not with --force either
        foreach ([['--yes' => true], ['--force' => true], ['--dry-run' => true]] as $options) {
            [$code, $output] = $this->clean(['table' => $template] + $options);
            $this->assertSame(1, $code, $output);
            $this->assertStringContainsString('ZzTablesA', $output);
        }
        $this->assertSame(StorageState::PHYSICAL_READ, $this->state($template));

        // --all: the tables nobody names are cleaned, the others are listed at the end with the plugin and the place
        [$code, $output] = $this->clean(['--all' => true, '--yes' => true]);
        $this->assertSame(1, $code, $output);
        $summary = strval(strstr($output, 'summary:'));
        foreach ([$template => 'ZzTablesA', $prefixed => 'ZzTablesA (templates/portal/config.json)', $named => 'ZzTablesA (Names.php)'] as $name => $why) {
            $this->assertMatchesRegularExpression('/' . preg_quote($name, '/') . ': NOT cleaned .*' . preg_quote($why, '/') . '/u', $summary);
            $this->assertSame(StorageState::PHYSICAL_READ, $this->state($name));
        }
        $this->assertSame(StorageState::CLEANED, $this->state($free));

        // named in the code only: the administrator may know better
        [$code, $output] = $this->clean(['table' => $named, '--force' => true]);
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('ZzTablesA (Names.php)', $output);
        $this->assertSame(StorageState::CLEANED, $this->state($named));

        // it declares it: nothing stops
        $this->made[0]->options = [PhysicalOnlyPlugins::READY_KEY => true];
        $this->made[0]->save();
        [$code, $output] = $this->clean(['table' => $template, '--yes' => true]);
        $this->assertSame(0, $code, $output);
    }

    /** Nothing can be said about the tables of a plugin without files here, or with SQL on the values and no table named. */
    public function testAPluginWhoseTablesAreNotKnownStopsTheCleanup(): void
    {
        $name = 'ppu_a_' . strtolower(\Illuminate\Support\Str::random(5));
        $table = $this->table($name);
        foreach (['ZzTablesB' => null, 'ZzTablesC' => ['Plugin.php' => "<?php\n\$q->whereRaw(\"json_extract(value, '\$.code') = 1\");\n"]] as $plugin => $files) {
            $made = $this->plugin($plugin, $files);
            [$code, $output] = $this->clean(['table' => $name, '--yes' => true]);
            $this->assertSame(1, $code, $output);
            $this->assertStringContainsString($plugin, $output);
            $this->assertStringContainsString('--force', $output);
            $this->assertStringContainsString($plugin, strval(PluginTableStorage::unknownWarning($table)));
            DB::table('plugins')->where('id', $made->id)->update(['active_flg' => 0]);
        }
        // code without any sign of the values: it does not stop
        $this->plugin('ZzTablesD', ['Plugin.php' => "<?php\n\$x = 1;\n"]);
        $this->assertNull(PluginTableStorage::unknownWarning($table));
        [$code, $output] = $this->clean(['table' => $name, '--yes' => true]);
        $this->assertSame(0, $code, $output);
    }

    /** The page of the conversion: the warning is there without the record, by the plugin that names the table. */
    public function testThePageOfTheConversionWarns(): void
    {
        $x = strtolower(\Illuminate\Support\Str::random(5));
        $table = $this->newTable("ppw_issue_$x", [['code', ColumnType::TEXT, []]]);
        $other = $this->newTable("ppw_order_$x", [['code', ColumnType::TEXT, []]]);
        $plugin = $this->plugin('ZzTablesE', ['templates/config.json' => strval(json_encode(['custom_tables' => [['table_name' => "ppw_issue_$x"]]]))]);
        $this->assertStringContainsString('ZzTablesE', strval(PluginTableStorage::warning($table)));
        $this->assertNull(PluginTableStorage::warning($other));
        $plugin->options = ['storage_column_ready' => true];
        $plugin->save();
        $this->assertNull(PluginTableStorage::warning($table));
    }

    /** The names in the files: a table with the end of a word is not one, a key of a text is not one. */
    public function testTheNamesInTheFiles(): void
    {
        $plugin = $this->plugin('ZzTablesF', ['A.php' => "<?php\n\$a = ['customer' => 'Customer', 'f_ticket' => 1]; \$b = 'product'; // 'f_note'\n", 'lang/en/a.php' => "<?php return 'f_lang';"], ['target_table' => 'f_chosen']);
        $place = function (string $name) use ($plugin) {
            $table = new CustomTable();
            $table->table_name = $name;
            return PluginTableNames::place($plugin, $table);
        };
        foreach (['f_ticket' => 'A.php', 'product' => 'A.php', 'f_note' => 'A.php', 'x_f_note' => 'A.php', 'f_chosen' => 'options', 'customer' => null, 'my_product' => null, 'f_lang' => null, 'f_tick' => null] as $name => $expected) {
            $this->assertSame($expected, $place($name), $name);
        }
    }
}
