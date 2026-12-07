<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\DataImportExport\Providers\Import\DefaultTableProvider;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Lookup\InvoiceCheck;
use Exceedone\Exment\Services\Lookup\Lookup;
use Exceedone\Exment\Services\Studio\BlankFormBuilder;
use Exceedone\Exment\Tests\TestDefine;
use Exceedone\Exment\Tests\TestTrait;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\MessageBag;

/**
 * The check of an invoice registration number asks the Web-API of the National Tax Agency on a
 * save on the screen, and not for each record of an import (only for a record whose number
 * changes). HTTP fakes only (*.invalid).
 *
 * Making a table creates its data table (DDL), which a test transaction cannot roll back, so the
 * test deletes the table it made.
 */
class InvoiceCheckBatchTest extends FeatureTestBase
{
    use TestTrait;

    protected const TABLE = 'invoice_batch_check';
    protected const INVOICE = 'https://invoice.example.invalid/1';
    protected const APP_ID = 'APPID-BATCH-0001';

    /** @var mixed the features of the site before the test */
    protected $features;

    /** @var mixed the application ID of the site before the test */
    protected $appId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        Http::preventStrayRequests();
        config([
            'exment.features_locked' => '',
            'exment.lookup.invoice_api_url' => static::INVOICE,
        ]);
        // not in a transaction (the table is made): the settings of the site are put back in tearDown()
        $this->features = System::features();
        $this->appId = System::lookup_nta_app_id();
        Features::save([
            Lookup::INVOICE_FEATURE => ['enabled' => true, 'role_groups' => null],
        ]);
        System::lookup_nta_app_id(static::APP_ID);
        System::clearRequestSession();
        System::clearCache();
        Features::reset();
        Cache::flush();
        InvoiceCheck::reset();
        Http::fake([
            static::INVOICE . '/num?*' => Http::response(strval(file_get_contents(exment_package_path('tests/fixtures/lookup/invoice_not_found.json'))), 200, ['Content-Type' => 'application/json']),
        ]);
    }

    protected function tearDown(): void
    {
        System::clearRequestSession();
        CustomTable::where('table_name', static::TABLE)->first()?->delete();
        // the features of the site as they were (all of them: System::features() replaces the whole)
        System::features($this->features);
        System::lookup_nta_app_id($this->appId);
        System::clearCache();
        Features::reset();
        parent::tearDown();
    }

    /**
     * @param string $mode the mode of the check: 'block' (the save is stopped) or 'warn'
     */
    protected function makeTable(string $mode = 'block'): CustomTable
    {
        $table = BlankFormBuilder::build(BlankFormBuilder::normalize([
            'table_view_name' => 'invoice batch check',
            'table_name' => static::TABLE,
            'fields' => [
                ['type' => ColumnType::TEXT, 'label' => 'Invoice', 'column_name' => 'invoice_no'],
            ],
        ]));
        $column = CustomColumn::where('custom_table_id', $table->id)->where('column_name', 'invoice_no')->firstOrFail();
        $column->setOption('invoice_check', '1');
        $column->setOption('invoice_check_mode', $mode);
        $column->save();
        System::clearRequestSession();
        return CustomTable::getEloquent($table->id);
    }

    /**
     * @param array<int, array<int, mixed>> $rows the rows of the data (id, invoice_no)
     * @return array<mixed> the errors
     */
    protected function validateImport(CustomTable $table, array $rows): array
    {
        System::clearRequestSession();
        $provider = new DefaultTableProvider(['custom_table' => $table, 'primary_key' => 'id']);
        // the first row: the keys, the second: the names (skipped), then the data
        $raw = array_merge([['id', 'value.invoice_no'], ['ID', 'Invoice']], $rows);
        [, $errors] = $provider->validateImportData($provider->getDataObject($raw, []));
        return $errors;
    }

    public function testAnImportDoesNotAskTheWebApi(): void
    {
        $table = $this->makeTable();

        // new records: not asked (a number not registered is not found out)
        $errors = $this->validateImport($table, [['', 'T7000012050002'], ['', 'T7000012050002']]);
        $this->assertSame([], $errors);
        // checked offline still: the form
        $errors = $this->validateImport($table, [['', 'T123']]);
        $this->assertNotEmpty($errors);
        Http::assertNothingSent();

        // a record with the same number: not asked
        $record = $table->getValueModel();
        $record->setValue('invoice_no', 'T7000012050002');
        $record->save();
        $errors = $this->validateImport($table, [[$record->id, 'T7000012050002']]);
        $this->assertSame([], $errors);
        Http::assertNothingSent();

        // a record whose number changes: asked, and stopped
        $errors = $this->validateImport($table, [[$record->id, 'T8000012050001']]);
        $this->assertNotEmpty($errors);
        Http::assertSentCount(1);
    }

    public function testASaveOnTheScreenAsksTheWebApi(): void
    {
        $table = $this->makeTable();
        $before = $table->getValueModel()->newQuery()->count();

        System::clearRequestSession();
        $this->post(admin_urls('data', static::TABLE), ['value' => ['invoice_no' => 'T7000012050002']]);
        Http::assertSentCount(1);

        System::clearRequestSession();
        $this->assertSame($before, CustomTable::getEloquent($table->id)->getValueModel()->newQuery()->count(), 'not registered: not saved');
    }

    public function testAWarningIsShownAfterTheSave(): void
    {
        $table = $this->makeTable('warn');
        $before = $table->getValueModel()->newQuery()->count();

        System::clearRequestSession();
        $response = $this->post(admin_urls('data', static::TABLE), ['value' => ['invoice_no' => 'T7000012050002']]);
        $this->assertGreaterThan(0, Http::recorded()->count(), 'the Web-API is asked');

        // the warning is a box on the page after the save (a flash), not a toastr: the toastr of
        // the form ("saved") would take the place of it
        $response->assertSessionHas('warning');
        $warning = \Exceedone\Exment\Tests\SessionBags::messages('warning');
        $this->assertInstanceOf(MessageBag::class, $warning);
        $this->assertSame(strval(exmtrans('lookup.features.invoice')), $warning->first('title'));
        $message = strval($warning->first('message'));
        $this->assertStringContainsString('T7000012050002', $message);
        $this->assertStringContainsString(strval(exmtrans('lookup.notice.invoice')), $message, 'the notice of the National Tax Agency');

        System::clearRequestSession();
        $this->assertSame($before + 1, CustomTable::getEloquent($table->id)->getValueModel()->newQuery()->count(), 'a warning only: saved');
    }
}
