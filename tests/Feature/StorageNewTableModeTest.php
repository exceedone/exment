<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\StorageMode;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Exceptions\StorageConversionException;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\Storage\ConversionAvailability;
use Exceedone\Exment\Services\Storage\ConversionSwitch;
use Exceedone\Exment\Services\Storage\EnabledConversion;
use Exceedone\Exment\Services\Storage\NewTableStorage;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Services\Storage\UnavailableConversion;
use Exceedone\Exment\Services\TemplateImportExport\TemplateImporter;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The storage of new tables is decided in one place (NewTableStorage, ISS00064 M1) by one setting,
 * json | column (EXMENT_STORAGE_NEW_TABLE_MODE, else the system setting; json by default), and only while the typed columns are
 * offered. No DDL here: the creation itself is in StorageNewTableModeCreationTest (isolated database).
 */
class StorageNewTableModeTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        // EXMENT_TEST_FORCE_PHYSICAL_ONLY makes every table physical only and the conversion available: this file tests
        // the mode of new tables (JSON by default)
        if (\Exceedone\Exment\Services\Storage\PhysicalOnlyDefault::forcedForTests()) {
            $this->markTestSkipped('every table is physical only (EXMENT_TEST_FORCE_PHYSICAL_ONLY)');
        }
        $this->initAllTest();
        if (!TableStorage::installed()) {
            $this->markTestSkipped('the storage columns are not migrated');
        }
    }

    private function offered(bool $offered): void
    {
        $this->app->instance(ConversionAvailability::class, $offered ? new EnabledConversion() : new UnavailableConversion());
    }

    private function importMode(TemplateImporter $importer): string
    {
        $method = new \ReflectionMethod($importer, 'storageModeOfImport');
        $method->setAccessible(true);
        return strval($method->invoke($importer));
    }

    public function testFreshDefaultIsJson(): void
    {
        // EXMENT_STORAGE_NEW_TABLE_MODE is not set by default (the system settings decide), and nothing is saved there
        $this->assertNull(config('exment.storage_new_table_mode'), 'the default of EXMENT_STORAGE_NEW_TABLE_MODE');
        $this->assertNull(\Exceedone\Exment\Model\System::storedValue(NewTableStorage::SETTING));
        $this->offered(true);
        $this->assertSame(NewTableStorage::MODE_JSON, NewTableStorage::configuredMode());
        $this->assertSame(StorageMode::JSON, NewTableStorage::defaultMode());
        $this->assertSame(StorageMode::JSON, NewTableStorage::resolve(null));
        $this->assertSame(StorageMode::JSON, NewTableStorage::resolve(''));
        $this->assertSame(StorageMode::JSON, $this->importMode(new TemplateImporter()));
    }

    public function testColumnMakesNewTablesPhysicalWhileOffered(): void
    {
        $this->offered(true);
        foreach (['column', 'COLUMN', 'physical'] as $value) {
            config(['exment.storage_new_table_mode' => $value]);
            $this->assertSame(NewTableStorage::MODE_COLUMN, NewTableStorage::configuredMode(), $value);
            $this->assertSame(StorageMode::PHYSICAL, NewTableStorage::defaultMode(), $value);
            $this->assertSame(StorageMode::PHYSICAL, NewTableStorage::resolve(null), $value);
        }
        // what was chosen on the screen wins
        $this->assertSame(StorageMode::JSON, NewTableStorage::resolve(StorageMode::JSON));
        // an unknown value is "not chosen"
        $this->assertSame(StorageMode::PHYSICAL, NewTableStorage::resolve('something'));
        config(['exment.storage_new_table_mode' => 'something']);
        $this->assertSame(NewTableStorage::MODE_JSON, NewTableStorage::configuredMode());
    }

    public function testColumnIsIgnoredWhileTheSwitchesAreOff(): void
    {
        config(['exment.storage_new_table_mode' => 'column']);
        $this->offered(false);
        $this->assertSame(StorageMode::JSON, NewTableStorage::defaultMode());
        $this->assertSame(StorageMode::JSON, NewTableStorage::resolve(null));
        $this->assertSame(StorageMode::JSON, $this->importMode(new TemplateImporter()));
    }

    /**
     * The template import - and so every caller of import(): the template screen and console, the packs of
     * Feature management, MCP create_table, the templates of plugins - follows the setting; an explicit mode wins.
     */
    public function testTemplateImportFollowsTheSetting(): void
    {
        config(['exment.storage_new_table_mode' => 'column']);
        $this->offered(true);
        $this->assertSame(StorageMode::PHYSICAL, $this->importMode(new TemplateImporter()));
        $this->assertSame(StorageMode::JSON, $this->importMode((new TemplateImporter())->setStorageMode(StorageMode::JSON)));
        request()->merge(['storage_mode_request' => StorageMode::JSON]);
        $this->assertSame(StorageMode::JSON, $this->importMode(new TemplateImporter()), 'the choice of the import screen');
        request()->offsetUnset('storage_mode_request');

        config(['exment.storage_new_table_mode' => 'json']);
        $this->assertSame(StorageMode::JSON, $this->importMode(new TemplateImporter()));
        $this->assertSame(StorageMode::PHYSICAL, $this->importMode((new TemplateImporter())->setStorageMode(StorageMode::PHYSICAL)));
    }

    public function testApplyLeavesJsonAndSystemTablesAlone(): void
    {
        $this->offered(true);
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT);
        $this->assertNull(NewTableStorage::apply($table, StorageMode::JSON));
        $this->assertTrue(TableStorage::fresh($table)->isJson());

        $system = CustomTable::getEloquent(SystemTableName::USER);
        $this->assertNull(NewTableStorage::apply($system, StorageMode::PHYSICAL), 'R6: an existing system table (it holds rows) stays JSON');
        $this->assertTrue(TableStorage::fresh($system)->isJson());
    }

    public function testPhysicalAskedWhereNotOfferedIsRefused(): void
    {
        $this->offered(false);
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT);
        try {
            NewTableStorage::apply($table, StorageMode::PHYSICAL);
            $this->fail('physical must be refused while the typed columns are off');
        } catch (StorageConversionException $ex) {
            $this->assertSame(ConversionSwitch::unavailableMessage('custom_table.storage_mode_unavailable'), $ex->getMessage());
        }
        $this->assertTrue(TableStorage::fresh($table)->isJson());
    }
}
