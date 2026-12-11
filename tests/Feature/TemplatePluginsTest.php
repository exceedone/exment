<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\TemplateExportTarget;
use Exceedone\Exment\Exceptions\InvalidZipEntryException;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Plugin\PluginInstaller;
use Exceedone\Exment\Services\PluginDistribution\ReleaseVerifier;
use Exceedone\Exment\Services\TemplateImportExport\TemplateExporter;
use Exceedone\Exment\Services\TemplateImportExport\TemplateImporter;
use Exceedone\Exment\Services\TemplateImportExport\TemplatePlugins;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Exceedone\Exment\Tests\TestTrait;
use ExmentAdminCore\Admin\Auth\Database\OperationLog;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

/**
 * The plugins a template carries (TemplatePlugins): off at first; on import a plugin is
 * installed only when a system administrator chose so (signed or not), and plugin uploads
 * are allowed on the site.
 */
class TemplatePluginsTest extends FeatureTestBase
{
    use TestTrait;
    use DatabaseTransactions;

    public const NAME = 'TestTemplateCarried';
    public const UUID = '6b1d2c3e-4f50-4a61-8b72-9c83d4e5f601';
    public const TEMPLATE = 'test_template_carried';

    /** The test key of BundledPluginsTest (test-release-1: trusted only in the tests). */
    public const TEST_KEY_ID = 'test-release-1';
    public const TEST_PUBLIC_KEY = 'XosHheXT+5cF3fcUZ16LVVzeOiwih3D/BvbgxYFDsYM=';
    public const SIGNED_NAME = 'ExmentSignSample';
    public const SIGNED_UUID = '2f3c8d0e-6a51-4b7e-9c2d-5e8f1a0b3c47';

    protected string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        config(['exment.features_locked' => '', 'exment.plugin_upload_enabled' => true]);
        Storage::fake(Define::DISKNAME_ADMIN);
        ReleaseVerifier::resetTestKeys();
        ReleaseVerifier::trustForTests(static::TEST_KEY_ID, static::TEST_PUBLIC_KEY);
        // no bundled releases of the machine
        $this->dir = sys_get_temp_dir() . '/exment_tplplg_' . uniqid();
        File::makeDirectory($this->dir, 0777, true);
        config(['exment.bundled_plugins_path' => $this->dir]);
        $this->turn(false);
        $this->be($this->admin());
    }

    protected function tearDown(): void
    {
        $this->turn(false);
        ReleaseVerifier::resetTestKeys();
        File::deleteDirectory($this->dir);
        foreach ([Define::DISKNAME_PLUGIN_LOCAL, Define::DISKNAME_PLUGIN_SYNC] as $disk) {
            foreach ([static::NAME, static::SIGNED_NAME] as $name) {
                try {
                    Storage::disk($disk)->deleteDirectory($name);
                } catch (\Throwable $e) {
                    // not there
                }
            }
        }
        try {
            (new TemplateImporter())->deleteTemplate(static::TEMPLATE);
        } catch (\Throwable $e) {
            // not there
        }
        parent::tearDown();
    }

    protected function turn(bool $on): void
    {
        Features::save([TemplatePlugins::FEATURE => ['enabled' => $on, 'role_groups' => null]]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
    }

    protected function admin(): LoginUser
    {
        return LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
    }

    /**
     * The files of the test plugin (an event plugin).
     *
     * @param string|array<int, string> $targets its target tables
     * @return array<string, string>
     */
    protected function pluginFiles(string $version, $targets = 'custom_value_edit_all'): array
    {
        return [
            'config.json' => strval(json_encode([
                'plugin_name' => static::NAME,
                'uuid' => static::UUID,
                'plugin_view_name' => 'Test Template Carried',
                'description' => 'carried by a template',
                'author' => 'Exceed One',
                'version' => $version,
                'plugin_type' => 'event',
                'event_triggers' => 'saved',
                'target_tables' => $targets,
            ])),
            'Plugin.php' => "<?php\nnamespace App\\Plugins\\" . static::NAME . ";\n\nuse Exceedone\\Exment\\Services\\Plugin\\PluginEventBase;\n\nclass Plugin extends PluginEventBase\n{\n    public function execute()\n    {\n        return true;\n    }\n}\n",
        ];
    }

    /**
     * Install the test plugin as an uploaded one.
     */
    protected function installByHand(string $version): Plugin
    {
        $zipPath = $this->dir . '/' . static::NAME . '-' . $version . '.zip';
        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        foreach ($this->pluginFiles($version) as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
        session()->forget('errorMess');
        PluginInstaller::uploadPlugin(new UploadedFile($zipPath, basename($zipPath), 'application/zip', null, true));
        $this->assertNull(session()->pull('errorMess'));
        System::clearRequestSession();
        return Plugin::getPluginByUUID(static::UUID) ?? throw new \RuntimeException('not installed');
    }

    /**
     * A template zip carrying the test plugin as files.
     *
     * @param array<string, string> $extra more entries
     * @param string|array<int, string> $targets the target tables of the plugin
     */
    protected function template(string $version = '1.0.0', array $extra = [], bool $withFiles = true, $targets = 'custom_value_edit_all'): string
    {
        $zipPath = $this->dir . '/' . static::TEMPLATE . '-' . uniqid() . '.zip';
        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('config.json', strval(json_encode([
            'template_name' => static::TEMPLATE,
            'template_view_name' => 'Test template carried',
            'description' => '',
            TemplatePlugins::CONFIG_KEY => [['name' => static::NAME, 'version' => $version, 'uuid' => static::UUID, 'signed' => false]],
        ])));
        if ($withFiles) {
            foreach ($this->pluginFiles($version, $targets) as $name => $content) {
                $zip->addFromString(TemplatePlugins::DIR . '/' . static::NAME . '/' . $name, $content);
            }
        }
        foreach ($extra as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
        return $zipPath;
    }

    /**
     * @return array<int, array{name: string, version: string, signed: bool, installed: bool, reason: string|null, detail: string|null}>
     */
    protected function import(string $zipPath, bool $withPlugins): array
    {
        $importer = (new TemplateImporter())->withPlugins($withPlugins);
        $importer->uploadTemplate(new UploadedFile($zipPath, basename($zipPath), 'application/zip', null, true));
        System::clearRequestSession();
        return $importer->pluginResults();
    }

    public function testTheFeatureIsOffAtFirst(): void
    {
        $this->assertTrue(Features::exists(TemplatePlugins::FEATURE));
        $settings = Features::settings();
        unset($settings[TemplatePlugins::FEATURE]);
        \DB::table('systems')->where('system_name', Features::SETTING)->update(['system_value' => json_encode($settings)]);
        System::clearCache();
        Features::reset();
        $this->assertFalse(Features::enabled(TemplatePlugins::FEATURE));
        $this->assertNotContains(TemplateExportTarget::PLUGIN, TemplateExportTarget::exportOptions());

        // its endpoint answers "not found" while it is off
        $this->post(admin_url('template/plugins'), [], ['X-Requested-With' => 'XMLHttpRequest'])->assertStatus(404);
    }

    public function testExportPutsThePluginIntoTheZip(): void
    {
        $plugin = $this->installByHand('1.0.0');

        // off: nothing carried, even when asked
        $config = $this->exportedConfig([TemplateExportTarget::PLUGIN], [], [$plugin->id]);
        $this->assertArrayNotHasKey(TemplatePlugins::CONFIG_KEY, $config[0]);

        $this->turn(true);
        $this->assertContains(TemplateExportTarget::PLUGIN, TemplateExportTarget::exportOptions());
        [$json, $names, $zip] = $this->exportedConfig([TemplateExportTarget::PLUGIN], [], [$plugin->id]);
        $this->assertSame([['name' => static::NAME, 'version' => '1.0.0', 'uuid' => static::UUID, 'signed' => false]], $json[TemplatePlugins::CONFIG_KEY]);
        $this->assertContains('plugins/' . static::NAME . '/config.json', $names);
        $this->assertContains('plugins/' . static::NAME . '/Plugin.php', $names);
        $this->assertStringContainsString('class Plugin extends PluginEventBase', $zip['plugins/' . static::NAME . '/Plugin.php']);
        // the target tables set on this site travel with it
        $this->assertSame(['custom_value_edit_all'], json_decode($zip['plugins/' . static::NAME . '/config.json'], true)['target_tables']);

        // none chosen: the plugins of the tables exported
        [$json] = $this->exportedConfig([TemplateExportTarget::PLUGIN], ['custom_value_edit_all'], []);
        $this->assertContains(static::NAME, array_column($json[TemplatePlugins::CONFIG_KEY] ?? [], 'name'));
        // a table it is not for: not carried
        [$json] = $this->exportedConfig([TemplateExportTarget::PLUGIN], ['no_such_table_of_the_test'], []);
        $this->assertNotContains(static::NAME, array_column($json[TemplatePlugins::CONFIG_KEY] ?? [], 'name'));
    }

    public function testPluginsChosenWithoutTheTargetAreCarried(): void
    {
        $plugin = $this->installByHand('1.0.0');
        $this->turn(true);
        $this->be($this->admin());

        // the plugin chosen in the list, the target "plugins" not checked: carried all the same
        [$json, $names] = $this->exportedConfig([TemplateExportTarget::TABLE], ['custom_value_edit_all'], [$plugin->id]);
        $this->assertSame([['name' => static::NAME, 'version' => '1.0.0', 'uuid' => static::UUID, 'signed' => false]], $json[TemplatePlugins::CONFIG_KEY] ?? null);
        $this->assertContains('plugins/' . static::NAME . '/Plugin.php', $names);

        // nothing chosen and the target not checked: no plugins (the tables' plugins are not added)
        [$json, $names] = $this->exportedConfig([TemplateExportTarget::TABLE], ['custom_value_edit_all'], []);
        $this->assertArrayNotHasKey(TemplatePlugins::CONFIG_KEY, $json);
        $this->assertEmpty(array_filter($names, fn ($name) => str_starts_with($name, 'plugins/')));
        // an empty value of the list (the form sends one) is not a choice
        [$json] = $this->exportedConfig([TemplateExportTarget::TABLE], ['custom_value_edit_all'], ['']);
        $this->assertArrayNotHasKey(TemplatePlugins::CONFIG_KEY, $json);

        // the feature off: nothing carried, even when chosen
        $this->turn(false);
        [$json] = $this->exportedConfig([TemplateExportTarget::TABLE], ['custom_value_edit_all'], [$plugin->id]);
        $this->assertArrayNotHasKey(TemplatePlugins::CONFIG_KEY, $json);
    }

    public function testTheExportFormCarriesPluginsChosenWithoutTheTarget(): void
    {
        $plugin = $this->installByHand('1.0.0');
        $this->turn(true);
        $this->be($this->admin());

        // as the form sends it: the target "plugins" not checked, a plugin chosen in the list
        $response = $this->post(admin_url('template/export'), [
            'template_name' => static::TEMPLATE,
            'template_view_name' => 'Test',
            'export_target' => ['', TemplateExportTarget::TABLE],
            'target_tables' => ['', 'custom_value_edit_all'],
            'target_plugins' => ['', strval($plugin->id)],
        ])->assertOk();
        $download = $response->baseResponse;
        $this->assertInstanceOf(\Symfony\Component\HttpFoundation\BinaryFileResponse::class, $download);
        $path = $download->getFile()->getPathname();
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path) === true);
        $config = json_decode(strval($zip->getFromName('config.json')), true);
        $hasPlugin = $zip->locateName('plugins/' . static::NAME . '/Plugin.php') !== false;
        $zip->close();
        @unlink($path);
        $this->assertSame([static::NAME], array_column($config[TemplatePlugins::CONFIG_KEY] ?? [], 'name'));
        $this->assertTrue($hasPlugin);
    }

    public function testTheExportPageChecksTheTargetWhenAPluginIsChosen(): void
    {
        $this->turn(true);
        \ExmentAdminCore\Admin\Admin::$script = [];
        $controller = app(\Exceedone\Exment\Controllers\TemplateController::class);
        (new \ReflectionMethod($controller, 'exportBoxForm'))->invoke($controller);
        $script = implode("\n", \ExmentAdminCore\Admin\Admin::$script);
        \ExmentAdminCore\Admin\Admin::$script = [];
        $this->assertStringContainsString('select[name="target_plugins[]"]', $script);
        $this->assertStringContainsString('input[name="export_target[]"]', $script);
        $this->assertStringContainsString('"' . TemplateExportTarget::PLUGIN . '"', $script);
        $this->assertStringContainsString("prop('checked', true)", $script);
    }

    /**
     * @param array<int, string> $targets
     * @param array<int, string> $tables
     * @param array<int, int|string> $plugins
     * @return array{0: array<string, mixed>, 1: array<int, string>, 2: array<string, string>}
     */
    protected function exportedConfig(array $targets, array $tables, array $plugins): array
    {
        $response = TemplateExporter::exportTemplate(static::TEMPLATE, 'Test', '', null, [
            'export_target' => $targets,
            'target_tables' => $tables,
            'target_plugins' => $plugins,
        ]);
        $path = $response->getFile()->getPathname();
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path));
        $names = [];
        $contents = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = strval($zip->getNameIndex($i));
            $names[] = $name;
            $contents[$name] = strval($zip->getFromIndex($i));
        }
        $zip->close();
        @unlink($path);
        return [json_decode($contents['config.json'], true), $names, $contents];
    }

    public function testImportWithTheFeatureOff(): void
    {
        $results = $this->import($this->template(), true);
        $this->assertNull(Plugin::getPluginByUUID(static::UUID));
        $this->assertCount(1, $results);
        $this->assertFalse($results[0]['installed']);
        $this->assertSame(TemplatePlugins::REASON_FEATURE_OFF, $results[0]['reason']);
        [, $leftOut] = TemplatePlugins::messages($results);
        $this->assertStringContainsString(static::NAME, $leftOut[0]);
    }

    public function testNotSignedAndNotChosen(): void
    {
        $this->turn(true);
        $results = $this->import($this->template(), false);
        $this->assertNull(Plugin::getPluginByUUID(static::UUID));
        $this->assertSame(TemplatePlugins::REASON_NOT_SIGNED, $results[0]['reason']);
    }

    public function testAnAdministratorChoseToInstallThem(): void
    {
        $this->turn(true);
        $before = OperationLog::query()->where('path', 'template/import/plugins')->count();
        $results = $this->import($this->template(), true);
        $this->assertTrue($results[0]['installed'], strval($results[0]['reason'] . ' ' . $results[0]['detail']));
        $plugin = Plugin::getPluginByUUID(static::UUID);
        $this->assertNotNull($plugin);
        $this->assertSame('1.0.0', strval($plugin->version));
        $this->assertSame(['custom_value_edit_all'], array_values((array)array_get($plugin, 'options.target_tables')));

        // the operation log: who, which plugins
        $log = OperationLog::query()->where('path', 'template/import/plugins')->orderByDesc('id')->first();
        $this->assertSame($before + 1, OperationLog::query()->where('path', 'template/import/plugins')->count());
        $this->assertNotNull($log);
        $this->assertSame(intval(TestDefine::TESTDATA_USER_LOGINID_ADMIN), intval($log->user_id));
        $this->assertStringContainsString(static::NAME, strval($log->input));
    }

    /**
     * A plugin of the template works on a table that is neither on the site nor in the template:
     * told (the import goes on, the plugin is installed).
     */
    public function testATableThePluginNeedsIsMissing(): void
    {
        $this->turn(true);
        $importer = (new TemplateImporter())->withPlugins(true);
        $path = $this->template();
        $importer->uploadTemplate(new UploadedFile($path, basename($path), 'application/zip', null, true));
        System::clearRequestSession();
        $this->assertTrue($importer->pluginResults()[0]['installed']);
        $this->assertSame([], $importer->pluginMissingTables(), 'its table is on the site');

        $path = $this->template('1.0.1', [], true, ['custom_value_edit_all', 'tp_missing_table']);
        $importer->uploadTemplate(new UploadedFile($path, basename($path), 'application/zip', null, true));
        System::clearRequestSession();
        $this->assertTrue($importer->pluginResults()[0]['installed'], 'not stopped');
        $this->assertSame([['name' => static::NAME, 'tables' => ['tp_missing_table']]], $importer->pluginMissingTables());
        $messages = TemplatePlugins::missingTablesMessages($importer->pluginMissingTables());
        $this->assertStringContainsString('tp_missing_table', $messages[0]);
        $this->assertStringContainsString(static::NAME, $messages[0]);

        // the page tells it
        $path = $this->template('1.0.2', [], true, ['tp_missing_table']);
        $this->post(admin_url('template/import'), ['upload_template' => new UploadedFile($path, basename($path), 'application/zip', null, true), 'with_plugins' => ['', '1']])->assertRedirect();
        System::clearRequestSession();
        $this->assertSame('1.0.2', strval(Plugin::getPluginByUUID(static::UUID)->version ?? null));
        $warning = session('warning');
        $this->assertNotNull($warning);
        // the message: [HtmlString] (admin_html_message)
        $text = '';
        $messages = (array) $warning->get('message');
        array_walk_recursive($messages, function ($m) use (&$text) {
            $text .= ' ' . strval($m);
        });
        $this->assertStringContainsString('tp_missing_table', $text);
    }

    /**
     * A plugin left out and a table a plugin needs missing at once: the page tells both
     * (admin_warning() keeps only the last one of a request, so they are flashed as one).
     */
    public function testThePageTellsThePluginLeftOutAndTheMissingTables(): void
    {
        $this->turn(true);
        // not signed and "install the plugins too" not chosen: left out
        $path = $this->template('1.0.0', [], true, ['tp_missing_table']);
        $this->post(admin_url('template/import'), ['upload_template' => new UploadedFile($path, basename($path), 'application/zip', null, true), 'with_plugins' => ['']])->assertRedirect();
        System::clearRequestSession();
        $this->assertNull(Plugin::getPluginByUUID(static::UUID), 'left out');

        $warning = session('warning');
        $this->assertNotNull($warning);
        $text = strval($warning->get('title')[0] ?? '');
        $messages = (array) $warning->get('message');
        array_walk_recursive($messages, function ($m) use (&$text) {
            $text .= ' ' . strval($m);
        });
        // the plugin left out
        $this->assertStringContainsString(esc_html(strval(exmtrans('template.plugins_left_out'))), $text);
        $this->assertStringContainsString(static::NAME, $text);
        // the table it needs
        $this->assertStringContainsString(esc_html(strval(exmtrans('template.plugins_missing_tables'))), $text);
        $this->assertStringContainsString('tp_missing_table', $text);
    }

    public function testThePageWithAndWithoutTheChoice(): void
    {
        $this->turn(true);
        $upload = function () {
            $path = $this->template();
            return new UploadedFile($path, basename($path), 'application/zip', null, true);
        };

        // the list before it is imported
        $preview = $this->post(admin_url('template/plugins'), ['upload_template' => $upload()], ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->json('plugins');
        $this->assertSame(static::NAME, $preview[0]['name'] ?? null);
        $this->assertSame('1.0.0', $preview[0]['version'] ?? null);
        $this->assertFalse($preview[0]['signed'] ?? null);
        $this->assertNull(Plugin::getPluginByUUID(static::UUID), 'the list installs nothing');

        // not checked: [""]
        $this->post(admin_url('template/import'), ['upload_template' => $upload(), 'with_plugins' => ['']])->assertRedirect();
        $this->assertNull(Plugin::getPluginByUUID(static::UUID));

        System::clearRequestSession();
        $this->post(admin_url('template/import'), ['upload_template' => $upload(), 'with_plugins' => ['', '1']])->assertRedirect();
        System::clearRequestSession();
        $this->assertSame('1.0.0', strval(Plugin::getPluginByUUID(static::UUID)->version ?? null));
    }

    public function testANonAdministratorCannotChoose(): void
    {
        $this->turn(true);
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1));
        $results = $this->import($this->template(), true);
        $this->assertNull(Plugin::getPluginByUUID(static::UUID));
        $this->assertSame(TemplatePlugins::REASON_NOT_ADMIN, $results[0]['reason']);
        // nor the list of the page
        $path = $this->template();
        $response = $this->post(admin_url('template/plugins'), ['upload_template' => new UploadedFile($path, basename($path), 'application/zip', null, true)], ['X-Requested-With' => 'XMLHttpRequest']);
        $this->assertStringNotContainsString(static::NAME, strval($response->getContent()));
    }

    public function testAPathTraversalEntryIsRefused(): void
    {
        $this->turn(true);
        $zipPath = $this->template('1.0.0', ['plugins/' . static::NAME . '/../../../evil.php' => '<?php echo 1;']);
        try {
            $this->import($zipPath, true);
            $this->fail('a template with a path traversal entry was imported');
        } catch (InvalidZipEntryException $e) {
            $this->assertNotSame('', $e->getMessage());
        }
        $this->assertNull(Plugin::getPluginByUUID(static::UUID));
        $this->assertNull(TemplatePlugins::preview($zipPath));
    }

    public function testAnOlderVersionDoesNotOverwrite(): void
    {
        $this->turn(true);
        $this->installByHand('1.1.0');

        $results = $this->import($this->template('1.0.0'), true);
        $this->assertSame(TemplatePlugins::REASON_NOT_NEWER, $results[0]['reason']);
        $this->assertSame('1.1.0', $results[0]['detail']);
        $this->assertSame('1.1.0', strval(Plugin::getPluginByUUID(static::UUID)->version ?? null));

        // the same version: nothing to do
        $results = $this->import($this->template('1.1.0'), true);
        $this->assertSame(TemplatePlugins::REASON_NOT_NEWER, $results[0]['reason']);

        // a newer one: updated in place
        $results = $this->import($this->template('1.2.0'), true);
        $this->assertTrue($results[0]['installed']);
        $this->assertSame('1.2.0', strval(Plugin::getPluginByUUID(static::UUID)->version ?? null));
    }

    public function testASignedOfficialPluginNeedsTheChoiceToo(): void
    {
        $this->turn(true);
        [$record, $releaseZip] = $this->makeRelease('1.0.0');
        $zipPath = $this->signedTemplate($record, $releaseZip);

        $preview = TemplatePlugins::preview($zipPath);
        $this->assertTrue($preview[0]['signed'] ?? null);

        // not chosen: not installed, even signed (a template uploaded on another page installs no plugin)
        $results = $this->import($zipPath, false);
        $this->assertFalse($results[0]['installed']);
        $this->assertTrue($results[0]['signed']);
        $this->assertSame(TemplatePlugins::REASON_NOT_CHOSEN, $results[0]['reason']);
        $this->assertNull(Plugin::getPluginByUUID(static::SIGNED_UUID));
        [, $leftOut] = TemplatePlugins::messages($results);
        $this->assertStringContainsString(static::SIGNED_NAME, $leftOut[0]);

        // chosen by a system administrator: installed
        $results = $this->import($zipPath, true);
        $this->assertTrue($results[0]['installed'], strval($results[0]['reason'] . ' ' . $results[0]['detail']));
        $this->assertTrue($results[0]['signed']);
        $this->assertSame('1.0.0', strval(Plugin::getPluginByUUID(static::SIGNED_UUID)->version ?? null));

        // a record that does not match its zip: not signed
        $broken = $this->dir . '/broken-template.zip';
        copy($zipPath, $broken);
        $zip = new \ZipArchive();
        $zip->open($broken);
        $record['version'] = '1.0.1';
        $zip->addFromString('plugins/' . static::SIGNED_NAME . TemplatePlugins::RELEASE_JSON, strval(json_encode($record)));
        $zip->close();
        $this->assertFalse(TemplatePlugins::preview($broken)[0]['signed'] ?? null);
    }

    public function testANonAdministratorCannotInstallASignedOne(): void
    {
        $this->turn(true);
        [$record, $releaseZip] = $this->makeRelease('1.0.0');
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1));
        $results = $this->import($this->signedTemplate($record, $releaseZip), true);
        $this->assertSame(TemplatePlugins::REASON_NOT_ADMIN, $results[0]['reason']);
        $this->assertNull(Plugin::getPluginByUUID(static::SIGNED_UUID));
    }

    /**
     * Plugin uploads turned off on the site (a shared site): no plugin of a template is
     * installed, signed or not, and the import tells it.
     */
    public function testPluginUploadsTurnedOff(): void
    {
        $this->turn(true);
        config(['exment.plugin_upload_enabled' => false]);
        [$record, $releaseZip] = $this->makeRelease('1.0.0');

        $results = $this->import($this->template(), true);
        $this->assertSame(TemplatePlugins::REASON_UPLOAD_DISABLED, $results[0]['reason']);
        $this->assertNull(Plugin::getPluginByUUID(static::UUID));

        $results = $this->import($this->signedTemplate($record, $releaseZip), true);
        $this->assertSame(TemplatePlugins::REASON_UPLOAD_DISABLED, $results[0]['reason']);
        $this->assertNull(Plugin::getPluginByUUID(static::SIGNED_UUID));

        [, $leftOut] = TemplatePlugins::messages($results);
        $this->assertStringContainsString(strval(exmtrans('template.plugin_reasons.upload_disabled')), $leftOut[0]);

        // the page: the import goes on and tells it
        $path = $this->template();
        $this->post(admin_url('template/import'), ['upload_template' => new UploadedFile($path, basename($path), 'application/zip', null, true), 'with_plugins' => ['', '1']])->assertRedirect();
        System::clearRequestSession();
        $this->assertNull(Plugin::getPluginByUUID(static::UUID));
        $this->assertNotNull(session('warning'));
    }

    /**
     * A plugin in the template that is not a plugin: left out (no uuid), or refused by the
     * checks of an uploaded plugin (a plugin type that does not exist).
     */
    public function testAnInvalidPluginIsRejected(): void
    {
        $this->turn(true);
        $files = $this->pluginFiles('1.0.0');

        // no uuid in its config.json
        $config = json_decode($files['config.json'], true);
        unset($config['uuid']);
        $results = $this->import($this->template('1.0.0', [
            TemplatePlugins::DIR . '/' . static::NAME . '/config.json' => strval(json_encode($config)),
            TemplatePlugins::DIR . '/' . static::NAME . '/Plugin.php' => $files['Plugin.php'],
        ], false), true);
        $this->assertFalse($results[0]['installed']);
        $this->assertSame(TemplatePlugins::REASON_INVALID, $results[0]['reason']);
        $this->assertNull(Plugin::getPluginByUUID(static::UUID));

        // a plugin type that does not exist: refused by PluginInstaller::uploadPlugin
        $config = json_decode($files['config.json'], true);
        $config['plugin_type'] = 'no_such_plugin_type';
        $results = $this->import($this->template('1.0.0', [
            TemplatePlugins::DIR . '/' . static::NAME . '/config.json' => strval(json_encode($config)),
            TemplatePlugins::DIR . '/' . static::NAME . '/Plugin.php' => $files['Plugin.php'],
        ], false), true);
        $this->assertFalse($results[0]['installed']);
        $this->assertSame(TemplatePlugins::REASON_ERROR, $results[0]['reason']);
        $this->assertNull(Plugin::getPluginByUUID(static::UUID));
    }

    /**
     * A template zip carrying the signed release of the sample plugin.
     *
     * @param array<string, mixed> $record
     */
    protected function signedTemplate(array $record, string $releaseZip): string
    {
        $zipPath = $this->dir . '/signed-template-' . uniqid() . '.zip';
        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('config.json', strval(json_encode([
            'template_name' => static::TEMPLATE,
            'template_view_name' => 'Signed',
            TemplatePlugins::CONFIG_KEY => [['name' => static::SIGNED_NAME, 'version' => '1.0.0', 'uuid' => static::SIGNED_UUID, 'signed' => true]],
        ])));
        $zip->addFile($releaseZip, 'plugins/' . static::SIGNED_NAME . TemplatePlugins::RELEASE_ZIP);
        $zip->addFromString('plugins/' . static::SIGNED_NAME . TemplatePlugins::RELEASE_JSON, strval(json_encode($record)));
        $zip->close();
        return $zipPath;
    }

    /**
     * A release of the sample plugin, signed with the test key (as BundledPluginsTest).
     *
     * @return array{0: array<string, mixed>, 1: string}
     */
    protected function makeRelease(string $version): array
    {
        $name = static::SIGNED_NAME;
        $zipPath = $this->dir . '/release-' . $version . '.zip';
        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('Plugin.php', "<?php\nnamespace App\\Plugins\\{$name};\n\nuse Exceedone\\Exment\\Services\\Plugin\\PluginPageBase;\n\nclass Plugin extends PluginPageBase\n{\n}\n");
        $zip->addFromString('config.json', strval(json_encode([
            'plugin_name' => $name, 'uuid' => static::SIGNED_UUID, 'plugin_view_name' => 'Exment Sign Sample', 'description' => 'sample',
            'author' => 'Exceed One', 'version' => $version, 'plugin_type' => 'page', 'uri' => 'exment_sign_sample',
        ])));
        $zip->close();
        $record = [
            'format' => ReleaseVerifier::FORMAT,
            'uuid' => static::SIGNED_UUID,
            'name' => $name,
            'version' => $version,
            'exment_requires' => '>=6.2',
            'php_requires' => '>=8.1',
            'sha256' => strval(hash_file('sha256', $zipPath)),
            'size' => intval(filesize($zipPath)),
            'released_at' => '2026-11-21T07:00:00Z',
            'key_id' => static::TEST_KEY_ID,
        ];
        $pair = sodium_crypto_sign_seed_keypair(hash('sha256', 'exment test release key 1 - do not trust', true));
        $record['signature'] = base64_encode(sodium_crypto_sign_detached(ReleaseVerifier::canonical($record), sodium_crypto_sign_secretkey($pair)));
        return [$record, $zipPath];
    }
}
