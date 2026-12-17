<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Exceedone\Exment\Tests\TestTrait;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

/**
 * The plugin page after an upload that is refused: the page says why.
 *
 * A plugin of a newer Exment (a type this Exment does not know, such as "theme" or "column", or
 * "exment_requires" of a higher version), and a zip that is not a plugin, are not installed.
 * Before, some of them came back to the plugin page without any message (or with a blank page).
 */
class PluginUploadMessageTest extends FeatureTestBase
{
    use TestTrait;
    use DatabaseTransactions;

    public const NAME = 'TestUploadMessage';
    public const UUID = '6b0e3f2a-8c1d-4e57-9a64-2f7d1c3b5e90';

    protected string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        config(['exment.plugin_upload_enabled' => true]);
        Storage::fake(Define::DISKNAME_ADMIN);
        $this->dir = sys_get_temp_dir() . '/exment_upload_message_' . uniqid();
        File::makeDirectory($this->dir, 0777, true);
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        \Exment::resolveVersionUsing(function () {
            return [null, '7.2.18'];
        });
    }

    protected function tearDown(): void
    {
        \Exment::resolveVersionUsing(null);
        if ($this->dir !== '' && is_dir($this->dir)) {
            File::deleteDirectory($this->dir);
        }
        foreach ([Define::DISKNAME_PLUGIN, Define::DISKNAME_PLUGIN_LOCAL, Define::DISKNAME_PLUGIN_SYNC] as $disk) {
            try {
                Storage::disk($disk)->deleteDirectory(static::NAME);
            } catch (\Throwable $e) {
                // not there
            }
        }
        System::clearCache();
        System::clearRequestSession();
        parent::tearDown();
    }

    /**
     * A zip of a plugin in its folder, as the official plugins are made.
     *
     * @param array<string, mixed>|null $config config.json (null: none)
     */
    protected function makeZip(?array $config): string
    {
        $path = $this->dir . '/plugin.zip';
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        if (isset($config)) {
            $zip->addFromString(static::NAME . '/config.json', strval(json_encode(array_merge([
                'plugin_name' => static::NAME,
                'uuid' => static::UUID,
                'plugin_view_name' => 'Test Upload Message',
                'description' => 'a plugin to check the message of the upload',
                'author' => 'Exceed One',
                'version' => '0.1.0',
            ], $config))));
        }
        $zip->addFromString(static::NAME . '/README.md', "a test plugin\n");
        $zip->close();
        return $path;
    }

    /**
     * Upload from the plugin page and come back to it, as the browser does.
     *
     * @param array<string, mixed>|null $config
     * @return \Illuminate\Testing\TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    protected function uploadFromThePage(?array $config)
    {
        $path = $this->makeZip($config);
        System::clearRequestSession();
        return $this->from(admin_url('plugin'))
            ->followingRedirects()
            ->post(admin_url('plugin'), [
                'fileUpload' => new UploadedFile($path, 'plugin.zip', 'application/zip', null, true),
            ]);
    }

    protected function knownTypes(): string
    {
        return implode(exmtrans('common.separate_word'), array_map('strtolower', \Exceedone\Exment\Enums\PluginType::keys()));
    }

    /**
     * A theme (a type of Exment 7.3, such as ExmentThemeCorporate 0.1.0).
     */
    public function testAThemeIsRefusedWithTheType(): void
    {
        $response = $this->uploadFromThePage(['plugin_type' => 'theme', 'uri' => 'test_upload_message']);
        $response->assertOk();
        $response->assertSee(exmtrans('plugin.error.unknown_type', [
            'types' => 'theme',
            'values' => $this->knownTypes(),
        ]));
        $this->assertNull(Plugin::getPluginByUUID(static::UUID));
    }

    /**
     * A column type of Exment 8.0 that says so (ExmentColumnColor 0.1.0): the version it needs.
     */
    public function testAPluginForExment8IsRefusedWithTheVersion(): void
    {
        $response = $this->uploadFromThePage(['plugin_type' => 'column', 'exment_requires' => '>=8.0.0', 'uri' => 'test_upload_message']);
        $response->assertOk();
        $response->assertSee(exmtrans('plugin.error.exment_requires', ['requires' => '>=8.0.0', 'version' => '7.2.18']));
        $this->assertNull(Plugin::getPluginByUUID(static::UUID));
    }

    /**
     * A type this Exment does not know, without "exment_requires": the type is named.
     */
    public function testAnUnknownTypeIsNamed(): void
    {
        $response = $this->uploadFromThePage(['plugin_type' => 'column']);
        $response->assertOk();
        $response->assertSee(exmtrans('plugin.error.unknown_type', [
            'types' => 'column',
            'values' => $this->knownTypes(),
        ]));
        $this->assertNull(Plugin::getPluginByUUID(static::UUID));
    }

    /**
     * A zip without config.json: a message, not a blank page.
     */
    public function testAZipWithoutConfigSaysSo(): void
    {
        $response = $this->uploadFromThePage(null);
        $response->assertOk();
        $response->assertSee(exmtrans('plugin.error.no_config'));
        $this->assertNull(Plugin::getPluginByUUID(static::UUID));
    }
}
