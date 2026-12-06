<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\CountryFilter\CountryData;
use Exceedone\Exment\Services\CountryFilter\CountryFilter;
use Exceedone\Exment\Services\CountryFilter\Htaccess;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Illuminate\Support\Facades\Http;

/**
 * The access by country written for Apache (ISS00103, stage 2): the blocks of the ranges, the
 * section between its two lines (the rest of the file as it was), only for what Apache can say,
 * put back when the site does not answer, taken away by --disable. A .htaccess of the test's own.
 */
class CountryFilterHtaccessTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected string $dir;
    protected string $file;

    protected const OTHER = "<IfModule mod_rewrite.c>\nRewriteEngine On\n</IfModule>\n";

    protected function setUp(): void
    {
        parent::setUp();
        // another test of this process may have looked at the removal already
        Htaccess::forgetRemovalCheck();
        $this->initAllTest();
        $this->dir = sys_get_temp_dir() . '/exment-htaccess-' . uniqid();
        mkdir($this->dir);
        $this->file = $this->dir . '/.htaccess';
        file_put_contents($this->file, static::OTHER);
        config(['exment.features_locked' => '', 'exment.country_filter.data_path' => $this->dir . '/geoip',
            'exment.country_filter.htaccess_path' => $this->file, 'exment.country_filter.disabled' => false]);
        Features::save([CountryFilter::FEATURE => ['enabled' => true, 'role_groups' => null]]);
        System::country_filter([]);
        System::country_filter_htaccess([]);
        System::clearCache();
        Features::reset();
        $this->assertTrue(CountryData::build([implode("\n", [
            'apnic|JP|ipv4|203.0.113.0|256|20100101|allocated',
            'apnic|JP|ipv4|192.0.2.10|6|20100101|allocated',
            'arin|US|ipv4|198.51.100.0|256|20100101|allocated',
            'apnic|JP|ipv6|2001:db8::|32|20100101|allocated',
        ])]));
    }

    protected function tearDown(): void
    {
        Features::save([CountryFilter::FEATURE => ['enabled' => false, 'role_groups' => null]]);
        System::country_filter([]);
        foreach (array_merge(glob($this->dir . '/geoip/*') ?: [], glob($this->dir . '/{,.}*', GLOB_BRACE) ?: []) as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        @rmdir($this->dir . '/geoip');
        @rmdir($this->dir);
        // the copy of .htaccess the writes kept (in the site's storage)
        @unlink(Htaccess::backupFile());
        @rmdir(dirname(Htaccess::backupFile()));
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $values
     * @return array{on: bool, countries: array<int, string>, unknown: bool, ips: string, scope: string, target: string}
     */
    protected function settings(array $values = []): array
    {
        /** @var array{on: bool, countries: array<int, string>, unknown: bool, ips: string, scope: string, target: string} $settings */
        $settings = $values + ['on' => true, 'countries' => ['JP'], 'unknown' => false, 'ips' => '', 'scope' => 'all', 'target' => 'htaccess'];
        return $settings;
    }

    /**
     * Runs the command now and expects it to end well.
     *
     * @param array<string, mixed> $arguments
     */
    protected function runCommand(string $name, array $arguments = []): void
    {
        $command = $this->artisan($name, $arguments);
        $this->assertInstanceOf(\Illuminate\Testing\PendingCommand::class, $command);
        $command->assertExitCode(0)->run();
    }

    public function testTheBlocksOfARange(): void
    {
        $v4 = fn ($a, $b) => Htaccess::cidrs(strval(inet_pton($a)), strval(inet_pton($b)));
        $this->assertSame(['203.0.113.0/24'], $v4('203.0.113.0', '203.0.113.255'));
        $this->assertSame(['192.0.2.10/31', '192.0.2.12/30'], $v4('192.0.2.10', '192.0.2.15'));
        $this->assertSame(['10.0.0.1/32', '10.0.0.2/31', '10.0.0.4/32'], $v4('10.0.0.1', '10.0.0.4'));
        $this->assertSame(['0.0.0.0/0'], $v4('0.0.0.0', '255.255.255.255'));
        $this->assertSame(['2001:db8::/32'], Htaccess::cidrs(strval(inet_pton('2001:db8::')), strval(inet_pton('2001:db8:ffff:ffff:ffff:ffff:ffff:ffff'))));
    }

    public function testTheSectionAndTheRestOfTheFile(): void
    {
        $section = strval(Htaccess::section($this->settings(['ips' => "198.51.100.7\n198.51.100.20-198.51.100.23"])));
        $this->assertStringStartsWith(Htaccess::BEGIN . "\n", $section);
        $this->assertStringEndsWith(Htaccess::END . "\n", $section);
        $this->assertStringContainsString('Require ip 192.0.2.10/31 192.0.2.12/30 203.0.113.0/24 2001:db8::/32 198.51.100.7 198.51.100.20/30', $section);
        $this->assertStringNotContainsString('198.51.100.0/24', $section);

        $result = Htaccess::write($this->settings(), false);
        $this->assertTrue($result['ok']);
        $this->assertSame('written', $result['message']);
        $text = strval(file_get_contents($this->file));
        $this->assertStringStartsWith(Htaccess::BEGIN, $text);
        $this->assertStringEndsWith(static::OTHER, $text);
        // the same again: nothing written
        $this->assertSame('same', Htaccess::write($this->settings(), false)['message']);
        // the file before is kept out of public, in the site's storage
        $this->assertSame(static::OTHER, file_get_contents(Htaccess::backupFile()));
        // the section changed by hand: put back as the settings say
        file_put_contents($this->file, str_replace('203.0.113.0/24', '0.0.0.0/0', $text));
        $this->assertSame('written', Htaccess::write($this->settings(), false)['message']);
        $this->assertSame($text, file_get_contents($this->file));

        // what Apache cannot say: the section taken away, the rest kept
        foreach ([['unknown' => true], ['scope' => 'login'], ['target' => 'laravel'], ['on' => false]] as $change) {
            Htaccess::write($this->settings(), false);
            $this->assertSame('removed', Htaccess::write($this->settings($change), false)['message'], strval(json_encode($change)));
            $this->assertSame(static::OTHER, file_get_contents($this->file));
        }
    }

    public function testTooManyBlocksAreLeftToLaravel(): void
    {
        Htaccess::write($this->settings(), false);
        $this->assertNotNull(Htaccess::current());
        // JP is 4 blocks here
        config(['exment.country_filter.htaccess_max' => 3]);
        $result = Htaccess::write($this->settings(), false);
        $this->assertFalse($result['ok']);
        $this->assertSame('too_many', $result['message']);
        $this->assertNull(Htaccess::current());
        $this->assertSame(static::OTHER, file_get_contents($this->file));
        $this->assertSame(4, Htaccess::last()['blocks']);
    }

    public function testPutBackWhenTheSiteDoesNotAnswer(): void
    {
        Http::fake(['*' => Http::response('', 500)]);
        $result = Htaccess::write($this->settings());
        $this->assertFalse($result['ok']);
        $this->assertSame('not_taken', $result['message']);
        $this->assertSame(static::OTHER, file_get_contents($this->file));
        $this->assertSame('not_taken', Htaccess::last()['message']);
        // a site that answers: kept
        Http::fake(['*' => Http::response('', 200)]);
    }

    public function testTheWayBackAndTheDailyRun(): void
    {
        CountryFilter::save($this->settings());
        Htaccess::write(CountryFilter::settings(), false);
        $this->assertNotNull(Htaccess::current());
        // lost in an update: the daily run puts it back (the data not taken here)
        file_put_contents($this->file, static::OTHER);
        config(['exment.country_filter.auto_update' => false]);
        Http::fake(['*' => Http::response('', 200)]);
        CountryFilter::daily();
        $this->assertNotNull(Htaccess::current());
        // --disable takes it away
        $this->runCommand('exment:country-filter', ['--disable' => true]);
        System::clearCache();
        $this->assertNull(Htaccess::current());
        $this->assertSame(static::OTHER, file_get_contents($this->file));
    }

    public function testTheSwitchOfTheServerTakesTheLinesAway(): void
    {
        CountryFilter::save($this->settings());
        Htaccess::write(CountryFilter::settings(), false);
        $this->assertNotNull(Htaccess::current());
        config(['exment.country_filter.disabled' => true]);
        // the daily run: taken away, not written again
        config(['exment.country_filter.auto_update' => false]);
        CountryFilter::daily();
        $this->assertNull(Htaccess::current());
        $this->assertSame(static::OTHER, file_get_contents($this->file));
        CountryFilter::daily();
        $this->assertNull(Htaccess::current());
        // and by the command without option (an administrator shut out by Apache never reaches PHP)
        config(['exment.country_filter.disabled' => false]);
        Htaccess::write(CountryFilter::settings(), false);
        config(['exment.country_filter.disabled' => true]);
        $this->runCommand('exment:country-filter');
        $this->assertNull(Htaccess::current());
        // and on the first request PHP gets
        config(['exment.country_filter.disabled' => false]);
        Htaccess::write(CountryFilter::settings(), false);
        config(['exment.country_filter.disabled' => true]);
        $this->get(admin_url('auth/login'))->assertOk();
        $this->assertNull(Htaccess::current());
        config(['exment.country_filter.disabled' => false]);
    }

    public function testTheFeatureNotUsedTakesTheLinesAway(): void
    {
        CountryFilter::save($this->settings());
        Htaccess::write(CountryFilter::settings(), false);
        $this->assertNotNull(Htaccess::current());
        // the feature turned off in the feature management: the daily run takes the lines away
        Features::save([CountryFilter::FEATURE => ['enabled' => false, 'role_groups' => null]]);
        Features::reset();
        $this->assertTrue(Htaccess::filterTurnedOff());
        config(['exment.country_filter.auto_update' => false]);
        CountryFilter::daily();
        $this->assertNull(Htaccess::current());
        $this->assertSame(static::OTHER, file_get_contents($this->file));
        // and the command without option
        Features::save([CountryFilter::FEATURE => ['enabled' => true, 'role_groups' => null]]);
        Features::reset();
        Htaccess::write(CountryFilter::settings(), false);
        $this->assertNotNull(Htaccess::current());
        Features::save([CountryFilter::FEATURE => ['enabled' => false, 'role_groups' => null]]);
        Features::reset();
        $this->runCommand('exment:country-filter');
        $this->assertNull(Htaccess::current());
    }

    public function testTheCheckAsksAppUrlAndTheBackupIsTheSites(): void
    {
        config(['app.url' => 'https://exment.example.invalid/sub']);
        $this->assertStringStartsWith('https://exment.example.invalid/sub/', strval(Htaccess::checkUrl()));
        $this->assertStringEndsWith('auth/login', strval(Htaccess::checkUrl()));
        /** @var non-empty-string $storage */
        $storage = storage_path();
        $this->assertStringStartsWith($storage, Htaccess::backupFile());
        $this->assertStringNotContainsString(CountryData::dir(), Htaccess::backupFile());
    }

    public function testOnlyUnderApache(): void
    {
        $this->assertTrue(Htaccess::isApache('Apache/2.4.62 (Debian)'));
        $this->assertFalse(Htaccess::isApache('nginx/1.27.0'));
        $this->assertFalse(Htaccess::isApache(''));
        $this->be(\Exceedone\Exment\Model\LoginUser::findOrFail(\Exceedone\Exment\Tests\TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        System::clearRequestSession();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7', 'SERVER_SOFTWARE' => 'nginx/1.27.0'])
            ->post(admin_url('country_filter'), ['on' => '1', 'countries' => ['JP'], 'scope' => 'all', 'ips' => '', 'target' => 'htaccess'])->assertRedirect();
        System::clearCache();
        $this->assertSame('laravel', CountryFilter::settings()['target']);
        $this->assertNull(Htaccess::current());
    }
}
