<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\RelationType;
use Exceedone\Exment\Enums\StorageMode;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\ConversionAvailability;
use Exceedone\Exment\Services\Storage\EnabledConversion;
use Exceedone\Exment\Services\Storage\PhysicalOnlyDefault;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Services\TemplateImportExport\TemplateImporter;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;

/**
 * A site updated to 8.0 keeps its JSON tables and creates new tables with typed columns (StorageDefaults): a JSON
 * parent with a new typed child, 1:n and n:n, is created, listed, searched, edited and deleted as before.
 * ISOLATED test database only (DDL, not transactional), like StorageNewTableModeCreationTest.
 */
class StorageNewTableMixedRelationTest extends FeatureTestBase
{
    protected function setUp(): void
    {
        parent::setUp();
        $c = config('database.connections.' . config('database.default'));
        $legacy = (int)$c['port'] === 3408 && $c['database'] === 'hyb_p1_test';
        if (!($legacy || \Exceedone\Exment\Tests\Support\IsolatedConversionExecutionProvider::guardsPass($this->app)) || !app()->environment('testing')) {
            $this->markTestSkipped('isolated database only');
        }
        $this->app->instance(ConversionAvailability::class, new EnabledConversion());
        config(['queue.default' => 'sync', 'exment.storage_new_table_mode' => 'column']);
        $this->actingAs(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
        System::clearRequestSession();
    }

    private function fresh(string $name): CustomTable
    {
        System::clearCache();
        System::clearRequestSession();
        return CustomTable::getEloquent($name);
    }

    /**
     * @param mixed $values custom values (a collection, an array or null)
     * @return array<int, int>
     */
    private function ids($values): array
    {
        $ids = [];
        foreach ((is_iterable($values) ? $values : []) as $value) {
            $ids[] = intval($value instanceof CustomValue ? $value->id : array_get((array)$value, 'id'));
        }
        return $ids;
    }

    private function createChild(string $name): CustomTable
    {
        (new TemplateImporter())->import(['custom_tables' => [[
            'table_name' => $name,
            'table_view_name' => $name,
            'description' => '',
            'options' => ['search_enabled' => 1],
            'custom_columns' => [
                ['column_name' => 'title', 'column_view_name' => 'title', 'column_type' => ColumnType::TEXT, 'options' => ['index_enabled' => 1]],
                ['column_name' => 'amount', 'column_view_name' => 'amount', 'column_type' => ColumnType::INTEGER, 'options' => []],
            ],
        ]]]);
        $table = $this->fresh($name);
        $storage = TableStorage::fresh($table);
        $this->assertSame([StorageMode::PHYSICAL, PhysicalOnlyDefault::enabled() ? StorageState::CLEANED : StorageState::PHYSICAL_READ], [$storage->mode(), $storage->state()], 'the new table is typed');
        return $table;
    }

    public function testAJsonParentWithATypedChildOneToMany(): void
    {
        $parentTable = $this->fresh(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE);
        $this->assertTrue(TableStorage::fresh($parentTable)->isJson(), 'the old table stays JSON');
        $name = 'hyb_mix_1n_' . substr(md5(uniqid('', true)), 0, 6);
        $child = $this->createChild($name);
        CustomRelation::create(['parent_custom_table_id' => $parentTable->id, 'child_custom_table_id' => $child->id, 'relation_type' => RelationType::ONE_TO_MANY]);
        $child = $this->fresh($name);

        /** @var CustomValue $parent */
        $parent = $parentTable->getValueModel()->query()->first();

        // create
        $value = $child->getValueModel();
        $value->parent_id = $parent->id;
        $value->parent_type = $parentTable->table_name;
        $value->setValue(['title' => 'mixneedle 1n', 'amount' => '7']);
        $value->save();

        // list (the children of the parent, the list and the page of the parent)
        // the children of the parent (the relation of the model is made when its class is built: here, by its columns)
        $children = $this->fresh($name)->getValueModel()->query()->where('parent_id', $parent->id)->where('parent_type', $parentTable->table_name)->get();
        $this->assertContains(intval($value->id), $this->ids($children));
        $this->get(admin_url('data/' . $name))->assertOk()->assertSee('mixneedle 1n');
        $this->get(admin_url('data/' . $parentTable->table_name . '/' . $parent->id))->assertOk();

        // a filter on the typed number (the free word search: StorageNewTableParityTest, JSON and typed side by side)
        $this->assertSame(1, $this->fresh($name)->getValueModel()->query()->where('value->amount', 7)->count());

        // edit
        /** @var CustomValue $edited */
        $edited = $this->fresh($name)->getValueModel()->find($value->id);
        $edited->setValue('amount', '8');
        $edited->save();
        /** @var CustomValue $again */
        $again = $this->fresh($name)->getValueModel()->find($value->id);
        $this->assertSame(8, intval($again->getValue('amount')));
        $this->assertSame($parent->id, intval($again->parent_id));

        // delete
        $again->delete();
        $this->assertNull($this->fresh($name)->getValueModel()->find($value->id));
    }

    public function testAJsonParentWithATypedChildManyToMany(): void
    {
        $parentTable = $this->fresh(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE_MANY_TO_MANY);
        $this->assertTrue(TableStorage::fresh($parentTable)->isJson(), 'the old table stays JSON');
        $name = 'hyb_mix_nn_' . substr(md5(uniqid('', true)), 0, 6);
        $child = $this->createChild($name);
        CustomRelation::create(['parent_custom_table_id' => $parentTable->id, 'child_custom_table_id' => $child->id, 'relation_type' => RelationType::MANY_TO_MANY]);
        $child = $this->fresh($name);

        $parents = $parentTable->getValueModel()->query()->take(2)->get();
        $this->assertCount(2, $parents);

        // create, and link it to two parents
        $value = $child->getValueModel();
        $value->setValue(['title' => 'mixneedle nn', 'amount' => '3']);
        $value->save();
        $pivot = CustomRelation::getRelationNamebyTables($parentTable, $child);
        foreach ($parents as $parent) {
            DB::table($pivot)->insert(['parent_id' => $parent->id, 'child_id' => $value->id]);
        }

        // list
        foreach ($parents as $parent) {
            $childIds = DB::table($pivot)->where('parent_id', $parent->id)->pluck('child_id')->all();
            $children = $this->fresh($name)->getValueModel()->query()->whereIn('id', $childIds)->get();
            $this->assertContains(intval($value->id), $this->ids($children));
            $this->get(admin_url('data/' . $parentTable->table_name . '/' . $parent->id))->assertOk();
        }
        $this->get(admin_url('data/' . $name))->assertOk()->assertSee('mixneedle nn');

        // edit
        /** @var CustomValue $edited */
        $edited = $this->fresh($name)->getValueModel()->find($value->id);
        $edited->setValue('title', 'mixneedle nn edited');
        $edited->save();
        /** @var CustomValue $again */
        $again = $this->fresh($name)->getValueModel()->find($value->id);
        $this->assertSame('mixneedle nn edited', $again->getValue('title'));

        // delete (to the trash, as on a JSON table); the pages of the parents still open
        $again->delete();
        $this->assertNull($this->fresh($name)->getValueModel()->find($value->id));
        foreach ($parents as $parent) {
            $this->get(admin_url('data/' . $parentTable->table_name . '/' . $parent->id))->assertOk();
        }
    }

    /**
     * Every way a table is created reads the same default (NewTableStorage), here the system setting (no .env):
     * the copy of a table and a pack of Feature management. The table screen, the template import, MCP and Studio:
     * StorageNewTableModeCreationTest.
     */
    public function testTheCopyFollowsTheSystemSetting(): void
    {
        config(['exment.storage_new_table_mode' => null]);
        System::storage_new_table_mode('column');
        $source = 'hyb_mix_src_' . substr(md5(uniqid('', true)), 0, 6);
        (new TemplateImporter())->setStorageMode(StorageMode::JSON)->import(['custom_tables' => [[
            'table_name' => $source, 'table_view_name' => $source, 'description' => '', 'options' => [],
            'custom_columns' => [['column_name' => 'title', 'column_view_name' => 'title', 'column_type' => ColumnType::TEXT, 'options' => []]],
        ]]]);
        $this->assertTrue(TableStorage::fresh($this->fresh($source))->isJson());

        $copy = 'hyb_mix_cp_' . substr(md5(uniqid('', true)), 0, 6);
        $this->post(admin_url('table/' . $this->fresh($source)->id . '/copy'), ['table_name' => $copy, 'table_view_name' => $copy])->assertOk();
        $storage = TableStorage::fresh($this->fresh($copy));
        $this->assertSame([StorageMode::PHYSICAL, PhysicalOnlyDefault::enabled() ? StorageState::CLEANED : StorageState::PHYSICAL_READ], [$storage->mode(), $storage->state()], 'the copy follows the setting');
        $this->assertTrue(TableStorage::fresh($this->fresh($source))->isJson(), 'the source does not change');
    }

    public function testAPackFollowsTheSystemSetting(): void
    {
        config(['exment.storage_new_table_mode' => null]);
        System::storage_new_table_mode('column');
        $before = CustomTable::query()->pluck('id')->all();
        \Exceedone\Exment\Services\FeaturePacks::install(\Exceedone\Exment\Services\Features::GENERAL_AFFAIRS);
        $notes = \Exceedone\Exment\Services\Storage\NewTableStorage::takeNotes();
        System::clearCache();
        $made = CustomTable::query()->whereNotIn('id', $before)->get();
        $this->assertGreaterThan(0, $made->count(), 'the pack made its tables');
        foreach ($made as $table) {
            $storage = TableStorage::fresh($table);
            // physical, or JSON with a note to the administrator (over a limit of the database, M3)
            $this->assertTrue($storage->mode() === StorageMode::PHYSICAL || array_key_exists($table->table_name, $notes), $table->table_name . ' follows the setting');
        }
    }

    /**
     * The tables a plugin creates (its setup imports a template) are JSON even when the site makes columns: a plugin may
     * read and write the JSON of its own tables straight (D-7). A plugin whose config.json says "storage_column_ready":
     * true (kept in its options by the installer), or that asks for the default of the site, gets the site's; one that
     * says it is ready but asks for "storage_mode": "json" keeps JSON; a table the user creates follows the site.
     */
    public function testAPluginCreatesJsonTablesUnlessItAsks(): void
    {
        require_once __DIR__ . '/../fixtures/StoragePluginProbe.php';
        config(['exment.storage_new_table_mode' => null]);
        System::storage_new_table_mode('column');
        $template = function (string $name): array {
            return ['custom_tables' => [[
                'table_name' => $name, 'table_view_name' => $name, 'description' => '', 'options' => [],
                'custom_columns' => [['column_name' => 'title', 'column_view_name' => 'title', 'column_type' => ColumnType::TEXT, 'options' => []]],
            ]]];
        };
        $suffix = substr(md5(uniqid('', true)), 0, 6);

        \App\Plugins\ExmentStorageProbe\StoragePluginProbe::import($template('hyb_plg_j_' . $suffix));
        $this->assertTrue(TableStorage::fresh($this->fresh('hyb_plg_j_' . $suffix))->isJson(), 'a plugin: JSON');

        \App\Plugins\ExmentStorageProbe\StoragePluginProbe::import($template('hyb_plg_c_' . $suffix), \Exceedone\Exment\Services\Storage\NewTableStorage::SITE_DEFAULT);
        $this->assertSame(StorageMode::PHYSICAL, TableStorage::fresh($this->fresh('hyb_plg_c_' . $suffix))->mode(), 'a plugin that asks: the site');

        (new TemplateImporter())->import($template('hyb_usr_c_' . $suffix));
        $this->assertSame(StorageMode::PHYSICAL, TableStorage::fresh($this->fresh('hyb_usr_c_' . $suffix))->mode(), 'the user: the site');

        // the plugin installed: what its config.json says decides
        $cases = [
            'n' => [['storage_column_ready' => null], StorageMode::JSON, 'installed, nothing said: JSON'],
            'r' => [['storage_column_ready' => true], StorageMode::PHYSICAL, 'ready: the site'],
            'o' => [['storage_column_ready' => true, 'storage_mode' => 'json'], StorageMode::JSON, 'ready, but asks for JSON: JSON'],
        ];
        $plugin = new \Exceedone\Exment\Model\Plugin();
        $plugin->plugin_name = 'ExmentStorageProbe';
        $plugin->plugin_view_name = 'Storage probe';
        $plugin->uuid = 'b6f0e3a2-3257-4c1d-9e8a-80a0c0d0e0f0';
        $plugin->author = 'Exment';
        $plugin->version = '1.0.0';
        $plugin->plugin_types = 'page';
        $plugin->active_flg = true;
        try {
            foreach ($cases as $key => [$options, $mode, $label]) {
                $plugin->options = $options;
                $plugin->save();
                \App\Plugins\ExmentStorageProbe\StoragePluginProbe::import($template('hyb_plg_' . $key . '_' . $suffix));
                $made = $this->fresh('hyb_plg_' . $key . '_' . $suffix);
                $this->assertSame($mode, TableStorage::fresh($made)->mode(), $label);

                // the plugin that created it is kept, and the page of the conversion warns unless the plugin is ready
                $this->assertSame($plugin->uuid, $made->getOption(\Exceedone\Exment\Services\Storage\PluginTableStorage::CREATOR_OPTION), $label . ': the creator is kept');
                $warning = \Exceedone\Exment\Services\Storage\PluginTableStorage::warning($made);
                if ($key === 'r') {
                    $this->assertNull($warning, 'ready: no warning');
                } else {
                    $this->assertSame(strval(exmtrans('storage_conversion.plugin_not_ready', ['plugin' => 'Storage probe'])), $warning, $label . ': warned');
                }
                $row = collect(app(\Exceedone\Exment\Services\Storage\StorageConversionStatus::class)->tables())->firstWhere('table_name', $made->table_name);
                $this->assertSame($warning, $row['plugin_warning'] ?? null, $label . ': the same in the list');
                $this->assertSame($warning, app(\Exceedone\Exment\Services\Storage\StorageConversionStatus::class)->table($made)['plugin_warning'], $label . ': and on the page of the table');
            }
            // a table the user created: no creator, no warning
            $userTable = $this->fresh('hyb_usr_c_' . $suffix);
            $this->assertNull($userTable->getOption(\Exceedone\Exment\Services\Storage\PluginTableStorage::CREATOR_OPTION));
            $this->assertNull(\Exceedone\Exment\Services\Storage\PluginTableStorage::warning($userTable));
            // a plugin with no row (the first imports above): nothing to keep
            $this->assertNull($this->fresh('hyb_plg_j_' . $suffix)->getOption(\Exceedone\Exment\Services\Storage\PluginTableStorage::CREATOR_OPTION));
        } finally {
            $plugin->delete();
        }
    }
}
