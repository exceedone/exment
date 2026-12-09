<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Plugin\PluginInstaller;
use Exceedone\Exment\Services\ZipService;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Exceedone\Exment\Tests\TestTrait;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

/**
 * An uploaded plugin file that is itself broken: not a zip, empty, cut off, or with data that does
 * not match the CRC of the zip. It is answered with "the zip file is broken or is not a zip file";
 * before, a file that could not be opened got the message of the data import, and the data of a
 * zip with a wrong CRC was extracted and installed as it was. A good zip without config.json,
 * or with a config.json that is not right, is answered with its own message.
 */
class PluginZipBrokenTest extends FeatureTestBase
{
    use TestTrait;
    use DatabaseTransactions;

    public const NAME = 'TestZipBroken';
    public const UUID = '6b1e3c0a-5d2f-4e7b-8a9c-1f2e3d4c5b6a';
    public const DESCRIPTION = 'a plugin to check the broken zip files';

    protected string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        config(['exment.plugin_upload_enabled' => true]);
        Storage::fake(Define::DISKNAME_ADMIN);
        $this->dir = sys_get_temp_dir() . '/exment_zipbroken_' . uniqid();
        File::makeDirectory($this->dir, 0777, true);
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function tearDown(): void
    {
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
        parent::tearDown();
    }

    /**
     * The bytes of a good plugin zip. config.json is stored (not compressed), so its text is in the zip.
     */
    protected function goodZipBytes(): string
    {
        $path = $this->dir . '/good.zip';
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('config.json', strval(json_encode([
            'plugin_name' => static::NAME,
            'uuid' => static::UUID,
            'plugin_view_name' => 'Test Zip Broken',
            'description' => static::DESCRIPTION,
            'author' => 'Exceed One',
            'version' => '1.0.0',
            'plugin_type' => 'event',
            'event_triggers' => 'saved',
            'target_tables' => 'custom_value_edit_all',
        ])));
        $zip->setCompressionName('config.json', \ZipArchive::CM_STORE);
        $zip->addFromString('Plugin.php', "<?php\nnamespace App\Plugins\\" . static::NAME . ";\n\nuse Exceedone\Exment\Services\Plugin\PluginEventBase;\n\nclass Plugin extends PluginEventBase\n{\n    public function execute()\n    {\n        return true;\n    }\n}\n");
        $zip->close();
        return strval(file_get_contents($path));
    }

    /**
     * The good zip with one letter of the description changed: the json is still right, but the
     * data does not match its CRC.
     */
    protected function wrongCrcBytes(): string
    {
        $bytes = $this->goodZipBytes();
        $pos = strpos($bytes, static::DESCRIPTION);
        $this->assertIsInt($pos);
        $bytes[$pos] = 'A';
        return $bytes;
    }

    protected function upload(string $bytes, string $name = 'plugin.zip'): ?string
    {
        $path = $this->dir . '/' . $name;
        file_put_contents($path, $bytes);
        session()->forget('errorMess');
        PluginInstaller::uploadPlugin(new UploadedFile($path, basename($path), 'application/zip', null, true));
        System::clearRequestSession();
        $message = session()->pull('errorMess');
        return isset($message) ? strval($message) : null;
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function brokenProvider(): array
    {
        return [
            'not a zip' => ['this is not a zip file'],
            'empty file' => [''],
            'zip signature only' => ["PK\x03\x04 broken zip"],
            // the end record of a zip and nothing else
            'zip without entries' => ["PK\x05\x06" . str_repeat("\0", 18)],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('brokenProvider')]
    public function testABrokenFileIsReportedAsABrokenZip(string $bytes): void
    {
        $this->assertSame(exmtrans('plugin.error.zip_broken'), $this->upload($bytes));
        $this->assertNull(Plugin::getPluginByUUID(static::UUID));
    }

    public function testACutOffZipIsReportedAsABrokenZip(): void
    {
        $bytes = $this->goodZipBytes();
        $this->assertSame(exmtrans('plugin.error.zip_broken'), $this->upload(substr($bytes, 0, intdiv(strlen($bytes), 2))));
        $this->assertNull(Plugin::getPluginByUUID(static::UUID));
    }

    public function testAZipWithAWrongCrcIsReportedAsABrokenZip(): void
    {
        $this->assertSame(exmtrans('plugin.error.zip_broken'), $this->upload($this->wrongCrcBytes()));
        $this->assertNull(Plugin::getPluginByUUID(static::UUID));
    }

    public function testTheCrcIsChecked(): void
    {
        $good = $this->dir . '/check_good.zip';
        $wrong = $this->dir . '/check_wrong.zip';
        file_put_contents($good, $this->goodZipBytes());
        file_put_contents($wrong, $this->wrongCrcBytes());

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($good));
        $this->assertFalse(ZipService::isBrokenZip($zip));
        $zip->close();

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($wrong));
        $this->assertTrue(ZipService::isBrokenZip($zip));
        $zip->close();
    }

    public function testAGoodZipIsInstalledAsBefore(): void
    {
        $this->assertNull($this->upload($this->goodZipBytes()));
        $plugin = Plugin::getPluginByUUID(static::UUID);
        $this->assertNotNull($plugin);
        $this->assertSame(static::DESCRIPTION, $plugin->description);
    }

    /**
     * A good zip with these entries.
     *
     * @param array<string, string> $entries name => content
     */
    protected function zipBytes(array $entries): string
    {
        $path = $this->dir . '/entries.zip';
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
        return strval(file_get_contents($path));
    }

    /**
     * A zip without config.json (in no folder) is answered with "no config.json"; before, the
     * answer was empty (a blank page).
     */
    public function testAZipWithoutConfigIsReported(): void
    {
        $plugin = "<?php\nnamespace App\\Plugins\\" . static::NAME . ";\n\nclass Plugin\n{\n}\n";
        foreach (['top' => ['Plugin.php' => $plugin], 'in a folder' => [static::NAME . '/Plugin.php' => $plugin, static::NAME . '/readme.txt' => 'x']] as $label => $entries) {
            $this->assertSame(exmtrans('plugin.error.no_config'), $this->upload($this->zipBytes($entries)), $label);
            $this->assertNull(Plugin::getPluginByUUID(static::UUID), $label);
        }
    }

    /**
     * A config.json that is not a json object is answered with "config.json is wrong" (a number or
     * a text used to stop the validator with an error).
     */
    public function testAWrongConfigIsReported(): void
    {
        foreach (['not json' => '{ plugin_name: ', 'empty object' => '{}', 'number' => '123', 'text' => '"plugin"', 'empty' => ''] as $label => $config) {
            $this->assertSame(exmtrans('common.message.wrongconfig'), $this->upload($this->zipBytes(['config.json' => $config])), $label);
        }
        $this->assertNull(Plugin::getPluginByUUID(static::UUID));
    }

    /**
     * A config.json without the keys it needs is answered with the messages of the validation.
     */
    public function testAConfigWithoutTheKeysIsReported(): void
    {
        $message = $this->upload($this->zipBytes(['config.json' => strval(json_encode(['description' => 'no keys']))]));
        $this->assertNotNull($message);
        $this->assertNotSame('', trim(strval($message)));
        $this->assertNull(Plugin::getPluginByUUID(static::UUID));
    }
}
