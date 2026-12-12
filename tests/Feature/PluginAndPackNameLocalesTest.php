<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\MenuType;
use Exceedone\Exment\Model\Menu;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\MenuTitle;
use Exceedone\Exment\Services\NameLocales;
use Exceedone\Exment\Services\Plugin\PluginInstaller;
use Exceedone\Exment\Services\TemplateImportExport\TemplateImporter;
use Exceedone\Exment\Services\TemplateImportExport\TemplateNames;
use Exceedone\Exment\Services\UserLocale;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * The names of the plugins and of the groups of the packs in the language of the user:
 * - a plugin: plugin_view_name_<locale> / description_<locale> of config.json, kept in its
 *   options on the install, shown everywhere its name is (Feature management, the plugins, the
 *   menu, the role groups) and as stored where the names are as stored
 * - a pack: its groups of the menu (「総務」 of the general affairs pack) get the names of the
 *   languages of the pack on the import, and a site that imported it before gets them while the
 *   title is still the pack's
 * - the group "ga" the app ExmentGA asks for is 「人事・総務」 (hr)
 */
class PluginAndPackNameLocalesTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        NameLocales::reset();
        MenuTitle::reset();
        $this->onPage('');
    }

    protected function tearDown(): void
    {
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

    protected function plugin(): Plugin
    {
        $id = DB::table('plugins')->insertGetId([
            'uuid' => (string) \Illuminate\Support\Str::uuid(), 'plugin_name' => 'NameLocalesTest' . uniqid(),
            'plugin_view_name' => 'テストのプラグイン', 'description' => 'テストの説明', 'plugin_types' => '0', 'active_flg' => 0,
            'version' => '1.0.0', 'created_at' => now(), 'updated_at' => now(),
            'options' => json_encode(PluginInstaller::localeOptions([
                'plugin_view_name' => 'テストのプラグイン',
                'plugin_view_name_en' => 'Test plugin',
                'plugin_view_name_vi' => 'Plugin thử',
                'description_en' => 'The test description',
            ], ['uri' => 'name_locales_test']), JSON_UNESCAPED_UNICODE),
        ]);
        System::clearCache();
        System::clearRequestSession();
        return Plugin::query()->findOrFail($id);
    }

    /**
     * The name the plugin answers now (read anew each time: the language of the page changes).
     *
     * @phpstan-impure
     * @return mixed
     */
    protected function nameOf(Plugin $plugin)
    {
        return $plugin->getAttribute('plugin_view_name');
    }

    public function testTheInstallKeepsTheNamesOfTheLanguagesOfConfigJson(): void
    {
        $options = PluginInstaller::localeOptions([
            'plugin_view_name' => 'Exment Plugin GA（総務）',
            'plugin_view_name_en' => 'Exment Plugin GA (General affairs)',
            'plugin_view_name_zh_CN' => 'Exment Plugin GA（总务）',
            'description_vi' => 'Ứng dụng hành chính',
            'export_description' => 'not a language',
            'description_long' => 'not a language',
            'plugin_view_name_de' => '',
        ], ['uri' => 'exment_ga', NameLocales::key('fr') => 'a version before', NameLocales::fieldKey('description', 'fr') => 'before']);

        $this->assertSame('exment_ga', $options['uri']);
        $this->assertSame('Exment Plugin GA (General affairs)', $options[NameLocales::key('en')]);
        $this->assertSame('Exment Plugin GA（总务）', $options[NameLocales::key('zh_CN')]);
        $this->assertSame('Ứng dụng hành chính', $options[NameLocales::fieldKey('description', 'vi')]);
        // what this version no longer gives goes
        $this->assertArrayHasKey(NameLocales::key('fr'), $options);
        $this->assertNull($options[NameLocales::key('fr')]);
        $this->assertNull($options[NameLocales::fieldKey('description', 'fr')]);
        $this->assertArrayNotHasKey(NameLocales::key('de'), $options);
        $this->assertArrayNotHasKey('description_locale_long', $options);
        $this->assertArrayNotHasKey('export_description', $options);
    }

    public function testThePluginShowsItsNameInTheLanguageOfThePage(): void
    {
        $plugin = $this->plugin();

        \App::setLocale('en');
        $this->assertSame('Test plugin', $this->nameOf($plugin));
        $this->assertSame('The test description', $plugin->description);
        $this->assertSame('テストのプラグイン', $plugin->storedViewName());
        $this->assertSame('Test plugin', Plugin::getEloquent($plugin->id)->plugin_view_name);

        \App::setLocale('vi');
        $this->assertSame('Plugin thử', $this->nameOf($plugin));
        // a language config.json does not give: the stored text
        $this->assertSame('テストの説明', $plugin->description);

        \App::setLocale('ja');
        $this->assertSame('テストのプラグイン', $this->nameOf($plugin));

        // where the names are as stored (the API, raw())
        \App::setLocale('en');
        NameLocales::off();
        $this->assertSame('テストのプラグイン', $this->nameOf($plugin));
        NameLocales::reset();
        $this->onPage('api/plugin');
        $this->assertSame('テストのプラグイン', $this->nameOf($plugin));
    }

    public function testTheMenuOfAPluginFollowsTheNameOfThePlugin(): void
    {
        $plugin = $this->plugin();
        $rows = [
            ['id' => 1, 'menu_type' => MenuType::PLUGIN, 'menu_name' => $plugin->plugin_name, 'menu_target' => strval($plugin->id), 'title' => 'テストのプラグイン', 'options' => []],
            ['id' => 2, 'menu_type' => MenuType::PLUGIN, 'menu_name' => $plugin->plugin_name, 'menu_target' => strval($plugin->id), 'title' => 'Renamed by hand', 'options' => []],
        ];
        $this->assertSame(['Test plugin', 'Renamed by hand'], array_column(MenuTitle::localizeRows($rows, 'en'), 'title'));
        $this->assertSame(['テストのプラグイン', 'Renamed by hand'], array_column(MenuTitle::localizeRows($rows, 'ja'), 'title'));
        // the menu settings: as stored
        $this->onPage('auth/menu');
        $this->assertSame(['テストのプラグイン', 'Renamed by hand'], array_column(MenuTitle::localizeRows($rows, 'en'), 'title'));
    }

    /**
     * @return array<string, mixed>
     */
    protected function mergedPack(string $pack, string $locale): array
    {
        \App::setLocale($locale);
        $dir = exment_package_path('templates/' . $pack);
        $json = (new TemplateImporter())->getMergeJson(File::get($dir . '/config.json'), ['basePath' => $dir]);
        $this->assertIsArray($json);
        return $json;
    }

    /**
     * @param array<string, mixed> $json
     * @return array<string, mixed>
     */
    protected function menuOf(array $json, string $type, string $name): array
    {
        $menu = TemplateImporter::sameMenu($json, ['menu_type' => $type, 'menu_name' => $name]);
        $this->assertIsArray($menu, $name);
        return $menu;
    }

    public function testAPackGivesItsGroupsTheNamesOfItsLanguages(): void
    {
        // in Japanese, the language of config.json of the pack
        $json = $this->mergedPack('general_pack', 'ja');
        $general = $this->menuOf($json, MenuType::PARENT_NODE, 'general');
        $this->assertSame('総務', $general['title']);
        $this->assertSame('General affairs', array_get($general, 'options.' . NameLocales::key('en')));
        $this->assertSame('Hành chính', array_get($general, 'options.' . NameLocales::key('vi')));
        $this->assertArrayNotHasKey(NameLocales::key('ja'), (array) array_get($general, 'options'), 'the language of the import is the title itself');
        // what the pack had already stays (who sees the group)
        $this->assertSame(['general_admin_group', 'general_member_group'], array_get($general, 'options.visible_role_group_names'));
        // a menu of a table follows its table
        $this->assertArrayNotHasKey(NameLocales::key('en'), (array) array_get($this->menuOf($json, MenuType::TABLE, 'general_resource'), 'options'));

        // in English: config.json (Japanese, no "locale") is the Japanese, lang/en the English
        $json = $this->mergedPack('general_pack', 'en');
        $general = $this->menuOf($json, MenuType::PARENT_NODE, 'general');
        $this->assertSame('General affairs', $general['title']);
        $this->assertSame('総務', array_get($general, 'options.' . NameLocales::key('ja')));
        $this->assertArrayNotHasKey(NameLocales::key('en'), (array) array_get($general, 'options'));
        $table = collect((array) $json['custom_tables'])->firstWhere('table_name', 'general_resource');
        $this->assertIsArray($table);
        $this->assertNotSame('', strval(array_get($table, 'options.' . NameLocales::key('ja'))));

        // the contract pack the same
        $contract = $this->menuOf($this->mergedPack('contract_pack', 'ja'), MenuType::PARENT_NODE, 'legal_contract_menu');
        $this->assertSame('Contracts', array_get($contract, 'options.' . NameLocales::key('en')));

        // a group MenuTitle answers (the language files: "sales") is left to it
        $sales = $this->menuOf($this->mergedPack('sales_pack', 'ja'), MenuType::PARENT_NODE, 'sales');
        $this->assertArrayNotHasKey(NameLocales::key('en'), (array) array_get($sales, 'options'));
    }

    public function testThePackLanguageOfConfigJson(): void
    {
        $this->assertSame('ja', TemplateImporter::configLocale([], exment_package_path('templates/general_pack')));
        $this->assertSame('ja', TemplateImporter::configLocale(['locale' => 'ja'], exment_package_path('templates/sales_pack')));
        $this->assertSame('en', TemplateImporter::configLocale([], exment_package_path('templates/project_management')));
        $this->assertSame('en', TemplateImporter::configLocale([], exment_package_path('system_template')));
    }

    protected function groupRow(string $name, string $title): int
    {
        DB::table('admin_menu')->where('menu_type', MenuType::PARENT_NODE)->where('menu_name', $name)->delete();
        return intval(DB::table('admin_menu')->insertGetId([
            'parent_id' => 0, 'order' => 80, 'title' => $title, 'icon' => 'fa-folder', 'uri' => null,
            'menu_type' => MenuType::PARENT_NODE, 'menu_name' => $name, 'menu_target' => null,
            'options' => json_encode(['visible_role_group_names' => ['x']]), 'created_at' => now(), 'updated_at' => now(),
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    protected function optionsOf(int $id): array
    {
        $options = json_decode(strval(DB::table('admin_menu')->where('id', $id)->value('options')), true);
        return is_array($options) ? $options : [];
    }

    public function testASiteThatImportedThePackBeforeGetsTheNamesWhileTheTitleIsThePacks(): void
    {
        $general = $this->groupRow('general', '総務');
        $contract = $this->groupRow('legal_contract_menu', 'Our contracts');

        $migration = require __DIR__ . '/../../database/migrations/2027_03_31_000002_add_pack_menu_name_locales.php';
        $migration->up();

        $options = $this->optionsOf($general);
        $this->assertSame('General affairs', $options[NameLocales::key('en')] ?? null);
        $this->assertSame('Hành chính', $options[NameLocales::key('vi')] ?? null);
        $this->assertSame(['x'], $options['visible_role_group_names']);
        $this->assertArrayNotHasKey(NameLocales::key('ja'), $options);
        // a title the site changed stays as it is
        $this->assertSame(['visible_role_group_names' => ['x']], $this->optionsOf($contract));

        // the menu shows it in the language of the user
        $row = (array) DB::table('admin_menu')->where('id', $general)->first();
        $row['options'] = $this->optionsOf($general);
        $this->assertSame('Hành chính', MenuTitle::localizeRows([$row], 'vi')[0]['title']);

        // again: nothing more; a name the site gave in a language stays
        $options[NameLocales::key('en')] = 'GA';
        DB::table('admin_menu')->where('id', $general)->update(['options' => json_encode($options, JSON_UNESCAPED_UNICODE)]);
        $this->assertSame(0, TemplateNames::applyMenus(exment_package_path('templates/general_pack')));
        $this->assertSame('GA', $this->optionsOf($general)[NameLocales::key('en')]);
    }

    public function testTheGroupGaIsTheGroupHr(): void
    {
        $hr = Menu::groupParentId('hr');
        $this->assertNotNull($hr);
        $this->assertSame($hr, Menu::groupParentId('ga'));
        $this->assertFalse(DB::table('admin_menu')->where('menu_type', MenuType::PARENT_NODE)->where('menu_name', 'ga')->exists());
        $this->assertNull(Menu::groupParentId('no_such_group'));
    }
}
