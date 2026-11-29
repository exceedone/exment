<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Lookup\InvoiceCheck;
use Exceedone\Exment\Services\Lookup\Lookup;
use Exceedone\Exment\Services\Lookup\LookupException;
use Exceedone\Exment\Services\Lookup\NtaClient;
use Exceedone\Exment\Services\Lookup\PostalImporter;
use Exceedone\Exment\Services\Lookup\PostalSearch;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Exceedone\Exment\Validator\InvoiceNumberRule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * The import of the postal code data, the lookups, the API of Japan Post and the Web-API of the
 * National Tax Agency, with HTTP fakes only: every address is of *.invalid, and a request that no
 * fake answers fails the test (Http::preventStrayRequests). The answers are the ones of the
 * documents of the services (tests/fixtures/lookup).
 */
class LookupServicesTest extends UnitTestBase
{
    use DatabaseTransactions;

    protected const POSTAL_URL = 'https://postal.example.invalid/kogaki/zip/ken_all.zip';
    protected const OFFICE_URL = 'https://postal.example.invalid/office/zip/jigyosyo.zip';
    protected const JAPANPOST = 'https://japanpost.example.invalid/api/v2';
    protected const HOUJIN = 'https://houjin.example.invalid/4';
    protected const INVOICE = 'https://invoice.example.invalid/1';
    protected const APP_ID = 'APPID-TEST-0001';

    /** @var string[] */
    protected array $temporary = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        Http::preventStrayRequests();
        config([
            'exment.features_locked' => '',
            'exment.lookup.postal_ken_all_url' => static::POSTAL_URL,
            'exment.lookup.postal_office_url' => static::OFFICE_URL,
            'exment.lookup.japanpost_api_url' => static::JAPANPOST,
            'exment.lookup.houjin_api_url' => static::HOUJIN,
            'exment.lookup.invoice_api_url' => static::INVOICE,
            'exment.lookup.postal_min_rows' => 1,
        ]);
        Features::save([
            Lookup::POSTAL_FEATURE => ['enabled' => true],
            Lookup::CORPORATE_FEATURE => ['enabled' => true],
            Lookup::INVOICE_FEATURE => ['enabled' => true],
        ]);
        System::lookup_postal_source(Lookup::SOURCE_LOCAL);
        System::lookup_nta_app_id(static::APP_ID);
        System::lookup_postal_import_id(null);
        System::lookup_postal_sha256(null);
        System::lookup_postal_last_error(null);
        System::clearCache();
        Features::reset();
        Cache::flush();
        InvoiceCheck::reset();
    }

    protected function tearDown(): void
    {
        foreach ($this->temporary as $path) {
            @unlink($path);
        }
        System::clearCache();
        Features::reset();
        parent::tearDown();
    }

    protected static function fixture(string $name): string
    {
        return exment_package_path('tests/fixtures/lookup/' . $name);
    }

    protected function zipOf(string $entry, string $fixture): string
    {
        $path = strval(tempnam(sys_get_temp_dir(), 'exment_lookup_test_'));
        $this->temporary[] = $path;
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString($entry, strval(file_get_contents(static::fixture($fixture))));
        $zip->close();
        return $path;
    }

    protected function importSample(): void
    {
        (new PostalImporter())->importFiles([static::fixture('KEN_ALL_SAMPLE.CSV'), static::fixture('JIGYOSYO_SAMPLE.CSV')]);
    }

    // ---- the data on the server ----

    public function testTheDataIsImportedAndLookedUp(): void
    {
        $this->importSample();
        $importId = intval(System::lookup_postal_import_id());
        $this->assertGreaterThan(0, $importId);
        $this->assertSame(14, intval(System::lookup_postal_rows()));
        $this->assertSame(14, DB::table(PostalImporter::TABLE)->where('import_id', $importId)->count());

        $items = PostalSearch::byCode('１００－０００１');
        $this->assertCount(1, $items);
        $this->assertSame(['東京都', '千代田区', '千代田', '100-0001', '東京都千代田区千代田'], [$items[0]['prefecture'], $items[0]['city'], $items[0]['town'], $items[0]['formatted_postal_code'], $items[0]['address']]);

        $office = PostalSearch::byCode('1008994');
        $this->assertSame('東京中央郵便局', $office[0]['office_name']);
        $this->assertSame('東京都千代田区丸の内２丁目７－２', $office[0]['address']);

        // the town of several rows is one item, with its note
        $kyowa = PostalSearch::byCode('066-0005');
        $this->assertCount(1, $kyowa);
        $this->assertSame('協和', $kyowa[0]['town']);

        $this->assertSame([], PostalSearch::byCode('9999999'));
        $this->assertSame([], PostalSearch::byCode('12345'));

        // an address in part: the words anywhere, the digits as the data writes them
        $codes = array_column(PostalSearch::byAddress('千代田区 丸の内'), 'postal_code');
        $this->assertContains('1000005', $codes);
        $this->assertContains('1008994', $codes);
        $this->assertNotContains('1000001', $codes);
        $this->assertSame(['1008994'], array_column(PostalSearch::byAddress('丸の内 2丁目'), 'postal_code'));
        $this->assertSame([], PostalSearch::byAddress('千'), 'one character is not searched');
        $this->assertSame([], PostalSearch::byAddress('%'), 'a wildcard is not a search');
        Http::assertNothingSent();
    }

    public function testAFailedImportLeavesTheDataAsItWas(): void
    {
        $this->importSample();
        $before = intval(System::lookup_postal_import_id());
        try {
            (new PostalImporter())->importFiles([$this->zipOf('README.TXT', 'KEN_ALL_SAMPLE.CSV')]);
            $this->fail('imported');
        } catch (LookupException $ex) {
            $this->assertSame('invalid_data', $ex->reason);
        }
        $this->assertSame($before, intval(System::lookup_postal_import_id()));
        $this->assertSame(14, DB::table(PostalImporter::TABLE)->count(), 'only the rows in use');
        $this->assertCount(1, PostalSearch::byCode('1000001'));
        $this->assertStringContainsString('invalid_data', strval(System::lookup_postal_last_error()));
    }

    public function testFewerRowsThanTheWholeDataAreNotImported(): void
    {
        config(['exment.lookup.postal_min_rows' => 100000]);
        try {
            (new PostalImporter())->importFiles([static::fixture('KEN_ALL_SAMPLE.CSV')]);
            $this->fail('imported');
        } catch (LookupException $ex) {
            $this->assertStringContainsString('fewer than 100000', $ex->getMessage());
        }
        $this->assertSame(0, DB::table(PostalImporter::TABLE)->count());
        $this->assertSame(0, intval(System::lookup_postal_import_id()));
        // a part, on purpose (--allow-small)
        (new PostalImporter())->importFiles([static::fixture('KEN_ALL_SAMPLE.CSV')], false);
        $this->assertSame(12, intval(System::lookup_postal_rows()));
    }

    public function testANewImportReplacesTheOneBefore(): void
    {
        $this->importSample();
        $first = intval(System::lookup_postal_import_id());
        (new PostalImporter())->importFiles([static::fixture('KEN_ALL_SAMPLE.CSV')]);
        $second = intval(System::lookup_postal_import_id());
        $this->assertGreaterThan($first, $second);
        $this->assertSame(0, DB::table(PostalImporter::TABLE)->where('import_id', $first)->count());
        $this->assertSame([], PostalSearch::byCode('1008994'), 'the offices are not in the new data');
    }

    public function testTheDownloadIsCheckedAndNotImportedTwice(): void
    {
        $zip = strval(file_get_contents($this->zipOf('KEN_ALL.CSV', 'KEN_ALL_SAMPLE.CSV')));
        Http::fake([static::POSTAL_URL => Http::response($zip, 200, ['Content-Type' => 'application/zip'])]);

        $result = (new PostalImporter())->importDownloaded(false, true);
        $this->assertTrue($result['imported']);
        $this->assertSame(12, $result['rows']);
        $this->assertCount(1, PostalSearch::byCode('1000001'));

        // the same download: nothing changes
        $again = (new PostalImporter())->importDownloaded(false, true);
        $this->assertFalse($again['imported']);
        Http::assertSentCount(2);
        Http::assertSent(function (Request $request) {
            return $request->url() === static::POSTAL_URL && $request->method() === 'GET';
        });
    }

    public function testADownloadThatIsNotAZipIsRefused(): void
    {
        Http::fake([static::POSTAL_URL => Http::sequence()
            ->push('<html>maintenance</html>', 200, ['Content-Type' => 'text/html'])
            ->push('', 404)]);
        try {
            (new PostalImporter())->importDownloaded(false);
            $this->fail('imported');
        } catch (LookupException $ex) {
            $this->assertSame('invalid_data', $ex->reason);
            $this->assertStringContainsString('not a zip', $ex->getMessage());
        }

        try {
            (new PostalImporter())->importDownloaded(false);
            $this->fail('imported');
        } catch (LookupException $ex) {
            $this->assertSame('failed', $ex->reason);
        }

        config(['exment.lookup.postal_ken_all_url' => 'http://postal.example.invalid/ken_all.zip']);
        $this->expectException(LookupException::class);
        (new PostalImporter())->importDownloaded(false);
    }

    public function testTheCommandImportsAFileGiven(): void
    {
        $code = \Artisan::call('exment:postal-import', ['--file' => [$this->zipOf('KEN_ALL.CSV', 'KEN_ALL_SAMPLE.CSV'), $this->zipOf('JIGYOSYO.CSV', 'JIGYOSYO_SAMPLE.CSV')]]);
        $this->assertSame(0, $code, \Artisan::output());
        $this->assertSame(14, intval(System::lookup_postal_rows()));

        $this->assertSame(1, \Artisan::call('exment:postal-import', ['--file' => [$this->zipOf('README.TXT', 'KEN_ALL_SAMPLE.CSV')]]));
        Http::assertNothingSent();
    }

    public function testTheScheduleImportsOnlyWhileTheFeatureIsUsed(): void
    {
        System::lookup_postal_auto_update(true);
        System::clearCache();
        $this->assertTrue(\Exceedone\Exment\Console\PostalImportCommand::scheduled());

        System::lookup_postal_source(Lookup::SOURCE_JAPANPOST_API);
        System::clearCache();
        $this->assertFalse(\Exceedone\Exment\Console\PostalImportCommand::scheduled(), 'the API is used');

        System::lookup_postal_source(Lookup::SOURCE_LOCAL);
        Features::save([Lookup::POSTAL_FEATURE => ['enabled' => false]]);
        System::clearCache();
        Features::reset();
        $this->assertFalse(\Exceedone\Exment\Console\PostalImportCommand::scheduled(), 'the feature is off');
        $this->assertSame(0, \Artisan::call('exment:postal-import', ['--scheduled' => true]));
        Http::assertNothingSent();
    }

    // ---- the API of Japan Post ----

    protected function useJapanPostApi(): void
    {
        System::lookup_postal_source(Lookup::SOURCE_JAPANPOST_API);
        System::lookup_japanpost_client_id('client-1');
        System::lookup_japanpost_secret_key('secret-1');
        System::lookup_japanpost_forwarded_for('203.0.113.10');
        System::clearCache();
    }

    public function testThePostalCodeFromTheApiOfJapanPost(): void
    {
        $this->useJapanPostApi();
        Http::fake([
            static::JAPANPOST . '/j/token' => Http::response(['token' => 'token-1', 'token_type' => 'jwt', 'expires_in' => 600, 'scope' => 'J1'], 200),
            static::JAPANPOST . '/searchcode/1000001*' => Http::response(strval(file_get_contents(static::fixture('japanpost_searchcode.json'))), 200, ['Content-Type' => 'application/json']),
            static::JAPANPOST . '/searchcode/A7E2FK2*' => Http::response(strval(file_get_contents(static::fixture('japanpost_digital.json'))), 200, ['Content-Type' => 'application/json']),
            static::JAPANPOST . '/searchcode/*' => Http::response(['error_code' => '404-1029-0001', 'message' => 'not found'], 404),
            static::JAPANPOST . '/addresszip' => Http::response(strval(file_get_contents(static::fixture('japanpost_searchcode.json'))), 200, ['Content-Type' => 'application/json']),
        ]);

        $items = PostalSearch::byCode('100-0001');
        $this->assertSame(['1000001', '東京都', '千代田区', '千代田'], [$items[0]['postal_code'], $items[0]['prefecture'], $items[0]['city'], $items[0]['town']]);
        // a digital address, the API only
        $digital = PostalSearch::byCode('a7e2fk2');
        $this->assertSame('A7E2FK2', $digital[0]['digital_address']);
        $this->assertSame('東京都千代田区千代田１－１', $digital[0]['address']);
        $this->assertSame([], PostalSearch::byCode('9999999'));
        $this->assertSame('1000001', PostalSearch::byAddress('千代田区千代田')[0]['postal_code']);

        Http::assertSent(function (Request $request) {
            return $request->url() === static::JAPANPOST . '/j/token'
                && $request['grant_type'] === 'client_credentials' && $request['client_id'] === 'client-1' && $request['secret_key'] === 'secret-1'
                && $request->hasHeader('X-Forwarded-For', '203.0.113.10');
        });
        Http::assertSent(function (Request $request) {
            return str_starts_with($request->url(), static::JAPANPOST . '/searchcode/1000001')
                && $request->hasHeader('Authorization', 'Bearer token-1') && $request->hasHeader('X-Forwarded-For', '203.0.113.10');
        });
        Http::assertSent(function (Request $request) {
            return $request->url() === static::JAPANPOST . '/addresszip' && $request['freeword'] === '千代田区千代田';
        });
        // one token for all, and the answers kept: the same code again asks nothing
        $sent = count(Http::recorded());
        PostalSearch::byCode('1000001');
        $this->assertCount($sent, Http::recorded());
        $this->assertCount(1, Http::recorded(function (Request $request) {
            return str_ends_with($request->url(), '/j/token');
        }));
    }

    public function testARefusedTokenIsMadeAgainOnce(): void
    {
        $this->useJapanPostApi();
        Http::fake([
            static::JAPANPOST . '/j/token' => Http::sequence()->push(['token' => 'old', 'expires_in' => 600])->push(['token' => 'new', 'expires_in' => 600]),
            static::JAPANPOST . '/searchcode/*' => Http::sequence()
                ->push(['error_code' => '401-0000-0001'], 401)
                ->push(strval(file_get_contents(static::fixture('japanpost_searchcode.json'))), 200, ['Content-Type' => 'application/json']),
        ]);
        $this->assertCount(1, PostalSearch::byCode('1000001'));
        Http::assertSent(function (Request $request) {
            return str_contains($request->url(), '/searchcode/') && $request->hasHeader('Authorization', 'Bearer new');
        });
    }

    public function testTheErrorsOfTheApiOfJapanPost(): void
    {
        $this->useJapanPostApi();
        Http::fake([
            static::JAPANPOST . '/j/token' => Http::response(['error_code' => '401-1000-0001', 'message' => 'invalid client'], 401),
        ]);
        try {
            PostalSearch::byCode('1000001');
            $this->fail('no error');
        } catch (LookupException $ex) {
            $this->assertSame('rejected', $ex->reason);
            $this->assertStringNotContainsString('secret-1', $ex->getMessage());
        }

        System::lookup_japanpost_secret_key(null);
        System::clearCache();
        try {
            PostalSearch::byCode('1000001');
            $this->fail('no error');
        } catch (LookupException $ex) {
            $this->assertSame('not_set', $ex->reason);
        }
    }

    // ---- the corporate number ----

    public function testTheCompaniesOfAName(): void
    {
        Http::fake([
            static::HOUJIN . '/name*' => Http::response(strval(file_get_contents(static::fixture('houjin_name.xml'))), 200, ['Content-Type' => 'application/xml']),
        ]);
        $items = NtaClient::fromSettings()->searchCorporations('国税商事');
        $this->assertCount(2, $items);
        $this->assertSame(['2040001999902', '株式会社国税商事', 'コクゼイショウジ', '260-0822', '千葉県千葉市中央区蘇我５丁目９番１号', false], [$items[0]['number'], $items[0]['name'], $items[0]['furigana'], $items[0]['postal_code'], $items[0]['address'], $items[0]['closed']]);
        $this->assertTrue($items[1]['closed']);
        $this->assertSame('2026-09-30', $items[1]['close_date']);

        Http::assertSent(function (Request $request) {
            parse_str(strval(parse_url($request->url(), PHP_URL_QUERY)), $query);
            return str_starts_with($request->url(), static::HOUJIN . '/name?')
                && $query['id'] === static::APP_ID && $query['name'] === '国税商事'
                && $query['type'] === '12' && $query['mode'] === '2' && $query['target'] === '1' && $query['close'] === '1';
        });

        // the half-width letters are sent full-width
        NtaClient::fromSettings()->searchCorporations('ABC 商事');
        Http::assertSent(function (Request $request) {
            parse_str(strval(parse_url($request->url(), PHP_URL_QUERY)), $query);
            return ($query['name'] ?? null) === 'ＡＢＣ　商事';
        });
    }

    public function testTheCompanyOfANumber(): void
    {
        Http::fake([
            static::HOUJIN . '/num*' => Http::response(strval(file_get_contents(static::fixture('houjin_name.xml'))), 200, ['Content-Type' => 'application/xml']),
        ]);
        $items = NtaClient::fromSettings()->searchCorporations('2040-0019-99902');
        $this->assertSame('2040001999902', $items[0]['number']);
        Http::assertSent(function (Request $request) {
            parse_str(strval(parse_url($request->url(), PHP_URL_QUERY)), $query);
            return str_starts_with($request->url(), static::HOUJIN . '/num?') && $query['number'] === '2040001999902' && $query['history'] === '0';
        });

        // a wrong check digit is told without a request
        $count = count(Http::recorded());
        try {
            NtaClient::fromSettings()->searchCorporations('1040001999902');
            $this->fail('no error');
        } catch (LookupException $ex) {
            $this->assertSame('invalid', $ex->reason);
        }
        $this->assertCount($count, Http::recorded());
    }

    /**
     * @return array<string, array{0: \Closure(): mixed, 1: string}>
     */
    public static function houjinErrors(): array
    {
        return [
            'limited' => [fn () => Http::response('', 403), 'limited'],
            'the ID refused' => [fn () => Http::response('', 404), 'rejected'],
            'too many' => [fn () => Http::response("180,検索結果件数が多いため結果をお返しできません。\r\n", 400), 'too_many'],
            'a request refused' => [fn () => Http::response(strval(mb_convert_encoding("101,商号又は名称にはUTF-8でエンコードして設定してください。\r\n", 'SJIS-win', 'UTF-8')), 400), 'invalid'],
            'a failure' => [fn () => Http::response('', 500), 'failed'],
            'not the answer' => [fn () => Http::response('<html></html>', 200), 'failed'],
            'not reached' => [fn () => throw new ConnectionException('cURL error 28: timed out for ' . static::HOUJIN . '/name?id=' . static::APP_ID), 'unreachable'],
        ];
    }

    /**
     * @param \Closure(): mixed $response
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('houjinErrors')]
    public function testTheErrorsOfTheCorporateNumberWebApi(\Closure $response, string $reason): void
    {
        Http::fake([static::HOUJIN . '/*' => $response]);
        try {
            NtaClient::fromSettings()->searchCorporations('国税商事');
            $this->fail('no error');
        } catch (LookupException $ex) {
            $this->assertSame($reason, $ex->reason);
            // the application ID is never in what is told
            $this->assertStringNotContainsString(static::APP_ID, $ex->getMessage());
            $this->assertStringNotContainsString(static::APP_ID, Lookup::errorMessage($ex));
            $this->assertNull($ex->getPrevious());
            if ($reason === 'invalid') {
                $this->assertStringContainsString('101', $ex->detail);
            }
        }
    }

    public function testNothingIsAskedWithoutTheApplicationId(): void
    {
        System::lookup_nta_app_id(null);
        System::clearCache();
        $this->assertFalse(Lookup::corporateEnabled());
        $this->expectException(LookupException::class);
        NtaClient::fromSettings();
    }

    // ---- the invoice registration number ----

    protected function fakeInvoice(): void
    {
        Http::fake([
            static::INVOICE . '/num?*T2040001999902*' => Http::response(strval(file_get_contents(static::fixture('invoice_registered.json'))), 200, ['Content-Type' => 'application/json']),
            static::INVOICE . '/num?*T3040001999901*' => Http::response(strval(file_get_contents(static::fixture('invoice_disposed.json'))), 200, ['Content-Type' => 'application/json']),
            static::INVOICE . '/num?*' => Http::response(strval(file_get_contents(static::fixture('invoice_not_found.json'))), 200, ['Content-Type' => 'application/json']),
        ]);
    }

    public function testAnInvoiceNumberIsChecked(): void
    {
        $this->fakeInvoice();
        $this->assertNull(InvoiceCheck::check('T2040001999902', '（株）国税商事'));
        $this->assertNull(InvoiceCheck::check('ｔ２０４０００１９９９９０２'));

        [$message, $certain] = InvoiceCheck::check('T2040001999902', '株式会社財務商事') ?? ['', false];
        $this->assertTrue($certain);
        $this->assertStringContainsString('株式会社国税商事', $message);
        // what the Web-API answered, with its source (the terms of use, article 6)
        $notice = strval(exmtrans('lookup.notice.invoice'));
        $this->assertStringNotContainsString('lookup.notice', $notice);
        $this->assertStringContainsString($notice, $message);

        [$message, $certain] = InvoiceCheck::check('T3040001999901') ?? ['', false];
        $this->assertTrue($certain);
        $this->assertStringContainsString('2026-09-30', $message);
        $this->assertStringContainsString($notice, $message);

        [, $certain] = InvoiceCheck::check('T7000012050002') ?? ['', false];
        $this->assertTrue($certain, 'not registered');

        [, $certain] = InvoiceCheck::check('2040001999902') ?? ['', false];
        $this->assertTrue($certain, 'no T');

        Http::assertSent(function (Request $request) {
            parse_str(strval(parse_url($request->url(), PHP_URL_QUERY)), $query);
            return str_starts_with($request->url(), static::INVOICE . '/num?') && $query['id'] === static::APP_ID
                && $query['number'] === 'T2040001999902' && $query['type'] === '21' && $query['history'] === '0';
        });
    }

    public function testAnInvoiceNumberNotCheckedNeverStopsASave(): void
    {
        System::lookup_nta_app_id(null);
        System::clearCache();
        [$message, $certain] = InvoiceCheck::check('T2040001999902') ?? ['', true];
        $this->assertFalse($certain);
        $this->assertNotSame('', $message);
        // the check digit only, when the Web-API cannot be asked: a warning
        [, $certain] = InvoiceCheck::check('T1040001999902') ?? ['', true];
        $this->assertFalse($certain);
        Http::assertNothingSent();

        Features::save([Lookup::INVOICE_FEATURE => ['enabled' => false]]);
        Features::reset();
        $this->assertNull(InvoiceCheck::check('not a number'), 'the feature is off');
    }

    public function testTheRuleWarnsOrStopsTheSave(): void
    {
        $this->fakeInvoice();
        $column = new CustomColumn(['column_name' => 'invoice_no', 'column_view_name' => 'Invoice', 'column_type' => 'text', 'options' => ['invoice_check' => '1', 'invoice_check_mode' => 'warn', 'invoice_name_column' => 'company']]);
        $rule = (new InvoiceNumberRule($column))->setData(['value' => ['company' => '株式会社財務商事']]);
        $this->assertTrue($rule->passes('value.invoice_no', 'T2040001999902'), 'a warning only');

        $column->setOption('invoice_check_mode', 'block');
        $rule = (new InvoiceNumberRule($column))->setData(['value' => ['company' => '株式会社財務商事']]);
        $this->assertFalse($rule->passes('value.invoice_no', 'T2040001999902'));
        $this->assertStringContainsString('株式会社国税商事', $rule->message());

        $rule = (new InvoiceNumberRule($column))->setData(['value' => ['company' => '国税商事']]);
        $this->assertTrue($rule->passes('value.invoice_no', 'T2040001999902'));
        $this->assertTrue($rule->passes('value.invoice_no', ''), 'empty');
    }

    public function testABatchSaveDoesNotAskTheWebApiForANumberThatDidNotChange(): void
    {
        $this->fakeInvoice();
        $column = new CustomColumn(['column_name' => 'invoice_no', 'column_view_name' => 'Invoice', 'column_type' => 'text', 'options' => ['invoice_check' => '1', 'invoice_check_mode' => 'block']]);

        // a new record of an import: not asked, even a number not registered passes
        $rule = InvoiceCheck::batch(function () use ($column) {
            return new InvoiceNumberRule($column);
        });
        $this->assertFalse(InvoiceCheck::inBatch(), 'batch() ends');
        $this->assertTrue($rule->passes('value.invoice_no', 'T7000012050002'));
        // the same number the record has: not asked
        $rule = new InvoiceNumberRule($column, 'T7000012050002', true);
        $this->assertTrue($rule->passes('value.invoice_no', 'ｔ７０００００１２０５０００２'));
        Http::assertNothingSent();
        // checked offline still: the form stops the save, a wrong check digit is a warning
        $this->assertFalse($rule->passes('value.invoice_no', 'T123'));
        $this->assertTrue((new InvoiceNumberRule($column, null, true))->passes('value.invoice_no', 'T1040001999902'));
        Http::assertNothingSent();

        // a number that changed: asked
        $rule = new InvoiceNumberRule($column, 'T2040001999902', true);
        $this->assertFalse($rule->passes('value.invoice_no', 'T7000012050002'));
        Http::assertSentCount(1);
    }

    public function testAScreenSaveAsksTheWebApi(): void
    {
        $this->fakeInvoice();
        $column = new CustomColumn(['column_name' => 'invoice_no', 'column_view_name' => 'Invoice', 'column_type' => 'text', 'options' => ['invoice_check' => '1', 'invoice_check_mode' => 'block']]);
        $rule = new InvoiceNumberRule($column, 'T7000012050002');
        $this->assertFalse($rule->passes('value.invoice_no', 'T7000012050002'), 'asked, even for the same number');
        Http::assertSentCount(1);
    }

    /**
     * The answers are kept for a day (config exment.lookup.cache_seconds): a number found, and a
     * number not found too.
     */
    public function testTheAnswersOfTheInvoiceWebApiAreKeptForADay(): void
    {
        $this->assertSame(86400, intval(config('exment.lookup.cache_seconds')));
        $this->fakeInvoice();
        $this->assertNull(InvoiceCheck::check('T2040001999902'));
        $this->assertNull(InvoiceCheck::check('T2040001999902'));
        $this->assertNotNull(InvoiceCheck::check('T7000012050002'));
        $this->assertNotNull(InvoiceCheck::check('T7000012050002'));
        Http::assertSentCount(2);

        // after a day, asked again
        $this->travel(86401)->seconds();
        $this->assertNull(InvoiceCheck::check('T2040001999902'));
        $this->assertNotNull(InvoiceCheck::check('T7000012050002'));
        Http::assertSentCount(4);
    }
}
