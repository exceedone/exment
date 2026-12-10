<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\StorageMode;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Mcp\TableBuilder;
use Exceedone\Exment\Services\Storage\ConversionAvailability;
use Exceedone\Exment\Services\Storage\EnabledConversion;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Services\TemplateImportExport\TemplateImporter;
use Exceedone\Exment\Tests\TestDefine;

/**
 * New tables follow EXMENT_STORAGE_NEW_TABLE_MODE on every way they are created (ISS00064 M1): the table
 * screen, the template import, MCP create_table. ISOLATED test database only (DDL, not transactional),
 * like StoragePhysicalCreationTest; the typed columns are offered by the test binding.
 */
class StorageNewTableModeCreationTest extends FeatureTestBase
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
        config(['queue.default' => 'sync']);
        $this->actingAs(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
        System::clearRequestSession();
    }

    private function fresh(string $name): CustomTable
    {
        System::clearCache();
        System::clearRequestSession();
        return CustomTable::getEloquent($name);
    }

    /** @return array{0: string, 1: string} mode, state */
    private function modeOf(string $name): array
    {
        $storage = TableStorage::fresh($this->fresh($name));
        return [$storage->mode(), $storage->state()];
    }

    private function name(string $prefix): string
    {
        return $prefix . substr(md5(uniqid('', true)), 0, 6);
    }

    /**
     * @param array<int, array<int, mixed>> $columns [name, type, options]
     * @return array<string, mixed>
     */
    private function templateJson(string $table, array $columns): array
    {
        return ['custom_tables' => [[
            'table_name' => $table,
            'table_view_name' => $table,
            'description' => '',
            'options' => ['search_enabled' => 1],
            'custom_columns' => array_map(function ($c) {
                return ['column_name' => $c[0], 'column_view_name' => $c[0], 'column_type' => $c[1], 'options' => $c[2] ?? []];
            }, $columns),
        ]]];
    }

    public function testTheTableScreenFollowsTheSetting(): void
    {
        config(['exment.storage_new_table_mode' => 'json']);
        $json = $this->name('hyb_nt_scr_j');
        $this->post(admin_url('table'), ['table_name' => $json, 'table_view_name' => $json, 'options' => []]);
        $this->assertSame([StorageMode::JSON, StorageState::JSON], $this->modeOf($json), 'fresh default: JSON');

        config(['exment.storage_new_table_mode' => 'column']);
        $physical = $this->name('hyb_nt_scr_c');
        $this->post(admin_url('table'), ['table_name' => $physical, 'table_view_name' => $physical, 'options' => []]);
        $this->assertSame([StorageMode::PHYSICAL, StorageState::PHYSICAL_READ], $this->modeOf($physical), 'column: a new table is physical');

        // JSON chosen on the screen wins over the setting
        $chosen = $this->name('hyb_nt_scr_x');
        $this->post(admin_url('table'), ['table_name' => $chosen, 'table_view_name' => $chosen, 'options' => [], 'storage_mode_request' => StorageMode::JSON]);
        $this->assertSame([StorageMode::JSON, StorageState::JSON], $this->modeOf($chosen));

        // an existing table is never changed by the setting (edit)
        $this->assertSame([StorageMode::JSON, StorageState::JSON], $this->modeOf($json));
    }

    public function testTheTemplateImportFollowsTheSetting(): void
    {
        config(['exment.storage_new_table_mode' => 'column']);
        $name = $this->name('hyb_nt_tpl_');
        (new TemplateImporter())->import($this->templateJson($name, [['a', ColumnType::TEXT], ['n', ColumnType::INTEGER]]));
        $this->assertSame([StorageMode::PHYSICAL, StorageState::PHYSICAL_READ], $this->modeOf($name));

        config(['exment.storage_new_table_mode' => 'json']);
        $json = $this->name('hyb_nt_tpl_j');
        (new TemplateImporter())->import($this->templateJson($json, [['a', ColumnType::TEXT]]));
        $this->assertSame([StorageMode::JSON, StorageState::JSON], $this->modeOf($json));
    }

    public function testMcpCreateTableFollowsTheSetting(): void
    {
        config(['exment.storage_new_table_mode' => 'column']);
        $name = $this->name('hyb_nt_mcp_');
        $plan = TableBuilder::plan(['table' => $name, 'label' => 'mcp', 'columns' => [
            ['name' => 'title', 'label' => 'title', 'type' => 'text'],
            ['name' => 'amount', 'label' => 'amount', 'type' => 'integer'],
        ]]);
        TableBuilder::create($plan, LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $this->assertSame([StorageMode::PHYSICAL, StorageState::PHYSICAL_READ], $this->modeOf($name));

        // a record made afterwards goes to the typed columns and reads back
        $table = $this->fresh($name);
        $saved = $table->getValueModel()->setValue(['title' => 't', 'amount' => '7']);
        $saved->save();
        $this->assertSame(7, intval($this->fresh($name)->getValueModel()->find($saved->id)->getValue('amount')));
    }
}
