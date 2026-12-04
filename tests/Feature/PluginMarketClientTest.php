<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Services\PluginDistribution\MarketClient;
use Exceedone\Exment\Services\PluginDistribution\MarketSource;
use Exceedone\Exment\Services\PluginDistribution\ReleaseException;
use Exceedone\Exment\Services\PluginDistribution\ReleaseVerifier;
use Illuminate\Support\Facades\Http;

/**
 * ISS00420 PR 1: the plugin market reads the free plugins of its place (MarketSource), checks
 * every record with ReleaseVerifier, offers only the releases that fit the site, and checks a
 * zip before it is used. A key of the tests signs the releases here.
 */
class PluginMarketClientTest extends FeatureTestBase
{
    protected const KEY_ID = 'test-release-7';
    protected const UUID = '7a1d2c3b-4e5f-4a6b-8c7d-9e0f1a2b3c4d';

    /** @var non-empty-string */
    protected string $secretKey = 'x';

    /** @var array<string, string> file name => content */
    protected array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        $pair = sodium_crypto_sign_keypair();
        $this->secretKey = sodium_crypto_sign_secretkey($pair);
        ReleaseVerifier::trustForTests(static::KEY_ID, base64_encode(sodium_crypto_sign_publickey($pair)));
        MarketClient::forget();
        $this->files = [];
    }

    protected function tearDown(): void
    {
        ReleaseVerifier::resetTestKeys();
        MarketClient::forget();
        parent::tearDown();
    }

    public function testTheSignedReleasesThatFitAreOffered(): void
    {
        $this->release('MarketSample', '1.0.0');
        $this->release('MarketSample', '1.2.0');
        $this->release('MarketSample', '9.0.0', ['exment_requires' => '>=99.0']);
        // not signed by a trusted key, a record of another file, not a record
        $this->release('MarketOther', '1.0.0', ['key_id' => 'release-2099-1'], 'b2c3d4e5-f6a7-4b8c-9d0e-1f2a3b4c5d6e');
        $this->files['MarketSample-2.0.0.json'] = $this->files['MarketSample-1.0.0.json'];
        $this->files['MarketBroken-1.0.0.json'] = 'not json';
        $this->fakeMarket();

        $result = MarketClient::releases();
        $this->assertNull($result['error']);
        $this->assertSame(['1.0.0', '1.2.0', '9.0.0'], array_column($result['releases'], 'version'));
        $this->assertSame([
            'MarketBroken-1.0.0.json' => 'format',
            'MarketOther-1.0.0.json' => 'key',
            'MarketSample-2.0.0.json' => 'field',
        ], $result['unusable']);

        // what fits this site, the newest first (9.0.0 needs Exment 99)
        $available = MarketClient::available(false, '7.4.0');
        $this->assertSame([static::UUID], array_keys($available));
        $this->assertSame(['1.2.0', '1.0.0'], array_column($available[static::UUID], 'version'));
        $this->assertSame('1.2.0', MarketClient::latest(static::UUID, '7.4.0')['version'] ?? null);

        // read once a day: the cache, until an administrator asks again
        $sent = count(Http::recorded());
        MarketClient::releases();
        $this->assertCount($sent, Http::recorded());
        MarketClient::releases(true);
        $this->assertGreaterThan($sent, count(Http::recorded()));

        // only the request: no site id, no domain; the User-Agent says Exment
        Http::assertSent(function ($request) {
            return str_starts_with($request->header('User-Agent')[0] ?? '', 'Exment/')
                && !$request->hasHeader('X-Exment-Site') && !$request->hasHeader('Authorization');
        });
    }

    public function testAZipIsCheckedBeforeItIsUsed(): void
    {
        $record = $this->release('MarketSample', '1.2.0');
        $this->fakeMarket();
        $path = MarketClient::download($record, '7.4.0');
        try {
            $this->assertSame(hash('sha256', $this->files['MarketSample-1.2.0.zip']), hash_file('sha256', $path));
        } finally {
            @unlink($path);
        }

        // another zip under the same name: refused, nothing left
        $this->files['MarketSample-1.2.0.zip'] = $this->zip('MarketSample', '1.2.0', 'changed');
        $before = glob(sys_get_temp_dir() . '/exment-market-*') ?: [];
        try {
            MarketClient::download($record, '7.4.0');
            $this->fail('a changed zip was accepted');
        } catch (ReleaseException $e) {
            $this->assertSame('zip', $e->reason());
        }
        $this->assertSame($before, glob(sys_get_temp_dir() . '/exment-market-*') ?: []);
    }

    public function testOnlyThePlacesOfTheCodeAndNoRedirect(): void
    {
        $this->assertTrue(MarketSource::allowedUrl(MarketSource::listUrl()));
        $this->assertTrue(MarketSource::allowedUrl(strval(MarketSource::fileUrl('ExmentPM-1.12.7.zip'))));
        foreach (['http://api.github.com/x', 'https://example.com/x', 'https://user@api.github.com/x', 'https://api.github.com:8443/x', 'ftp://exments.com/x'] as $url) {
            $this->assertFalse(MarketSource::allowedUrl($url), $url);
        }
        foreach (['../ExmentPM-1.0.0.zip', 'ExmentPM-1.0.0.php', 'ExmentPM.zip', 'Exment PM-1.0.0.zip'] as $name) {
            $this->assertNull(MarketSource::fileUrl($name), $name);
        }

        // a redirect is not followed; a failure is shown and kept a short time only
        Http::fake(['*' => Http::response('', 302, ['Location' => 'https://example.com/evil.json'])]);
        $result = MarketClient::releases(true);
        $this->assertNotNull($result['error']);
        $this->assertSame([], $result['releases']);
        Http::assertNotSent(function ($request) {
            return str_contains($request->url(), 'example.com');
        });
    }

    /**
     * Make a release (a zip and its signed record) in $files.
     *
     * @param array<string, mixed> $change
     * @return array<string, mixed>
     */
    protected function release(string $name, string $version, array $change = [], string $uuid = self::UUID): array
    {
        $zip = $this->zip($name, $version, '', $uuid);
        $record = array_merge([
            'format' => ReleaseVerifier::FORMAT,
            'uuid' => $uuid,
            'name' => $name,
            'version' => $version,
            'exment_requires' => '>=6.2',
            'php_requires' => '>=8.1',
            'sha256' => hash('sha256', $zip),
            'size' => strlen($zip),
            'released_at' => '2026-12-05T00:00:00Z',
            'key_id' => static::KEY_ID,
        ], $change);
        $record['signature'] = base64_encode(sodium_crypto_sign_detached(ReleaseVerifier::canonical($record), $this->secretKey));
        $this->files[$name . '-' . $version . '.zip'] = $zip;
        $this->files[$name . '-' . $version . '.json'] = strval(json_encode($record, JSON_UNESCAPED_SLASHES));
        return $record;
    }

    protected function zip(string $name, string $version, string $extra = '', string $uuid = self::UUID): string
    {
        $path = strval(tempnam(sys_get_temp_dir(), 'market-test-'));
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('config.json', strval(json_encode(['plugin_name' => $name, 'uuid' => $uuid, 'version' => $version, 'plugin_type' => 'page'])));
        $zip->addFromString('Plugin.php', "<?php\n// " . $extra . "\n");
        $zip->close();
        $content = strval(file_get_contents($path));
        @unlink($path);
        return $content;
    }

    /**
     * The place of the market answers with $files (a list as GitHub gives it), read at each
     * request: a test may change a file after.
     */
    protected function fakeMarket(): void
    {
        Http::fake(function ($request) {
            $url = $request->url();
            if ($url === MarketSource::listUrl()) {
                $list = [['name' => '.gitkeep']];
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
