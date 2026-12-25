<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\DataArchive;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\DataArchive\ArchiveStore;
use Exceedone\Exment\Services\DataArchive\DataArchiver;
use Exceedone\Exment\Services\DataArchive\TableArchiver;
use Exceedone\Exment\Services\Storage\PhysicalOnlyPlugins;
use Exceedone\Exment\Services\Storage\PluginTableNames;
use Exceedone\Exment\Services\Storage\PluginTableStorage;
use Exceedone\Exment\Services\Storage\PluginValueNotices;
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

    /** A file of a plugin that is large is read too; one that was not read says nothing about the tables, so nothing is known. */
    public function testALargeFileOfAPlugin(): void
    {
        $x = strtolower(\Illuminate\Support\Str::random(5));
        [$named, $free] = ["ppl_ticket_$x", "ppl_order_$x"];
        $table = $this->table($named);
        $other = $this->table($free);
        $fill = fn (int $bytes) => str_repeat('// ' . str_repeat('x', 96) . "\n", intdiv($bytes, 100) + 1);
        $code = "\$q->whereRaw(\"json_extract(value, '\$.code') = 1\");\n";

        // 280 KB, as the controller of a real one: its SQL and the name after it are found
        $large = $this->plugin('ZzTablesL', ['Controller.php' => "<?php\n" . $fill(286720) . $code . "\$t = '$named';\n"]);
        $this->assertGreaterThan(PluginValueNotices::MAX_BYTES, strlen(strval(Storage::disk(Define::DISKNAME_PLUGIN_LOCAL)->get($large->getPath() . '/Controller.php'))));
        $this->assertSame('Controller.php', PluginTableNames::place($large, $table));
        $this->assertFalse(PluginTableNames::unknown($large), 'it names a table, so the others are not its');
        $this->assertSame(['named' => [], 'unknown' => []], PhysicalOnlyPlugins::maybeNotReady($other));
        $this->assertSame(1, $this->clean(['table' => $named, '--yes' => true])[0]);
        DB::table('plugins')->where('id', $large->id)->update(['active_flg' => 0]);

        // SQL of its own in a large file, and no table named: unknown
        $sql = $this->plugin('ZzTablesM', ['Controller.php' => "<?php\n" . $fill(286720) . $code]);
        $this->assertTrue(PluginTableNames::unknown($sql));
        DB::table('plugins')->where('id', $sql->id)->update(['active_flg' => 0]);
        // an UPDATE over several lines, which no line shows by itself; one of a table of the plugin itself says nothing
        $lines = $this->plugin('ZzTablesLines', ['Plugin.php' => "<?php\n\$db->run(\"\n  update \$t\n  set value =\n ? where id = ?\", [\$v, \$id]);\n"]);
        $this->assertTrue(PluginTableNames::unknown($lines));
        DB::table('plugins')->where('id', $lines->id)->update(['active_flg' => 0]);
        // the name of the index column, which is empty without the JSON copy
        $index = $this->plugin('ZzTablesIndex', ['Plugin.php' => "<?php\n\$q->where(\$c->getIndexColumnName(), 1);\n"]);
        $this->assertTrue(PluginTableNames::unknown($index));
        DB::table('plugins')->where('id', $index->id)->update(['active_flg' => 0]);
        $own = $this->plugin('ZzTablesOwn', ['Plugin.php' => "<?php\nDB::update('update my_settings set value = ?', [\$v]);\n"]);
        $this->assertFalse(PluginTableNames::unknown($own));
        DB::table('plugins')->where('id', $own->id)->update(['active_flg' => 0]);

        // over the limit, and a template that cannot be read
        foreach (['ZzTablesN' => ['Controller.php' => "<?php\n" . $fill(PluginValueNotices::MAX_READ), 'size'], 'ZzTablesO' => ['templates/a/config.json' => '{"custom_tables": [', 'json']] as $name => $files) {
            $why = array_key_first($files) . ': ' . strval(exmtrans('storage_conversion.plugin_unread.' . array_pop($files), ['mb' => 4]));
            $made = $this->plugin($name, $files + ['Plugin.php' => "<?php\n"]);
            $this->assertTrue(PluginTableNames::unknown($made), $name);
            [$code, $output] = $this->clean(['table' => $free, '--yes' => true]);
            $this->assertSame(1, $code, $output);
            $this->assertStringContainsString("$name ($why)", $output);
            $this->assertStringContainsString('--force', $output);
            $this->assertStringContainsString("$name ($why)", strval(PluginTableStorage::unknownWarning($other)), 'the page of the conversion');
            $this->assertSame(StorageState::PHYSICAL_READ, $this->state($free));
            // it is no dead end
            [$code, $output] = $this->clean(['table' => $free, '--force' => true, '--dry-run' => true]);
            $this->assertSame(0, $code, $output);
            $this->assertStringContainsString("$name ($why)", $output);
            if ($name === 'ZzTablesO') {
                [$code, $output] = $this->clean(['table' => $free, '--force' => true]);
                $this->assertSame(0, $code, $output);
                $this->assertSame(StorageState::CLEANED, $this->state($free));
            }
            DB::table('plugins')->where('id', $made->id)->update(['active_flg' => 0]);
        }
    }

    /** Set up with letters in front of the names: the table with the name of the template is somebody else's. */
    public function testATableWithTheNameOfATemplate(): void
    {
        $x = strtolower(\Illuminate\Support\Str::random(5));
        [$own, $people] = ["ab_ppx_$x", "ppx_$x"];
        $this->table($own);
        $this->table($people);
        $plugin = $this->plugin('ZzTablesP', ['templates/config.json' => strval(json_encode(['custom_tables' => [['table_name' => $people]]]))]);
        [$code, $output] = $this->clean(['table' => $people, '--force' => true]);
        $this->assertSame(1, $code, 'the settings say nothing: the table of the plugin. ' . $output);
        $this->assertStringContainsString(strval(exmtrans('storage_conversion.clean_plugin_own')), $output, 'the way out');
        // the way out it names: the plugin switched off
        DB::table('plugins')->where('id', $plugin->id)->update(['active_flg' => 0]);
        $this->assertSame(0, $this->clean(['table' => $people, '--yes' => true, '--dry-run' => true])[0]);
        DB::table('plugins')->where('id', $plugin->id)->update(['active_flg' => 1]);
        // straight: a save of the plugin keeps the keys it had
        $settings = function (array $options, array $custom) use ($plugin): Plugin {
            DB::table('plugins')->where('id', $plugin->id)->update(['options' => json_encode((object)$options), 'custom_options' => json_encode((object)$custom)]);
            PluginTableNames::forget();
            return Plugin::query()->whereKey($plugin->id)->firstOrFail();
        };
        // the name itself is in the settings too: its table
        $this->assertSame('templates/config.json', PluginTableNames::template($settings(['project_table' => $own, 'old_table' => $people], []), $this->fresh($people)));
        foreach (['custom_options' => [[], ['portal' => ['project_table' => $own]]], 'options' => [['project_table' => $own], []]] as $where => [$options, $custom]) {
            $this->assertNull(PluginTableNames::template($settings($options, $custom), $this->fresh($people)), $where);
            foreach ([$own, $people] as $name) {
                [$code, $output] = $this->clean(['table' => $name, '--yes' => true]);
                $this->assertSame(1, $code, "$where, $name: " . $output);
                $this->assertStringContainsString('ZzTablesP', $output);
            }
        }
        [$code, $output] = $this->clean(['table' => $people, '--force' => true]);
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('ZzTablesP', $output);
        $this->assertSame(StorageState::CLEANED, $this->state($people));
    }

    /** A plugin that is switched off is named, and stops nothing. The repair of some rows (--rows) takes no copy out: no plugin stops it. */
    public function testAPluginThatIsSwitchedOffAndSomeRows(): void
    {
        $name = 'ppz_ticket_' . strtolower(\Illuminate\Support\Str::random(5));
        $table = $this->table($name);
        $id = intval(DB::table(getDBTableName($table))->value('id'));
        $plugin = $this->plugin('ZzTablesQ', ['A.php' => "<?php\n\$t = '$name';\n"]);
        $rows = ['table' => $name, '--repair' => true, '--take' => 'typed', '--rows' => strval($id), '--dry-run' => true];
        $this->assertSame(0, $this->clean($rows)[0]);
        $this->assertSame(0, $this->clean(['--dry-run' => false] + $rows)[0]);
        $this->assertSame(StorageState::PHYSICAL_READ, $this->state($name));
        [$code, $output] = $this->clean(['table' => $name, '--repair' => true, '--take' => 'typed', '--dry-run' => true]);
        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('ZzTablesQ', $output);

        $said = strval(exmtrans('storage_conversion.clean_plugin_off', ['table' => strval($table->table_view_name), 'plugins' => 'ZzTablesQ']));
        $this->assertStringNotContainsString($said, $output);
        DB::table('plugins')->where('id', $plugin->id)->update(['active_flg' => 0]);
        // not for a table it does not name
        $other = 'ppz_order_' . strtolower(\Illuminate\Support\Str::random(5));
        $this->table($other);
        [$code, $output] = $this->clean(['table' => $other, '--yes' => true]);
        $this->assertSame(0, $code, $output);
        $this->assertStringNotContainsString('ZzTablesQ', $output);
        [$code, $output] = $this->clean(['table' => $name, '--yes' => true]);
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString($said, $output);
        $this->assertSame(StorageState::CLEANED, $this->state($name));
    }

    /** After a repair the plugins are named that may write into the table again with SQL of their own. */
    public function testTheRepairNamesThePluginThatWrites(): void
    {
        $name = 'ppz_ticket_' . strtolower(\Illuminate\Support\Str::random(5));
        $table = $this->table($name);
        $db = getDBTableName($table);
        $id = intval(DB::table($db)->value('id'));
        $write = "\$t = '$name';\nDB::update(\"update \$db\n set value = ? where id = 1\", [\$v]);\n";
        $this->plugin('ZzTablesWrites', ['A.php' => "<?php\n" . $write]);
        $this->plugin('ZzTablesOnlyNames', ['A.php' => "<?php\n\$t = '$name';\n"]);
        $this->plugin('ZzTablesOfAnother', ['A.php' => "<?php\n" . str_replace($name, 'user', $write)]);
        $column = strval($this->fresh($name)->custom_columns_cache->first()?->column_name);
        $around = fn () => DB::statement("update `$db` set value = json_set(coalesce(value, '{}'), '$.\"$column\"', 'another') where id = ?", [$id]);
        $said = strval(exmtrans('storage_conversion.repair_plugin', ['plugin' => 'ZzTablesWrites', 'places' => 'A.php:3']));
        $rows = ['table' => $name, '--repair' => true, '--take' => 'typed', '--rows' => strval($id), '--empty-json-values' => true];
        $around();
        $this->assertStringNotContainsString('ZzTables', $this->clean($rows + ['--dry-run' => true])[1]);
        [$code, $output] = $this->clean($rows);
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString($said, $output);
        $this->assertStringNotContainsString('ZzTablesO', $output);
    }

    /** The tests and tools at the top are left out, code in a folder of such a name further down is not; a link is not read. */
    public function testTheFoldersOfAPlugin(): void
    {
        $code = fn (string $table) => "<?php\n\$q->whereRaw(\"json_extract(value, '\$.a') = 1\");\n\$t = '$table';\n";
        $files = [];
        foreach (['src/Tools/Import.php', 'src/tests/A.php', 'src/Lang/B.php', 'tools/C.php', 'Tests/D.php', 'src/vendor/E.php', 'resources/lang/en/F.php'] as $file) {
            $files[$file] = $code('fld_' . strtolower(basename($file, '.php')));
        }
        $plugin = $this->plugin('ZzTablesR', $files);
        foreach (['import' => true, 'a' => true, 'b' => true, 'c' => false, 'd' => false, 'e' => false, 'f' => false] as $name => $read) {
            $table = new CustomTable();
            $table->table_name = "fld_$name";
            $this->assertSame($read, PluginTableNames::place($plugin, $table) !== null, $name);
        }
        $folder = Storage::disk(Define::DISKNAME_PLUGIN_LOCAL)->path($plugin->getPath());
        $unread = [];
        $this->assertSame(['resources/lang/en/F.php:2', 'src/Lang/B.php:2', 'src/Tools/Import.php:2', 'src/tests/A.php:2'], PluginValueNotices::scan($folder, null, $unread));
        $this->assertSame([], $unread);
        $this->assertNull(PluginTableNames::unread($plugin));

        symlink($folder . '/src/Tools', $folder . '/linked');
        symlink($folder . '/src/Tools/Import.php', $folder . '/Linked.php');
        try {
            PluginTableNames::forget();
            PluginValueNotices::scan($folder, null, $unread);
            ksort($unread);
            $this->assertSame(['Linked.php' => 'link', 'linked' => 'link'], $unread);
            $why = strval(exmtrans('storage_conversion.plugin_unread.link'));
            $this->assertStringContainsString("Linked.php: $why", strval(PluginTableNames::unread($plugin)));

            // switched off: told as not known, and it stops nothing
            $name = 'ppf_order_' . strtolower(\Illuminate\Support\Str::random(5));
            $this->table($name);
            $this->assertSame(1, $this->clean(['table' => $name, '--yes' => true, '--dry-run' => true])[0]);
            DB::table('plugins')->where('id', $plugin->id)->update(['active_flg' => 0]);
            [$code, $output] = $this->clean(['table' => $name, '--yes' => true]);
            $this->assertSame(0, $code, $output);
            $this->assertStringContainsString(strval(exmtrans('storage_conversion.clean_plugin_off_unknown', ['table' => $name, 'plugins' => 'ZzTablesR (' . PluginTableNames::unread($plugin) . ')'])), $output);
        } finally {
            unlink($folder . '/linked');
            unlink($folder . '/Linked.php');
        }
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

    /**
     * A whole table taken from its archive has the form it had, and the record of its plugin; the JSON copy too while a plugin
     * that does not say it works without it may use the table.
     */
    public function testAnArchivedTableComesBackInItsForm(): void
    {
        $x = strtolower(\Illuminate\Support\Str::random(5));
        [$json, $copy, $only, $issue, $old] = ["ppr_json_$x", "ppr_copy_$x", "ppr_only_$x", "ppr_issue_$x", "ppr_old_$x"];
        $this->newTable($json, [['code', ColumnType::TEXT, []]]);
        $this->fresh($json)->getValueModel()->setValue(['code' => 'A-1'])->save();
        foreach ([$copy, $only, $issue, $old] as $name) {
            $this->table($name);
        }
        $uuid = \Illuminate\Support\Str::uuid()->toString();
        PluginTableStorage::recordCreator([$copy], $uuid);
        foreach ([$only, $issue] as $name) {
            $this->assertSame(0, $this->clean(['table' => $name, '--yes' => true])[0]);
        }
        $this->plugin('ZzTablesG', ['A.php' => "<?php\n\$t = '$issue'; \$u = '$old';\n"]);
        // the new tables of the site: in typed columns without the copy
        config(['exment.storage_new_table_mode' => 'column', 'exment.storage_physical_only' => true]);
        $driver = System::data_archive_driver();
        System::data_archive_driver(ArchiveStore::DRIVER_LOCAL);
        DataArchive::forgetTableExists();
        try {
            foreach ([$json => StorageState::JSON, $copy => StorageState::PHYSICAL_READ, $only => StorageState::CLEANED, $issue => StorageState::PHYSICAL_READ, $old => StorageState::PHYSICAL_READ] as $name => $state) {
                $archive = TableArchiver::archive($this->fresh($name), null, 1);
                $this->assertNull(CustomTable::query()->where('table_name', $name)->first());
                $this->assertSame(1, DataArchiver::restore($archive, 1));
                $table = $this->fresh($name);
                $this->assertSame($state, $this->state($name), $name);
                $this->assertSame('A-1', $table->getValueModel()->query()->firstOrFail()->getValue('code'), $name);
                $this->assertSame($name === $copy ? $uuid : null, $table->getOption(PluginTableStorage::CREATOR_OPTION), $name);
                ArchiveStore::delete(strval($archive->disk), strval($archive->path));
                DB::table('data_archive_events')->where('data_archive_id', $archive->id)->delete();
                $archive->delete();
            }
            // an archive that does not say the form: with the copy, and JSON where a plugin that is not ready names the table
            $importer = new \ReflectionMethod(TableArchiver::class, 'importerOf');
            $of = function (string $name, array $storage) use ($importer): array {
                $made = $importer->invoke(null, $name, $storage);
                return [(new \ReflectionProperty($made, 'storageMode'))->getValue($made), (new \ReflectionProperty($made, 'physicalOnly'))->getValue($made)];
            };
            $this->assertSame(['physical', false], $of("ppr_none_$x", []));
            $this->assertSame(['json', false], $of($issue, []));
            $this->assertSame(['physical', true], $of("ppr_none_$x", ['mode' => 'physical', 'copy' => false]));
        } finally {
            System::data_archive_driver($driver);
        }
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
