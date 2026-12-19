<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\ConversionAvailability;
use Exceedone\Exment\Services\Storage\DrainAttestation;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Services\Storage\UnavailableConversion;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * Stage B block 5 management screen through the HTTP kernel (isolated database).
 * The production binding (UnavailableConversion) is kept except where a test binds execution.
 */
class StorageConversionHttpTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        // these tests are about the production binding (UnavailableConversion). A test host that runs the
        // storage integration binds execution (IsolatedConversionExecutionProvider, EXMENT_TEST_ENABLE_CONVERSION=1):
        // the screens then say something else, and the tests that post would dirty the database (ISS00064 H-05)
        if (!(app(ConversionAvailability::class) instanceof UnavailableConversion)) {
            $this->markTestSkipped('conversion execution is bound by the test host (EXMENT_TEST_ENABLE_CONVERSION=1); this test needs the production binding');
        }
        $this->initAllTest();
    }

    private function asUser(string $login): void
    {
        app('auth')->forgetGuards();
        System::clearRequestSession();
        $this->actingAs(LoginUser::find($login), 'admin');
    }

    private function editTable(): CustomTable
    {
        return CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT);
    }

    /**
     * The site as one that never used the conversion (rolled back with the test): no history, every table JSON.
     * A test before (DDL commits) may have left a converted table or a history.
     */
    private function neverUsed(): void
    {
        \DB::table('custom_table_storage_transitions')->delete();
        \DB::table('custom_table_storage_runs')->delete();
        \DB::table('custom_tables')->update(['storage_state' => 'json', 'storage_mode' => 'json']);
    }

    /** Something of the conversion in the history of the site (rolled back with the test). */
    private function usedOnce(int $tableId): void
    {
        \DB::table('custom_table_storage_transitions')->insert(['custom_table_id' => $tableId, 'from_state' => 'json', 'to_state' => 'json', 'from_generation' => 0, 'to_generation' => 0, 'created_at' => now()]);
    }

    /**
     * Off by default, also by the address: a site that never used the conversion gets 404 for the pages and the
     * actions. Once the site has something of it (here a step in its history) the pages open and say what is off.
     */
    public function testAdminPagesRenderAndReportUnavailableExecution(): void
    {
        // the server stops it (EXMENT_STORAGE_CONVERSION_ENABLED=false): not set, MySQL / MariaDB leave it to Feature management
        config(['exment.storage_conversion_enabled' => false]);
        $this->asUser(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->neverUsed();
        $this->get(admin_url('storage_conversion'))->assertStatus(404);
        $this->get(admin_url('storage_conversion/' . $this->editTable()->id))->assertStatus(404);

        $this->usedOnce((int)$this->editTable()->id);
        $index = $this->get(admin_url('storage_conversion'));
        $index->assertStatus(200);
        $index->assertSee(exmtrans('storage_conversion.execution_unavailable'));
        // the page says which switch is off, and nothing of the development
        $index->assertSee(exmtrans('storage_conversion.missing_server_switch'));
        $index->assertDontSee(exmtrans('storage_conversion.missing_raw_writer_enforcement'));
        $index->assertDontSee(exmtrans('storage_conversion.missing_integration_verification'));

        $show = $this->get(admin_url('storage_conversion/' . $this->editTable()->id));
        $show->assertStatus(200);
        $show->assertSee(exmtrans('storage_conversion.preflight'));
        $show->assertSee('name="_token"', false);
        $show->assertSee('disabled', false);
    }

    /**
     * Every action of the controller refuses a non-system user with 403 before anything else.
     * Called directly (as SafetyCheckAdminPageTest does): Exment's 403 page ends the process
     * inside the HTTP test kernel.
     */
    public function testNonAdminIsRefused(): void
    {
        $this->asUser(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $controller = new \Exceedone\Exment\Controllers\StorageConversionController();
        $id = $this->editTable()->id;
        $request = \Illuminate\Http\Request::create('/', 'POST');
        $calls = [
            'index' => function () use ($controller, $request) {
                return $controller->index($request, new \ExmentAdminCore\Admin\Layout\Content());
            },
            'show' => function () use ($controller, $request, $id) {
                return $controller->show($request, new \ExmentAdminCore\Admin\Layout\Content(), $id);
            },
        ];
        foreach (['provision', 'dualwrite', 'backfill', 'verify', 'awaitConfirmation', 'cutover', 'cancel', 'rollback', 'cleanup', 'deprovision'] as $action) {
            $calls[$action] = function () use ($controller, $request, $id, $action) {
                return $controller->$action($request, $id);
            };
        }
        foreach ($calls as $name => $call) {
            try {
                $call();
                $this->fail("$name: a non-system user must be refused");
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                $this->assertSame(403, $e->getStatusCode(), $name);
            }
        }
        $this->assertTrue(TableStorage::fresh($this->editTable())->isJson());
    }

    /**
     * The system menu entry: selectable on the menu screen (ja/en label), visible to a system
     * administrator, hidden from a user without system permission; the route keeps its own gate.
     */
    public function testMenuEntryAuthorization(): void
    {
        $this->assertSame('storage_conversion', \Exceedone\Exment\Model\Define::MENU_SYSTEM_DEFINITION['storage_conversion']['uri']);
        $controller = new \Exceedone\Exment\Controllers\MenuController();
        $options = new \ReflectionMethod($controller, 'getMenuType');
        $options->setAccessible(true);
        $list = $options->invoke($controller, \Exceedone\Exment\Enums\MenuType::SYSTEM, false);
        $this->assertArrayHasKey('storage_conversion', $list);
        foreach (['ja', 'en'] as $locale) {
            app()->setLocale($locale);
            $this->assertNotSame('menu.system_definitions.storage_conversion', exmtrans('menu.system_definitions.storage_conversion'));
        }

        $item = ['uri' => 'storage_conversion', 'menu_type' => \Exceedone\Exment\Enums\MenuType::SYSTEM];
        $this->asUser(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->assertTrue(\Exment::user()->visible($item), 'system administrator sees the entry');
        $this->asUser(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $this->assertFalse(\Exment::user()->visible($item), 'user without system permission does not');

        // off by default: the address is blocked too (404) on a site that never used the conversion
        $this->asUser(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->neverUsed();
        $this->get(admin_url('storage_conversion'))->assertStatus(404);
        // a site that used it: the page opens and reports execution as unavailable
        $this->usedOnce((int)$this->editTable()->id);
        $this->get(admin_url('storage_conversion'))->assertStatus(200)->assertSee(exmtrans('storage_conversion.execution_unavailable'));
    }

    public function testPostWhileUnavailableDoesNothing(): void
    {
        $this->asUser(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $table = $this->editTable();
        // a site that never used the conversion: every action is blocked by its address (404)
        $this->neverUsed();
        foreach (['provision', 'dualwrite', 'cancel', 'cutover', 'rollback', 'cleanup', 'deprovision', 'initialize'] as $action) {
            $this->post(admin_url("storage_conversion/{$table->id}/$action"))->assertStatus(404);
        }
        $this->assertTrue(TableStorage::fresh($table)->isJson());
        $this->assertSame(0, \DB::table('custom_table_storage_runs')->count());
        $this->assertSame(0, \DB::table('custom_table_storage_transitions')->count());

        // a site that used it: the actions are refused by the controller (back to the page), nothing is done
        $this->usedOnce((int)$table->id);
        foreach (['provision', 'dualwrite', 'cancel', 'cutover', 'rollback', 'cleanup', 'deprovision'] as $action) {
            $this->post(admin_url("storage_conversion/{$table->id}/$action"))->assertRedirect(admin_url('storage_conversion/' . $table->id));
        }
        $this->assertTrue(TableStorage::fresh($table)->isJson());
        $this->assertSame(0, \DB::table('custom_table_storage_runs')->count());
        $this->assertSame(1, \DB::table('custom_table_storage_transitions')->count());
    }

    public function testAvailableActionsAreRecheckedByServices(): void
    {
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
        $this->asUser(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $table = $this->editTable();
        $attest = [];
        foreach (DrainAttestation::REQUIRED as $code) {
            $attest['attest_' . $code] = '1';
        }
        // a confirmation for a run / version that does not exist, on a table not awaiting confirmation
        $this->post(admin_url("storage_conversion/{$table->id}/cutover"), $attest + ['confirm_l5' => '1', 'run_id' => 999999, 'generation' => 0, 'report_version' => 'stale', 'attest_measures' => 'x'])
            ->assertRedirect();
        $this->post(admin_url("storage_conversion/{$table->id}/rollback"), $attest + ['attest_measures' => 'x'])->assertRedirect();
        $this->post(admin_url("storage_conversion/{$table->id}/cleanup"), ['confirm_table_name' => 'wrong'])->assertRedirect();
        $this->assertTrue(TableStorage::fresh($table)->isJson(), 'every refused action left the table untouched');
        // system table (R6) refused by the services even when available
        $user = CustomTable::getEloquent('user');
        $this->post(admin_url("storage_conversion/{$user->id}/dualwrite"))->assertRedirect();
        $this->assertTrue(TableStorage::fresh($user)->isJson());
    }

    public function testPostRoutesCarryCsrfAndTheMiddlewareRejectsMissingTokens(): void
    {
        $route = app('router')->getRoutes()->match(\Illuminate\Http\Request::create(admin_url('storage_conversion/1/cutover'), 'POST'));
        $middleware = app('router')->gatherRouteMiddleware($route);
        $this->assertContains(\Exceedone\Exment\Middleware\VerifyCsrfToken::class, $middleware);

        // Laravel skips CSRF while running unit tests; the same middleware with that switch off
        $csrf = new class (app(), app('encrypter')) extends \Exceedone\Exment\Middleware\VerifyCsrfToken {
            protected function runningUnitTests()
            {
                return false;
            }
        };
        $request = \Illuminate\Http\Request::create(admin_url('storage_conversion/1/cutover'), 'POST');
        $request->setLaravelSession(app('session.store'));
        $this->expectException(\Illuminate\Session\TokenMismatchException::class);
        $csrf->handle($request, function () {
            return response('passed');
        });
    }

    /**
     * Every branch of the detail view compiles (state-dependent forms, L5 report, runs, lifecycle).
     */
    public function testDetailViewCompilesForEveryState(): void
    {
        $this->asUser(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $table = $this->editTable();
        foreach (['json', 'provisioned', 'dualwrite', 'backfilling', 'verifying', 'awaiting_confirmation', 'physical_read', 'failed'] as $state) {
            $html = view('exment::storage-conversion.show', [
                'execution' => ['available' => $state !== 'json', 'missing' => ['integration_verification'], 'driver' => 'mariadb', 'installed' => true],
                'table' => $table,
                'status' => [
                    'storage' => ['mode' => $state === 'physical_read' ? 'physical' : 'json', 'state' => $state, 'generation' => 2],
                    'preflight' => ['eligible' => false, 'blockers' => [['code' => 'row_size_exceeded', 'message' => 'm']], 'warnings' => [['code' => 'driver_unverified', 'message' => 'w']], 'dependencies' => ['D-3' => 'x'], 'plan_error' => null],
                    'plan' => null,
                    'runs' => ['verify' => ['id' => 3, 'status' => 'completed', 'result' => 'passed', 'boundary_id' => 9, 'checkpoint_id' => 9, 'pending' => 0, 'counts' => ['rows' => 9], 'error' => 'RuntimeException 0', 'started_at' => null, 'finished_at' => null]],
                    'l5_report' => ['run_id' => 3, 'generation' => 2, 'l5' => ['num' => ['invalid' => 1]], 'version' => 'v'],
                    'transitions' => [['from_state' => 'json', 'to_state' => 'provisioned', 'from_generation' => 0, 'to_generation' => 0, 'actor_user_id' => 1, 'created_at' => '2026-11-25 00:00:00']],
                ],
                'attestationCodes' => DrainAttestation::REQUIRED,
                'actionBase' => admin_url('storage_conversion/' . $table->id),
            ])->render();
            $this->assertStringContainsString(exmtrans('storage_conversion.state_' . $state), $html, $state);
        }
    }

    /** Run only after rolling the two Stage B migrations back (C:\hyb_p1_work runner). */
    public function testPagesWithoutStorageMigrations(): void
    {
        if (\Schema::hasColumn('custom_tables', 'storage_state')) {
            $this->markTestSkipped('storage migrations are present');
        }
        $this->asUser(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        // nothing of the conversion without its migrations: off, also by the address
        $this->get(admin_url('storage_conversion'))->assertStatus(404);
        $this->get(admin_url('storage_conversion/' . $this->editTable()->id))->assertStatus(404);
        // a JSON table works as before without the migrations
        $m = $this->editTable()->getValueModel()->first();
        $m->setValue('text', 'no migration')->save();
        $this->assertSame('no migration', $this->editTable()->getValueModel()->find($m->id)->getValue('text'));
    }
}
