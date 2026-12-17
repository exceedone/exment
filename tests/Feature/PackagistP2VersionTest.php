<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Exment;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * The new version notice reads the Composer v2 metadata of packagist
 * (repo.packagist.org/p2/exceedone/exment.json, minified "composer/2.0") first, and the package
 * page JSON (packagist.org/packages/exceedone/exment.json, which may lag some hours) only when the
 * p2 metadata cannot be read. Packagist is a fake here (Http::fake()): no network.
 */
class PackagistP2VersionTest extends FeatureTestBase
{
    use DatabaseTransactions;

    private const P2 = 'repo.packagist.org/p2/exceedone/exment.json';
    private const PACKAGE_PAGE = 'packagist.org/packages/exceedone/exment.json';

    /** @var array<string, string|null>|null the versions of composer.lock that Exment had (fakeInstalledVersion()) */
    private ?array $composerLockVersions = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        Exment::packagistJsonUsing(null);
        $this->forgetVersionCache();
    }

    protected function tearDown(): void
    {
        Exment::packagistJsonUsing(null);
        Exment::rootComposerJsonUsing(null);
        if (!is_null($this->composerLockVersions)) {
            $property = new \ReflectionProperty(Exment::class, 'composerLockVersions');
            $property->setValue(null, $this->composerLockVersions);
        }
        $this->forgetVersionCache();
        System::clearCache();
        parent::tearDown();
    }

    // expanding the minified metadata --------------------------------------------

    public function testTheMinifiedVersionsAreExpandedAsComposerDoes(): void
    {
        $expanded = Exment::expandComposerMinified($this->p2Json()['packages']['exceedone/exment']);

        $this->assertCount(5, $expanded);
        // the first entry is whole
        $this->assertSame('v7.3.13-rc1', $expanded[0]['version']);
        // a key that is not in an entry is the one of the entry before it
        $this->assertSame('v7.3.12', $expanded[1]['version']);
        $this->assertSame('exceedone/exment', $expanded[1]['name']);
        $this->assertSame('^2.1', $expanded[1]['require']['exceedone/exment-admin-core']);
        $this->assertSame(['ext-gd' => 'images'], $expanded[1]['suggest']);
        // "__unset" removes the key (for this entry and the next ones)
        $this->assertArrayNotHasKey('suggest', $expanded[2]);
        $this->assertArrayNotHasKey('suggest', $expanded[3]);
        // a key that is given again replaces the whole value
        $this->assertSame(['php' => '^8.1', 'exceedone/exment-admin-core' => '^1.0.6'], $expanded[3]['require']);
        $this->assertSame(['php' => '^8.1', 'exceedone/exment-admin-core' => '^1.0.6'], $expanded[4]['require']);
        $this->assertSame('2026-11-30T00:00:00+00:00', $expanded[4]['time']);
    }

    public function testTheVersionsOfTheP2JsonAreKeyedByTheVersion(): void
    {
        $exment = new Exment();
        $versions = $exment->versionsFromP2Json($this->p2Json());
        $this->assertIsArray($versions);
        $this->assertSame(['v7.3.13-rc1', 'v7.3.12', 'v7.3.11', 'v7.2.16', 'v7.2.15'], array_keys($versions));

        // a p2 JSON that is not minified is read as it is
        $plain = ['packages' => ['exceedone/exment' => [
            ['version' => 'v7.3.12', 'version_normalized' => '7.3.12.0'],
            ['version' => 'v7.3.11', 'version_normalized' => '7.3.11.0'],
        ]]];
        $this->assertSame(['v7.3.12', 'v7.3.11'], array_keys($exment->versionsFromP2Json($plain) ?? []));

        // nothing of exment
        $this->assertNull($exment->versionsFromP2Json(null));
        $this->assertNull($exment->versionsFromP2Json(['packages' => []]));
        $this->assertNull($exment->versionsFromP2Json(['packages' => ['other/package' => [['version' => 'v1.0.0']]]]));
        $this->assertNull($exment->versionsFromP2Json(['packages' => ['exceedone/exment' => []], 'minified' => 'composer/2.0']));
    }

    // the request: p2 first, the package page JSON when p2 fails --------------------

    public function testTheP2MetadataIsReadFirstAndRcIsNotTheLatest(): void
    {
        Http::fake([
            self::P2 => Http::response($this->p2Json(), 200),
            self::PACKAGE_PAGE => Http::response($this->packagePageJson('v7.3.11'), 200),
        ]);

        $exment = new Exment();
        $json = $exment->fetchPackagistJson();
        $this->assertIsArray($json);
        $versions = $json['package']['versions'];

        $this->assertArrayHasKey('v7.3.12', $versions);
        $this->assertSame(['exceedone/exment-admin-core' => '^2.1'], $exment->pickUpdateRequires($versions['v7.3.12']));
        // the release candidate is in p2, but a stable site is not told about it
        $this->assertArrayHasKey('v7.3.13-rc1', $versions);
        $this->assertSame('v7.3.12', $exment->pickLatestStableVersion($versions));
        $this->assertSame(['7.3' => 'v7.3.12', '7.2' => 'v7.2.16'], $exment->pickLatestStableVersionsByLine($versions));

        Http::assertSent(fn (Request $request) => $request->url() === 'https://' . self::P2);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'packagist.org/packages/'));
    }

    public function testThePackagePageJsonIsReadWhenP2Fails(): void
    {
        Http::fake([
            self::P2 => Http::response('Service Unavailable', 503),
            self::PACKAGE_PAGE => Http::response($this->packagePageJson('v7.3.11'), 200),
        ]);

        $exment = new Exment();
        $json = $exment->fetchPackagistJson();
        $this->assertIsArray($json);
        $this->assertSame('v7.3.11', $exment->pickLatestStableVersion($json['package']['versions']));
        Http::assertSentCount(2);
    }

    public function testThePackagePageJsonIsReadWhenP2IsNotReadable(): void
    {
        foreach ([
            Http::response('<html>not json</html>', 200),
            Http::response(['packages' => []], 200),
            Http::response(['packages' => ['exceedone/exment' => []], 'minified' => 'composer/2.0'], 200),
        ] as $p2) {
            $this->fakeHttpAgain([
                self::P2 => $p2,
                self::PACKAGE_PAGE => Http::response($this->packagePageJson('v7.3.11'), 200),
            ]);
            $json = (new Exment())->fetchPackagistJson();
            $this->assertIsArray($json);
            $this->assertSame(['v7.3.11', 'v7.3.10'], array_keys($json['package']['versions']));
        }
    }

    public function testThePackagePageJsonIsReadWhenP2CannotBeReached(): void
    {
        Http::fake([
            self::P2 => function () {
                throw new ConnectionException('cURL error 28: Connection timed out');
            },
            self::PACKAGE_PAGE => Http::response($this->packagePageJson('v7.3.11'), 200),
        ]);

        $json = (new Exment())->fetchPackagistJson();

        $this->assertIsArray($json);
        $this->assertSame('v7.3.11', (new Exment())->pickLatestStableVersion($json['package']['versions']));
    }

    public function testNothingWhenNeitherCanBeRead(): void
    {
        Http::fake([
            self::P2 => Http::response('', 500),
            self::PACKAGE_PAGE => function () {
                throw new ConnectionException('cURL error 6: Could not resolve host');
            },
        ]);
        $this->assertNull((new Exment())->fetchPackagistJson());

        $this->fakeHttpAgain([
            self::P2 => Http::response('', 404),
            self::PACKAGE_PAGE => Http::response(['status' => 'error'], 200),
        ]);
        $this->assertNull((new Exment())->fetchPackagistJson());
    }

    // the notice: the cache, and no question when outside_api is off ---------------

    public function testTheNoticeTellsTheVersionOfP2AndKeepsItInTheCache(): void
    {
        $this->fakeInstalledVersion('v7.3.11');
        System::outside_api(true);
        System::clearCache();
        Exment::rootComposerJsonUsing(fn () => ['require' => ['exceedone/exment' => '^7.0', 'exceedone/exment-admin-core' => '^2.1']]);

        Http::fake([
            self::P2 => Http::response($this->p2Json(), 200),
            // the package page JSON lags: it does not know v7.3.12 yet
            self::PACKAGE_PAGE => Http::response($this->packagePageJson('v7.3.11'), 200),
        ]);

        $this->assertSame(['v7.3.12', 'v7.3.11'], \Exment::getExmentVersion());
        $cached = json_decode((string) Cache::get(Define::SYSTEM_KEY_SESSION_SYSTEM_VERSION), true);
        $this->assertSame('v7.3.12', $cached['latest']);
        $this->assertSame(['7.3' => 'v7.3.12', '7.2' => 'v7.2.16'], $cached['line_latests']);
        $this->assertFalse($cached['needs_manual']);

        // asked again: from the cache, no request
        $this->assertSame(['v7.3.12', 'v7.3.11'], \Exment::getExmentVersion());
        Http::assertSentCount(1);
    }

    public function testNoRequestWhenOutsideApiIsOff(): void
    {
        $this->fakeInstalledVersion('v7.3.11');
        System::outside_api(false);
        System::clearCache();
        Http::fake();

        $this->assertSame([null, 'v7.3.11'], \Exment::getExmentVersion());
        Http::assertNothingSent();
    }

    public function testAFailedQuestionIsNotAskedAgainAtOnce(): void
    {
        $this->fakeInstalledVersion('v7.3.11');
        System::outside_api(true);
        System::clearCache();
        Http::fake([
            self::P2 => Http::response('', 500),
            self::PACKAGE_PAGE => Http::response('', 500),
        ]);

        $this->assertSame([null, null], \Exment::getExmentVersion());
        // offline: until the cache expires, the site does not ask again
        $this->assertSame([null, 'v7.3.11'], \Exment::getExmentVersion());
        Http::assertSentCount(2);
    }

    // helpers ---------------------------------------------------------------------

    /**
     * A p2 JSON of exceedone/exment as repo.packagist.org gives it (newest first, minified).
     *
     * @return array<string, mixed>
     */
    private function p2Json(): array
    {
        return [
            'packages' => [
                'exceedone/exment' => [
                    [
                        'name' => 'exceedone/exment',
                        'description' => 'Management for Product assets.',
                        'version' => 'v7.3.13-rc1',
                        'version_normalized' => '7.3.13.0-RC1',
                        'license' => ['GPL-2.0-or-later'],
                        'time' => '2026-12-15T01:00:00+00:00',
                        'require' => ['php' => '^8.2', 'exceedone/exment-admin-core' => '^2.1'],
                        'suggest' => ['ext-gd' => 'images'],
                    ],
                    [
                        'version' => 'v7.3.12',
                        'version_normalized' => '7.3.12.0',
                        'time' => '2026-12-14T01:00:00+00:00',
                    ],
                    [
                        'version' => 'v7.3.11',
                        'version_normalized' => '7.3.11.0',
                        'time' => '2026-12-13T01:00:00+00:00',
                        'suggest' => '__unset',
                    ],
                    [
                        'version' => 'v7.2.16',
                        'version_normalized' => '7.2.16.0',
                        'time' => '2026-12-14T02:00:00+00:00',
                        'require' => ['php' => '^8.1', 'exceedone/exment-admin-core' => '^1.0.6'],
                    ],
                    [
                        'version' => 'v7.2.15',
                        'version_normalized' => '7.2.15.0',
                        'time' => '2026-11-30T00:00:00+00:00',
                    ],
                ],
            ],
            'minified' => 'composer/2.0',
        ];
    }

    /**
     * A package page JSON (packagist.org/packages/...) whose newest version is $latest.
     *
     * @return array<string, mixed>
     */
    private function packagePageJson(string $latest): array
    {
        $normalized = ltrim($latest, 'v') . '.0';
        return ['package' => ['name' => 'exceedone/exment', 'versions' => [
            $latest => ['version' => $latest, 'version_normalized' => $normalized, 'require' => ['exceedone/exment-admin-core' => '^2.1']],
            'v7.3.10' => ['version' => 'v7.3.10', 'version_normalized' => '7.3.10.0', 'require' => ['exceedone/exment-admin-core' => '^2.1']],
        ]]];
    }

    /**
     * Http::fake() again with other responses: a second Http::fake() would add its stubs after
     * the first ones (and the first ones answer), so a new factory is faked.
     *
     * @param array<string, mixed> $stubs
     */
    private function fakeHttpAgain(array $stubs): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake($stubs);
    }

    private function forgetVersionCache(): void
    {
        Cache::forget(Define::SYSTEM_KEY_SESSION_SYSTEM_VERSION);
        Cache::forget(Define::SYSTEM_KEY_SESSION_SYSTEM_VERSION_EXECUTE);
    }

    /**
     * The version composer.lock gives (Exment::getVersionFromComposerLock()), for this test only.
     */
    private function fakeInstalledVersion(string $version): void
    {
        $lock = base_path('composer.lock');
        if (!\File::exists($lock)) {
            $this->markTestSkipped('the site has no composer.lock');
        }
        $property = new \ReflectionProperty(Exment::class, 'composerLockVersions');
        $this->composerLockVersions = $this->composerLockVersions ?? $property->getValue();
        $property->setValue(null, [$lock . ':' . @filemtime($lock) => $version]);
    }
}
