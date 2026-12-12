<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\MenuType;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\MenuTitle;
use Exceedone\Exment\Services\NameLocales;
use Exceedone\Exment\Services\Plugin\PluginInstaller;
use Exceedone\Exment\Services\Plugin\PluginMenuNames;
use Exceedone\Exment\Services\TemplateImportExport\TemplatePlugins;
use Exceedone\Exment\Services\UserLocale;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

/**
 * The plugins in the language of the user, where #2957 left them in the language of config.json:
 * - the list of the plugins and the plugins to choose on the export of a template (a page where
 *   the names are as stored) show the name of the language (plugin_view_name_<locale>)
 * - the entry an app makes in the menu (「資産のアプリ」) shows the title its language files give
 *   (menu_title), kept in the options of the plugin on the install; the entries whose title is
 *   still the plugin's get name_locale_<locale> on the install and by the migration
 *   2027_03_31_000003, a title the site changed and a name the site gave stay
 */
class PluginMenuNameLocalesTest extends FeatureTestBase
{
    use DatabaseTransactions;

    public const NAME = 'TestMenuNames';
    public const UUID = '6b1f0c52-3a7d-4e8b-9c2f-5d4e3a2b1c0d';

    protected string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        Storage::fake(Define::DISKNAME_ADMIN);
        $this->dir = sys_get_temp_dir() . '/exment_menunames_' . uniqid();
        File::makeDirectory($this->dir, 0777, true);
        NameLocales::reset();
        MenuTitle::reset();
        $this->onPage('');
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
        $user = LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        if ($user && !is_null($user->getSettingValue(UserLocale::SETTING_KEY))) {
            $user->setSettingValue(UserLocale::SETTING_KEY, null);
        }
        UserLocale::clearCache();
        NameLocales::reset();
        MenuTitle::reset();
        \App::setLocale(UserLocale::siteDefault());
        System::clearCache();
        parent::tearDown();
    }

    protected function onPage(string $path): void
    {
        app()->instance('request', Request::create(admin_url($path)));
        NameLocales::reset();
    }

    /**
     * Upload the test plugin: its language files give the title of its entry of the menu.
     */
    protected function install(): Plugin
    {
        $lang = function (array $lines) {
            return "<?php\nreturn " . var_export($lines, true) . ";\n";
        };
        $path = $this->dir . '/plugin.zip';
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('config.json', strval(json_encode([
            'plugin_name' => static::NAME,
            'uuid' => static::UUID,
            'plugin_view_name' => 'メニューのテスト',
            'plugin_view_name_en' => 'Menu test',
            'description' => 'test',
            'author' => 'Exceed One',
            'version' => '1.0.0',
            'plugin_type' => 'event',
            'event_triggers' => 'saved',
            'target_tables' => 'custom_value_edit_all',
            // config.json may give it too
            'menu_title_ko' => '테스트 앱',
        ], JSON_UNESCAPED_UNICODE)));
        $zip->addFromString('Plugin.php', "<?php\nnamespace App\\Plugins\\" . static::NAME . ";\n\nuse Exceedone\\Exment\\Services\\Plugin\\PluginEventBase;\n\nclass Plugin extends PluginEventBase\n{\n    public function execute()\n    {\n        return true;\n    }\n}\n");
        $zip->addFromString('resources/lang/ja/testmenunames.php', $lang(['menu_title' => 'テストのアプリ', 'other' => 'x']));
        $zip->addFromString('resources/lang/en/testmenunames.php', $lang(['menu_title' => 'The test app']));
        // another file of the language: the file named as the plugin comes first
        $zip->addFromString('resources/lang/en/aaa.php', $lang(['menu_title' => 'Not this one']));
        $zip->addFromString('resources/lang/vi/testmenunames.php', $lang(['menu_title' => 'Ứng dụng thử']));
        // a language without the title
        $zip->addFromString('resources/lang/de/testmenunames.php', $lang(['other' => 'x']));
        $zip->close();

        session()->forget('errorMess');
        PluginInstaller::uploadPlugin(new UploadedFile($path, basename($path), 'application/zip', null, true));
        System::clearCache();
        System::clearRequestSession();
        $this->assertNull(session()->pull('errorMess'));
        $plugin = Plugin::getPluginByName(static::NAME);
        $this->assertNotNull($plugin);
        return $plugin;
    }

    /**
     * @param array<string, mixed>|null $options
     */
    protected function menu(Plugin $plugin, string $title, ?array $options = null): int
    {
        return intval(DB::table('admin_menu')->insertGetId([
            'parent_id' => 0, 'order' => 90, 'title' => $title, 'icon' => 'fa-cube', 'uri' => '',
            'menu_type' => MenuType::PLUGIN, 'menu_name' => 'test_menu_names', 'menu_target' => strval($plugin->id),
            'options' => isset($options) ? json_encode($options, JSON_UNESCAPED_UNICODE) : null,
            'created_at' => now(), 'updated_at' => now(),
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    protected function menuOptions(int $id): array
    {
        $options = json_decode(strval(DB::table('admin_menu')->where('id', $id)->value('options')), true);
        return is_array($options) ? $options : [];
    }

    /**
     * @return array<string, mixed>
     */
    protected function pluginOptions(Plugin $plugin): array
    {
        $options = json_decode(strval(DB::table('plugins')->where('id', $plugin->id)->value('options')), true);
        return is_array($options) ? $options : [];
    }

    protected function runMigration(): void
    {
        $migration = require __DIR__ . '/../../database/migrations/2027_03_31_000003_add_plugin_menu_name_locales.php';
        $migration->up();
        System::clearCache();
        System::clearRequestSession();
    }

    public function testTheInstallKeepsTheTitlesOfTheMenu(): void
    {
        $plugin = $this->install();

        $this->assertSame([
            'en' => 'The test app',
            'ja' => 'テストのアプリ',
            'ko' => '테스트 앱',
            'vi' => 'Ứng dụng thử',
        ], PluginMenuNames::of($plugin));
        $this->assertSame('The test app', $this->pluginOptions($plugin)[NameLocales::fieldKey('menu_title', 'en')] ?? null);
    }

    public function testTheUpdateGivesTheEntriesTheirNames(): void
    {
        $plugin = $this->install();
        // the entries the plugin made after the install, in Japanese
        $made = $this->menu($plugin, 'テストのアプリ');
        $renamed = $this->menu($plugin, 'Our app');
        $named = $this->menu($plugin, 'テストのアプリ', [NameLocales::key('en') => 'Mine', 'x' => 1]);

        $this->install();

        $options = $this->menuOptions($made);
        $this->assertSame('The test app', $options[NameLocales::key('en')] ?? null);
        $this->assertSame('Ứng dụng thử', $options[NameLocales::key('vi')] ?? null);
        $this->assertSame('테스트 앱', $options[NameLocales::key('ko')] ?? null);
        $this->assertArrayNotHasKey(NameLocales::key('de'), $options);
        // a title the site changed: nothing
        $this->assertSame([], $this->menuOptions($renamed));
        // a name the site gave stays
        $options = $this->menuOptions($named);
        $this->assertSame('Mine', $options[NameLocales::key('en')]);
        $this->assertSame('Ứng dụng thử', $options[NameLocales::key('vi')] ?? null);
        $this->assertSame(1, $options['x']);
    }

    public function testTheMenuShowsTheTitleOfTheLanguage(): void
    {
        $plugin = $this->install();
        $rows = [
            // an entry the plugin made after the install: no names of its own
            ['id' => 1, 'menu_type' => MenuType::PLUGIN, 'menu_name' => 'test_menu_names', 'menu_target' => strval($plugin->id), 'title' => 'テストのアプリ', 'options' => []],
            ['id' => 2, 'menu_type' => MenuType::PLUGIN, 'menu_name' => 'test_menu_names', 'menu_target' => strval($plugin->id), 'title' => 'Our app', 'options' => []],
            // an entry with a name of its own in a language (ExmentGA gives them)
            ['id' => 3, 'menu_type' => MenuType::PLUGIN, 'menu_name' => 'test_menu_names', 'menu_target' => strval($plugin->id), 'title' => 'テストのアプリ', 'options' => [NameLocales::key('en') => 'Mine']],
            // an entry called as the plugin
            ['id' => 4, 'menu_type' => MenuType::PLUGIN, 'menu_name' => 'test_menu_names', 'menu_target' => strval($plugin->id), 'title' => 'メニューのテスト', 'options' => []],
        ];
        $this->assertSame(['The test app', 'Our app', 'Mine', 'Menu test'], array_column(MenuTitle::localizeRows($rows, 'en'), 'title'));
        $this->assertSame(['Ứng dụng thử', 'Our app', 'Ứng dụng thử', 'メニューのテスト'], array_column(MenuTitle::localizeRows($rows, 'vi'), 'title'));
        $this->assertSame(['テストのアプリ', 'Our app', 'テストのアプリ', 'メニューのテスト'], array_column(MenuTitle::localizeRows($rows, 'ja'), 'title'));
        // a language the plugin has no title in: as stored
        $this->assertSame('テストのアプリ', MenuTitle::localizeRows([$rows[0]], 'de')[0]['title']);
        // the menu settings: as stored
        $this->onPage('auth/menu');
        $this->assertSame(['テストのアプリ', 'Our app', 'テストのアプリ', 'メニューのテスト'], array_column(MenuTitle::localizeRows($rows, 'en'), 'title'));
    }

    public function testTheMigrationGivesTheNamesToWhatWasInstalledBefore(): void
    {
        $plugin = $this->install();
        // as a site installed it before: no titles in the options of the plugin
        $before = array_filter($this->pluginOptions($plugin), function ($key) {
            return !str_starts_with(strval($key), NameLocales::fieldKey('menu_title', ''));
        }, ARRAY_FILTER_USE_KEY);
        DB::table('plugins')->where('id', $plugin->id)->update(['options' => json_encode($before, JSON_UNESCAPED_UNICODE)]);
        System::clearCache();
        $made = $this->menu($plugin, 'テストのアプリ', ['x' => 1]);
        $renamed = $this->menu($plugin, 'Our app');

        $this->runMigration();

        $this->assertSame('Ứng dụng thử', $this->pluginOptions($plugin)[NameLocales::fieldKey('menu_title', 'vi')] ?? null);
        $this->assertSame($before[NameLocales::key('en')] ?? null, $this->pluginOptions($plugin)[NameLocales::key('en')] ?? null, 'the other options stay');
        $options = $this->menuOptions($made);
        $this->assertSame('The test app', $options[NameLocales::key('en')] ?? null);
        $this->assertSame('Ứng dụng thử', $options[NameLocales::key('vi')] ?? null);
        $this->assertSame(1, $options['x']);
        $this->assertSame([], $this->menuOptions($renamed));

        // again: nothing changes
        $plugins = DB::table('plugins')->where('id', $plugin->id)->value('options');
        $menus = DB::table('admin_menu')->whereIn('id', [$made, $renamed])->orderBy('id')->pluck('options')->all();
        $this->runMigration();
        $this->assertSame($plugins, DB::table('plugins')->where('id', $plugin->id)->value('options'));
        $this->assertSame($menus, DB::table('admin_menu')->whereIn('id', [$made, $renamed])->orderBy('id')->pluck('options')->all());

        // a name the site gave later stays
        $options[NameLocales::key('en')] = 'Mine';
        DB::table('admin_menu')->where('id', $made)->update(['options' => json_encode($options, JSON_UNESCAPED_UNICODE)]);
        $this->runMigration();
        $this->assertSame('Mine', $this->menuOptions($made)[NameLocales::key('en')]);
    }

    public function testAPluginMakesItsEntryWithTheTitlesOfTheLanguages(): void
    {
        $plugin = $this->install();
        $names = ['ja' => '新しいアプリ', 'en' => 'New app', 'vi' => 'Ứng dụng mới', 'x y' => 'not a language'];
        DB::table('admin_menu')->where('menu_type', MenuType::PLUGIN)->where('menu_name', 'test_menu_new')->delete();

        $id = PluginMenuNames::ensure($plugin, 'test_menu_new', $names, ['group' => 'hr', 'icon' => 'fa-users']);
        $this->assertNotNull($id);
        $row = DB::table('admin_menu')->where('id', $id)->first();
        $this->assertNotNull($row);
        $this->assertSame(UserLocale::siteDefault() === 'en' ? 'New app' : ($names[UserLocale::siteDefault()] ?? 'New app'), $row->title);
        $this->assertSame(strval($plugin->id), strval($row->menu_target));
        $this->assertSame(\Exceedone\Exment\Model\Menu::groupParentId('hr'), intval($row->parent_id));
        $options = $this->menuOptions($id);
        $this->assertSame('New app', $options[NameLocales::key('en')] ?? null);
        $this->assertSame('Ứng dụng mới', $options[NameLocales::key('vi')] ?? null);
        $this->assertArrayNotHasKey(NameLocales::key('x y'), $options);
        // kept in the plugin too, with the titles of its language files
        $this->assertSame('New app', $this->pluginOptions($plugin)[NameLocales::fieldKey('menu_title', 'en')] ?? null);

        // again: the same entry, nothing written
        $before = DB::table('admin_menu')->where('id', $id)->value('updated_at');
        $this->assertSame($id, PluginMenuNames::ensure($plugin, 'test_menu_new', $names));
        $this->assertSame(1, DB::table('admin_menu')->where('menu_type', MenuType::PLUGIN)->where('menu_name', 'test_menu_new')->count());
        $this->assertSame($before, DB::table('admin_menu')->where('id', $id)->value('updated_at'));

        // an entry the site renamed keeps its title in every language
        DB::table('admin_menu')->where('id', $id)->update(['title' => 'Our app', 'options' => null]);
        PluginMenuNames::ensure($plugin, 'test_menu_new', $names);
        $this->assertSame([], $this->menuOptions($id));
        System::clearCache();
        System::clearRequestSession();
        $row = (array) DB::table('admin_menu')->where('id', $id)->first();
        $row['options'] = [];
        $this->assertSame('Our app', MenuTitle::localizeRows([$row], 'en')[0]['title']);
        $row['title'] = '新しいアプリ';
        $this->assertSame('New app', MenuTitle::localizeRows([$row], 'en')[0]['title']);
    }

    protected function namedPlugin(): Plugin
    {
        $id = DB::table('plugins')->insertGetId([
            'uuid' => (string) \Illuminate\Support\Str::uuid(), 'plugin_name' => 'ListNameTest' . uniqid(),
            'plugin_view_name' => 'テストのプラグイン', 'description' => 'テストの説明', 'plugin_types' => '0', 'active_flg' => 0,
            'version' => '1.0.0', 'created_at' => now(), 'updated_at' => now(),
            'options' => json_encode(PluginInstaller::localeOptions([
                'plugin_view_name' => 'テストのプラグイン',
                'plugin_view_name_en' => 'Test plugin',
            ], ['uri' => 'list_name_test']), JSON_UNESCAPED_UNICODE),
        ]);
        System::clearCache();
        System::clearRequestSession();
        return Plugin::query()->findOrFail($id);
    }

    public function testTheListOfThePluginsShowsTheNameOfTheLanguage(): void
    {
        $plugin = $this->namedPlugin();
        config(['exment.locale' => 'ja']);
        $user = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $user->setSettingValue(UserLocale::SETTING_KEY, 'en');
        UserLocale::clearCache();
        System::clearRequestSession();
        $this->be($user);

        $html = strval($this->get(admin_url('plugin') . '?per_page=100&plugin_name=' . urlencode(strval($plugin->plugin_name)))->assertOk()->getContent());
        NameLocales::reset();
        $this->assertStringContainsString('Test plugin', $html);
        $this->assertStringNotContainsString('テストのプラグイン', $html);
    }

    /**
     * The label of the plugin on the export of a template now (read anew: the language changes).
     *
     * @phpstan-impure
     * @return mixed
     */
    protected function exportLabel(Plugin $plugin)
    {
        return array_get(TemplatePlugins::options(), strval($plugin->id));
    }

    public function testThePluginsToChooseOnTheExportOfATemplateAreInTheLanguage(): void
    {
        $plugin = $this->namedPlugin();
        $this->onPage('template');
        $tail = ' (' . $plugin->plugin_name . ' 1.0.0)';

        \App::setLocale('en');
        // the export page has the names as stored
        $this->assertSame('テストのプラグイン', $plugin->plugin_view_name);
        $this->assertSame('Test plugin' . $tail, $this->exportLabel($plugin));

        \App::setLocale('vi');
        $this->assertSame('テストのプラグイン' . $tail, $this->exportLabel($plugin));

        \App::setLocale('ja');
        $this->assertSame('テストのプラグイン' . $tail, $this->exportLabel($plugin));
    }
}
