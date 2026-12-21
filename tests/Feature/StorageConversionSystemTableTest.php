<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\ConversionAvailability;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;

/**
 * The page of the conversion never handles a system table, also by its address (8.0, owner 2026-12-18): the page of
 * the table and every action send the administrator back to the list with how the table is stored, and nothing
 * changes. A system table of an existing site stays JSON; one a new 8.0 site made with typed columns is kept so by
 * Exment ("back to JSON" would leave its typed columns behind).
 *
 * Runs in the storage jobs (JSON system tables, the conversion available) and in the job "systables" (the system
 * tables of a new site in typed columns).
 */
class StorageConversionSystemTableTest extends FeatureTestBase
{
    /** Every action of the page (RouteServiceProvider). */
    protected const ACTIONS = ['provision', 'dualwrite', 'backfill', 'verify', 'await_confirmation', 'cutover', 'cancel', 'rollback',
        'cleanup', 'deprovision', 'auto_index', 'initialize', 'cancel_initialize', 'reconcile', 'retry', 'requeue'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        // the storage jobs (an isolated database: the conversion is allowed there) or a site where it is on (the job
        // "systables": the defaults of a new 8.0 site); elsewhere the page answers 404 to everyone
        $isolated = \Exceedone\Exment\Tests\Support\IsolatedConversionExecutionProvider::guardsPass($this->app) && app()->environment('testing');
        if (!TableStorage::installed() || !($isolated || app(ConversionAvailability::class)->isAvailable())) {
            $this->markTestSkipped('the conversion is not available on this site: the page answers 404 to everyone');
        }
        $this->app->instance(ConversionAvailability::class, new class () implements ConversionAvailability {
            public function isAvailable(): bool
            {
                return true;
            }

            public function missing(): array
            {
                return [];
            }
        });
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        System::clearRequestSession();
    }

    /**
     * @return array<string, mixed>
     */
    protected function snapshot(CustomTable $table): array
    {
        return [
            'storage' => TableStorage::fresh($table)->toArray(),
            'transitions' => DB::table('custom_table_storage_transitions')->where('custom_table_id', $table->id)->count(),
            'columns' => \Schema::getColumnListing(getDBTableName($table)),
            'jobs' => DB::getSchemaBuilder()->hasTable('jobs') ? DB::table('jobs')->count() : 0,
        ];
    }

    public function testTheSystemTablesAreNeverHandledByThePage(): void
    {
        foreach ([SystemTableName::USER, SystemTableName::ORGANIZATION, SystemTableName::COMMENT, SystemTableName::MAIL_TEMPLATE] as $name) {
            System::clearCache();
            $table = CustomTable::getEloquent($name);
            $this->assertInstanceOf(CustomTable::class, $table, $name);
            $before = $this->snapshot($table);
            $expected = strval(exmtrans('storage_conversion.' . (TableStorage::fresh($table)->isJson() ? 'system_table_json' : 'system_table_column')));

            // the page of the table: back to the list, with how it is stored
            $this->get(admin_url('storage_conversion/' . $table->id))->assertRedirect(admin_url('storage_conversion'));
            $this->assertStringContainsString($expected, json_encode(session('toastr'), JSON_UNESCAPED_UNICODE) ?: '', $name);
            session()->forget('toastr');

            // every action: refused the same way, nothing changes
            foreach (static::ACTIONS as $action) {
                $this->post(admin_url('storage_conversion/' . $table->id . '/' . $action), [
                    'confirm_table_name' => $table->table_name, 'attest_measures' => 'x', 'confirm_l5' => '1',
                ])->assertRedirect(admin_url('storage_conversion'));
                session()->forget('toastr');
            }
            $this->assertSame($before, $this->snapshot($table), "$name: nothing changed");
        }

        // a table of the users still opens
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT);
        $this->assertInstanceOf(CustomTable::class, $table);
        $this->get(admin_url('storage_conversion/' . $table->id))->assertOk();
    }
}
