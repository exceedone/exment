<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Plugin\PluginInstaller;
use Exceedone\Exment\Services\PluginDistribution\ReleaseVerifier;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Exceedone\Exment\Tests\TestTrait;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

/**
 * A plugin for a newer Exment. config.json says the version of Exment it needs ("exment_requires",
 * as in the plugin market); the installer used to ignore it. A plugin that asks for a higher version
 * is now refused with a message that says which version it needs, and a plugin type this Exment does
 * not know (a type of a newer Exment) is refused with a message that names the type, instead of
 * "the selected plugin type is invalid".
 */
class PluginExmentRequiresTest extends FeatureTestBase
{
    use TestTrait;
    use DatabaseTransactions;

    public const NAME = 'TestExmentRequires';
    public const UUID = '0d6f2b7e-3a41-4c9d-9e85-6b2c1f4a7d30';

    protected string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        config(['exment.plugin_upload_enabled' => true]);
        Storage::fake(Define::DISKNAME_ADMIN);
        $this->dir = sys_get_temp_dir() . '/exment_requires_' . uniqid();
        File::makeDirectory($this->dir, 0777, true);
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        // the version of this site, as a released Exment has it
        \Exment::resolveVersionUsing(function () {
            return [null, '8.0.0'];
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
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $config what config.json has besides the usual keys
     */
    protected function upload(array $config): ?string
    {
        $path = $this->dir . '/plugin.zip';
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('config.json', strval(json_encode(array_merge([
            'plugin_name' => static::NAME,
            'uuid' => static::UUID,
            'plugin_view_name' => 'Test Exment Requires',
            'description' => 'a plugin to check exment_requires',
            'author' => 'Exceed One',
            'version' => '1.0.0',
            'plugin_type' => 'event',
            'event_triggers' => 'saved',
            'target_tables' => 'custom_value_edit_all',
        ], $config))));
        $zip->addFromString('Plugin.php', "<?php\nnamespace App\Plugins\\" . static::NAME . ";\n\nuse Exceedone\Exment\Services\Plugin\PluginEventBase;\n\nclass Plugin extends PluginEventBase\n{\n    public function execute()\n    {\n        return true;\n    }\n}\n");
        $zip->close();

        session()->forget('errorMess');
        PluginInstaller::uploadPlugin(new UploadedFile($path, basename($path), 'application/zip', null, true));
        System::clearRequestSession();
        $message = session()->pull('errorMess');
        return isset($message) ? strval($message) : null;
    }

    public function testAPluginForAHigherVersionIsRefusedWithTheVersion(): void
    {
        $message = $this->upload(['exment_requires' => '>=8.1.0']);
        $this->assertSame(exmtrans('plugin.error.exment_requires', ['requires' => '>=8.1.0', 'version' => '8.0.0']), $message);
        $this->assertStringContainsString('>=8.1.0', strval($message));
        $this->assertNull(Plugin::getPluginByUUID(static::UUID));
    }

    /**
     * A type of a newer Exment (one 8.0 does not know) and the version it needs: the version is what is said.
     */
    public function testTheVersionIsSaidBeforeAnUnknownType(): void
    {
        $message = $this->upload(['exment_requires' => '>=8.1.0', 'plugin_type' => 'futuretype']);
        $this->assertSame(exmtrans('plugin.error.exment_requires', ['requires' => '>=8.1.0', 'version' => '8.0.0']), $message);
        $this->assertNull(Plugin::getPluginByUUID(static::UUID));
    }

    public function testAnUnknownPluginTypeIsRefusedWithAMessage(): void
    {
        $message = $this->upload(['plugin_type' => 'futuretype']);
        $this->assertNotNull($message);
        $this->assertStringContainsString('futuretype', strval($message));
        $this->assertSame(exmtrans('plugin.error.unknown_type', [
            'types' => 'futuretype',
            'values' => implode(exmtrans('common.separate_word'), array_map('strtolower', \Exceedone\Exment\Enums\PluginType::keys())),
        ]), $message);
        $this->assertNull(Plugin::getPluginByUUID(static::UUID));
    }

    public function testAPluginForThisVersionIsInstalled(): void
    {
        $this->assertNull($this->upload(['exment_requires' => '>=8.0.0']));
        $this->assertNotNull(Plugin::getPluginByUUID(static::UUID));
    }

    /**
     * A development checkout of Exment does not check the version.
     */
    public function testADevelopmentCheckoutDoesNotCheck(): void
    {
        \Exment::resolveVersionUsing(function () {
            return [null, 'dev-develop/8.0.0'];
        });
        $this->assertNull($this->upload(['exment_requires' => '>=8.1.0']));
        $this->assertNotNull(Plugin::getPluginByUUID(static::UUID));
    }

    /**
     * A release candidate installed from its branch, as its release notes say
     * ("exceedone/exment:dev-rc/8.0.0-rc16 as 8.0.0"): the version is the name of the branch,
     * read as its release (8.0.0), so a plugin for a newer Exment is refused there too.
     */
    public function testAReleaseCandidateBranchChecksAsItsRelease(): void
    {
        \Exment::resolveVersionUsing(function () {
            return [null, 'dev-rc/8.0.0-rc16'];
        });
        $message = $this->upload(['exment_requires' => '>=8.1.0']);
        $this->assertSame(exmtrans('plugin.error.exment_requires', ['requires' => '>=8.1.0', 'version' => '8.0.0']), $message);
        $this->assertNull(Plugin::getPluginByUUID(static::UUID));

        $this->assertNull($this->upload(['exment_requires' => '>=8.0.0']));
        $this->assertNotNull(Plugin::getPluginByUUID(static::UUID));
    }

    /**
     * The release of the market and the config.json read the version of this Exment the same way.
     */
    public function testTheMarketRecordIsReadTheSameWay(): void
    {
        $this->assertTrue(ReleaseVerifier::fits(['exment_requires' => '>=8.0.0'], '8.0.0-rc14'));
        $this->assertFalse(ReleaseVerifier::fits(['exment_requires' => '>=8.1.0'], 'v8.0.0'));
        $this->assertTrue(ReleaseVerifier::fits(['exment_requires' => '>=8.1.0'], 'dev-develop/8.0.0'));
        $this->assertSame('8.0.0', ReleaseVerifier::releaseVersion('v8.0.0-rc14'));
        $this->assertNull(ReleaseVerifier::releaseVersion('dev-develop/8.0.0'));
        $this->assertSame('8.0.0', ReleaseVerifier::releaseVersion('dev-rc/8.0.0-rc16'));
        $this->assertFalse(ReleaseVerifier::fits(['exment_requires' => '>=8.1.0'], 'dev-rc/8.0.0-rc16'));
        $this->assertTrue(ReleaseVerifier::fits(['exment_requires' => '>=8.0.0'], 'dev-rc/8.0.0-rc16'));
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: bool}>
     */
    public static function versionProvider(): array
    {
        return [
            'lower' => ['>=8.1.0', '8.0.0', false],
            'with v' => ['>=8.1.0', 'v8.0.0', false],
            'the same' => ['>=8.0.0', '8.0.0', true],
            'higher' => ['>=7.3.0', '8.0.0', true],
            'a release candidate counts as its release' => ['>=8.0.0', '8.0.0-rc14', true],
            'a range' => ['>=7.1 <8.0', '8.0.1', false],
            'a development checkout is not checked' => ['>=8.1.0', 'dev-develop/8.0.0', true],
            'the branch of a release candidate is its release' => ['>=8.1.0', 'dev-rc/8.0.0-rc16', false],
            'the branch of a release candidate fits its release' => ['>=8.0.0', 'dev-rc/8.0.0-rc16', true],
            'another branch named rc is not a release candidate' => ['>=8.1.0', 'dev-rc/next', true],
            'a constraint that cannot be read is not checked' => ['newest please', '8.0.0', true],
            'no constraint' => ['', '8.0.0', true],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('versionProvider')]
    public function testExmentRequiresError(string $requires, string $version, bool $installs): void
    {
        $message = PluginInstaller::exmentRequiresError(['exment_requires' => $requires], $version);
        if ($installs) {
            $this->assertNull($message);
        } else {
            $this->assertNotNull($message);
            $this->assertStringContainsString($requires, strval($message));
        }
    }
}
