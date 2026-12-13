<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Services\Login\Saml\SamlAuth;
use Exceedone\Exment\Services\Login\Saml\SamlLibrary;
use Exceedone\Exment\Services\Login\Saml\SamlResponseCheck;

/**
 * The short check of the SAML response before onelogin/php-saml processes it, and the version
 * check of onelogin/php-saml.
 */
class SamlResponseCheckTest extends UnitTestBase
{
    private const RSA_SHA256 = 'http://www.w3.org/2001/04/xmldsig-more#rsa-sha256';
    private const ENVELOPED = 'http://www.w3.org/2000/09/xmldsig#enveloped-signature';
    private const EXC_C14N = 'http://www.w3.org/2001/10/xml-exc-c14n#';

    public function testASignedResponseIsAccepted(): void
    {
        $this->assertNull(SamlResponseCheck::checkXml($this->response()));
        $this->assertNull(SamlResponseCheck::check(base64_encode($this->response())));
        // as some IdPs send it, with line breaks
        $this->assertNull(SamlResponseCheck::check(chunk_split(base64_encode($this->response()), 76, "\r\n")));
    }

    public function testNoResponseIsLeftToTheLibrary(): void
    {
        $this->assertNull(SamlResponseCheck::check(null));
        $this->assertNull(SamlResponseCheck::check(''));
    }

    public function testAResponseThatIsNotTextIsRefused(): void
    {
        $this->assertSame(SamlResponseCheck::REASON_NOT_TEXT, SamlResponseCheck::check(['a' => 'b']));
    }

    public function testADoctypeIsRefused(): void
    {
        $xml = '<?xml version="1.0"?>' . "\n" . '<!DOCTYPE Response [<!ENTITY a "b">]>' . "\n" . $this->response(false);
        $this->assertSame(SamlResponseCheck::REASON_DOCTYPE, SamlResponseCheck::checkXml($xml));
        $this->assertSame(SamlResponseCheck::REASON_DOCTYPE, SamlResponseCheck::check(base64_encode($xml)));

        // lower case, and an entity alone
        $this->assertSame(SamlResponseCheck::REASON_DOCTYPE, SamlResponseCheck::checkXml('<!doctype x>' . $this->response(false)));
        $this->assertSame(SamlResponseCheck::REASON_DOCTYPE, SamlResponseCheck::checkXml('<!ENTITY x "y">' . $this->response(false)));

        // in another encoding than the one the pattern reads
        $utf16 = mb_convert_encoding('<?xml version="1.0" encoding="UTF-16LE"?><!DOCTYPE Response [<!ENTITY a "b">]>' . $this->response(false), 'UTF-16LE', 'UTF-8');
        $this->assertNotNull(SamlResponseCheck::checkXml("\xFF\xFE" . $utf16));
    }

    public function testAnHmacSignatureMethodIsRefused(): void
    {
        foreach ([
            'http://www.w3.org/2000/09/xmldsig#hmac-sha1',
            'http://www.w3.org/2001/04/xmldsig-more#hmac-sha256',
            'http://www.w3.org/2001/04/xmldsig-more#hmac-sha384',
            'http://www.w3.org/2001/04/xmldsig-more#hmac-sha512',
        ] as $method) {
            $xml = $this->response(true, $method);
            $this->assertSame(SamlResponseCheck::REASON_SIGNATURE_METHOD, SamlResponseCheck::checkXml($xml), $method);
            $this->assertSame(SamlResponseCheck::REASON_SIGNATURE_METHOD, SamlResponseCheck::check(base64_encode($xml)), $method);
        }

        // whatever the prefix of the signature
        $xml = str_replace(['<ds:', '</ds:', 'xmlns:ds='], ['<sig:', '</sig:', 'xmlns:sig='], $this->response(true, 'http://www.w3.org/2000/09/xmldsig#hmac-sha1'));
        $this->assertSame(SamlResponseCheck::REASON_SIGNATURE_METHOD, SamlResponseCheck::checkXml($xml));
    }

    public function testAnXpathTransformIsRefused(): void
    {
        foreach ([
            'http://www.w3.org/TR/1999/REC-xpath-19991116',
            'http://www.w3.org/2002/06/xmldsig-filter2',
            'http://www.w3.org/TR/1999/REC-xslt-19991116',
        ] as $transform) {
            $xml = $this->response(true, self::RSA_SHA256, [self::ENVELOPED, $transform]);
            $this->assertSame(SamlResponseCheck::REASON_TRANSFORM, SamlResponseCheck::checkXml($xml), $transform);
        }
    }

    public function testALargeResponseIsRefused(): void
    {
        $xml = $this->response();
        $this->assertSame(SamlResponseCheck::REASON_TOO_LARGE, SamlResponseCheck::checkXml($xml, strlen($xml) - 1));
        $this->assertNull(SamlResponseCheck::checkXml($xml, strlen($xml)));
        $this->assertSame(SamlResponseCheck::REASON_TOO_LARGE, SamlResponseCheck::check(base64_encode($xml), strlen($xml) - 1));
        // refused before it is decoded
        $this->assertSame(SamlResponseCheck::REASON_TOO_LARGE, SamlResponseCheck::check(str_repeat('A', 2001), 1000));

        // the limit of the configuration
        config(['exment.saml_response_max_bytes' => 100]);
        $this->assertSame(100, SamlResponseCheck::maxBytes());
        $this->assertSame(SamlResponseCheck::REASON_TOO_LARGE, SamlResponseCheck::checkXml($xml));
        config(['exment.saml_response_max_bytes' => null]);
        $this->assertSame(SamlResponseCheck::DEFAULT_MAX_BYTES, SamlResponseCheck::maxBytes());
    }

    public function testWhatIsNotXmlIsRefused(): void
    {
        $this->assertSame(SamlResponseCheck::REASON_INVALID_XML, SamlResponseCheck::checkXml('<samlp:Response'));
        $this->assertSame(SamlResponseCheck::REASON_INVALID_XML, SamlResponseCheck::check(base64_encode('not xml')));
    }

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
        $this->assertSame('composer remove --no-update aacotroneo/laravel-saml2 && composer require -W onelogin/php-saml:^4.6 laravel/socialite:5.30.0', SamlLibrary::updateCommand(true));
        $this->assertSame('composer require -W onelogin/php-saml:^4.6 laravel/socialite:5.30.0', SamlLibrary::updateCommand(false));

        SamlLibrary::$versionsForTest = [SamlLibrary::PACKAGE => '3.11.1', SamlLibrary::XMLSECLIBS => '3.1.5', SamlLibrary::LARAVEL_SAML2 => '2.1.0'];
        $message = SamlLibrary::outdatedMessage();
        $this->assertStringContainsString('3.11.1', $message);
        $this->assertStringContainsString('3.1.5', $message);
        // php artisan exment:upgrade first; the same with composer, folded
        $this->assertStringContainsString('<code>php artisan exment:upgrade</code>', $message);
        $this->assertStringContainsString('composer remove --no-update aacotroneo/laravel-saml2 &amp;&amp; composer require -W onelogin/php-saml:^4.6 laravel/socialite:5.30.0 &amp;&amp; php artisan exment:update --force</code></details>', $message);
    }

    /**
     * The command of each message installs laravel/socialite 5.30.0 with onelogin/php-saml 4.6:
     * php-saml 4.6 (robrichards/xmlseclibs 4) needs phpseclib/phpseclib 3, and laravel/socialite
     * 5.30.1 and later need phpseclib 4, so "composer require -W onelogin/php-saml:^4.6" alone
     * stops on a site with socialite 5.33.
     */
    public function testEachLanguageGivesTheCommandWithSocialite(): void
    {
        $command = 'composer require -W onelogin/php-saml:^4.6 laravel/socialite:5.30.0';
        $this->assertSame($command, SamlAuth::requireCommand());

        $before = app()->getLocale();
        try {
            foreach (['ja', 'en', 'de', 'es', 'ko', 'vi', 'zh_CN'] as $locale) {
                app()->setLocale($locale);
                $this->assertStringContainsString($command, SamlAuth::missingMessage(), $locale);
                $this->assertStringNotContainsString(':command', SamlAuth::missingMessage(), $locale);

                SamlLibrary::$versionsForTest = [SamlLibrary::PACKAGE => '3.8.0', SamlLibrary::XMLSECLIBS => '3.1.1'];
                $this->assertStringContainsString('<code>php artisan exment:upgrade</code>', SamlLibrary::outdatedMessage(), $locale);
                $this->assertStringContainsString($command . ' &amp;&amp; php artisan exment:update --force</code>', SamlLibrary::outdatedMessage(), $locale);
                $this->assertStringNotContainsString(':command', SamlLibrary::outdatedMessage(), $locale);
            }
        } finally {
            app()->setLocale($before);
            SamlLibrary::$versionsForTest = null;
        }
    }

    /**
     * A SAML response as an IdP sends it (the signature is not real: only its shape is checked).
     *
     * @param array<int, string> $transforms
     */
    private function response(bool $declaration = true, string $method = self::RSA_SHA256, array $transforms = [self::ENVELOPED, self::EXC_C14N]): string
    {
        $transformXml = implode('', array_map(fn ($t) => '<ds:Transform Algorithm="' . $t . '"/>', $transforms));
        return ($declaration ? '<?xml version="1.0" encoding="UTF-8"?>' : '')
            . '<samlp:Response xmlns:samlp="urn:oasis:names:tc:SAML:2.0:protocol" xmlns:saml="urn:oasis:names:tc:SAML:2.0:assertion" ID="_resp1" Version="2.0" IssueInstant="2026-12-11T00:00:00Z" Destination="https://exment.example.com/admin/saml/login/test/acs">'
            . '<saml:Issuer>https://idp.example.com/metadata</saml:Issuer>'
            . '<samlp:Status><samlp:StatusCode Value="urn:oasis:names:tc:SAML:2.0:status:Success"/></samlp:Status>'
            . '<saml:Assertion ID="_assert1" Version="2.0" IssueInstant="2026-12-11T00:00:00Z">'
            . '<saml:Issuer>https://idp.example.com/metadata</saml:Issuer>'
            . '<ds:Signature xmlns:ds="http://www.w3.org/2000/09/xmldsig#"><ds:SignedInfo>'
            . '<ds:CanonicalizationMethod Algorithm="' . self::EXC_C14N . '"/>'
            . '<ds:SignatureMethod Algorithm="' . $method . '"/>'
            . '<ds:Reference URI="#_assert1"><ds:Transforms>' . $transformXml . '</ds:Transforms>'
            . '<ds:DigestMethod Algorithm="http://www.w3.org/2001/04/xmlenc#sha256"/><ds:DigestValue>AAAA</ds:DigestValue></ds:Reference>'
            . '</ds:SignedInfo><ds:SignatureValue>AAAA</ds:SignatureValue>'
            . '<ds:KeyInfo><ds:X509Data><ds:X509Certificate>AAAA</ds:X509Certificate></ds:X509Data></ds:KeyInfo></ds:Signature>'
            . '<saml:Subject><saml:NameID Format="urn:oasis:names:tc:SAML:1.1:nameid-format:emailAddress">user@example.com</saml:NameID></saml:Subject>'
            . '</saml:Assertion></samlp:Response>';
    }
}
