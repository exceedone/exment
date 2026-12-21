<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Services\UserLocale;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * A table being prepared (storage state "initializing": created as physical, its typed columns are being made for a
 * few seconds, e.g. right after a template import) is told as "being prepared, open it again": a notice page that
 * opens the page again by itself (503, Retry-After), JSON 503 for the API and the scripts; never the key
 * "admin.error_exception" and never an ERROR in the log.
 *
 * The state is set on the row of custom_tables and put back at the end (these tests are not in a transaction).
 */
class TableInitializingNoticeTest extends ApiTestBase
{
    private const TABLE = TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL;

    /** @var array<int, string> the levels of the lines written to the log */
    private $logged = [];

    /** @var array<string, mixed>|null the storage columns of the table before the test */
    private $before;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        if (!TableStorage::installed()) {
            $this->markTestSkipped('the storage columns of custom_tables are not installed');
        }
        Event::listen(MessageLogged::class, function (MessageLogged $event) {
            $this->logged[] = strval($event->level);
        });
    }

    protected function tearDown(): void
    {
        if (!is_null($this->before)) {
            DB::table('custom_tables')->where('table_name', self::TABLE)->update($this->before);
            $this->before = null;
            System::clearCache();
            System::clearRequestSession();
        }
        parent::tearDown();
    }

    private function initializing(): void
    {
        $row = (array)DB::table('custom_tables')->where('table_name', self::TABLE)->first(['storage_mode', 'storage_state', 'storage_generation']);
        $this->assertNotEmpty($row);
        $this->before = $row;
        DB::table('custom_tables')->where('table_name', self::TABLE)->update(['storage_state' => StorageState::INITIALIZING]);
        System::clearCache();
        System::clearRequestSession();
        $this->logged = [];
    }

    private function assertNoErrorLogged(): void
    {
        $errors = array_values(array_intersect($this->logged, ['error', 'critical', 'alert', 'emergency']));
        $this->assertSame([], $errors, 'no error is logged for a table being prepared');
    }

    public function testTheListTheDetailAndTheFormShowTheNotice(): void
    {
        $this->initializing();
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));

        foreach (['', '/1', '/1/edit', '/create'] as $path) {
            $response = $this->get(admin_url('data/' . self::TABLE . $path));
            $this->assertSame(503, $response->getStatusCode(), "data/{table}$path");
            $this->assertSame(strval(\Exceedone\Exment\Exceptions\TableInitializingException::RETRY_AFTER), $response->headers->get('Retry-After'));
            $html = strval($response->getContent());
            $this->assertStringContainsString('id="exment-table-initializing"', $html, "data/{table}$path");
            $this->assertStringContainsString(esc_html(exmtrans('error.table_initializing')), $html);
            $this->assertStringNotContainsString('admin.error_exception', $html);
            $this->assertStringNotContainsString('being initialized as physical', $html);
        }
        $this->assertNoErrorLogged();
    }

    public function testAPjaxPageGetsTheNoticeWith200(): void
    {
        $this->initializing();
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));

        $response = $this->get(admin_url('data/' . self::TABLE), ['X-PJAX' => 'true', 'X-Requested-With' => 'XMLHttpRequest']);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('id="exment-table-initializing"', strval($response->getContent()));
        $this->assertNoErrorLogged();
    }

    public function testAScriptOfTheScreensGetsJson503(): void
    {
        $this->initializing();
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));

        $response = $this->get(admin_url('data/' . self::TABLE), ['X-Requested-With' => 'XMLHttpRequest']);
        $response->assertStatus(503);
        $response->assertHeader('Retry-After');
        $response->assertJson(['result' => false, 'code' => 'table_initializing', 'message' => exmtrans('error.table_initializing')]);
        $this->assertNoErrorLogged();
    }

    public function testTheApiGetsJson503WithRetryAfter(): void
    {
        $token = $this->getAdminAccessToken([ApiScope::VALUE_READ, ApiScope::VALUE_WRITE]);
        $this->initializing();

        foreach (['', '/1'] as $path) {
            \Auth::forgetGuards();
            $response = $this->withHeaders(['Authorization' => "Bearer $token"])->get(exment_api_urls('api', 'data', self::TABLE) . $path);
            $response->assertStatus(503);
            $this->assertSame(strval(\Exceedone\Exment\Exceptions\TableInitializingException::RETRY_AFTER), $response->headers->get('Retry-After'));
            $response->assertJson(['code' => 'table_initializing', 'retry_after' => \Exceedone\Exment\Exceptions\TableInitializingException::RETRY_AFTER]);
        }
        $this->assertNoErrorLogged();
    }

    public function testTheTableOpensAsUsualOnceReady(): void
    {
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $response = $this->get(admin_url('data/' . self::TABLE), ['X-Requested-With' => 'XMLHttpRequest']);
        $this->assertLessThan(500, $response->getStatusCode());
        $this->assertStringNotContainsString('exment-table-initializing', strval($response->getContent()));
    }

    public function testTheTitleOfAnErrorInsideAPageIsTranslated(): void
    {
        $locale = \App::getLocale();
        try {
            foreach (['ja', 'en', 'vi'] as $lang) {
                UserLocale::apply($lang);
                $this->assertNotSame('admin.error_exception', trans('admin.error_exception'), $lang);
            }
        } finally {
            UserLocale::apply($locale);
        }
    }
}
