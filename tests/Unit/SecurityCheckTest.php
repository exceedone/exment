<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Enums\SystemRequireResult;
use Exceedone\Exment\Services\SystemRequire\Security;
use Illuminate\Support\Facades\Http;

/**
 * The security check (ISS02833): each item from the settings, the site asked about
 * itself through a fake, the items a SaaS site sees, and the fixes.
 */
class SecurityCheckTest extends UnitTestBase
{
    /** @var array<string> */
    protected $tempDirs = [];

    protected function setUp(): void
    {
        parent::setUp();
        // the paths of the fakes below are of a site with the prefix "admin"
        config(['admin.route.prefix' => 'admin']);
    }

    protected function tearDown(): void
    {
        Security\SiteProbe::clear();
        foreach ($this->tempDirs as $dir) {
            @rmdir($dir);
        }
        parent::tearDown();
    }

    public function testDebugEnvAndKey(): void
    {
        config(['app.debug' => true, 'app.env' => 'local', 'app.key' => '']);
        $this->assertSame(SystemRequireResult::NG, (new Security\AppDebugSecurity())->checkResult());
        $this->assertSame(SystemRequireResult::WARNING, (new Security\AppEnvSecurity())->checkResult());
        $this->assertSame(SystemRequireResult::NG, (new Security\AppKeySecurity())->checkResult());

        config(['app.debug' => false, 'app.env' => 'production', 'app.key' => 'base64:' . base64_encode(random_bytes(32))]);
        $this->assertSame(SystemRequireResult::OK, (new Security\AppDebugSecurity())->checkResult());
        $this->assertSame(SystemRequireResult::OK, (new Security\AppEnvSecurity())->checkResult());
        $this->assertSame(SystemRequireResult::OK, (new Security\AppKeySecurity())->checkResult());
        $this->assertFalse((new Security\AppDebugSecurity())->canFix(), 'nothing to fix');

        config(['app.key' => 'SomeRandomString']);
        $this->assertSame(SystemRequireResult::NG, (new Security\AppKeySecurity())->checkResult());
        // a new key is never made from the screen
        $this->assertFalse((new Security\AppKeySecurity())->canFix());
    }

    /**
     * The list of the APP_KEY of the download zips, as read by the check.
     *
     * @param array<string, true>|null $hashes null: read the file again
     */
    protected function shippedList(?array $hashes): void
    {
        $ref = new \ReflectionProperty(Security\AppKeySecurity::class, 'shipped');
        $ref->setAccessible(true);
        $ref->setValue(null, $hashes);
    }

    /**
     * The APP_KEY of a download zip: named by the line its .env has (EXMENT_SHIPPED_APP_KEY_SHA256),
     * or by the list of the zips published. A high risk, with its own words.
     */
    public function testTheKeyOfTheDownloadZip(): void
    {
        $zipKey = 'base64:' . base64_encode(random_bytes(32));
        try {
            // the line of the .env of the zip
            config(['app.key' => $zipKey, 'exment.shipped_app_key_sha256' => hash('sha256', $zipKey)]);
            $this->shippedList([]);
            $item = new Security\AppKeySecurity();
            $this->assertTrue(Security\AppKeySecurity::isShipped());
            $this->assertSame(SystemRequireResult::NG, $item->checkResult());
            $this->assertTrue($item->isHigh());
            $this->assertSame(exmtrans('security_check.item.app_key.shipped_warning'), $item->getMessage());
            $this->assertSame(exmtrans('security_check.item.app_key.shipped_fix'), $item->getFixText());
            $this->assertFalse($item->canFix(), 'a new key is never made from the screen');
            // written in capitals
            config(['exment.shipped_app_key_sha256' => strtoupper(hash('sha256', $zipKey))]);
            $this->assertTrue(Security\AppKeySecurity::isShipped());

            // php artisan key:generate: the line stays and does not match any more
            config(['app.key' => 'base64:' . base64_encode(random_bytes(32))]);
            $item = new Security\AppKeySecurity();
            $this->assertFalse(Security\AppKeySecurity::isShipped());
            $this->assertSame(SystemRequireResult::OK, $item->checkResult());
            $this->assertFalse($item->isHigh());
            $this->assertSame(exmtrans('security_check.item.app_key.fix'), $item->getFixText());

            // the list of the zips published (a zip without the line)
            config(['app.key' => $zipKey, 'exment.shipped_app_key_sha256' => null]);
            $this->shippedList([hash('sha256', $zipKey) => true]);
            $item = new Security\AppKeySecurity();
            $this->assertSame(SystemRequireResult::NG, $item->checkResult());
            $this->assertTrue($item->isHigh());
            $this->assertSame(exmtrans('security_check.item.app_key.shipped_warning'), $item->getMessage());

            // a sample value keeps its own words and is no high risk
            config(['app.key' => 'SomeRandomString']);
            $item = new Security\AppKeySecurity();
            $this->assertSame(SystemRequireResult::NG, $item->checkResult());
            $this->assertFalse($item->isHigh());
            $this->assertSame(exmtrans('security_check.item.app_key.warning'), $item->getMessage());
        } finally {
            $this->shippedList(null);
        }
    }

    /**
     * After exment:app-key rotate: APP_KEY is a key of this site, but the one of the zip is still
     * among the previous keys (still read) until forget-previous. Told, with the steps left;
     * other previous keys, or none, are not.
     */
    public function testTheKeyOfTheZipAmongThePreviousKeys(): void
    {
        $zipKey = 'base64:' . base64_encode(random_bytes(32));
        $before = [config('app.key'), config('app.previous_keys'), config('exment.app_previous_keys'), config('exment.shipped_app_key_sha256')];
        try {
            $this->shippedList([hash('sha256', $zipKey) => true]);
            config(['app.key' => 'base64:' . base64_encode(random_bytes(32)), 'exment.shipped_app_key_sha256' => null, 'exment.app_previous_keys' => '']);

            // the key of the zip among the previous keys
            config(['app.previous_keys' => ['base64:' . base64_encode(random_bytes(32)), $zipKey]]);
            $item = new Security\AppKeySecurity();
            $this->assertFalse(Security\AppKeySecurity::isShipped());
            $this->assertTrue(Security\AppKeySecurity::previousShipped());
            $this->assertTrue(Security\AppKeySecurity::onlyPreviousShipped());
            $this->assertSame(SystemRequireResult::NG, $item->checkResult());
            $this->assertTrue($item->isHigh());
            $this->assertSame(exmtrans('security_check.item.app_key.previous_shipped_warning'), $item->getMessage());
            $this->assertSame(exmtrans('security_check.item.app_key.previous_shipped_fix'), $item->getFixText());
            $this->assertFalse($item->canFix());

            // as the line of .env only (APP_PREVIOUS_KEYS, the config not set from it yet)
            config(['app.previous_keys' => [], 'exment.app_previous_keys' => ' base64:' . base64_encode(random_bytes(32)) . ' , ' . $zipKey . ' ']);
            $this->assertTrue(Security\AppKeySecurity::previousShipped());
            $this->assertSame(SystemRequireResult::NG, (new Security\AppKeySecurity())->checkResult());

            // other previous keys: nothing to tell
            config(['app.previous_keys' => ['base64:' . base64_encode(random_bytes(32))], 'exment.app_previous_keys' => '']);
            $item = new Security\AppKeySecurity();
            $this->assertFalse(Security\AppKeySecurity::previousShipped());
            $this->assertFalse(Security\AppKeySecurity::onlyPreviousShipped());
            $this->assertSame(SystemRequireResult::OK, $item->checkResult());
            $this->assertFalse($item->isHigh());
            $this->assertSame(exmtrans('security_check.item.app_key.fix'), $item->getFixText());

            // no previous keys (after forget-previous)
            config(['app.previous_keys' => [], 'exment.app_previous_keys' => '']);
            $item = new Security\AppKeySecurity();
            $this->assertFalse(Security\AppKeySecurity::previousShipped());
            $this->assertSame(SystemRequireResult::OK, $item->checkResult());
            $this->assertFalse($item->isHigh());

            // APP_KEY still the one of the zip: its own words first
            config(['app.key' => $zipKey, 'app.previous_keys' => [$zipKey]]);
            $item = new Security\AppKeySecurity();
            $this->assertFalse(Security\AppKeySecurity::onlyPreviousShipped());
            $this->assertSame(exmtrans('security_check.item.app_key.shipped_warning'), $item->getMessage());
            $this->assertSame(exmtrans('security_check.item.app_key.shipped_fix'), $item->getFixText());
        } finally {
            config(['app.key' => $before[0], 'app.previous_keys' => $before[1], 'exment.app_previous_keys' => $before[2], 'exment.shipped_app_key_sha256' => $before[3]]);
            $this->shippedList(null);
        }
    }

    /**
     * The list shipped with Exment: SHA-256 only (never a key), and a key of this site is not in it.
     */
    public function testTheListOfTheDownloadZips(): void
    {
        $file = exment_package_path(Security\AppKeySecurity::SHIPPED_LIST);
        $this->assertFileExists($file);
        $hashes = 0;
        foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || strpos($line, '#') === 0) {
                continue;
            }
            $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $line, 'a line of the list is a SHA-256');
            $hashes++;
        }
        $this->assertGreaterThan(0, $hashes);
        $this->shippedList(null);
        try {
            config(['app.key' => 'base64:' . base64_encode(random_bytes(32)), 'exment.shipped_app_key_sha256' => null]);
            $this->assertFalse(Security\AppKeySecurity::isShipped());
            $this->assertSame(SystemRequireResult::OK, (new Security\AppKeySecurity())->checkResult());
        } finally {
            $this->shippedList(null);
        }
    }

    /**
     * The archives published later are in the list too, as the check reads it (one of them).
     */
    public function testTheListHasTheArchivesPublishedLater(): void
    {
        $this->shippedList(null);
        try {
            $read = new \ReflectionMethod(Security\AppKeySecurity::class, 'shippedHashes');
            $hashes = $read->invoke(null);
            $this->assertArrayHasKey('004d47ddae1acdd57120cbfa853ac01bd602f165f7065db365c5a53f4877589b', $hashes);
            $this->assertGreaterThanOrEqual(414, count($hashes));
        } finally {
            $this->shippedList(null);
        }
    }

    /**
     * The words of the key of the zip, in every language.
     */
    public function testTheWordsOfTheKeyOfTheZipInEveryLanguage(): void
    {
        foreach (['de', 'en', 'es', 'ja', 'ko', 'vi', 'zh_CN'] as $locale) {
            foreach (['shipped_warning', 'shipped_fix'] as $name) {
                $text = trans('exment::exment.security_check.item.app_key.' . $name, [], $locale);
                $this->assertIsString($text);
                $this->assertStringStartsNotWith('exment::', $text, "$name in $locale");
            }
            // the key changed with the saved data kept (exment:app-key), not key:generate
            $fix = trans('exment::exment.security_check.item.app_key.shipped_fix', [], $locale);
            $this->assertStringContainsString('exment:app-key rotate', $fix, $locale);
            $this->assertStringContainsString('exment:app-key forget-previous', $fix, $locale);
            $this->assertStringNotContainsString('key:generate', $fix, $locale);

            // the key of the zip still among the previous keys: the steps left, in their order
            foreach (['previous_shipped_warning', 'previous_shipped_fix'] as $name) {
                $text = trans('exment::exment.security_check.item.app_key.' . $name, [], $locale);
                $this->assertIsString($text);
                $this->assertStringStartsNotWith('exment::', $text, "$name in $locale");
            }
            $fix = trans('exment::exment.security_check.item.app_key.previous_shipped_fix', [], $locale);
            $migrate = strpos($fix, 'exment:app-key migrate');
            $status = strpos($fix, 'exment:app-key status');
            $forget = strpos($fix, 'exment:app-key forget-previous');
            $this->assertNotFalse($migrate, $locale);
            $this->assertNotFalse($status, $locale);
            $this->assertNotFalse($forget, $locale);
            $this->assertTrue($migrate < $status && $status < $forget, $locale);
        }
    }

    public function testDisplayErrors(): void
    {
        try {
            foreach (['1' => SystemRequireResult::WARNING, 'On' => SystemRequireResult::WARNING, 'stdout' => SystemRequireResult::WARNING, '' => SystemRequireResult::OK, '0' => SystemRequireResult::OK, 'Off' => SystemRequireResult::OK, 'stderr' => SystemRequireResult::OK] as $value => $result) {
                Security\DisplayErrorsSecurity::$value = fn () => strval($value);
                $this->assertSame($result, (new Security\DisplayErrorsSecurity())->checkResult(), 'display_errors=' . $value);
            }
            Security\DisplayErrorsSecurity::$value = fn () => 'On';
            $item = new Security\DisplayErrorsSecurity();
            $this->assertStringContainsString('.user.ini', strval($item->getFixText()));
            $this->assertSame(Security\SecurityBase::SCOPE_SERVER, $item->scope(), 'a SaaS site cannot change it');
            $this->assertFalse($item->canFix(), 'not from the page');
            $this->assertContains('display_errors', Security\SecurityCheck::INSTALL_ITEMS);
        } finally {
            Security\DisplayErrorsSecurity::$value = null;
        }
    }

    public function testTheSessionCookie(): void
    {
        config(['app.url' => 'http://example.test', 'session.http_only' => true, 'session.same_site' => 'lax', 'session.secure' => false]);
        // on http, secure is not asked for (it would stop the sign-in)
        $this->assertSame([], (new Security\SessionCookieSecurity())->wanted());

        config(['app.url' => 'https://example.test', 'session.same_site' => null]);
        $this->assertSame(['SESSION_SAME_SITE' => 'lax', 'SESSION_SECURE_COOKIE' => 'true'], (new Security\SessionCookieSecurity())->wanted());
        $this->assertSame(SystemRequireResult::WARNING, (new Security\SessionCookieSecurity())->checkResult());
    }

    /**
     * SESSION_SECURE_COOKIE not set: the cookie is secure on a request over https, so the
     * page (over https) does not ask for it; the command line (not https) still does.
     */
    public function testTheSessionCookieNotSetIsSecureOverHttps(): void
    {
        config(['app.url' => 'https://example.test', 'session.http_only' => true, 'session.same_site' => 'lax', 'session.secure' => null]);
        $this->assertSame(['SESSION_SECURE_COOKIE' => 'true'], (new Security\SessionCookieSecurity())->wanted());

        $this->app['request']->server->set('HTTPS', 'on');
        $this->assertTrue(Security\SessionCookieSecurity::secure());
        $this->assertSame([], (new Security\SessionCookieSecurity())->wanted());
        $this->assertSame(SystemRequireResult::OK, (new Security\SessionCookieSecurity())->checkResult());
        $this->assertStringContainsString('secure=true (auto)', strval((new Security\SessionCookieSecurity())->getResultText()));

        // set to false: asked for, also over https
        config(['session.secure' => false]);
        $this->assertSame(['SESSION_SECURE_COOKIE' => 'true'], (new Security\SessionCookieSecurity())->wanted());
        $this->app['request']->server->remove('HTTPS');
    }

    /**
     * A site without the admin prefix (the default of a new site from 7.2.1): the login
     * page is /auth/login, not /admin/auth/login (which only redirects there). The lines
     * to add are for Apache (.htaccess) and nginx.
     */
    public function testTheHeadersOfASiteWithoutThePrefix(): void
    {
        config(['app.url' => 'https://example.test', 'admin.route.prefix' => '']);
        Http::fake([
            'https://example.test/auth/login' => Http::response('', 200, [
                'X-Frame-Options' => 'SAMEORIGIN',
                'X-Content-Type-Options' => 'nosniff',
                'Referrer-Policy' => 'same-origin',
                'Strict-Transport-Security' => 'max-age=31536000',
            ]),
            'https://example.test/*' => Http::response('', 302),
        ]);
        $this->assertSame('auth/login', Security\SiteProbe::adminPath('auth/login'));
        $this->assertSame([], (new Security\HeadersSecurity())->missing());

        config(['admin.route.prefix' => '/admin/']);
        $this->assertSame('admin/auth/login', Security\SiteProbe::adminPath('/auth/login'));
    }

    public function testTheHeadersOfTheLoginPage(): void
    {
        config(['app.url' => 'https://example.test']);
        Http::fake(['https://example.test/admin/auth/login' => Http::response('', 200, [
            'X-Frame-Options' => 'SAMEORIGIN',
            'X-Content-Type-Options' => 'nosniff',
        ])]);
        $check = new Security\HeadersSecurity();
        $this->assertSame(['referrer-policy', 'strict-transport-security'], $check->missing());
        $this->assertSame(SystemRequireResult::WARNING, $check->checkResult());
        $this->assertStringContainsString('Referrer-Policy', strval($check->getFixText()));
        $this->assertStringContainsString('Header always set Referrer-Policy', strval($check->getFixText()));
        $this->assertStringContainsString('add_header Referrer-Policy', strval($check->getFixText()));
    }

    public function testNoHstsAskedOnHttp(): void
    {
        config(['app.url' => 'http://example.test']);
        Http::fake(['http://example.test/admin/auth/login' => Http::response('', 200, [
            'X-Frame-Options' => 'SAMEORIGIN',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'same-origin',
        ])]);
        $this->assertSame([], (new Security\HeadersSecurity())->missing());
    }

    public function testWhatMustNotBeServed(): void
    {
        config(['app.url' => 'https://example.test']);
        Http::fake([
            'https://example.test/.env' => Http::response('APP_KEY=', 200),
            'https://example.test/*' => Http::response('', 404),
        ]);
        $check = new Security\ExposedPathSecurity();
        $this->assertSame(['.env'], $check->exposed());
        $this->assertSame(SystemRequireResult::NG, $check->checkResult());
        $this->assertTrue($check->isHigh());
    }

    public function testBasicAuthInFrontOfTheSiteIsNotChecked(): void
    {
        config(['app.url' => 'https://example.test']);
        Http::fake(['https://example.test/*' => Http::response('', 401, ['WWW-Authenticate' => 'Basic realm="site"'])]);
        // not "headers missing", not "nothing served"
        $headers = new Security\HeadersSecurity();
        $this->assertNull($headers->missing());
        $this->assertSame(exmtrans('security_check.not_checked'), $headers->getResultText());
        $exposed = new Security\ExposedPathSecurity();
        $this->assertNull($exposed->exposed());
        $this->assertSame(SystemRequireResult::WARNING, $exposed->checkResult());
        $this->assertFalse($exposed->checked());
    }

    public function testARedirectOfTheLoginPageIsNotChecked(): void
    {
        config(['app.url' => 'https://example.test']);
        Http::fake(['https://example.test/*' => Http::response('', 302, ['Location' => 'https://example.test/other'])]);
        $this->assertNull((new Security\HeadersSecurity())->missing());
    }

    public function testNothingServedWhenRefused(): void
    {
        config(['app.url' => 'https://example.test']);
        Http::fake(['https://example.test/*' => Http::response('', 403)]);
        $this->assertSame([], (new Security\ExposedPathSecurity())->exposed());
    }

    public function testASiteThatCannotReachItselfIsNotOk(): void
    {
        config(['app.url' => 'https://example.test']);
        Http::fake(function () {
            throw new \Illuminate\Http\Client\ConnectionException('no route');
        });
        $exposed = new Security\ExposedPathSecurity();
        $this->assertNull($exposed->exposed());
        $this->assertFalse($exposed->checked());
        $this->assertNotSame(SystemRequireResult::OK, $exposed->checkResult());
        $this->assertNull((new Security\HeadersSecurity())->missing());
        // unknown, said so: not the wording of a problem, and how to look by hand
        $this->assertSame(exmtrans('security_check.item.exposed_path.unknown'), $exposed->getMessage());
        $this->assertNotSame(exmtrans('security_check.item.exposed_path.warning'), $exposed->getMessage());
        $this->assertStringContainsString('https://example.test/.env', strval($exposed->getFixText()));
        $headers = new Security\HeadersSecurity();
        $this->assertSame(exmtrans('security_check.item.headers.unknown'), $headers->getMessage());
        $this->assertStringContainsString('https://example.test/admin/auth/login', strval($headers->getFixText()));
        $this->assertFalse($exposed->isHigh());
    }

    /**
     * A site that does not reach itself waits once: the other paths and items do not ask again
     * (it is remembered for a while), and a short time out.
     */
    public function testOneProbeThatFailsStopsTheOthers(): void
    {
        config(['app.url' => 'https://example.test']);
        $asked = 0;
        Http::fake(function () use (&$asked) {
            $asked++;
            throw new \Illuminate\Http\Client\ConnectionException('timed out');
        });
        $this->assertNull((new Security\ExposedPathSecurity())->exposed());
        $this->assertNull((new Security\HeadersSecurity())->missing());
        $this->assertSame(1, $asked, 'one request, not one for each path and item');
        $this->assertLessThanOrEqual(3, Security\SiteProbe::TIMEOUT_SECONDS);
        // a site that answers again: asked once it is cleared
        Security\SiteProbe::clear();
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['https://example.test/*' => Http::response('', 404)]);
        $this->assertSame([], (new Security\ExposedPathSecurity())->exposed());
    }

    /**
     * Without APP_URL (empty, or not in .env so that Laravel says http://localhost) the site is not
     * asked, and the items say so: set APP_URL.
     */
    /**
     * "Weak or not" of a password is kept for its hash: the candidates are hashed once for it,
     * a password changed (another hash) is checked again, and the user code is in the key.
     */
    public function testTheWeakPasswordKeptForItsHash(): void
    {
        $weak = \Hash::make('adminadmin');
        $this->assertTrue(Security\AdminPasswordSecurity::isWeak($weak, 'someone'));
        $key = 'exment_admin_password_weak:' . hash('sha256', $weak . "\0" . 'someone');
        $this->assertSame('weak', \Cache::get($key));
        // kept: what is kept is answered, without hashing again
        \Cache::put($key, 'not', 60);
        $this->assertFalse(Security\AdminPasswordSecurity::isWeak($weak, 'someone'));
        \Cache::forget($key);

        // a password changed: another hash, checked
        $strong = \Hash::make('a-long-pass-phrase-' . uniqid());
        $this->assertFalse(Security\AdminPasswordSecurity::isWeak($strong, 'someone'));
        // the user code: the same hash, another code
        $code = \Hash::make('taro');
        $this->assertTrue(Security\AdminPasswordSecurity::isWeak($code, 'taro'));
        $this->assertFalse(Security\AdminPasswordSecurity::isWeak($code, 'jiro'));
        $this->assertFalse(Security\AdminPasswordSecurity::isWeak('', 'taro'));
    }

    /**
     * APP_URL of localhost (the .env of exment.zip) on a site opened at another address: the site
     * is not asked, and the items say APP_URL is not its address.
     */
    public function testAppUrlOfLocalhostOnASiteOpenedElsewhere(): void
    {
        config(['app.url' => 'http://localhost', 'exment.site_probe_url' => '']);
        $asked = 0;
        Http::fake(function () use (&$asked) {
            $asked++;
            return Http::response('', 200);
        });
        $this->app->instance('request', \Illuminate\Http\Request::create('https://exment.example.com/admin/security_check'));
        $this->assertSame('exment.example.com', Security\SiteProbe::otherAddress());
        $this->assertNull(Security\SiteProbe::base());
        $text = (new Security\HeadersSecurity())->getResultText();
        $this->assertSame(exmtrans('security_check.app_url_other', ['app_url' => 'http://localhost', 'host' => 'exment.example.com']), $text);
        $this->assertStringContainsString('exment.example.com', strval($text));
        $this->assertSame(0, $asked);

        // opened at localhost itself, or APP_URL its address: asked
        $this->app->instance('request', \Illuminate\Http\Request::create('http://127.0.0.1/admin'));
        $this->assertNull(Security\SiteProbe::otherAddress());
        config(['app.url' => 'https://exment.example.com']);
        $this->app->instance('request', \Illuminate\Http\Request::create('https://other.example.com/admin'));
        $this->assertNull(Security\SiteProbe::otherAddress());
        // EXMENT_SITE_PROBE_URL: asked there
        config(['app.url' => 'http://localhost', 'exment.site_probe_url' => 'http://web']);
        $this->assertNull(Security\SiteProbe::otherAddress());
        $this->assertSame('http://web', Security\SiteProbe::base());
    }

    public function testWithoutAppUrlTheSiteIsNotAsked(): void
    {
        config(['app.url' => '', 'exment.site_probe_url' => '']);
        $asked = 0;
        Http::fake(function () use (&$asked) {
            $asked++;
            return Http::response('', 200);
        });
        $this->assertTrue(Security\SiteProbe::noAddress());
        $headers = new Security\HeadersSecurity();
        $this->assertNull($headers->missing());
        $this->assertSame(exmtrans('security_check.no_app_url'), $headers->getResultText());
        $this->assertSame(exmtrans('security_check.no_app_url'), (new Security\ExposedPathSecurity())->getResultText());
        $this->assertSame(0, $asked);
        // EXMENT_SITE_PROBE_URL alone is an address
        config(['exment.site_probe_url' => 'http://web']);
        $this->assertFalse(Security\SiteProbe::noAddress());
    }

    public function testStorageOpenToEveryone(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('no POSIX permissions here');
        }
        $dir = sys_get_temp_dir() . '/exment_security_' . uniqid('', true);
        mkdir($dir);
        $this->tempDirs[] = $dir;
        chmod($dir, 0777);

        $check = new Security\FilePermissionSecurity();
        $check->storage = $dir;
        $this->assertTrue($check->storageOpen());

        chmod($dir, 0750);
        $this->assertFalse($check->storageOpen());
    }

    public function testLogsAndSessionsReadableByOthers(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('no POSIX permissions here');
        }
        $dir = sys_get_temp_dir() . '/exment_security_' . uniqid('', true);
        mkdir($dir . '/logs', 0750, true);
        mkdir($dir . '/framework/sessions', 0750, true);
        chmod($dir, 0750);
        chmod($dir . '/logs', 0750);
        chmod($dir . '/framework/sessions', 0750);
        file_put_contents($dir . '/framework/sessions/abc', 'a session');
        chmod($dir . '/framework/sessions/abc', 0600);
        file_put_contents($dir . '/logs/laravel.log', 'a log');
        chmod($dir . '/logs/laravel.log', 0644);

        $check = new Security\FilePermissionSecurity();
        $check->files = new FilePermissionTuningNone();
        $check->storage = $dir;
        $this->assertSame(['logs/*' => '644'], $check->storageReadable());
        $this->assertSame(SystemRequireResult::WARNING, $check->checkResult());
        $this->assertStringContainsString('storage/logs/* (644)', strval($check->getResultText()));
        $this->assertStringContainsString('chmod -R o-rwx storage', strval($check->getFixText()));

        // a folder open to the others (755) with the files closed
        chmod($dir . '/logs/laravel.log', 0640);
        chmod($dir . '/framework/sessions', 0755);
        $this->assertSame(['framework/sessions' => '755'], $check->storageReadable());

        chmod($dir . '/framework/sessions', 0750);
        $this->assertSame([], $check->storageReadable());
        $this->assertSame(SystemRequireResult::OK, $check->checkResult());

        @unlink($dir . '/framework/sessions/abc');
        @unlink($dir . '/logs/laravel.log');
        @rmdir($dir . '/framework/sessions');
        @rmdir($dir . '/framework');
        @rmdir($dir . '/logs');
        @rmdir($dir);
    }

    public function testASaasSiteSeesOnlyWhatItCanFix(): void
    {
        config(['exment.features_locked' => '']);
        $all = array_keys((new Security\SecurityCheck())->items());
        $this->assertContains('file_permission', $all);
        $this->assertContains('admin_password', $all);

        config(['exment.features_locked' => 'tuning,studio']);
        $this->assertFalse(Security\SecurityCheck::serverItemsShown());
        $this->assertSame(['admin_password', 'two_factor'], array_keys((new Security\SecurityCheck())->items()));
    }

    public function testOnlyAHighRiskOpensThePageAfterTheInitialize(): void
    {
        // a fresh site without two-step sign-in: the dashboard, told of it there
        $low = new Security\SecurityCheck([new SecurityItemRecorder('two_factor', false)]);
        $this->assertSame(['page' => false, 'high' => 0, 'other' => 1], $low->afterInitialize());

        $high = new Security\SecurityCheck([new SecurityItemRecorder('two_factor', false), new SecurityItemRecorder('app_debug', true, true)]);
        $this->assertSame(['page' => true, 'high' => 1, 'other' => 1], $high->afterInitialize());
        $this->assertSame(['app_debug'], array_keys($high->highProblems()));
    }

    public function testWhatIsAHighRisk(): void
    {
        config(['app.debug' => true]);
        $this->assertTrue((new Security\AppDebugSecurity())->isHigh());
        config(['app.debug' => false]);
        $this->assertFalse((new Security\AppDebugSecurity())->isHigh());

        $this->assertFalse((new Security\TwoFactorSecurity())->isHigh());
        $this->assertFalse((new Security\HeadersSecurity())->isHigh());

        // .env or .git served is high; vendor alone is a problem, not high
        config(['app.url' => 'https://example.test']);
        Http::fake([
            'https://example.test/vendor/*' => Http::response('{}', 200),
            'https://example.test/*' => Http::response('', 404),
        ]);
        $vendor = new Security\ExposedPathSecurity();
        $this->assertSame(['vendor'], $vendor->exposed());
        $this->assertFalse($vendor->isHigh());
    }

    public function testAServedGitIsAHighRisk(): void
    {
        config(['app.url' => 'https://example.test']);
        Http::fake([
            'https://example.test/.git/*' => Http::response('ref: refs/heads/main', 200),
            'https://example.test/*' => Http::response('', 404),
        ]);
        $check = new Security\ExposedPathSecurity();
        $this->assertSame(['.git'], $check->exposed());
        $this->assertTrue($check->isHigh());
    }

    public function testOnlyWhatCanBeFixedIsFixed(): void
    {
        $fixable = new SecurityItemRecorder('fixable', true);
        $advice = new SecurityItemRecorder('advice', false);
        $check = new Security\SecurityCheck([$fixable, $advice]);

        $this->assertFalse($check->fix('unknown'));
        $this->assertFalse($check->fix('advice'));
        $this->assertSame(0, $advice->fixed);
        $this->assertTrue($check->fix('fixable'));
        $this->assertSame(1, $fixable->fixed);
        $this->assertSame(['fixable', 'advice'], array_keys($check->problems()));
    }
}

/**
 * An item that is never right, fixable or not, counting the fixes.
 */
class SecurityItemRecorder extends Security\SecurityBase
{
    /** @var string */
    protected $name;

    /** @var bool */
    protected $fixable;

    /** @var int */
    public $fixed = 0;

    /** @var bool */
    protected $high;

    public function __construct(string $name, bool $fixable, bool $high = false)
    {
        $this->name = $name;
        $this->fixable = $fixable;
        $this->high = $high;
    }

    public function isHigh(): bool
    {
        return $this->high;
    }

    protected function key(): string
    {
        return $this->name;
    }

    public function scope(): string
    {
        return static::SCOPE_SITE;
    }

    public function checkResult(): string
    {
        return SystemRequireResult::WARNING;
    }

    public function canFix(): bool
    {
        return $this->fixable;
    }

    public function fix(): void
    {
        $this->fixed++;
    }
}

/** The tuning's file check with nothing open (.env and the config cache are not looked at). */
class FilePermissionTuningNone extends \Exceedone\Exment\Services\SystemRequire\Tuning\FilePermissionTuning
{
    /**
     * @return array<string, string>
     */
    public function openFiles(): array
    {
        return [];
    }
}
