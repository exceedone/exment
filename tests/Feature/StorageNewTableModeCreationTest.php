<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\StorageMode;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Mcp\TableBuilder;
use Exceedone\Exment\Exceptions\StorageConversionException;
use Exceedone\Exment\Services\Storage\ConversionAvailability;
use Exceedone\Exment\Services\Storage\EnabledConversion;
use Exceedone\Exment\Services\Storage\NewTableStorage;
use Exceedone\Exment\Services\Storage\PhysicalOnlyDefault;
use Exceedone\Exment\Services\Storage\PhysicalSchemaManager;
use Exceedone\Exment\Services\Storage\PhysicalTableInitializer;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Services\TemplateImportExport\TemplateImporter;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;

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

    private function uniqueName(string $prefix): string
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
        $json = $this->uniqueName('hyb_nt_scr_j');
        $this->post(admin_url('table'), ['table_name' => $json, 'table_view_name' => $json, 'options' => []]);
        $this->assertSame([StorageMode::JSON, StorageState::JSON], $this->modeOf($json), 'fresh default: JSON');

        config(['exment.storage_new_table_mode' => 'column']);
        $physical = $this->uniqueName('hyb_nt_scr_c');
        $this->post(admin_url('table'), ['table_name' => $physical, 'table_view_name' => $physical, 'options' => []]);
        $this->assertSame([StorageMode::PHYSICAL, PhysicalOnlyDefault::enabled() ? StorageState::CLEANED : StorageState::PHYSICAL_READ], $this->modeOf($physical), 'column: a new table is physical');

        // JSON chosen on the screen wins over the setting
        $chosen = $this->uniqueName('hyb_nt_scr_x');
        $this->post(admin_url('table'), ['table_name' => $chosen, 'table_view_name' => $chosen, 'options' => [], 'storage_mode_request' => StorageMode::JSON]);
        $this->assertSame([StorageMode::JSON, StorageState::JSON], $this->modeOf($chosen));

        // an existing table is never changed by the setting (edit)
        $this->assertSame([StorageMode::JSON, StorageState::JSON], $this->modeOf($json));
    }

    public function testTheTemplateImportFollowsTheSetting(): void
    {
        config(['exment.storage_new_table_mode' => 'column']);
        $name = $this->uniqueName('hyb_nt_tpl_');
        (new TemplateImporter())->import($this->templateJson($name, [['a', ColumnType::TEXT], ['n', ColumnType::INTEGER]]));
        $this->assertSame([StorageMode::PHYSICAL, PhysicalOnlyDefault::enabled() ? StorageState::CLEANED : StorageState::PHYSICAL_READ], $this->modeOf($name));

        config(['exment.storage_new_table_mode' => 'json']);
        $json = $this->uniqueName('hyb_nt_tpl_j');
        (new TemplateImporter())->import($this->templateJson($json, [['a', ColumnType::TEXT]]));
        $this->assertSame([StorageMode::JSON, StorageState::JSON], $this->modeOf($json));
    }

    public function testMcpCreateTableFollowsTheSetting(): void
    {
        config(['exment.storage_new_table_mode' => 'column']);
        $name = $this->uniqueName('hyb_nt_mcp_');
        $plan = TableBuilder::plan(['table' => $name, 'label' => 'mcp', 'columns' => [
            ['name' => 'title', 'label' => 'title', 'type' => 'text'],
            ['name' => 'amount', 'label' => 'amount', 'type' => 'integer'],
        ]]);
        TableBuilder::create($plan, LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $this->assertSame([StorageMode::PHYSICAL, PhysicalOnlyDefault::enabled() ? StorageState::CLEANED : StorageState::PHYSICAL_READ], $this->modeOf($name));

        // a record made afterwards goes to the typed columns and reads back
        $table = $this->fresh($name);
        $saved = $table->getValueModel()->setValue(['title' => 't', 'amount' => '7']);
        $saved->save();
        /** @var \Exceedone\Exment\Model\CustomValue $found */
        $found = $this->fresh($name)->getValueModel()->find($saved->id);
        $this->assertSame(7, intval($found->getValue('amount')));
    }

    /**
     * 22 searched file columns: 22 x 3,074 bytes > 65,535 as varchar(768), so without the mediumtext of a full row (with
     * it, only about 190 columns are over the limit).
     *
     * @return array<int, array<int, mixed>>
     */
    private function overTheRowSize(): array
    {
        config(['exment.storage_unsearched_as_text' => false]);
        $columns = [];
        for ($i = 1; $i <= 22; $i++) {
            $columns[] = ["f$i", ColumnType::FILE, ['index_enabled' => '1']];
        }
        return $columns;
    }

    /**
     * M3: a new table over a limit of the database is created as JSON instead of being refused, the
     * administrator is told, and the storage history of the table keeps why.
     */
    public function testATableOverTheLimitsIsCreatedAsJsonAndTheAdministratorIsTold(): void
    {
        if (PhysicalSchemaManager::driverFamily() === 'sqlsrv') {
            $this->markTestSkipped('the row size limit of this test is the one of MySQL / MariaDB');
        }
        config(['exment.storage_new_table_mode' => 'column']);
        NewTableStorage::takeNotes();
        $name = $this->uniqueName('hyb_nt_big_');
        (new TemplateImporter())->import($this->templateJson($name, $this->overTheRowSize()));

        $table = $this->fresh($name);
        $this->assertInstanceOf(CustomTable::class, $table, 'the table was created, not refused');
        $this->assertSame([StorageMode::JSON, StorageState::JSON], $this->modeOf($name));
        $this->assertCount(22, $table->custom_columns_cache);

        $notes = NewTableStorage::takeNotes();
        $this->assertArrayHasKey($name, $notes, 'a note for the administrator');
        $this->assertStringContainsString(exmtrans('custom_table.storage_mode_fallback_reasons.row_size_exceeded'), $notes[$name]);

        $audit = DB::table('custom_table_storage_transitions')->where('custom_table_id', $table->id)->orderByDesc('id')->first();
        $this->assertNotNull($audit, 'the storage history keeps it');
        $details = json_decode(strval($audit->attestation), true);
        $this->assertIsArray($details);
        $this->assertSame('created_as_json', $details['operation'] ?? null);
        $this->assertContains('row_size_exceeded', $details['reasons'] ?? []);

        // a table within the limits is still physical, with no note
        $small = $this->uniqueName('hyb_nt_small_');
        (new TemplateImporter())->import($this->templateJson($small, [['f1', ColumnType::FILE], ['n', ColumnType::INTEGER]]));
        $this->assertSame([StorageMode::PHYSICAL, PhysicalOnlyDefault::enabled() ? StorageState::CLEANED : StorageState::PHYSICAL_READ], $this->modeOf($small));
        $this->assertSame([], NewTableStorage::takeNotes());
    }

    /**
     * Studio (a blank form) makes its columns one by one: the storage is decided once they are all there, so a
     * table over the limits is made as JSON (not refused half way by an ALTER), and one within them is physical.
     */
    public function testStudioDecidesWithAllItsColumns(): void
    {
        if (PhysicalSchemaManager::driverFamily() === 'sqlsrv') {
            $this->markTestSkipped('the row size limit of this test is the one of MySQL / MariaDB');
        }
        config(['exment.storage_new_table_mode' => 'column']);
        NewTableStorage::takeNotes();
        // a blank form has no searched files: files of varchar(768), as a searched one, so that 22 are over the limit
        config(['exment.storage_unsearched_as_text' => false]);
        $fields = function (int $files) {
            $out = [['type' => ColumnType::TEXT, 'label' => 'title', 'column_name' => 'title']];
            for ($i = 1; $i <= $files; $i++) {
                $out[] = ['type' => ColumnType::FILE, 'label' => "f$i", 'column_name' => "f$i"];
            }
            return $out;
        };

        $big = $this->uniqueName('hyb_nt_sf_');
        $table = \Exceedone\Exment\Services\Studio\BlankFormBuilder::build(\Exceedone\Exment\Services\Studio\BlankFormBuilder::normalize([
            'table_view_name' => $big, 'table_name' => $big, 'fields' => $fields(22),
        ]));
        $this->assertSame([StorageMode::JSON, StorageState::JSON], $this->modeOf($big), 'over the limits: JSON, not refused');
        $this->assertCount(23, $this->fresh($big)->custom_columns_cache);
        $this->assertArrayHasKey($big, NewTableStorage::takeNotes(), 'the administrator is told');
        $this->assertSame((int)$table->id, (int)$this->fresh($big)->id);

        $small = $this->uniqueName('hyb_nt_ss_');
        \Exceedone\Exment\Services\Studio\BlankFormBuilder::build(\Exceedone\Exment\Services\Studio\BlankFormBuilder::normalize([
            'table_view_name' => $small, 'table_name' => $small, 'fields' => $fields(2),
        ]));
        $this->assertSame([StorageMode::PHYSICAL, PhysicalOnlyDefault::enabled() ? StorageState::CLEANED : StorageState::PHYSICAL_READ], $this->modeOf($small));
        $this->assertSame([], NewTableStorage::takeNotes());
    }

    /** M3 is for new tables only: the initializer itself still refuses a table over the limits, and changes nothing. */
    public function testTheInitializerItselfStillRefusesOverTheLimits(): void
    {
        if (PhysicalSchemaManager::driverFamily() === 'sqlsrv') {
            $this->markTestSkipped('the row size limit of this test is the one of MySQL / MariaDB');
        }
        config(['exment.storage_new_table_mode' => 'json']);
        $name = $this->uniqueName('hyb_nt_ref_');
        (new TemplateImporter())->import($this->templateJson($name, $this->overTheRowSize()));
        try {
            app(PhysicalTableInitializer::class)->initialize($this->fresh($name), 1);
            $this->fail('the initializer must refuse a table over the limits');
        } catch (StorageConversionException $ex) {
            $this->assertStringContainsString('cannot be created as physical', $ex->getMessage());
        }
        $this->assertSame([StorageMode::JSON, StorageState::JSON], $this->modeOf($name));
    }
}
