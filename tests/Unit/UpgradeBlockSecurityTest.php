<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Enums\SystemRequireResult;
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
                'php' => '^8.3',
                'exceedone/exment' => '^8.0',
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
        foreach (['^8.0', '~8.0', '>=8.0 <9', '8.0.*', 'dev-develop/8.0.0 as 8.0.0'] as $constraint) {
            $json = static::clean();
            $json['require']['exceedone/exment'] = $constraint;
            $this->assertSame([], $this->causesOf($json), $constraint);
        }

        // laravel/pint: Exment 8 needs PHP 8.3, where versions of it can be installed
        $json = static::clean();
        $json['require-dev']['laravel/pint'] = '^1.18';
        $this->assertSame([], $this->causesOf($json));
    }

    public function testLaravelSaml2(): void
    {
        $json = static::clean();
        $json['require']['aacotroneo/laravel-saml2'] = '^2.1';
        $causes = $this->causesOf($json);
        $this->assertSame([UpgradeBlockSecurity::CAUSE_SAML2], array_keys($causes));

        $item = new UpgradeBlockSecurity();
        $this->assertSame(SystemRequireResult::WARNING, $item->checkResult());
        $this->assertSame(exmtrans('security_check.item.upgrade_block.warning'), $item->getMessage());
        $this->assertStringContainsString('composer remove --no-update aacotroneo/laravel-saml2', strval($item->getFixText()));
        $this->assertStringContainsString('aacotroneo/laravel-saml2', strval($item->getResultText()));
    }

    public function testExmentOfOneVersion(): void
    {
        foreach (['v7.2.13', '8.0.0', '==8.0.0', '=v8.0.0'] as $constraint) {
            $json = static::clean();
            $json['require']['exceedone/exment'] = $constraint;
            $this->assertSame([UpgradeBlockSecurity::CAUSE_PINNED => $constraint], $this->causesOf($json), $constraint);
        }
        $this->assertStringContainsString('v7.2.13', implode(' ', UpgradeBlockSecurity::causeTexts([UpgradeBlockSecurity::CAUSE_PINNED => 'v7.2.13'])));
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
            'require' => ['exceedone/exment' => 'v8.0.0', 'aacotroneo/laravel-saml2' => '^2.1'],
            'require-dev' => ['laravel/pint' => '^1.18'],
        ];
        $this->assertSame(
            [UpgradeBlockSecurity::CAUSE_SAML2, UpgradeBlockSecurity::CAUSE_PINNED, UpgradeBlockSecurity::CAUSE_AUDIT],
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
    }

    public function testTheAdvisoryAloneIsACaution(): void
    {
        $json = static::clean();
        unset($json['config']);
        $causes = $this->causesOf($json);
        $this->assertSame([UpgradeBlockSecurity::CAUSE_AUDIT], array_keys($causes));
        $this->assertSame([], UpgradeBlockSecurity::blockingCauses($causes));
        $this->assertSame(exmtrans('security_check.item.upgrade_block.caution'), (new UpgradeBlockSecurity())->getMessage());

        $json['require']['aacotroneo/laravel-saml2'] = '^2.1';
        $json['require']['exceedone/exment'] = 'v7.2.13';
        $causes = $this->causesOf($json);
        $this->assertSame([UpgradeBlockSecurity::CAUSE_SAML2, UpgradeBlockSecurity::CAUSE_PINNED], array_keys(UpgradeBlockSecurity::blockingCauses($causes)));
        $this->assertSame(exmtrans('security_check.item.upgrade_block.warning'), (new UpgradeBlockSecurity())->getMessage());
        $this->assertStringEndsWith('composer update -o && php artisan exment:update', UpgradeBlockSecurity::FALLBACK_COMMAND);
    }

    public function testTheWordsInEveryLanguage(): void
    {
        $keys = ['label', 'explain', 'warning', 'fix', 'notice_title', 'caution', 'fallback', 'cause_saml2', 'cause_pinned', 'cause_audit'];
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
