<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\CountryFilter\CountryFilter;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Storage\Adapter\ExmentAdapterFtp;
use Exceedone\Exment\Storage\Adapter\ExmentAdapterSftp;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * A place of the files (SFTP) that does not answer: a plain message on the screen, the exception in the log; the numbers of
 * the connection written in .env, which are texts; and exment:geoip-update says a failure with its exit code.
 */
class FileStorageUnreachableTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    /** The files of the records on an SFTP server nobody answers for, its numbers as .env gives them. */
    private function onAServerThatDoesNotAnswer(): void
    {
        config([
            'filesystems.disks.sftp' => ['driver' => 'sftp', 'host' => '127.0.0.1', 'port' => '1', 'username' => 'u', 'password' => 'p', 'timeout' => '2', 'maxTries' => '0', 'root' => '/'],
            'exment.driver.exment' => 'sftp',
        ]);
        Storage::forgetDisk(Define::DISKNAME_ADMIN);
    }

    public function testThePlainMessageOnTheScreen(): void
    {
        $this->onAServerThatDoesNotAnswer();
        $logged = [];
        Log::listen(function ($message) use (&$logged) {
            $logged[] = $message->message;
        });
        \Route::middleware(['adminweb', 'admin'])->get(config('admin.route.prefix') . '/a-screen-with-files', fn () => strval(Storage::disk(Define::DISKNAME_ADMIN)->exists('a.txt')));
        $plain = strval(exmtrans('error.file_storage_unreachable'));
        $this->assertNotSame('', $plain);

        $page = $this->get(admin_url('a-screen-with-files'));
        $page->assertSee($plain)->assertDontSee('Unable to check');
        $this->assertStringContainsString('Unable to check existence for: a.txt', implode("\n", $logged), 'the details are in the log');

        $answer = $this->get(admin_url('a-screen-with-files'), ['X-Requested-With' => 'XMLHttpRequest']);
        $this->assertSame($plain, $answer->json('toastr'));
        $this->assertFalse($answer->json('result'));
    }

    public function testAnotherErrorKeepsItsMessage(): void
    {
        $this->assertFalse(\Exment::isFileStorageUnreachable(new \RuntimeException('another', 0, new \GuzzleHttp\Exception\ConnectException('an API', new \GuzzleHttp\Psr7\Request('GET', 'https://a.invalid')))));
        $this->assertFalse(\Exment::isFileStorageUnreachable(\League\Flysystem\UnableToReadFile::fromLocation('a.txt', 'not there')));
        $this->assertTrue(\Exment::isFileStorageUnreachable(\League\Flysystem\UnableToReadFile::fromLocation('a.txt', '', new \GuzzleHttp\Exception\ConnectException('S3', new \GuzzleHttp\Psr7\Request('GET', 'https://a.invalid')))));
    }

    public function testTheNumbersOfTheEnvAreNumbers(): void
    {
        config(['filesystems.disks.sftp' => ['host' => 'a.invalid', 'username' => 'u', 'root' => '/', 'port' => '2222', 'timeout' => '20', 'maxTries' => '']]);
        $config = ExmentAdapterSftp::getConfig(['mergeFrom' => 'exment']);
        $this->assertSame([2222, 20, null], [$config['port'], $config['timeout'], $config['maxTries']]);
        $this->assertInstanceOf(ExmentAdapterSftp::class, ExmentAdapterSftp::getAdapter(app(), ['mergeFrom' => 'exment'], 'sftp'));

        config(['filesystems.disks.ftp' => ['host' => 'a.invalid', 'username' => 'u', 'password' => 'p', 'port' => '2121', 'timeout' => 'abc']]);
        $config = ExmentAdapterFtp::getConfig(['mergeFrom' => 'exment']);
        $this->assertSame([2121, null], [$config['port'], $config['timeout']]);
        $this->assertInstanceOf(ExmentAdapterFtp::class, ExmentAdapterFtp::getAdapter(app(), ['mergeFrom' => 'exment'], 'ftp'));
    }

    public function testTheExitCodeOfTheDataOfTheCountries(): void
    {
        config(['exment.features_locked' => '', 'exment.country_filter.auto_update' => true, 'exment.country_filter.data_path' => sys_get_temp_dir() . '/exment-geoip-' . uniqid()]);
        Features::save([CountryFilter::FEATURE => ['enabled' => true, 'role_groups' => null]]);
        System::outside_api(true);
        Http::fake(['*' => Http::response('', 503)]);
        $this->assertSame(1, \Artisan::call('exment:geoip-update'));
        // not taken here: no failure
        config(['exment.country_filter.auto_update' => false]);
        $this->assertSame(0, \Artisan::call('exment:geoip-update'));
    }
}
