<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Controllers\FileController;
use Exceedone\Exment\Enums\FileType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\File as ExmentFile;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\RoleGroupUserOrganization;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Auth2factor\RememberedDevices;
use Exceedone\Exment\Services\FileSending;
use Exceedone\Exment\Services\LogManagement\LogWriter;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\SignedUrlStorage;
use Exceedone\Exment\Tests\TestDefine;
use ExmentAdminCore\Admin\Auth\Database\OperationLog;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

/**
 * POST <admin>/files/urls: the signed urls of many pictures in one request. Every file is checked
 * as on /files/<uuid>; whatever is not given (not there, not to be seen, another table, not a
 * picture, a file only sent from here, a disk that does not sign) is left out of the answer, the
 * same for all, and the page uses /files/<uuid> for it.
 *
 * The users of the test data (as ChildRowParentPermissionTest):
 * - admin: the administrator.
 * - user2: reads every record of custom_value_edit_all, and only its own of custom_value_edit.
 * - company2-userF: belongs to no role group, so reaches no record of either table.
 *
 * Each case is asked of /files/<uuid> too, so that the answers are compared with today's.
 */
class FileUrlsBatchTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    protected const TABLE_ALL = TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL;
    protected const TABLE_SHARED = TestDefine::TESTDATA_TABLE_NAME_EDIT;

    protected const USER_ADMIN = 1;
    protected const USER_USER2 = 3;
    /** company2-userF */
    protected const USER_NO_ROLE = 10;

    /** @var string */
    protected $root = '';

    /** @var SignedUrlStorage */
    protected $storage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        Notification::fake();
        config(['exment.file_urls_batch' => true, 'exment.file_urls_max' => 50, 'exment.log_write_mode' => LogWriter::MODE_SYNC]);
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'exment_urls_' . bin2hex(random_bytes(6));
        $this->storage = new SignedUrlStorage($this->root);
        Storage::set(strval(config('admin.upload.disk')), $this->storage->disk());
        $this->actAs(static::USER_ADMIN);
    }

    protected function tearDown(): void
    {
        Storage::forgetDisk(strval(config('admin.upload.disk')));
        \File::deleteDirectory($this->root);
        System::clearCache();
        System::clearRequestSession();
        parent::tearDown();
    }

    /**
     * A new controller and an empty request cache for every request, as a new PHP process has.
     *
     * @param string $method
     * @param string $uri
     * @param array<mixed> $parameters
     * @param array<mixed> $cookies
     * @param array<mixed> $files
     * @param array<mixed> $server
     * @param string|null $content
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        foreach ($this->app['router']->getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }
        System::clearRequestSession();

        return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
    }

    // the cases of the rights ---------------------------------------------------------------

    public function testPicturesTheUserMaySeeAreSigned(): void
    {
        $record = $this->record(static::TABLE_ALL, 'pictures');
        $a = $this->picture($record, 'a.png');
        $b = $this->picture($record, 'b.jpg');
        $withExtension = $b->uuid . '.jpg';

        $answer = $this->urls([$a->uuid, $withExtension])->assertOk();
        $this->assertStringContainsString('no-store', strval($answer->headers->get('Cache-Control')));
        $urls = $answer->json('urls');
        $this->assertSame([$a->uuid, $withExtension], array_keys($urls));
        foreach ($urls as $one) {
            $this->assertStringStartsWith('https://storage.example.com/', $one['url']);
            $this->assertSame(FileController::redirectCacheSeconds(), $one['expires_in']);
        }
        // a picture: the storage is asked nothing (as /files for a picture of a page)
        $this->assertSame([], $this->storage->asked);
        $this->assertSame('image/png', $this->storage->signed[0]['ResponseContentType']);
        $this->assertSame('image/jpeg', $this->storage->signed[1]['ResponseContentType']);

        // /files gives the same files
        $this->assertFilesGives($a, true);
        $this->assertFilesGives($b, true);
    }

    public function testARecordTheUserMayNotSeeIsLeftOut(): void
    {
        $private = $this->record(static::TABLE_SHARED, 'private');
        $hidden = $this->picture($private, 'hidden.png');
        $this->actAs(static::USER_USER2);
        $own = $this->record(static::TABLE_SHARED, 'own');
        $seen = $this->picture($own, 'seen.png');

        $urls = $this->urls([$hidden->uuid, $seen->uuid])->assertOk()->json('urls');
        $this->assertSame([$seen->uuid], array_keys($urls));
        $this->assertFilesGives($hidden, false);
        $this->assertFilesGives($seen, true);
    }

    public function testAUserWithoutRightsOnTheTableGetsNothing(): void
    {
        $open = $this->record(static::TABLE_ALL, 'open');
        $file = $this->picture($open, 'open.png');
        $this->actAs(static::USER_NO_ROLE);

        $this->assertSame([], $this->urls([$file->uuid, $file->uuid . '.png'])->assertOk()->json('urls'));
        $this->assertFilesGives($file, false);
        $this->assertSame([], $this->storage->signed);
    }

    public function testAMemberJustRemovedGetsNothing(): void
    {
        $open = $this->record(static::TABLE_ALL, 'open');
        $file = $this->picture($open, 'open.png');
        $this->actAs(static::USER_USER2);
        $this->assertArrayHasKey($file->uuid, $this->urls([$file->uuid])->json('urls'));

        // taken out of every role group (as the user and through the organizations)
        RoleGroupUserOrganization::query()->delete();
        System::clearCache();
        $this->actAs(static::USER_USER2);

        $this->assertSame([], $this->urls([$file->uuid])->assertOk()->json('urls'));
        $this->assertFilesGives($file, false);
    }

    public function testNotSignedInGetsNoUrls(): void
    {
        $file = $this->picture($this->record(static::TABLE_ALL, 'open'), 'open.png');
        auth()->guard('admin')->logout();
        System::clearRequestSession();

        $answer = $this->urls([$file->uuid]);
        $this->assertNotSame(200, $answer->getStatusCode());
        $this->assertStringNotContainsString('storage.example.com', strval($answer->getContent()));
        $this->assertSame([], $this->storage->signed);
        $this->assertFilesGives($file, false);
    }

    /**
     * A public form has its own addresses for its files, and none for this: the entry is only
     * under the admin pages, behind their login.
     */
    public function testAPublicFormDoesNotReachIt(): void
    {
        $base = trim(\Exceedone\Exment\Services\Site\PublicFormPaths::base(), '/');
        foreach ($this->app['router']->getRoutes()->getRoutes() as $route) {
            if (str_ends_with($route->uri(), 'files/urls')) {
                $this->assertSame('exment.files_urls', $route->getName());
                $this->assertStringStartsNotWith($base . '/', $route->uri());
                $this->assertContains('admin', $route->gatherMiddleware());
            }
        }
        $this->assertNotNull($this->app['router']->getRoutes()->getByName('exment.files_urls'));

        // a visitor of a public form is not logged in
        $file = $this->picture($this->record(static::TABLE_ALL, 'open'), 'open.png');
        auth()->guard('admin')->logout();
        $this->assertNotSame(200, $this->postJson(url($base . '/' . make_uuid() . '/files/urls'), ['files' => [$file->uuid]])->getStatusCode());
        $this->assertSame([], $this->storage->signed);
    }

    /**
     * Another site (another database, another prefix of the storage): its files are not rows of
     * this database, so they are not found.
     */
    public function testAFileOfAnotherSiteIsLeftOut(): void
    {
        $other = make_uuid();
        $this->assertSame([], $this->urls([$other, $other . '.png'])->assertOk()->json('urls'));
        $this->get(admin_url("files/{$other}"))->assertNotFound();
    }

    public function testADeletedFileIsLeftOut(): void
    {
        $file = $this->picture($this->record(static::TABLE_ALL, 'open'), 'gone.png');
        $uuid = $file->uuid;
        $file->delete();

        $this->assertSame([], $this->urls([$uuid])->assertOk()->json('urls'));
        $this->get(admin_url("files/{$uuid}"))->assertNotFound();
    }

    /**
     * Only uuids: "<table>/<name>" (right or wrong table), the stored name of the file (its own
     * uuid is another one) and a path are left out, as a uuid that is not there. /files/<table>/<name>
     * gives the file; the entry does not (stricter).
     */
    public function testAnythingButAUuidIsLeftOut(): void
    {
        $file = $this->picture($this->record(static::TABLE_ALL, 'open'), 'open.png');
        $asked = [
            static::TABLE_ALL . '/' . $file->local_filename,
            static::TABLE_SHARED . '/' . $file->local_filename,
            static::TABLE_ALL . '/' . $file->uuid,
            $file->local_filename,
            $file->path,
        ];
        $this->assertNotSame($file->uuid, pathinfo($file->local_filename, PATHINFO_FILENAME));
        $this->assertSame([], $this->urls($asked)->assertOk()->json('urls'));
        $this->assertSame([], $this->storage->signed);
        $this->assertSame([$file->uuid], array_keys($this->urls(array_merge($asked, [$file->uuid]))->json('urls')));
    }

    /**
     * A file uploaded and not attached to a record yet, of another user: an upload of an editor
     * (tmpfiles) is no file row, and a file row without a record is only given for the kinds of
     * file shown without a record (avatars, the system's images, the images of the forms).
     */
    public function testAnotherPersonsUploadNotAttachedYetIsLeftOut(): void
    {
        // a file row of a column, not attached to a record yet
        $loose = $this->putFile(FileType::CUSTOM_VALUE_COLUMN, static::TABLE_ALL, 'loose.png');
        // an upload of an editor: on the temporary disk, no file row
        $tmp = make_uuid();
        Storage::disk(Define::DISKNAME_TEMP_UPLOAD)->put($tmp, strval(base64_decode(static::PNG)));
        try {
            $this->actAs(static::USER_USER2);
            $this->assertSame([], $this->urls([$loose->uuid, $tmp])->assertOk()->json('urls'));
        } finally {
            Storage::disk(Define::DISKNAME_TEMP_UPLOAD)->delete($tmp);
        }
        // the avatar of a user, shown without a record: given
        $avatar = $this->putFile(FileType::AVATAR, 'avatar', 'me.png');
        $this->assertArrayHasKey($avatar->uuid, $this->urls([$avatar->uuid])->json('urls'));
    }

    public function testMoreThanTheLimitIsRefusedAndNothingIsSigned(): void
    {
        $file = $this->picture($this->record(static::TABLE_ALL, 'open'), 'open.png');
        $many = array_merge([$file->uuid], array_map(fn () => make_uuid(), range(1, 50)));

        $answer = $this->urls($many)->assertStatus(422);
        $this->assertStringContainsString('no-store', strval($answer->headers->get('Cache-Control')));
        $this->assertNull($answer->json('urls'));
        $this->assertSame([], $this->storage->signed);

        config(['exment.file_urls_max' => 2]);
        $this->urls([$file->uuid, make_uuid(), make_uuid()])->assertStatus(422);
        $this->urls([$file->uuid, make_uuid()])->assertOk();
    }

    /**
     * Values that are not a list of file addresses: 422. Addresses of another form (a path, a
     * name that is not a uuid, two slashes): left out.
     */
    public function testOddValues(): void
    {
        $file = $this->picture($this->record(static::TABLE_ALL, 'open'), 'open.png');
        foreach ([null, 'x', 1, ['a' => $file->uuid], [[$file->uuid]], [1], [''], [str_repeat('a', 301)]] as $files) {
            $this->postJson(admin_url('files/urls'), ['files' => $files])->assertStatus(422);
        }
        $this->postJson(admin_url('files/urls'), [])->assertStatus(422);

        $odd = [
            '../' . $file->uuid,
            static::TABLE_ALL . '/../' . $file->local_filename,
            '/' . $file->uuid,
            $file->uuid . '/',
            $file->uuid . '.png.php',
            '%',
            '*',
            "' or 1=1 --",
            static::TABLE_ALL . '/%',
            strtoupper(static::TABLE_ALL) . '/' . $file->local_filename,
        ];
        $this->assertSame([], $this->urls($odd)->assertOk()->json('urls'));
        $this->assertSame([], $this->storage->signed);
        // an upper case uuid is the same uuid
        $this->assertSame([strtoupper($file->uuid)], array_keys($this->urls([strtoupper($file->uuid)])->json('urls')));
    }

    public function testTheSameFileManyTimesIsSignedOnce(): void
    {
        $file = $this->picture($this->record(static::TABLE_ALL, 'open'), 'open.png');
        $urls = $this->urls(array_fill(0, 50, $file->uuid))->assertOk()->json('urls');
        $this->assertSame([$file->uuid], array_keys($urls));
        $this->assertCount(1, $this->storage->signed);
    }

    /**
     * Only pictures: a pdf, an svg (a script can be in it), a file without an extension keep
     * /files/<uuid>, which sends them as before.
     */
    public function testAFileThatIsNotAPictureIsLeftOut(): void
    {
        $record = $this->record(static::TABLE_ALL, 'open');
        $pdf = $this->picture($record, 'a.pdf');
        $svg = $this->picture($record, 'a.svg');
        $html = $this->picture($record, 'a.html');
        $this->assertSame([], $this->urls([$pdf->uuid, $svg->uuid, $html->uuid])->assertOk()->json('urls'));
        $this->assertFilesGives($pdf, true);
    }

    public function testTheUrlLivesAsOnFilesAndIsShownAsThere(): void
    {
        $file = $this->picture($this->record(static::TABLE_ALL, 'open'), 'open.png');

        config(['exment.file_download_temporary_url_minutes' => 5]);
        $this->assertSame(240, $this->urls([$file->uuid])->json('urls.' . $file->uuid . '.expires_in'));
        $this->assertSame("attachment; filename*=UTF-8''open.png", last($this->storage->signed)['ResponseContentDisposition']);

        config(['exment.file_download_inline_extensions' => ['png']]);
        $this->urls([$file->uuid])->assertOk();
        $this->assertSame("inline; filename*=UTF-8''open.png", last($this->storage->signed)['ResponseContentDisposition']);
    }

    /**
     * exment.file_urls_batch off: a plain 404, as an address that is not there. No file row read,
     * nothing signed, no row in the operation log. It is read on each request (the route is there
     * either way), so a cached config (config:cache) and cached routes keep working.
     */
    public function testTheSwitchOff(): void
    {
        $file = $this->picture($this->record(static::TABLE_ALL, 'open'), 'open.png');
        $before = OperationLog::query()->max('id') ?? 0;
        foreach ([false, 'false', '0', 'off'] as $off) {
            config(['exment.file_urls_batch' => $off]);
            $this->assertFalse(FileController::fileUrlsBatchOn());
            \DB::enableQueryLog();
            \DB::flushQueryLog();
            $this->urls([$file->uuid])->assertNotFound();
            $fileQueries = array_filter(\DB::getQueryLog(), fn ($q) => preg_match('/ from [`"]?files[`"]?/i', $q['query']) === 1);
            \DB::disableQueryLog();
            $this->assertSame([], array_values($fileQueries), 'no file row read');
        }
        $this->assertSame([], $this->storage->signed);
        $this->assertSame(0, OperationLog::query()->where('id', '>', $before)->count(), 'no row in the operation log');
        $this->assertNotNull($this->app['router']->getRoutes()->getByName('exment.files_urls'));
        // the pages go on with /files
        $this->assertFilesGives($file, true);

        config(['exment.file_urls_batch' => true]);
        $this->urls([$file->uuid])->assertOk();
        // the default is in config/exment.php only (on): changing it there is enough
        $this->assertStringContainsString("'file_urls_batch' => env('EXMENT_FILE_URLS_BATCH', true),", strval(file_get_contents(dirname(__DIR__, 2) . '/config/exment.php')));
    }

    public function testALocalDiskGivesNothing(): void
    {
        $file = $this->picture($this->record(static::TABLE_ALL, 'open'), 'open.png');
        Storage::forgetDisk(strval(config('admin.upload.disk')));
        $this->assertSame([], $this->urls([$file->uuid])->assertOk()->json('urls'));
    }

    /**
     * The files of a product's own tables ("system_..."; exment-saas: the knowledge files of the
     * chatbot) are only sent from here, unless the product says otherwise.
     */
    public function testTheFilesOfAProductsOwnTablesStayHere(): void
    {
        $file = $this->putFile(FileType::CUSTOM_VALUE_COLUMN, 'system_chatbot_knowledge_files', 'k.png');
        $file->parent_type = 'system_chatbot_knowledge_files';
        $file->parent_id = 1;
        $file->save();
        $method = new \ReflectionMethod(FileController::class, 'batchKeepsHere');
        $this->assertTrue($method->invoke(null, $file));
        $this->assertSame([], $this->urls([$file->uuid])->assertOk()->json('urls'));
    }

    /**
     * A file under a rule of FileSending (an application's files sent from here only) is left out;
     * the others of the same request are given. A rule that fails counts as "from here".
     */
    public function testAFileUnderARuleOfFileSendingIsLeftOut(): void
    {
        $record = $this->record(static::TABLE_ALL, 'open');
        $kept = $this->picture($record, 'kept.png');
        $given = $this->picture($record, 'given.png');
        try {
            FileSending::fromHereWhen('file_urls_batch_test', fn (ExmentFile $file) => $file->uuid === $kept->uuid);
            $this->assertSame([$given->uuid], array_keys($this->urls([$kept->uuid, $given->uuid])->assertOk()->json('urls')));

            FileSending::fromHereWhen('file_urls_batch_test_throws', function (ExmentFile $file) {
                throw new \RuntimeException('a rule that fails');
            });
            $this->assertSame([], $this->urls([$kept->uuid, $given->uuid])->assertOk()->json('urls'));
        } finally {
            FileSending::forget('file_urls_batch_test');
            FileSending::forget('file_urls_batch_test_throws');
        }
        $this->assertCount(2, $this->urls([$kept->uuid, $given->uuid])->json('urls'));
    }

    /**
     * The two-step verification, the IP and country filters, the login, the token of the form
     * (CSRF): the same middleware as /files/<uuid>, and the throttle besides.
     */
    public function testTheMiddlewareIsTheOneOfFiles(): void
    {
        $routes = $this->app['router']->getRoutes();
        $urls = $routes->getByName('exment.files_urls');
        $this->assertNotNull($urls);
        $files = $routes->match(Request::create(admin_url('files/' . make_uuid()), 'GET'));
        $this->assertSame('POST', $urls->methods()[0]);

        $without = fn (array $m) => array_values(array_filter($m, fn ($one) => !str_starts_with(strval($one), 'throttle')));
        $this->assertSame($without($files->gatherMiddleware()), $without($urls->gatherMiddleware()));
        $this->assertContains('throttle:' . max(1, intval(config('exment.file_urls_per_minute', 30))) . ',1,files_urls', $urls->gatherMiddleware());
        $this->assertContains('adminweb', $urls->gatherMiddleware());
        $this->assertContains('admin', $urls->gatherMiddleware());
        $groups = $this->app['router']->getMiddlewareGroups();
        $this->assertContains(\Exceedone\Exment\Middleware\VerifyCsrfToken::class, $groups['adminweb']);
        foreach (['admin.auth', 'admin.auth-2factor', 'admin.web-ipfilter', 'admin.country-filter:web'] as $one) {
            $this->assertContains($one, $groups['admin'], $one);
        }
    }

    public function testASessionWithoutItsSecondStepGetsNothing(): void
    {
        $file = $this->picture($this->record(static::TABLE_ALL, 'open'), 'open.png');
        config(['exment.login_use_2factor' => true, 'exment.login_2factor_required' => false, 'exment.login_2factor_grace_days' => 0]);
        System::login_use_2factor(true);
        System::login_2factor_provider('email');
        System::login_2factor_grace_days(null);
        System::login_2factor_remember_days(0);
        System::login_2factor_started_at(null);
        System::clearCache();
        RememberedDevices::resetTableCache();
        $this->actAs(static::USER_USER2);
        session()->forget(Define::SYSTEM_KEY_SESSION_AUTH_2FACTOR);

        $this->get(admin_url("files/{$file->uuid}"))->assertRedirect(admin_url('auth-2factor'));
        $this->urls([$file->uuid])->assertRedirect(admin_url('auth-2factor'));
        $this->assertSame([], $this->storage->signed);
    }

    public function testTheIpFilterAppliesAsOnFiles(): void
    {
        $file = $this->picture($this->record(static::TABLE_ALL, 'open'), 'open.png');
        System::web_ip_filters('192.0.2.0/24');
        System::clearCache();
        $server = ['REMOTE_ADDR' => '198.51.100.7'];

        // the page of the filter (as IpFilterExemptionTest), for both
        $files = $this->withServerVariables($server)->get(admin_url("files/{$file->uuid}"), ['Sec-Fetch-Dest' => 'image']);
        $this->assertStringContainsString('Exment | Error', strval($files->getContent()));
        $this->assertFalse($files->isRedirect());
        $urls = $this->withServerVariables($server)->postJson(admin_url('files/urls'), ['files' => [$file->uuid]]);
        $this->assertStringContainsString('Exment | Error', strval($urls->getContent()));
        $this->assertStringNotContainsString('"urls"', strval($urls->getContent()));
        $this->assertSame([], $this->storage->signed);
    }

    public function testTheThrottle(): void
    {
        $limit = max(1, intval(config('exment.file_urls_per_minute', 30)));
        for ($i = 0; $i < $limit; $i++) {
            $this->urls([])->assertOk();
        }
        $this->urls([make_uuid()])->assertStatus(429);
        // /files is not counted with it
        $file = $this->picture($this->record(static::TABLE_ALL, 'open'), 'open.png');
        $this->assertFilesGives($file, true);
    }

    // the logs and the queries ----------------------------------------------------------------

    /**
     * One row of the operation log for each file asked, as one request to /files each wrote, and
     * no url of the storage in any log.
     */
    public function testTheLogsHaveARowForEachFileAndNoUrl(): void
    {
        $record = $this->record(static::TABLE_ALL, 'open');
        $a = $this->picture($record, 'a.png');
        $b = $this->picture($record, 'b.png');
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
            $logged[] = $event->message . json_encode($event->context);
        });

        $before = OperationLog::query()->max('id') ?? 0;
        $this->get(admin_url("files/{$a->uuid}"), ['Sec-Fetch-Dest' => 'image']);
        $today = OperationLog::query()->where('id', '>', $before)->get();
        $this->assertCount(1, $today, 'a request to /files writes one row');

        $before = OperationLog::query()->max('id') ?? 0;
        $this->urls([$a->uuid, $b->uuid, make_uuid()])->assertOk();
        $rows = OperationLog::query()->where('id', '>', $before)->get();
        $views = $rows->where('method', 'GET');
        $this->assertCount(3, $views, 'one for each file asked');
        $this->assertSame($today->first()->path, $views->first()->path, 'the same path as /files');
        foreach ($rows as $row) {
            $this->assertStringNotContainsString('storage.example.com', json_encode($row->toArray()) ?: '');
        }
        foreach ($logged as $line) {
            $this->assertStringNotContainsString('storage.example.com', $line);
        }
    }

    public function testTheFileRowsAreReadTogether(): void
    {
        $record = $this->record(static::TABLE_ALL, 'open');
        $asked = [];
        for ($i = 0; $i < 10; $i++) {
            $asked[] = $this->picture($record, "p{$i}.png")->uuid;
        }
        \DB::enableQueryLog();
        \DB::flushQueryLog();
        $this->assertCount(10, $this->urls($asked)->assertOk()->json('urls'));
        $fileQueries = array_filter(\DB::getQueryLog(), fn ($q) => preg_match('/^select .* from [`"]?files[`"]?/i', $q['query']) === 1);
        \DB::disableQueryLog();
        $this->assertCount(1, $fileQueries, 'one query for the file rows');
    }

    // helpers ---------------------------------------------------------------------------------

    /**
     * @param array<mixed> $files
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    protected function urls(array $files): TestResponse
    {
        return $this->postJson(admin_url('files/urls'), ['files' => $files]);
    }

    /**
     * What /files/<uuid> answers a picture of a page: a redirect to the storage, or not.
     */
    protected function assertFilesGives(ExmentFile $file, bool $gives): void
    {
        $answer = $this->get(admin_url("files/{$file->uuid}"), ['Sec-Fetch-Dest' => 'image']);
        $location = strval($answer->headers->get('Location'));
        $this->assertSame($gives, $answer->isRedirect() && str_starts_with($location, 'https://storage.example.com/'), "/files/{$file->uuid}: " . $answer->getStatusCode());
    }

    protected function actAs(int $base_user_id): void
    {
        $user = LoginUser::where('base_user_id', $base_user_id)->first();
        if (!$user instanceof LoginUser) {
            $this->fail("the test data has no login user for the user $base_user_id");
        }
        $this->be($user);
        System::clearRequestSession();
    }

    protected function record(string $table_name, string $text): CustomValue
    {
        $table = CustomTable::getEloquent($table_name);
        if (!$table instanceof CustomTable) {
            $this->fail("the test data has no $table_name table");
        }
        $row = $table->getValueModel();
        $row->setValue(['text' => $text]);
        $row->save();

        return $row;
    }

    protected function putFile(string $fileType, string $dir, string $name): ExmentFile
    {
        $file = ExmentFile::storeAs($fileType, strval(base64_decode(static::PNG)), $dir, $name);
        $this->storage->asked = [];
        $this->storage->signed = [];

        return $file;
    }

    /**
     * A file of a record (a column of the record).
     */
    protected function picture(CustomValue $record, string $name): ExmentFile
    {
        $table_name = $record->custom_table->table_name;
        $file = $this->putFile(FileType::CUSTOM_VALUE_COLUMN, $table_name, $name);
        $file->parent_id = $record->id;
        $file->parent_type = $table_name;
        $file->save();

        return $file;
    }
}
