<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Storage\Adapter\ExmentAdapterAzureOss;

/**
 * Azure through azure-oss/storage-blob-flysystem (ISS00170): the connection string is the one of the
 * old adapter (the same settings), and the old adapter is kept while the package is not installed.
 */
class AzureOssAdapterTest extends UnitTestBase
{
    public function testTheConnectionStringIsTheOneOfTheOldAdapter(): void
    {
        $this->assertSame(
            'DefaultEndpointsProtocol=https;AccountName=acc;AccountKey=a2V5;',
            ExmentAdapterAzureOss::connectionString(['account' => 'acc', 'key' => 'a2V5'])
        );
    }

    public function testAnEndpointForTheEmulator(): void
    {
        $this->assertSame(
            'DefaultEndpointsProtocol=http;AccountName=devstoreaccount1;AccountKey=a2V5;BlobEndpoint=http://azurite:10000/devstoreaccount1;',
            ExmentAdapterAzureOss::connectionString(['account' => 'devstoreaccount1', 'key' => 'a2V5', 'endpoint' => 'http://azurite:10000/devstoreaccount1'])
        );
    }

    public function testTheOldAdapterWithoutThePackage(): void
    {
        if (ExmentAdapterAzureOss::available()) {
            $this->markTestSkipped('azure-oss/storage-blob-flysystem is installed here');
        }
        $source = (string) file_get_contents(exment_package_path('src/Enums/Driver.php'));
        $this->assertStringContainsString('ExmentAdapterAzureOss::available() ? Adapter\ExmentAdapterAzureOss::class : Adapter\ExmentAdapterAzure::class', $source);
    }
}
