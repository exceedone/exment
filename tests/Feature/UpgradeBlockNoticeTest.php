<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\SystemRequire\Security\UpgradeBlockSecurity;
use Exceedone\Exment\Tests\TestDefine;

/**
 * composer.json keeps composer update from bringing a new version of Exment: the dashboard tells
 * the system administrators, with the causes and the command. The others see nothing of it.
 */
class UpgradeBlockNoticeTest extends FeatureTestBase
{
    protected string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        System::clearRequestSession();
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'exment_upgrade_notice_' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        UpgradeBlockSecurity::$dir = $this->dir;
        UpgradeBlockSecurity::clear();
    }

    protected function tearDown(): void
    {
        $file = $this->dir . DIRECTORY_SEPARATOR . 'composer.json';
        if (is_file($file)) {
            unlink($file);
        }
        if ($this->dir !== '' && is_dir($this->dir)) {
            rmdir($this->dir);
        }
        UpgradeBlockSecurity::$dir = null;
        UpgradeBlockSecurity::clear();
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $json
     */
    protected function composerJson(array $json): void
    {
        file_put_contents($this->dir . DIRECTORY_SEPARATOR . 'composer.json', json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        UpgradeBlockSecurity::clear();
    }

    protected function dashboard(string $loginId): string
    {
        $this->be(LoginUser::findOrFail($loginId));
        return (string) $this->get(admin_url(''))->getContent();
    }

    public function testTheAdministratorSeesTheCausesAndTheCommand(): void
    {
        $json = \Exceedone\Exment\Tests\Unit\UpgradeBlockSecurityTest::clean();
        $json['require']['aacotroneo/laravel-saml2'] = '^2.1';
        $json['require']['exceedone/exment'] = 'v7.2.13';
        $this->composerJson($json);

        $html = $this->dashboard(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->assertStringContainsString('exment-upgrade-block-command', $html);
        $this->assertStringContainsString(e(UpgradeBlockSecurity::fixCommand()), $html);
        // php artisan exment:upgrade --force, and the same with composer folded
        $this->assertStringContainsString('php artisan exment:update', $html);
        $this->assertStringNotContainsString('exment:upgrade', $html);
        $this->assertStringContainsString('exment-upgrade-block-fallback', $html);
        $this->assertStringContainsString(e(UpgradeBlockSecurity::FALLBACK_COMMAND), $html);
        $this->assertStringContainsString(e(exmtrans('security_check.item.upgrade_block.notice_title')), $html);
        $this->assertStringContainsString('v7.2.13', $html);
    }

    public function testTheAdvisoryAloneIsNotOnTheDashboard(): void
    {
        // it stops only Composer 2.9 or later: the security check tells it
        $json = \Exceedone\Exment\Tests\Unit\UpgradeBlockSecurityTest::clean();
        unset($json['config']);
        $this->composerJson($json);
        $this->assertCount(1, UpgradeBlockSecurity::causes());
        $this->assertStringNotContainsString('exment-upgrade-block-command', $this->dashboard(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    public function testAUserSeesNothing(): void
    {
        $json = \Exceedone\Exment\Tests\Unit\UpgradeBlockSecurityTest::clean();
        $json['require']['aacotroneo/laravel-saml2'] = '^2.1';
        $this->composerJson($json);

        $html = $this->dashboard(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $this->assertStringNotContainsString('exment-upgrade-block-command', $html);
    }

    public function testNothingWithACleanComposerJsonOrWithoutIt(): void
    {
        $this->composerJson(\Exceedone\Exment\Tests\Unit\UpgradeBlockSecurityTest::clean());
        $this->assertStringNotContainsString('exment-upgrade-block-command', $this->dashboard(TestDefine::TESTDATA_USER_LOGINID_ADMIN));

        unlink($this->dir . DIRECTORY_SEPARATOR . 'composer.json');
        UpgradeBlockSecurity::clear();
        $this->assertStringNotContainsString('exment-upgrade-block-command', $this->dashboard(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }
}
