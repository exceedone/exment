<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Services\MenuArranger;
use Exceedone\Exment\Services\MenuTitle;
use Exceedone\Exment\Services\SafetyCheck\SafetyCheckInstaller;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestTrait;
use Illuminate\Support\Facades\DB;

/**
 * The order and the names of the menu of the settings (ISS03068): a new site has them from
 * system_template. A site made before keeps its menu (UpgradedSiteKeepsItsMenuTest).
 */
class AdminMenuOrderAndNamesTest extends FeatureTestBase
{
    use TestTrait;
    use DatabaseTransactions;

    protected const LOCALES = ['en', 'ja', 'de', 'es', 'ko', 'vi', 'zh_CN'];

    protected const NEW_TITLES = [
        'safety_check_setting' => '安否確認の設定',
        'meili_setting' => '全文検索の設定',
        'login_setting' => 'ログインの設定',
        'api_setting' => 'API App Settings',
        'version_thinning' => 'ファイルの古い版の間引き',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        MenuTitle::reset();
    }

    protected function groupId(string $name): ?int
    {
        $id = DB::table('admin_menu')->where('menu_type', 'parent_node')->where('menu_name', $name)->value('id');
        return isset($id) ? intval($id) : null;
    }

    /**
     * @return string[]
     */
    protected function children(string $parent): array
    {
        return DB::table('admin_menu')->where('parent_id', $this->groupId($parent))->orderBy('order')->orderBy('id')->pluck('menu_name')->map(function ($name) {
            return strval($name);
        })->all();
    }

    protected function row(string $type, string $name): ?\stdClass
    {
        $row = DB::table('admin_menu')->where('menu_type', $type)->where('menu_name', $name)->orderBy('id')->first();
        return $row instanceof \stdClass ? $row : null;
    }

    public function testANewSiteHasTheOrderAndTheNames(): void
    {
        // the trash at the top, before "Master"; not in a group of the settings
        $trash = $this->row('system', 'trash');
        $this->assertNotNull($trash);
        $this->assertSame(0, intval($trash->parent_id));
        $this->assertSame(MenuArranger::TOP_ORDERS['trash'], intval($trash->order));
        $roots = DB::table('admin_menu')->where('parent_id', 0)->orderBy('order')->orderBy('id')->pluck('menu_name')->map(function ($name) {
            return strval($name);
        })->all();
        $this->assertSame(['home', 'trash', 'master', 'admin_data'], array_values(array_intersect($roots, ['home', 'trash', 'master', 'admin_data'])));
        $this->assertSame(['backup', 'version_thinning', 'storage_usage', 'mail_queue'], $this->children('admin_tools'));
        $this->assertSame(['system', 'feature', 'safety_check_setting', 'tuning', 'maintenance', 'storage_conversion'], array_values(array_intersect($this->children('admin'), ['system', 'feature', 'safety_check_setting', 'tuning', 'maintenance', 'storage_conversion'])));

        // the icons of the system menus
        foreach (['guests' => 'fa-street-view', 'access_reviews' => 'fa-calendar-check-o', 'log_management' => 'fa-list-alt', 'log_alerts' => 'fa-exclamation-triangle', 'maintenance' => 'fa-pause', 'cell_style_preset' => 'fa-eyedropper', 'backup' => 'fa-floppy-o'] as $name => $icon) {
            $this->assertSame($icon, Define::MENU_SYSTEM_DEFINITION[$name]['icon'], $name);
            $row = $this->row('system', $name);
            $this->assertNotNull($row, $name);
            $this->assertSame($icon, $row->icon, $name);
        }
        $this->assertSame('fa-user-circle', $this->row('parent_node', 'admin_user')->icon ?? null);
    }

    public function testNoTwoMenusHaveTheSameIcon(): void
    {
        // a group may have the icon of the page it is named after
        $named = ['admin' => 'system', 'admin_data' => 'custom_table', 'admin_appearance' => 'appearance', 'admin_plugins' => 'plugin', 'request' => 'workflow_task'];
        $icons = [];
        foreach (Define::MENU_SYSTEM_DEFINITION as $name => $define) {
            $icons[$define['icon']][] = $name;
        }
        foreach (Define::MENU_GROUP_DEFINITION as $name => $define) {
            $icons[$define['icon']][] = 'group:' . $name;
        }
        foreach (MenuArranger::ADMIN_GROUPS as $name => [$icon]) {
            $icons[$icon][] = 'group:' . $name;
        }
        // the tables of the install with a menu: the menu shows the icon of the table
        foreach (static::templateTableIcons() as $name => $icon) {
            $icons[$icon][] = 'table:' . $name;
        }
        // the safety check (the page of every day; its settings have another icon)
        $icons[SafetyCheckInstaller::ICON][] = 'custom:safety_check';
        foreach (['document_issuer' => 'table:base_info', 'menu' => 'table:organization', 'safety_check_setting' => 'custom:safety_check'] as $name => $other) {
            $this->assertNotContains($other, $icons[Define::MENU_SYSTEM_DEFINITION[$name]['icon']], $name);
        }
        // with the Lucide icons two names may draw one picture (fa-file-pdf-o, fa-file-text): by the picture
        $images = static::lucideImages();
        $pictures = [];
        foreach ($icons as $icon => $names) {
            $key = $images[$icon] ?? $icon;
            $pictures[$key] = array_merge($pictures[$key] ?? [], $names);
        }
        $this->assertNotSame($images['fa-file-text'], $images[Define::MENU_SYSTEM_DEFINITION['document_layout']['icon']] ?? null, 'document_layout');
        foreach ($pictures as $names) {
            $names = array_values(array_filter($names, function ($name) use ($named, $names) {
                $group = str_starts_with($name, 'group:') ? substr($name, 6) : null;
                if (isset($group) && isset($named[$group]) && in_array($named[$group], $names, true)) {
                    return false;
                }
                return true;
            }));
            // notify: its page only says that the notifications moved (no menu, GitHub #2289)
            $names = array_values(array_diff($names, ['notify']));
            $this->assertLessThanOrEqual(1, count($names), implode(', ', $names));
        }
    }

    /**
     * The Lucide picture of each Font Awesome name icons-lucide.css knows (two names may share one).
     *
     * @return array<string, string> icon => picture (the url of --exm-lu)
     */
    public static function lucideImages(): array
    {
        $css = strval(file_get_contents(exment_package_path('public/vendor/exment/css/icons-lucide.css')));
        preg_match_all('/((?:\.exm-icons-lucide \.fa-[a-z0-9-]+::before[,\s]*)+)\{ --exm-lu: url\("([^"]+)"/', $css, $matches, PREG_SET_ORDER);
        $images = [];
        foreach ($matches as $match) {
            preg_match_all('/\.fa-([a-z0-9-]+)::before/', $match[1], $names);
            foreach ($names[1] as $name) {
                $images['fa-' . $name] = $match[2];
            }
        }
        return $images;
    }

    /**
     * The icons of the tables of system_template that have a menu there.
     *
     * @return array<string, string> table_name => icon
     */
    public static function templateTableIcons(): array
    {
        $json = json_decode(strval(file_get_contents(exment_package_path('system_template/config.json'))), true);
        $tables = [];
        foreach ($json['custom_tables'] ?? [] as $table) {
            $tables[$table['table_name']] = $table['options']['icon'] ?? null;
        }
        $icons = [];
        foreach ($json['admin_menu'] ?? [] as $menu) {
            if (($menu['menu_type'] ?? null) === 'table' && isset($tables[$menu['menu_name']])) {
                $icons[$menu['menu_name']] = strval($tables[$menu['menu_name']]);
            }
        }
        return $icons;
    }

    public function testTheNamesInEveryLanguage(): void
    {
        $base = exment_package_path('system_template');
        foreach (static::LOCALES as $locale) {
            $file = $locale === 'en' ? "$base/config.json" : "$base/lang/$locale/lang.json";
            $json = json_decode(strval(file_get_contents($file)), true);
            $this->assertIsArray($json, $locale);
            $titles = [];
            foreach ($json['admin_menu'] as $menu) {
                $titles[$menu['menu_name']] = $menu['title'] ?? null;
            }
            // the template and the language file give the same name
            foreach (['safety_check_setting', 'meili_setting', 'login_setting', 'api_setting', 'version_thinning'] as $name) {
                $definition = trans('exment::exment.menu.system_definitions.' . $name, [], $locale);
                $this->assertSame($definition, $titles[$name] ?? null, "$locale $name");
            }
            // the menu and Feature management give the same name to the thinning
            $this->assertSame(
                trans('exment::exment.menu.system_definitions.version_thinning', [], $locale),
                trans('exment::exment.feature.features.version_thinning', [], $locale),
                $locale
            );
            $this->assertStringNotContainsString('exment::', strval(trans('exment::exment.safety.menu_title', [], $locale)), $locale);
        }
        foreach (static::NEW_TITLES as $name => $title) {
            $locale = $name === 'api_setting' ? 'en' : 'ja';
            $this->assertSame($title, trans('exment::exment.menu.system_definitions.' . $name, [], $locale), $name);
        }
        $this->assertSame('API アプリの設定', trans('exment::exment.menu.system_definitions.api_setting', [], 'ja'));
        $this->assertSame('通知テンプレート', trans('exment::exment.menu.system_definitions.mail_template', [], 'ja'));
        $this->assertSame('安否確認', trans('exment::exment.safety.menu_title', [], 'ja'));
    }
}
