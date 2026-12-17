<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Enums\SystemRequireResult;
use Exceedone\Exment\Services\Login\Saml\SamlLibrary;
use Exceedone\Exment\Services\SystemRequire\Security\SecurityCheck;
use Exceedone\Exment\Services\SystemRequire\Security\UpgradeBlockSecurity;

/**
 * composer.json keeps composer update from bringing a new version of Exment: each cause from a
 * composer.json of a test, none from a clean one, and nothing (no error) without the file.
 */
class UpgradeBlockSecurityTest extends UnitTestBase
{
    protected string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'exment_upgrade_block_' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        UpgradeBlockSecurity::$dir = $this->dir;
        UpgradeBlockSecurity::clear();
        // the libraries of the test site are not read (none installed); composer.lock of a test is
        SamlLibrary::$versionsForTest = [];
    }

    protected function tearDown(): void
    {
        foreach (['composer.json', 'composer.lock'] as $name) {
            if (is_file($this->dir . DIRECTORY_SEPARATOR . $name)) {
                unlink($this->dir . DIRECTORY_SEPARATOR . $name);
            }
        }
        if ($this->dir !== '' && is_dir($this->dir)) {
            rmdir($this->dir);
        }
        UpgradeBlockSecurity::$dir = null;
        UpgradeBlockSecurity::clear();
        SamlLibrary::$versionsForTest = null;
        parent::tearDown();
    }

    /**
     * A composer.json as the boilerplate has it now: nothing blocks.
     *
     * @return array<string, mixed>
     */
    public static function clean(): array
    {
        return [
            'require' => [
                'php' => '^8.2',
                'exceedone/exment' => '^7.3',
                'onelogin/php-saml' => '^4.6',
            ],
            'require-dev' => [
                'phpunit/phpunit' => '^11.0',
            ],
            'config' => [
                'audit' => [
                    'ignore' => [
                        UpgradeBlockSecurity::TCPDF_ADVISORY => 'TCPDF is given no URL.',
                    ],
                ],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $json
     * @return array<string, string>
     */
    protected function causesOf(array $json): array
    {
        file_put_contents($this->dir . DIRECTORY_SEPARATOR . 'composer.json', json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        UpgradeBlockSecurity::clear();
        return UpgradeBlockSecurity::causes();
    }

    public function testACleanComposerJsonBlocksNothing(): void
    {
        $this->assertSame([], $this->causesOf(static::clean()));
        $this->assertSame(SystemRequireResult::OK, (new UpgradeBlockSecurity())->checkResult());
        $this->assertNull((new UpgradeBlockSecurity())->getFixText());

        // the advisory ignored as a list, or the advisories not blocking
        $json = static::clean();
        $json['config']['audit']['ignore'] = [UpgradeBlockSecurity::TCPDF_ADVISORY];
        $this->assertSame([], $this->causesOf($json));
        $json['config']['audit'] = ['block-insecure' => false];
        $this->assertSame([], $this->causesOf($json));

        // a range of versions is not a version fixed
        foreach (['^7.3.10', '~7.3', '>=7.3 <8', '7.3.*', 'dev-develop/8.0.0 as 8.0.0'] as $constraint) {
            $json = static::clean();
            $json['require']['exceedone/exment'] = $constraint;
            $this->assertSame([], $this->causesOf($json), $constraint);
        }

        // laravel/pint on PHP 8.3: versions of it can be installed
        $json = static::clean();
        $json['require-dev']['laravel/pint'] = '^1.24';
        $json['config']['platform'] = ['php' => '8.3.0'];
        $this->assertSame([], $this->causesOf($json));
    }

    /**
     * @param array<string, string> $versions name => version
     */
    protected function lock(array $versions): void
    {
        $packages = [];
        foreach ($versions as $name => $version) {
            $packages[] = ['name' => $name, 'version' => $version];
        }
        file_put_contents($this->dir . DIRECTORY_SEPARATOR . 'composer.lock', json_encode(['packages' => $packages], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    public function testAacotroneoAloneBlocksNothing(): void
    {
        // composer update is not stopped by it (no "conflict" in Exment): the SAML libraries are what matters
        $json = static::clean();
        $json['require']['aacotroneo/laravel-saml2'] = '^2.1';
        $this->lock([SamlLibrary::PACKAGE => '4.6.0', SamlLibrary::XMLSECLIBS => '4.0.2']);
        $this->assertSame([], $this->causesOf($json));
    }

    public function testOldSamlLibraries(): void
    {
        $json = static::clean();
        $json['require']['aacotroneo/laravel-saml2'] = '2.1';
        $json['require']['onelogin/php-saml'] = '^3.11';
        $this->lock(['exceedone/exment' => 'v7.3.11', SamlLibrary::PACKAGE => '3.11.1', SamlLibrary::XMLSECLIBS => '3.1.5']);
        $causes = $this->causesOf($json);
        $this->assertSame([UpgradeBlockSecurity::CAUSE_SAML_OLD], array_keys($causes));
        $this->assertStringContainsString('3.11.1', $causes[UpgradeBlockSecurity::CAUSE_SAML_OLD]);
        $this->assertStringContainsString('3.1.5', $causes[UpgradeBlockSecurity::CAUSE_SAML_OLD]);
        // not a cause of the notice of the dashboard (the notice of the SAML login tells it)
        $this->assertSame([], UpgradeBlockSecurity::blockingCauses($causes));

        $item = new UpgradeBlockSecurity();
        $this->assertSame(SystemRequireResult::WARNING, $item->checkResult());
        $this->assertStringContainsString('3.11.1', strval($item->getMessage()));
        $this->assertStringContainsString('php artisan exment:update', strval($item->getFixText()));
        // the same with composer, when exment:upgrade cannot be used
        $this->assertStringContainsString('composer remove --no-update aacotroneo/laravel-saml2', strval($item->getFixText()));
        $this->assertStringContainsString('3.11.1', strval($item->getResultText()));

        // only robrichards/xmlseclibs old
        $this->lock([SamlLibrary::PACKAGE => '4.6.0', SamlLibrary::XMLSECLIBS => '4.0.1']);
        $this->assertSame([UpgradeBlockSecurity::CAUSE_SAML_OLD], array_keys($this->causesOf($json)));

        // without composer.lock: the ones installed
        unlink($this->dir . DIRECTORY_SEPARATOR . 'composer.lock');
        SamlLibrary::$versionsForTest = [SamlLibrary::PACKAGE => '3.11.1', SamlLibrary::XMLSECLIBS => '3.1.5'];
        $this->assertSame([UpgradeBlockSecurity::CAUSE_SAML_OLD], array_keys($this->causesOf($json)));
        SamlLibrary::$versionsForTest = [SamlLibrary::PACKAGE => '4.6.0', SamlLibrary::XMLSECLIBS => '4.0.2'];
        $this->assertSame([], $this->causesOf($json));
    }

    public function testComposerUpdateMakesItRead(): void
    {
        // composer.json the same, composer.lock new: read again
        $json = static::clean();
        $this->lock([SamlLibrary::PACKAGE => '3.11.1', SamlLibrary::XMLSECLIBS => '3.1.5']);
        $this->assertSame([UpgradeBlockSecurity::CAUSE_SAML_OLD], array_keys($this->causesOf($json)));
        $this->lock([SamlLibrary::PACKAGE => '4.6.0', SamlLibrary::XMLSECLIBS => '4.0.2', 'tecnickcom/tcpdf' => '6.10.1', 'claude/padding' => '1.0.0']);
        clearstatcache();
        $this->assertSame([], UpgradeBlockSecurity::causes());
    }

    public function testExmentOfOneVersion(): void
    {
        foreach (['v7.2.13', '7.3.11', '==7.3.11', '=v7.2.13'] as $constraint) {
            $json = static::clean();
            $json['require']['exceedone/exment'] = $constraint;
            $this->assertSame([UpgradeBlockSecurity::CAUSE_PINNED => $constraint], $this->causesOf($json), $constraint);
        }
        $this->assertStringContainsString('v7.2.13', implode(' ', UpgradeBlockSecurity::causeTexts([UpgradeBlockSecurity::CAUSE_PINNED => 'v7.2.13'])));
    }

    public function testPintOnPhp82(): void
    {
        $json = static::clean();
        $json['require-dev']['laravel/pint'] = '^1.24';
        $json['config']['platform'] = ['php' => '8.2.0'];
        $this->assertSame([UpgradeBlockSecurity::CAUSE_PINT => '8.2.0'], $this->causesOf($json));
    }

    public function testTheAdvisoryOfTcpdfNotIgnored(): void
    {
        $json = static::clean();
        unset($json['config']);
        $this->assertSame([UpgradeBlockSecurity::CAUSE_AUDIT => UpgradeBlockSecurity::TCPDF_ADVISORY], $this->causesOf($json));

        $json['config'] = ['audit' => ['ignore' => ['PKSA-other']]];
        $this->assertSame([UpgradeBlockSecurity::CAUSE_AUDIT => UpgradeBlockSecurity::TCPDF_ADVISORY], $this->causesOf($json));

        // TCPDF 7 in composer.lock: no advisory
        file_put_contents($this->dir . DIRECTORY_SEPARATOR . 'composer.lock', json_encode(['packages' => [['name' => 'tecnickcom/tcpdf', 'version' => '7.0.1']]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $this->assertSame([], $this->causesOf($json));
        file_put_contents($this->dir . DIRECTORY_SEPARATOR . 'composer.lock', json_encode(['packages' => [['name' => 'tecnickcom/tcpdf', 'version' => '6.10.1']]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $this->assertSame([UpgradeBlockSecurity::CAUSE_AUDIT => UpgradeBlockSecurity::TCPDF_ADVISORY], $this->causesOf($json));
    }

    public function testEveryCauseTogether(): void
    {
        $json = [
            'require' => ['exceedone/exment' => 'v7.2.13', 'aacotroneo/laravel-saml2' => '^2.1'],
            'require-dev' => ['laravel/pint' => '^1.24'],
            'config' => ['platform' => ['php' => '8.2.0']],
        ];
        $this->lock([SamlLibrary::PACKAGE => '3.11.1', SamlLibrary::XMLSECLIBS => '3.1.5']);
        $this->assertSame(
            [UpgradeBlockSecurity::CAUSE_SAML_OLD, UpgradeBlockSecurity::CAUSE_PINNED, UpgradeBlockSecurity::CAUSE_PINT, UpgradeBlockSecurity::CAUSE_AUDIT],
            array_keys($this->causesOf($json))
        );
    }

    public function testNoFileOrABrokenFileIsNoProblem(): void
    {
        // no composer.json
        $this->assertSame([], UpgradeBlockSecurity::causes());
        $this->assertSame(SystemRequireResult::OK, (new UpgradeBlockSecurity())->checkResult());

        // not JSON
        file_put_contents($this->dir . DIRECTORY_SEPARATOR . 'composer.json', '{ not json');
        UpgradeBlockSecurity::clear();
        $this->assertSame([], UpgradeBlockSecurity::causes());

        // a folder that is not there
        UpgradeBlockSecurity::$dir = $this->dir . DIRECTORY_SEPARATOR . 'missing';
        UpgradeBlockSecurity::clear();
        $this->assertCount(0, UpgradeBlockSecurity::causes());
    }

    public function testReadOnceForARequest(): void
    {
        $json = static::clean();
        $json['require']['aacotroneo/laravel-saml2'] = '^2.1';
        $this->causesOf($json);
        $read = new \ReflectionProperty(UpgradeBlockSecurity::class, 'read');
        $read->setAccessible(true);
        $this->assertCount(1, $read->getValue());
        UpgradeBlockSecurity::causes();
        UpgradeBlockSecurity::causes();
        $this->assertCount(1, $read->getValue());
    }

    public function testAnItemOfTheSecurityCheck(): void
    {
        $this->assertContains(UpgradeBlockSecurity::class, SecurityCheck::ITEMS);
        $this->assertSame('upgrade_block', (new UpgradeBlockSecurity())->getKey());
        $this->assertSame('php artisan exment:update', UpgradeBlockSecurity::fixCommand());
        // one composer line for every notice
        $this->assertSame(\Exceedone\Exment\Services\Update\UpgradeHint::FALLBACK, UpgradeBlockSecurity::FALLBACK_COMMAND);
        $this->assertStringEndsWith('composer update -o && php artisan exment:update', UpgradeBlockSecurity::FALLBACK_COMMAND);
    }

    public function testOnlyAFixedVersionIsSure(): void
    {
        // laravel/pint with PHP 8.2 and the advisory: Composer 2.9 or later only, a caution
        $json = static::clean();
        unset($json['config']);
        $json['require-dev']['laravel/pint'] = '^1.24';
        $json['config'] = ['platform' => ['php' => '8.2.0']];
        $causes = $this->causesOf($json);
        $this->assertSame([UpgradeBlockSecurity::CAUSE_PINT, UpgradeBlockSecurity::CAUSE_AUDIT], array_keys($causes));
        $this->assertSame([], UpgradeBlockSecurity::blockingCauses($causes));
        $item = new UpgradeBlockSecurity();
        $this->assertSame(SystemRequireResult::WARNING, $item->checkResult());
        $this->assertSame(exmtrans('security_check.item.upgrade_block.caution'), $item->getMessage());
        $this->assertStringContainsString('php artisan exment:update', strval($item->getFixText()));

        // one version fixed: sure
        $json['require']['exceedone/exment'] = 'v7.2.13';
        $causes = $this->causesOf($json);
        $this->assertSame([UpgradeBlockSecurity::CAUSE_PINNED], array_keys(UpgradeBlockSecurity::blockingCauses($causes)));
        $this->assertSame(exmtrans('security_check.item.upgrade_block.warning'), (new UpgradeBlockSecurity())->getMessage());
    }

    public function testTheWordsInEveryLanguage(): void
    {
        $keys = ['label', 'explain', 'warning', 'fix', 'notice_title', 'caution', 'fallback', 'cause_saml_old', 'cause_pinned', 'cause_pint', 'cause_audit'];
        foreach (['de', 'en', 'es', 'ja', 'ko', 'vi', 'zh_CN'] as $locale) {
            foreach ($keys as $key) {
                $text = trans('exment::exment.security_check.item.upgrade_block.' . $key, ['value' => 'X'], $locale);
                $this->assertIsString($text);
                $this->assertStringStartsNotWith('exment::', $text, "$key in $locale");
            }
            $this->assertStringContainsString('X', trans('exment::exment.security_check.item.upgrade_block.cause_pinned', ['value' => 'X'], $locale), $locale);
        }
    }
}
