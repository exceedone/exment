<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\PluginDistribution\AdminNotices;
use Exceedone\Exment\Services\PluginDistribution\AdvisoryVerifier;
use Exceedone\Exment\Services\PluginDistribution\BundledPlugins;
use Exceedone\Exment\Services\PluginDistribution\MarketClient;
use Exceedone\Exment\Services\PluginDistribution\MarketSource;
use Exceedone\Exment\Services\PluginDistribution\ReleaseException;
use Exceedone\Exment\Services\PluginDistribution\ReleaseVerifier;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * ISS00420 PR 4: the advisories of the plugin market (a version taken back, a hole in the
 * safety), signed by keys of their own role: a version they are about is not offered, and an
 * installed one is told to the system administrators.
 */
class PluginMarketAdvisoryTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected const RELEASE_KEY = 'test-release-9';
    protected const ADVISORY_KEY = 'test-advisory-1';
    protected const UUID = '9c3f4e5d-6a7b-4c8d-9e0f-1a2b3c4d5e6f';
    protected const NAME = 'ExmentAdvisorySample';
    protected const AJAX = ['X-Requested-With' => 'XMLHttpRequest'];

    /** @var non-empty-string */
    protected string $releaseSecret = 'x';

    /** @var non-empty-string */
    protected string $advisorySecret = 'x';

    /** @var array<string, string> */
    protected array $files = [];

    /** @var array<string, string> */
    protected array $advisories = [];

    /** @var array<string, mixed> */
    protected array $featuresBefore = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        Storage::fake(Define::DISKNAME_ADMIN);
        ReleaseVerifier::resetTestKeys();
        AdvisoryVerifier::resetTestKeys();
        $pair = sodium_crypto_sign_keypair();
        $this->releaseSecret = sodium_crypto_sign_secretkey($pair);
        ReleaseVerifier::trustForTests(static::RELEASE_KEY, base64_encode(sodium_crypto_sign_publickey($pair)));
        $pair = sodium_crypto_sign_keypair();
        $this->advisorySecret = sodium_crypto_sign_secretkey($pair);
        AdvisoryVerifier::trustForTests(static::ADVISORY_KEY, base64_encode(sodium_crypto_sign_publickey($pair)));
        MarketClient::forget();
        Features::reset();
        $this->featuresBefore = Features::settings();
        $this->fakeMarket();
    }

    protected function tearDown(): void
    {
        ReleaseVerifier::resetTestKeys();
        AdvisoryVerifier::resetTestKeys();
        MarketClient::forget();
        System::features($this->featuresBefore);
        System::clearRequestSession();
        System::clearCache();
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

    public function testTheKeysOfTheTwoRolesAreApart(): void
    {
        $advisory = $this->advisory('EXA-2026-1', '<1.1.0', 'security', '1.1.0');
        AdvisoryVerifier::verify($advisory);

        // an advisory signed by a key of the releases: refused
        $byRelease = $this->sign(array_merge($advisory, ['key_id' => static::RELEASE_KEY]), $this->releaseSecret);
        $this->assertReason('key', fn () => AdvisoryVerifier::verify($byRelease));

        // a release signed by a key of the advisories: refused
        $record = ['format' => ReleaseVerifier::FORMAT, 'uuid' => static::UUID, 'name' => static::NAME, 'version' => '1.0.0',
            'sha256' => str_repeat('a', 64), 'size' => 1, 'key_id' => static::ADVISORY_KEY];
        $record = $this->sign($record, $this->advisorySecret);
        $this->assertReason('key', fn () => ReleaseVerifier::verifyRecord($record));

        // changed after it was signed: refused; no real key of the advisories yet
        $changed = array_merge($advisory, ['versions' => '<9.0.0']);
        $this->assertReason('signature', fn () => AdvisoryVerifier::verify($changed));
        $this->assertSame([], AdvisoryVerifier::TRUSTED_KEYS);
        $this->assertNull(AdvisoryVerifier::publicKey('advisory-2026-1'));
    }

    public function testAVersionTakenBackIsNotOffered(): void
    {
        $this->release('1.0.0');
        $this->release('1.2.0');
        $this->useFeature(true);
        $this->assertSame('1.2.0', MarketClient::latest(static::UUID)['version'] ?? null);

        $this->publish($this->advisory('EXA-2026-2', '1.2.0', 'yanked'));
        $this->publish(['format' => AdvisoryVerifier::FORMAT, 'id' => 'EXA-2026-3'], 'EXA-2026-3.json');
        $result = MarketClient::releases(true);
        $this->assertCount(1, $result['advisories']);
        $this->assertSame('format', $result['unusable']['EXA-2026-3.json'] ?? null);
        $this->assertSame('1.0.0', MarketClient::latest(static::UUID)['version'] ?? null);
    }

    public function testAnInstalledVersionWithAHoleIsTold(): void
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
        $this->assertCount(0, MarketClient::affected());

        $this->publish($this->advisory('EXA-2026-4', '<1.1.0', 'security', '1.1.0', 'Update to 1.1.0.'));
        MarketClient::forget();
        $affected = MarketClient::affected();
        $this->assertCount(1, $affected);
        $key = 'advisory:EXA-2026-4:' . static::UUID . ':1.0.0';
        $pending = AdminNotices::pending();
        $this->assertArrayHasKey($key, $pending);
        $this->assertTrue($pending[$key]['mail']);
        $this->assertStringContainsString('Update to 1.1.0.', $pending[$key]['body']);

        // on the page of the market, at the installed version
        System::clearRequestSession();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $this->get(admin_url('plugin_market'), static::AJAX)->assertOk()
            ->assertSee('plugin-market-advisory', false)
            ->assertSee('EXA-2026-4');

        // the market off: nothing told
        $this->useFeature(false);
        $this->assertArrayNotHasKey($key, AdminNotices::pending());
    }

    public function testAPlaceWithoutAdvisories(): void
    {
        $this->release('1.0.0');
        $result = MarketClient::releases(true);
        $this->assertNull($result['error']);
        $this->assertSame([], $result['advisories']);
        $this->assertCount(1, $result['releases']);
    }

    /**
     * @param callable(): void $call
     */
    protected function assertReason(string $reason, callable $call): void
    {
        try {
            $call();
            $this->fail('accepted');
        } catch (ReleaseException $e) {
            $this->assertSame($reason, $e->reason());
        }
    }

    protected function useFeature(bool $enabled): void
    {
        $settings = Features::settings();
        $settings[MarketClient::FEATURE] = ['enabled' => $enabled, 'role_groups' => null, 'menu' => true];
        System::features($settings);
        System::clearRequestSession();
        System::clearCache();
        Features::reset();
    }

    /**
     * @param array<string, mixed> $record
     * @param non-empty-string $secret
     * @return array<string, mixed>
     */
    protected function sign(array $record, string $secret): array
    {
        unset($record['signature']);
        $record['signature'] = base64_encode(sodium_crypto_sign_detached(ReleaseVerifier::canonical($record), $secret));
        return $record;
    }

    /**
     * @return array<string, mixed>
     */
    protected function advisory(string $id, string $versions, string $kind, ?string $fixed = null, string $note = ''): array
    {
        return $this->sign([
            'format' => AdvisoryVerifier::FORMAT, 'id' => $id, 'uuid' => static::UUID, 'versions' => $versions,
            'kind' => $kind, 'fixed' => $fixed, 'note' => $note, 'published_at' => '2026-12-05T00:00:00Z',
            'key_id' => static::ADVISORY_KEY,
        ], $this->advisorySecret);
    }

    /**
     * @param array<string, mixed> $advisory
     */
    protected function publish(array $advisory, ?string $file = null): void
    {
        $this->advisories[$file ?? strval($advisory['id']) . '.json'] = strval(json_encode($advisory, JSON_UNESCAPED_SLASHES));
        MarketClient::forget();
    }

    protected function release(string $version): void
    {
        $path = strval(tempnam(sys_get_temp_dir(), 'market-adv-'));
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('Plugin.php', "<?php\nnamespace App\\Plugins\\" . static::NAME . ";\n\nuse Exceedone\\Exment\\Services\\Plugin\\PluginPageBase;\n\nclass Plugin extends PluginPageBase\n{\n}\n");
        $zip->addFromString('config.json', strval(json_encode([
            'plugin_name' => static::NAME, 'uuid' => static::UUID, 'plugin_view_name' => 'Exment Advisory Sample', 'description' => 'sample',
            'author' => 'Exceed One', 'version' => $version, 'plugin_type' => 'page', 'uri' => 'exment_advisory_sample',
        ])));
        $zip->close();
        $content = strval(file_get_contents($path));
        @unlink($path);
        $record = $this->sign([
            'format' => ReleaseVerifier::FORMAT, 'uuid' => static::UUID, 'name' => static::NAME, 'version' => $version,
            'exment_requires' => '>=6.2', 'php_requires' => '>=8.1', 'sha256' => hash('sha256', $content), 'size' => strlen($content),
            'released_at' => '2026-12-05T00:00:00Z', 'key_id' => static::RELEASE_KEY,
        ], $this->releaseSecret);
        $this->files[static::NAME . '-' . $version . '.zip'] = $content;
        $this->files[static::NAME . '-' . $version . '.json'] = strval(json_encode($record, JSON_UNESCAPED_SLASHES));
        MarketClient::forget();
    }

    protected function fakeMarket(): void
    {
        Http::fake(function ($request) {
            $url = $request->url();
            if ($url === MarketSource::listUrl()) {
                return Http::response(strval(json_encode(array_map(fn ($f) => ['name' => $f], array_keys($this->files)))), 200);
            }
            if ($url === MarketSource::advisoryListUrl()) {
                // no folder until an advisory is published
                return count($this->advisories) === 0 ? Http::response('', 404)
                    : Http::response(strval(json_encode(array_map(fn ($f) => ['name' => $f], array_keys($this->advisories)))), 200);
            }
            foreach ($this->files as $file => $content) {
                if ($url === MarketSource::fileUrl($file)) {
                    return Http::response($content, 200);
                }
            }
            foreach ($this->advisories as $file => $content) {
                if ($url === MarketSource::advisoryFileUrl($file)) {
                    return Http::response($content, 200);
                }
            }
            return Http::response('', 404);
        });
    }
}
