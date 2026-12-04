<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\PluginDistribution\BundledPlugins;
use Exceedone\Exment\Services\PluginDistribution\MarketClient;
use Exceedone\Exment\Services\PluginDistribution\MarketSource;
use Exceedone\Exment\Services\PluginDistribution\ReleaseVerifier;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * ISS00420 PR 2: the page of the plugin market. Off at first (feature "plugin_market"), the
 * system administrators only, a page of confirmation before install, update and going back.
 */
class PluginMarketPageTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected const KEY_ID = 'test-release-8';
    protected const UUID = '8b2e3d4c-5f6a-4b7c-9d8e-0f1a2b3c4d5e';
    protected const NAME = 'ExmentMarketSample';
    protected const AJAX = ['X-Requested-With' => 'XMLHttpRequest'];

    /** @var non-empty-string */
    protected string $secretKey = 'x';

    /** @var array<string, string> */
    protected array $files = [];

    /** @var array<string, mixed> */
    protected array $featuresBefore = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        Storage::fake(Define::DISKNAME_ADMIN);
        $pair = sodium_crypto_sign_keypair();
        $this->secretKey = sodium_crypto_sign_secretkey($pair);
        ReleaseVerifier::resetTestKeys();
        ReleaseVerifier::trustForTests(static::KEY_ID, base64_encode(sodium_crypto_sign_publickey($pair)));
        MarketClient::forget();
        Features::reset();
        $this->featuresBefore = Features::settings();
        $this->fakeMarket();
    }

    protected function tearDown(): void
    {
        ReleaseVerifier::resetTestKeys();
        MarketClient::forget();
        System::features($this->featuresBefore);
        System::clearRequestSession();
        Features::reset();
        foreach ([Define::DISKNAME_PLUGIN_LOCAL, Define::DISKNAME_PLUGIN_SYNC] as $disk) {
            try {
                Storage::disk($disk)->deleteDirectory(static::NAME);
            } catch (\Throwable $e) {
                // not there
            }
        }
        parent::tearDown();
    }

    public function testOffAtFirstAndTheAdministratorsOnly(): void
    {
        $this->asAdmin();
        $this->assertNotSame(200, $this->get(admin_url('plugin_market'), static::AJAX)->getStatusCode(), 'off at first');

        $this->useFeature(true);
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1));
        System::clearRequestSession();
        $this->assertNotSame(200, $this->get(admin_url('plugin_market'), static::AJAX)->getStatusCode());
        $this->release('1.0.0');
        $this->assertNotSame(302, $this->post(admin_urls('plugin_market', static::UUID, 'install'), [], static::AJAX)->getStatusCode());
        $this->assertNull($this->installedVersion());
    }

    public function testInstallUpdateAndGoBackEachAfterAConfirmation(): void
    {
        $this->release('1.0.0');
        $this->useFeature(true);
        $this->asAdmin();

        $page = $this->get(admin_url('plugin_market'), static::AJAX)->assertOk();
        $page->assertSee(static::UUID);
        $page->assertSee(admin_urls('plugin_market', static::UUID, 'install'), false);
        $page->assertSee(exmtrans('plugin_market.sent_help', ['source' => 'api.github.com']));

        // the page of confirmation only shows; nothing is installed by a GET
        $this->get(admin_urls('plugin_market', static::UUID, 'install'), static::AJAX)->assertOk()
            ->assertSee('id="plugin-market-confirm"', false);
        $this->assertNull($this->installedVersion());

        $this->post(admin_urls('plugin_market', static::UUID, 'install'), [], static::AJAX)->assertRedirect(admin_url('plugin_market'));
        $this->assertSame('1.0.0', $this->installedVersion());

        // a newer version: shown after "check now", installed only when confirmed
        $this->release('1.2.0');
        $this->post(admin_urls('plugin_market', 'refresh'), [], static::AJAX)->assertRedirect(admin_url('plugin_market'));
        $this->get(admin_url('plugin_market'), static::AJAX)->assertOk()
            ->assertSee(admin_urls('plugin_market', static::UUID, 'update'), false);
        $this->assertSame('1.0.0', $this->installedVersion());
        $this->post(admin_urls('plugin_market', static::UUID, 'update'), [], static::AJAX);
        $this->assertSame('1.2.0', $this->installedVersion());

        // back to the version before
        $this->get(admin_urls('plugin_market', static::UUID, 'rollback'), static::AJAX)->assertOk()
            ->assertSee('1.0.0');
        $this->post(admin_urls('plugin_market', static::UUID, 'rollback'), [], static::AJAX);
        $this->assertSame('1.0.0', $this->installedVersion());

        // an action that is not offered now: refused
        $this->post(admin_urls('plugin_market', static::UUID, 'install'), [], static::AJAX)->assertRedirect(admin_url('plugin_market'));
        $this->assertSame('1.0.0', $this->installedVersion()); // @phpstan-ignore method.alreadyNarrowedType (read again after the refused post)
    }

    public function testNothingWhenTheServerTurnsOffTheUpload(): void
    {
        $this->release('1.0.0');
        $this->useFeature(true);
        $this->asAdmin();
        config(['exment.plugin_upload_enabled' => false]);
        $this->get(admin_url('plugin_market'), static::AJAX)->assertOk()
            ->assertSee(exmtrans('plugin_market.upload_off'))
            ->assertDontSee(admin_urls('plugin_market', static::UUID, 'install'), false);
        $this->post(admin_urls('plugin_market', static::UUID, 'install'), [], static::AJAX);
        $this->assertNull($this->installedVersion());
    }

    public function testAZipThatDoesNotMatchIsNotInstalled(): void
    {
        $this->release('1.0.0');
        $this->files[static::NAME . '-1.0.0.zip'] = $this->zip('1.0.0', '// changed');
        $this->useFeature(true);
        $this->asAdmin();
        $this->post(admin_urls('plugin_market', static::UUID, 'install'), [], static::AJAX)->assertRedirect(admin_url('plugin_market'));
        $this->assertNull($this->installedVersion());
    }

    public function testANewerVersionIsToldOnceWhileTheMarketIsOn(): void
    {
        $this->release('1.0.0');
        $this->useFeature(true);
        $record = MarketClient::latest(static::UUID);
        $this->assertNotNull($record);
        $zip = MarketClient::download($record);
        try {
            BundledPlugins::installFromMarket($record, $zip);
        } finally {
            @unlink($zip);
        }
        $this->assertSame([], MarketClient::updates(), 'up to date');

        $this->release('1.2.0', ['security' => true]);
        $key = 'market:' . static::UUID . ':1.2.0';
        $updates = MarketClient::updates();
        $this->assertCount(1, $updates);
        $this->assertSame(['1.2.0', '1.0.0', true], [$updates[0]['version'], $updates[0]['installed'], $updates[0]['security']]);
        $pending = \Exceedone\Exment\Services\PluginDistribution\AdminNotices::pending();
        $this->assertArrayHasKey($key, $pending);
        $this->assertTrue($pending[$key]['mail'], 'a fix for the safety is mailed too');
        $this->assertStringContainsString(admin_url('plugin_market'), $pending[$key]['body']);

        // the market turned off: nothing is read, nothing told
        $this->useFeature(false);
        $this->assertArrayNotHasKey($key, \Exceedone\Exment\Services\PluginDistribution\AdminNotices::pending());

        // told once
        $this->useFeature(true);
        $before = \Exceedone\Exment\Model\NotifyNavbar::query()->where('notify_subject', 'like', '%' . static::NAME . '%')->orWhere('notify_subject', 'like', '%Exment Market Sample%')->count();
        \Exceedone\Exment\Services\PluginDistribution\AdminNotices::deliver();
        $after = \Exceedone\Exment\Model\NotifyNavbar::query()->where('notify_subject', 'like', '%' . static::NAME . '%')->orWhere('notify_subject', 'like', '%Exment Market Sample%')->count();
        $this->assertGreaterThan($before, $after);
        $this->assertArrayNotHasKey($key, \Exceedone\Exment\Services\PluginDistribution\AdminNotices::pending());
    }

    /** The version installed now (read again each time). */
    protected function installedVersion(): ?string
    {
        $plugin = BundledPlugins::installed(static::UUID);
        return isset($plugin) ? strval($plugin->version) : null;
    }

    protected function asAdmin(): void
    {
        System::clearRequestSession();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function useFeature(bool $enabled): void
    {
        $settings = Features::settings();
        $settings[MarketClient::FEATURE] = ['enabled' => $enabled, 'role_groups' => null, 'menu' => true];
        System::features($settings);
        System::clearRequestSession();
        Features::reset();
    }

    /**
     * @param array<string, mixed> $extra
     */
    protected function release(string $version, array $extra = []): void
    {
        $zip = $this->zip($version);
        $record = $extra + [
            'format' => ReleaseVerifier::FORMAT,
            'uuid' => static::UUID,
            'name' => static::NAME,
            'version' => $version,
            'exment_requires' => '>=6.2',
            'php_requires' => '>=8.1',
            'sha256' => hash('sha256', $zip),
            'size' => strlen($zip),
            'released_at' => '2026-12-05T00:00:00Z',
            'key_id' => static::KEY_ID,
        ];
        $record['signature'] = base64_encode(sodium_crypto_sign_detached(ReleaseVerifier::canonical($record), $this->secretKey));
        $this->files[static::NAME . '-' . $version . '.zip'] = $zip;
        $this->files[static::NAME . '-' . $version . '.json'] = strval(json_encode($record, JSON_UNESCAPED_SLASHES));
        MarketClient::forget();
    }

    protected function zip(string $version, string $extra = ''): string
    {
        $path = strval(tempnam(sys_get_temp_dir(), 'market-page-'));
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('Plugin.php', "<?php\nnamespace App\\Plugins\\" . static::NAME . ";\n\nuse Exceedone\\Exment\\Services\\Plugin\\PluginPageBase;\n\nclass Plugin extends PluginPageBase\n{\n}\n" . $extra . "\n");
        $zip->addFromString('config.json', strval(json_encode([
            'plugin_name' => static::NAME, 'uuid' => static::UUID, 'plugin_view_name' => 'Exment Market Sample', 'description' => 'sample',
            'author' => 'Exceed One', 'version' => $version, 'plugin_type' => 'page', 'uri' => 'exment_market_sample',
        ])));
        $zip->close();
        $content = strval(file_get_contents($path));
        @unlink($path);
        return $content;
    }

    protected function fakeMarket(): void
    {
        Http::fake(function ($request) {
            $url = $request->url();
            if ($url === MarketSource::listUrl()) {
                $list = [];
                foreach (array_keys($this->files) as $file) {
                    $list[] = ['name' => $file, 'type' => 'file'];
                }
                return Http::response(strval(json_encode($list)), 200);
            }
            foreach ($this->files as $file => $content) {
                if ($url === MarketSource::fileUrl($file)) {
                    return Http::response($content, 200);
                }
            }
            return Http::response('', 404);
        });
    }
}
