<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\PluginDistribution\ReleaseVerifier;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * ISS00420 PR 5: the upload of a plugin with the signed record of its release (a site off the
 * internet): checked when the .json is given, refused when it does not match; without it, as before.
 */
class PluginUploadReleaseTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected const KEY_ID = 'test-release-6';
    protected const UUID = '6d4e5f6a-7b8c-4d9e-8f0a-1b2c3d4e5f6a';
    protected const NAME = 'ExmentUploadSample';
    protected const AJAX = ['X-Requested-With' => 'XMLHttpRequest'];

    /** @var non-empty-string */
    protected string $secretKey = 'x';

    protected string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $pair = sodium_crypto_sign_keypair();
        $this->secretKey = sodium_crypto_sign_secretkey($pair);
        ReleaseVerifier::resetTestKeys();
        ReleaseVerifier::trustForTests(static::KEY_ID, base64_encode(sodium_crypto_sign_publickey($pair)));
        $this->dir = sys_get_temp_dir() . '/exment-upload-release-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700);
        System::clearRequestSession();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function tearDown(): void
    {
        ReleaseVerifier::resetTestKeys();
        \File::deleteDirectory($this->dir);
        foreach ([Define::DISKNAME_PLUGIN_LOCAL, Define::DISKNAME_PLUGIN_SYNC] as $disk) {
            try {
                Storage::disk($disk)->deleteDirectory(static::NAME);
            } catch (\Throwable $e) {
                // not there
            }
        }
        parent::tearDown();
    }

    public function testTheSignedReleaseIsChecked(): void
    {
        [$zip, $json] = $this->release('1.0.0');
        $this->get(admin_url('plugin'), static::AJAX)->assertOk()->assertSee('name="releaseJson"', false);
        $this->post(admin_url('plugin'), ['fileUpload' => $zip, 'releaseJson' => $json], static::AJAX);
        $this->assertSame('1.0.0', $this->installedVersion());
    }

    public function testAReleaseThatDoesNotMatchIsNotInstalled(): void
    {
        [$zip, $json] = $this->release('1.0.0');
        [$other] = $this->release('1.0.0', '// another');
        $this->post(admin_url('plugin'), ['fileUpload' => $other, 'releaseJson' => $json], static::AJAX)
            ->assertSessionHas('errorMess');
        $this->assertNull($this->installedVersion());

        // not JSON
        $bad = new UploadedFile($this->write('bad.json', 'not json'), 'bad.json', 'application/json', null, true);
        $this->post(admin_url('plugin'), ['fileUpload' => $zip, 'releaseJson' => $bad], static::AJAX)
            ->assertSessionHas('errorMess');
        $this->assertNull($this->installedVersion());
    }

    public function testWithoutTheRecordAsBefore(): void
    {
        [$zip] = $this->release('1.0.0');
        $this->post(admin_url('plugin'), ['fileUpload' => $zip], static::AJAX);
        $this->assertSame('1.0.0', $this->installedVersion());
    }

    protected function installedVersion(): ?string
    {
        $plugin = Plugin::query()->where('uuid', static::UUID)->first();
        return isset($plugin) ? strval($plugin->version) : null;
    }

    protected function write(string $name, string $content): string
    {
        $path = $this->dir . '/' . $name;
        file_put_contents($path, $content);
        return $path;
    }

    /**
     * @return array{0: UploadedFile, 1: UploadedFile}
     */
    protected function release(string $version, string $extra = ''): array
    {
        $name = static::NAME . '-' . $version . ($extra === '' ? '' : '-other');
        $zipPath = $this->dir . '/' . $name . '.zip';
        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('Plugin.php', "<?php\nnamespace App\\Plugins\\" . static::NAME . ";\n\nuse Exceedone\\Exment\\Services\\Plugin\\PluginPageBase;\n\nclass Plugin extends PluginPageBase\n{\n}\n" . $extra . "\n");
        $zip->addFromString('config.json', strval(json_encode([
            'plugin_name' => static::NAME, 'uuid' => static::UUID, 'plugin_view_name' => 'Exment Upload Sample', 'description' => 'sample',
            'author' => 'Exceed One', 'version' => $version, 'plugin_type' => 'page', 'uri' => 'exment_upload_sample',
        ])));
        $zip->close();
        $record = [
            'format' => ReleaseVerifier::FORMAT, 'uuid' => static::UUID, 'name' => static::NAME, 'version' => $version,
            'exment_requires' => '>=6.2', 'php_requires' => '>=8.1', 'sha256' => strval(hash_file('sha256', $zipPath)),
            'size' => intval(filesize($zipPath)), 'released_at' => '2026-12-05T00:00:00Z', 'key_id' => static::KEY_ID,
        ];
        $record['signature'] = base64_encode(sodium_crypto_sign_detached(ReleaseVerifier::canonical($record), $this->secretKey));
        $jsonPath = $this->write($name . '.json', strval(json_encode($record, JSON_UNESCAPED_SLASHES)));
        return [
            new UploadedFile($zipPath, basename($zipPath), 'application/zip', null, true),
            new UploadedFile($jsonPath, basename($jsonPath), 'application/json', null, true),
        ];
    }
}
