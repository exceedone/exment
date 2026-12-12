<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Storage\Adapter\ExmentAdapterSftp;
use League\Flysystem\PhpseclibV3\SftpAdapter;
use League\Flysystem\PhpseclibV3\SftpConnectionProvider;

/**
 * The SFTP storage is the adapter of phpseclib 3 (league/flysystem-sftp-v3), the version
 * robrichards/xmlseclibs 4 (onelogin/php-saml 4.6) needs, so a site can have both SFTP and SAML.
 */
class StorageSftpAdapterTest extends UnitTestBase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists(SftpAdapter::class)) {
            $this->markTestSkipped('league/flysystem-sftp-v3 is not installed.');
        }
    }

    public function testTheAdapterIsTheOneOfPhpseclib3(): void
    {
        $this->assertTrue(is_subclass_of(ExmentAdapterSftp::class, SftpAdapter::class));
    }

    public function testTheAdapterIsMadeWithoutConnecting(): void
    {
        // the connection is opened at the first use, not here
        $provider = SftpConnectionProvider::fromArray(['host' => '127.0.0.1', 'username' => 'exment', 'password' => 'secret', 'port' => 1]);
        $adapter = new ExmentAdapterSftp($provider, '/exment');
        $this->assertInstanceOf(SftpAdapter::class, $adapter);
    }
}
