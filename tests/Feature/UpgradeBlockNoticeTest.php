<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Login\Saml\SamlLibrary;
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
        SamlLibrary::$versionsForTest = [];
    }

    protected function tearDown(): void
    {
        foreach (['composer.json', 'composer.lock'] as $name) {
            $file = $this->dir . DIRECTORY_SEPARATOR . $name;
            if (is_file($file)) {
                unlink($file);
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
        $this->assertStringContainsString(e(exmtrans('security_check.item.upgrade_block.notice_title')), $html);
        $this->assertStringContainsString('v7.2.13', $html);
        // php artisan exment:upgrade --force, and the same with composer folded
        $this->assertStringContainsString('php artisan exment:update', $html);
        $this->assertStringNotContainsString('exment:upgrade', $html);
        $this->assertStringContainsString('exment-upgrade-block-fallback', $html);
        $this->assertStringContainsString(e(UpgradeBlockSecurity::FALLBACK_COMMAND), $html);
    }

    public function testOnlyACauseThatIsSure(): void
    {
        // laravel/pint with PHP 8.2 and no audit.ignore: only Composer 2.9 or later stops (the security check)
        $json = \Exceedone\Exment\Tests\Unit\UpgradeBlockSecurityTest::clean();
        $json['require-dev']['laravel/pint'] = '^1.24';
        $json['config'] = ['platform' => ['php' => '8.2.0']];
        $this->composerJson($json);
        $this->assertCount(2, UpgradeBlockSecurity::causes());
        $this->assertStringNotContainsString('exment-upgrade-block-command', $this->dashboard(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    public function testNotWithTheNoticeOfTheSamlLogin(): void
    {
        $json = \Exceedone\Exment\Tests\Unit\UpgradeBlockSecurityTest::clean();
        $json['require']['exceedone/exment'] = 'v7.2.13';
        $this->composerJson($json);
        SamlLibrary::$versionsForTest = [SamlLibrary::PACKAGE => '3.11.1', SamlLibrary::XMLSECLIBS => '3.1.5'];
        $id = \DB::table(\Exceedone\Exment\Enums\SystemTableName::LOGIN_SETTINGS)->insertGetId([
            'login_view_name' => 'claude upgrade block saml',
            'login_type' => \Exceedone\Exment\Enums\LoginType::SAML,
            'active_flg' => 0,
            'options' => '{}',
        ]);
        try {
            $this->assertTrue(UpgradeBlockSecurity::samlNoticeShown());
            $this->assertStringNotContainsString('exment-upgrade-block-command', $this->dashboard(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        } finally {
            \DB::table(\Exceedone\Exment\Enums\SystemTableName::LOGIN_SETTINGS)->where('id', $id)->delete();
        }
        // without a SAML login setting: shown
        $this->assertFalse(UpgradeBlockSecurity::samlNoticeShown());
        $this->assertStringContainsString('exment-upgrade-block-command', $this->dashboard(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    public function testTheOldSamlLibrariesAloneAreNotInThisNotice(): void
    {
        // the notice of the SAML login tells it (one notice only)
        $json = \Exceedone\Exment\Tests\Unit\UpgradeBlockSecurityTest::clean();
        $json['require']['aacotroneo/laravel-saml2'] = '2.1';
        file_put_contents($this->dir . DIRECTORY_SEPARATOR . 'composer.lock', json_encode(['packages' => [
            ['name' => SamlLibrary::PACKAGE, 'version' => '3.11.1'],
            ['name' => SamlLibrary::XMLSECLIBS, 'version' => '3.1.5'],
        ]]));
        $this->composerJson($json);
        $this->assertArrayHasKey(UpgradeBlockSecurity::CAUSE_SAML_OLD, UpgradeBlockSecurity::causes());

        $html = $this->dashboard(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->assertStringNotContainsString('exment-upgrade-block-command', $html);
        $this->assertStringNotContainsString(e(exmtrans('security_check.item.upgrade_block.cause_saml_old', ['value' => UpgradeBlockSecurity::causes()[UpgradeBlockSecurity::CAUSE_SAML_OLD]])), $html);
    }

    public function testAUserSeesNothing(): void
    {
        $json = \Exceedone\Exment\Tests\Unit\UpgradeBlockSecurityTest::clean();
        $json['require']['exceedone/exment'] = 'v7.2.13';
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
