<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Plugin\PluginInstaller;
use Exceedone\Exment\Services\PluginDistribution\ReleaseVerifier;
use Exceedone\Exment\Services\ZipService;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Exceedone\Exment\Tests\TestTrait;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

/**
 * A plugin zip whose entries use "\" between the folders (Compress-Archive of
 * PowerShell 5.1 writes them so) is installed like any other zip.
 */
class PluginZipBackslashTest extends FeatureTestBase
{
    use TestTrait;
    use DatabaseTransactions;

    public const NAME = 'TestZipBackslash';
    public const UUID = '0d2f4b6a-8c1e-4f3a-9b5d-7e6f8a9b0c12';

    protected string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        config(['exment.plugin_upload_enabled' => true]);
        Storage::fake(Define::DISKNAME_ADMIN);
        $this->dir = sys_get_temp_dir() . '/exment_zipbs_' . uniqid();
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
     * @param array<string, string> $entries name => content
     */
    protected function makeZip(array $entries, string $name = 'plugin'): string
    {
        $path = $this->dir . '/' . $name . '.zip';
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        foreach ($entries as $entry => $content) {
            $zip->addFromString($entry, $content);
        }
        $zip->close();
        return $path;
    }

    /**
     * The files of the test plugin, with "\" between the folders.
     *
     * @return array<string, string>
     */
    protected function pluginEntries(string $prefix = ''): array
    {
        return [
            $prefix . 'config.json' => strval(json_encode([
                'plugin_name' => static::NAME,
                'uuid' => static::UUID,
                'plugin_view_name' => 'Test Zip Backslash',
                'description' => 'a zip made by Compress-Archive',
                'author' => 'Exceed One',
                'version' => '1.0.0',
                'plugin_type' => 'event',
                'event_triggers' => 'saved',
                'target_tables' => 'custom_value_edit_all',
            ])),
            $prefix . 'Plugin.php' => "<?php\nnamespace App\\Plugins\\" . static::NAME . ";\n\nuse Exceedone\\Exment\\Services\\Plugin\\PluginEventBase;\n\nclass Plugin extends PluginEventBase\n{\n    public function execute()\n    {\n        return true;\n    }\n}\n",
            $prefix . 'Sub\\Helper.php' => "<?php\nnamespace App\\Plugins\\" . static::NAME . "\\Sub;\n\nclass Helper\n{\n}\n",
            $prefix . 'resources\\lang\\ja\\messages.php' => "<?php\nreturn ['hello' => 'hello'];\n",
        ];
    }

    protected function upload(string $zipPath): ?string
    {
        session()->forget('errorMess');
        PluginInstaller::uploadPlugin(new UploadedFile($zipPath, basename($zipPath), 'application/zip', null, true));
        System::clearRequestSession();
        $message = session()->pull('errorMess');
        return isset($message) ? strval($message) : null;
    }

    public function testTheZipIsExtractedWithFolders(): void
    {
        $zip = new \ZipArchive();
        $zip->open($this->makeZip($this->pluginEntries()));
        $this->assertTrue(ZipService::hasBackslashEntries($zip));
        $out = $this->dir . '/out';
        $this->assertTrue(ZipService::extractNormalized($zip, $out));
        $zip->close();

        $this->assertFileExists($out . '/config.json');
        $this->assertFileExists($out . '/Sub/Helper.php');
        $this->assertFileExists($out . '/resources/lang/ja/messages.php');
        $this->assertStringContainsString("'hello' => 'hello'", strval(file_get_contents($out . '/resources/lang/ja/messages.php')));
        $this->assertFileDoesNotExist($out . '/resources\\lang\\ja\\messages.php');
    }

    public function testAZipWithSlashesIsExtractedAsBefore(): void
    {
        $zip = new \ZipArchive();
        $zip->open($this->makeZip(['config.json' => '{}', 'Sub/Helper.php' => '<?php']));
        $this->assertFalse(ZipService::hasBackslashEntries($zip));
        $this->assertTrue(ZipService::extractNormalized($zip, $this->dir . '/out'));
        $zip->close();
        $this->assertFileExists($this->dir . '/out/Sub/Helper.php');
    }

    public function testAnUnsafeNameIsNotExtracted(): void
    {
        $zip = new \ZipArchive();
        $zip->open($this->makeZip(['config.json' => '{}', 'Sub\\..\\..\\evil.php' => '<?php']));
        $this->assertNotNull(ZipService::validateZipEntries($zip));
        $this->assertFalse(ZipService::extractNormalized($zip, $this->dir . '/out'));
        $zip->close();
        $this->assertFileDoesNotExist($this->dir . '/evil.php');
    }

    public function testThePluginIsInstalled(): void
    {
        $this->assertNull($this->upload($this->makeZip($this->pluginEntries())));

        $plugin = Plugin::getPluginByUUID(static::UUID);
        $this->assertNotNull($plugin);
        $path = $plugin->getLocalFullPath();
        $this->assertFileExists(path_join($path, 'Sub', 'Helper.php'));
        $this->assertFileExists(path_join($path, 'resources', 'lang', 'ja', 'messages.php'));
    }

    public function testThePluginInAFolderIsInstalled(): void
    {
        $this->assertNull($this->upload($this->makeZip($this->pluginEntries(static::NAME . '\\'))));
        $this->assertNotNull(Plugin::getPluginByUUID(static::UUID));
    }

    public function testTheConfigOfTheZipIsFound(): void
    {
        $config = ReleaseVerifier::configOfZip($this->makeZip($this->pluginEntries(static::NAME . '\\') + [
            static::NAME . '\\templates\\a\\config.json' => '{"template_name": "a"}',
        ]));
        $this->assertSame(static::NAME, $config['plugin_name'] ?? null);
    }

    /**
     * A plugin whose PluginPage.php is broken: the zip is extracted and the
     * file is read, so the message must say the file is broken, not that
     * its namespace is wrong.
     */
    public function testABrokenPhpFileIsReportedAsBroken(): void
    {
        $broken = [
            'binary' => "\x89PNG\r\n\x1a\n\0\0\0\rIHDR\0\0\x01\0" . str_repeat("\xff\xd8\x00\x10", 16),
            'text' => "q8#v!x)\n@@ garbage ]] {{\n",
            'not parsed' => "<?php\nnamespace App\Plugins\\" . static::NAME . ";\n\nclass PluginPage {\n    public function ( {\n",
        ];
        foreach ($broken as $label => $content) {
            $message = $this->upload($this->makeZip($this->pluginEntries() + ['PluginPage.php' => $content], 'broken_' . md5($label)));
            $this->assertSame(exmtrans('plugin.error.file_broken', ['files' => 'PluginPage.php']), $message, $label);
            $this->assertStringNotContainsString(exmtrans('plugin.error.class_wrongnamespace', ['classes' => '']), strval($message), $label);
            $this->assertNull(Plugin::getPluginByUUID(static::UUID), $label);
        }
    }

    public function testAWrongNamespaceIsStillReportedAsBefore(): void
    {
        $message = $this->upload($this->makeZip($this->pluginEntries() + [
            'PluginPage.php' => "<?php\nnamespace App\Plugins\Other;\n\nclass PluginPage\n{\n}\n",
        ]));
        $this->assertSame(exmtrans('plugin.error.class_wrongnamespace', ['classes' => 'PluginPage.php']), $message);
    }

    public function testAnEncodedPhpFileIsNotReportedAsBroken(): void
    {
        // encoded files are skipped before the check, even with bytes that are not text after the loader stub
        $line = str_repeat('QUJDREVGR0g', 7) . "\n";
        $encoded = "<?php if(!extension_loaded('ionCube Loader')){die('loader');} ?>\n" . $line . $line . $line . "\0\x01\x02";
        $this->assertNull($this->upload($this->makeZip($this->pluginEntries() + ['PluginPage.php' => $encoded])));
        $this->assertNotNull(Plugin::getPluginByUUID(static::UUID));
    }
}
