<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Middleware\EnvNotWritable;
use Exceedone\Exment\Services\Installer\AppKey;
use Exceedone\Exment\Services\Installer\InstallingForm;
use Illuminate\Http\Request;

/**
 * The install screens and APP_KEY: the key made at the first screen is kept at the end of the
 * install, and a .env that cannot be written stops on a page that says so.
 * No database: the settings changed here are put back in tearDown.
 */
class InstallerKeyKeptTest extends UnitTestBase
{
    /** @var array{0: mixed, 1: mixed} */
    private $keptConfig;

    protected function setUp(): void
    {
        parent::setUp();
        $this->keptConfig = [config('app.key'), config('exment.shipped_app_key_sha256')];
        // a site whose .env has no key yet (the .env of the tests has one)
        AppKey::$fileKeyReader = fn () => '';
    }

    protected function tearDown(): void
    {
        config(['app.key' => $this->keptConfig[0], 'exment.shipped_app_key_sha256' => $this->keptConfig[1]]);
        AppKey::$envWriter = null;
        AppKey::$installed = null;
        AppKey::$notWritten = null;
        AppKey::$fileKeyReader = null;
        parent::tearDown();
    }

    /**
     * @param array<int, array<string, string>> $written what is written to .env
     */
    private function writer(array &$written): void
    {
        AppKey::$envWriter = function (array $values) use (&$written) {
            $written[] = $values;
        };
    }

    private function notWritable(): void
    {
        AppKey::$envWriter = function (array $values) {
            throw new \ErrorException('file_put_contents(.env): Failed to open stream: Permission denied');
        };
    }

    public function testTheKeyOfTheFirstScreenIsKeptAtTheEnd(): void
    {
        $written = [];
        $this->writer($written);
        config(['app.key' => '']);
        AppKey::$installed = fn () => false;
        // the first screen
        $this->assertTrue(AppKey::ensure());
        $made = config('app.key');
        $this->assertCount(1, $written);

        // the end of the install: key:generate is not run again
        \Artisan::shouldReceive('call')->never();
        $this->assertFalse(InstallingForm::makeKeyIfNeeded());
        $this->assertSame($made, config('app.key'));
        $this->assertCount(1, $written);
    }

    public function testAnEmptyKeyIsMadeAtTheEnd(): void
    {
        config(['app.key' => '']);
        \Artisan::shouldReceive('call')->once()->with('key:generate', ['--force' => true])->andReturn(0);
        $this->assertTrue(InstallingForm::makeKeyIfNeeded());
    }

    public function testTheKeyOfAZipIsMadeAtTheEnd(): void
    {
        $zipKey = 'base64:' . base64_encode(random_bytes(32));
        config(['app.key' => $zipKey, 'exment.shipped_app_key_sha256' => hash('sha256', $zipKey)]);
        \Artisan::shouldReceive('call')->once()->with('key:generate', ['--force' => true])->andReturn(0);
        $this->assertTrue(InstallingForm::makeKeyIfNeeded());
    }

    public function testTheKeyNotWrittenIsLoggedAsAnError(): void
    {
        $this->notWritable();
        config(['app.key' => '']);
        AppKey::$installed = fn () => false;
        $log = \Log::spy();
        $this->assertTrue(AppKey::ensure());
        // the full path: in the log only
        $log->shouldHaveReceived('error')->once()->withArgs(function ($message) {
            return str_contains(strval($message), 'cannot write APP_KEY to .env')
                && str_contains(strval($message), path_join(base_path(), '.env'));
        });
        $this->assertSame(path_join(base_path(), '.env'), AppKey::$notWritten);
        // this request still has a key (nothing breaks before the page)
        $this->assertNotSame('', strval(config('app.key')));
    }

    public function testAKeyWrittenLeavesNoPage(): void
    {
        $written = [];
        $this->writer($written);
        config(['app.key' => '']);
        AppKey::$installed = fn () => false;
        $this->assertTrue(AppKey::ensure());
        $this->assertNull(AppKey::$notWritten);
    }

    public function testTheInstallerSaysWhyWhenEnvIsNotWritable(): void
    {
        $this->notWritable();
        config(['app.key' => '']);
        AppKey::$installed = fn () => false;
        $this->assertTrue(AppKey::ensure());

        // ajax: if the page were not there, a page of Exment could end the test (exit)
        $response = $this->get(admin_url('install'), ['X-Requested-With' => 'XMLHttpRequest', 'Accept-Language' => 'ja']);
        $response->assertStatus(200);
        $this->assertFalse($response->isRedirection(), 'no redirect');
        $response->assertSee(trans('exment::exment.install.env_not_writable.title', [], 'ja'));
        $response->assertSee(trans('exment::exment.install.env_not_writable.path', [], 'ja'));
        // no path of the server on the page (anyone may open it before the install)
        $response->assertDontSee(base_path(), false);
        $this->assertStringNotContainsString(base_path(), strval($response->getContent()));
        $response->assertSee('php artisan key:generate');
        // no cookie at all: nothing encrypted, no session
        $this->assertSame([], $response->headers->getCookies());
        $this->assertStringContainsString('no-store', strval($response->headers->get('Cache-Control')));

        // the next request the same (no loop: the same page, never a redirect)
        $this->get(admin_url('install'), ['X-Requested-With' => 'XMLHttpRequest', 'Accept-Language' => 'en'])
            ->assertStatus(200)
            ->assertSee(trans('exment::exment.install.env_not_writable.title', [], 'en'));
    }

    public function testThePageInEachLanguage(): void
    {
        foreach (EnvNotWritable::LOCALES as $locale) {
            $request = Request::create('/install', 'GET', [], [], [], ['HTTP_ACCEPT_LANGUAGE' => str_replace('_', '-', $locale)]);
            $html = strval(EnvNotWritable::response($request)->getContent());
            foreach (['title', 'text', 'path', 'todo', 'writable', 'key_generate', 'reload'] as $key) {
                $line = 'exment::exment.install.env_not_writable.' . $key;
                $text = strval(trans($line, [], $locale));
                $this->assertNotSame($line, $text, "{$locale}: {$key}");
                $this->assertStringContainsString(e($text), $html, "{$locale}: {$key}");
            }
            $this->assertStringNotContainsString(base_path(), $html, $locale);
        }
    }
}
