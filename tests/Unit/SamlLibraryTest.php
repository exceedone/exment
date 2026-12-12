<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Services\Login\Saml\SamlLibrary;

/**
 * The version check of the SAML libraries (onelogin/php-saml and robrichards/xmlseclibs), for the
 * warning of the login settings.
 */
class SamlLibraryTest extends UnitTestBase
{
    protected function tearDown(): void
    {
        SamlLibrary::$versionsForTest = null;
        parent::tearDown();
    }

    public function testAnOldPhpSamlIsReported(): void
    {
        // onelogin/php-saml 3 (with robrichards/xmlseclibs 3), or 4 before 4.6
        foreach (['3.8.2', 'v3.4.1', '3.0.0.0', '3.11.1', '4.3.2', '4.5.0'] as $version) {
            $this->assertTrue(SamlLibrary::isOutdatedVersions($version, '3.1.5'), $version);
            $this->assertTrue(SamlLibrary::isOutdatedVersions($version, null), $version);
        }
        // a branch, or not installed, is not taken as old
        $this->assertFalse(SamlLibrary::isOutdatedVersions('dev-master', null));
        $this->assertFalse(SamlLibrary::isOutdatedVersions(null, '3.1.1'));
    }

    public function testAnOldXmlseclibsIsReported(): void
    {
        $this->assertTrue(SamlLibrary::isOutdatedVersions('4.6.0', '4.0.1'));
        $this->assertTrue(SamlLibrary::isOutdatedVersions('4.6.0', 'v4.0.0'));
        $this->assertTrue(SamlLibrary::isOutdatedVersions('dev-master', '3.1.5'));
    }

    public function testPhpSaml46WithXmlseclibs4IsNotReported(): void
    {
        $this->assertFalse(SamlLibrary::isOutdatedVersions('4.6.0', '4.0.2'));
        $this->assertFalse(SamlLibrary::isOutdatedVersions('v4.6.0', '4.0.2.0'));
        $this->assertFalse(SamlLibrary::isOutdatedVersions('4.7.0', '4.1.0'));
        $this->assertFalse(SamlLibrary::isOutdatedVersions('4.6.0', null));
        $this->assertFalse(SamlLibrary::isOutdatedVersions('4.6.0', 'dev-master'));
    }

    public function testTheInstalledVersionsAreRead(): void
    {
        SamlLibrary::$versionsForTest = [SamlLibrary::PACKAGE => '3.11.1', SamlLibrary::XMLSECLIBS => '3.1.5', SamlLibrary::LARAVEL_SAML2 => '2.1.0'];
        $this->assertTrue(SamlLibrary::isOutdated());
        SamlLibrary::$versionsForTest = [SamlLibrary::PACKAGE => '4.6.0', SamlLibrary::XMLSECLIBS => '4.0.2'];
        $this->assertFalse(SamlLibrary::isOutdated());
        SamlLibrary::$versionsForTest = [];
        $this->assertFalse(SamlLibrary::isOutdated(), 'not installed');
    }

    public function testTheCommandTakesOutTheOldPackage(): void
    {
        $this->assertSame('composer remove --no-update aacotroneo/laravel-saml2 && composer require -W onelogin/php-saml:^4.6', SamlLibrary::updateCommand(true));
        $this->assertSame('composer require -W onelogin/php-saml:^4.6', SamlLibrary::updateCommand(false));

        SamlLibrary::$versionsForTest = [SamlLibrary::PACKAGE => '3.11.1', SamlLibrary::XMLSECLIBS => '3.1.5', SamlLibrary::LARAVEL_SAML2 => '2.1.0'];
        $message = SamlLibrary::outdatedMessage();
        $this->assertStringContainsString('3.11.1', $message);
        $this->assertStringContainsString('3.1.5', $message);
        $this->assertStringContainsString('<code>composer remove --no-update aacotroneo/laravel-saml2 &amp;&amp; composer require -W onelogin/php-saml:^4.6</code>', $message);
    }
}
