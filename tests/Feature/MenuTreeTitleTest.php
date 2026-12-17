<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\MenuType;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\MenuTitle;
use Exceedone\Exment\Services\MenuVisibility;
use Exceedone\Exment\Services\NameLocales;
use Exceedone\Exment\Services\UserLocale;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The tree of the menu settings (auth/menu) shows each menu in the language of the user, as the
 * menu of the pages does, with the stored title after it when it is not the same. The form of a
 * menu still shows and edits the stored title (NameLocales::OFF_PATHS).
 */
class MenuTreeTitleTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected const STORED = '資産のアプリ（テスト）';

    protected const TITLES = ['en' => 'Assets app (test)', 'vi' => 'Ứng dụng tài sản (test)', 'zh_CN' => '资产应用（测试）'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        NameLocales::reset();
        MenuTitle::reset();
        MenuVisibility::forgetRows();
    }

    protected function tearDown(): void
    {
        NameLocales::reset();
        \App::setLocale(UserLocale::siteDefault());
        $user = LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        if ($user) {
            $user->setSettingValue(UserLocale::SETTING_KEY, null);
        }
        UserLocale::clearCache();
        System::clearCache();
        MenuVisibility::forgetRows();
        parent::tearDown();
    }

    protected function beUserOf(string $locale): void
    {
        $user = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $user->setSettingValue(UserLocale::SETTING_KEY, $locale);
        UserLocale::clearCache();
        System::clearRequestSession();
        NameLocales::reset();
        MenuVisibility::forgetRows();
        $this->be($user);
    }

    /**
     * A menu with its names in English and Vietnamese, and the page of the system "loginuser"
     * with the Japanese title Exment gives it.
     *
     * @return array{0: int, 1: string} the id of the menu, the stored title of "loginuser"
     */
    protected function makeMenus(): array
    {
        $id = DB::table('admin_menu')->insertGetId([
            'parent_id' => 0, 'order' => 990, 'title' => static::STORED, 'icon' => 'fa-cube', 'uri' => 'https://example.com/assets',
            'menu_type' => MenuType::CUSTOM, 'menu_name' => 'menu_tree_title_test', 'menu_target' => null,
            'options' => json_encode([NameLocales::key('en') => static::TITLES['en'], NameLocales::key('vi') => static::TITLES['vi'], NameLocales::key('zh_CN') => static::TITLES['zh_CN']]),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $loginuser = trans('exment::exment.menu.system_definitions.loginuser', [], 'ja');
        $row = DB::table('admin_menu')->where('menu_type', MenuType::SYSTEM)->where('menu_name', 'loginuser')->first();
        if (isset($row)) {
            DB::table('admin_menu')->where('id', $row->id)->update(['title' => $loginuser]);
        } else {
            DB::table('admin_menu')->insert([
                'parent_id' => 0, 'order' => 991, 'title' => $loginuser, 'icon' => 'fa-user', 'uri' => 'loginuser',
                'menu_type' => MenuType::SYSTEM, 'menu_name' => 'loginuser', 'menu_target' => null,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        MenuVisibility::forgetRows();
        return [intval($id), $loginuser];
    }

    /**
     * The stored title after the shown one: full-width parentheses in Japanese and Chinese, " (...)" in the other languages.
     */
    protected function stored(string $title, bool $fullWidth = false): string
    {
        return $fullWidth
            ? '<small class="text-muted exm-menu-stored-title">（' . e($title) . '）</small>'
            : ' <small class="text-muted exm-menu-stored-title">(' . e($title) . ')</small>';
    }

    public function testTheTreeShowsTheTitleOfTheLanguageOfTheUser(): void
    {
        [, $loginuser] = $this->makeMenus();
        foreach (['en', 'vi'] as $locale) {
            $this->beUserOf($locale);
            $html = (string) $this->get(admin_url('auth/menu'))->assertOk()->getContent();
            $this->assertStringContainsString('<strong>' . e(static::TITLES[$locale]) . '</strong>' . $this->stored(static::STORED), $html, $locale);
            $this->assertStringNotContainsString('（' . e(static::STORED) . '）</small>', $html, "$locale: half-width parentheses");
            $shown = MenuTitle::localize(['menu_type' => MenuType::SYSTEM, 'menu_name' => 'loginuser', 'title' => $loginuser], $locale);
            $this->assertNotSame($loginuser, $shown);
            $this->assertStringContainsString('<strong>' . e($shown) . '</strong>' . $this->stored($loginuser), $html, "$locale: a page of the system");
        }
    }

    public function testTheTreeOfAChineseUserUsesFullWidthParentheses(): void
    {
        $this->makeMenus();
        $this->beUserOf('zh_CN');
        $html = (string) $this->get(admin_url('auth/menu'))->assertOk()->getContent();
        $this->assertStringContainsString('<strong>' . e(static::TITLES['zh_CN']) . '</strong>' . $this->stored(static::STORED, true), $html);
    }

    public function testTheTreeOfAJapaneseUserShowsTheStoredTitleOnly(): void
    {
        [, $loginuser] = $this->makeMenus();
        $this->beUserOf('ja');
        $html = (string) $this->get(admin_url('auth/menu'))->assertOk()->getContent();
        $this->assertStringContainsString('<strong>' . e(static::STORED) . '</strong>', $html);
        $this->assertStringContainsString('<strong>' . e($loginuser) . '</strong>', $html);
        $this->assertStringNotContainsString($this->stored(static::STORED), $html);
        $this->assertStringNotContainsString($this->stored($loginuser), $html);
    }

    /**
     * The form of a menu: the stored title in "title", the names of the languages in their own fields.
     */
    public function testTheFormStillEditsTheStoredTitle(): void
    {
        [$id] = $this->makeMenus();
        $this->beUserOf('en');
        $html = (string) $this->get(admin_url("auth/menu/{$id}/edit"))->assertOk()->getContent();
        $this->assertStringContainsString('value="' . e(static::STORED) . '"', $html);
        $this->assertStringContainsString('name="name_locales[en]"', $html);
        $this->assertStringContainsString('value="' . e(static::TITLES['en']) . '"', $html);
        $this->assertStringNotContainsString('exm-menu-stored-title', $html);
    }

    /**
     * The left menu on a page where the names are as stored (the menu settings) shows the groups
     * in the language of the user, as the other pages do: a site installed in Vietnamese has the
     * group "groupware" stored as "Groupware", with its Vietnamese name in the options.
     */
    public function testTheLeftMenuOnTheMenuSettingsShowsTheGroupInTheLanguage(): void
    {
        $id = \Exceedone\Exment\Model\Menu::groupParentId('groupware');
        $this->assertNotNull($id);
        $this->beUserOf('vi');
        \App::setLocale('vi');

        $titleOn = function (string $path): ?string {
            app()->instance('request', Request::create(admin_url($path)));
            NameLocales::reset();
            MenuTitle::reset();
            MenuVisibility::forgetRows();
            foreach ((new \Exceedone\Exment\Model\Menu())->allNodes() as $node) {
                if (array_get($node, 'menu_type') === MenuType::PARENT_NODE && array_get($node, 'menu_name') === 'groupware') {
                    return strval(array_get($node, 'title'));
                }
            }
            return null;
        };

        // the name the group has in Vietnamese (as the Groupware plugin gives it)
        DB::table('admin_menu')->where('id', $id)->update(['title' => 'Groupware', 'options' => json_encode([NameLocales::key('vi') => 'Nhóm (thử)'])]);
        foreach (['', 'auth/menu', 'auth/menu/' . $id . '/edit', 'table'] as $path) {
            $this->assertSame('Nhóm (thử)', $titleOn($path), "page: $path");
        }

        // no name of its own: the title Exment gave it, in the language of the user
        DB::table('admin_menu')->where('id', $id)->update(['title' => 'Groupware', 'options' => null]);
        foreach (['', 'auth/menu'] as $path) {
            $this->assertSame('Phần mềm nhóm', $titleOn($path), "page: $path");
        }

        // the stored title is not changed
        $this->assertSame('Groupware', DB::table('admin_menu')->where('id', $id)->value('title'));
        // the menus for the export of a template keep it as stored
        app()->instance('request', Request::create(admin_url('auth/menu')));
        NameLocales::reset();
        MenuVisibility::forgetRows();
        $raw = collect((new \Exceedone\Exment\Model\Menu())->withHidden()->allNodes())->first(function ($node) {
            return array_get($node, 'menu_name') === 'groupware' && array_get($node, 'menu_type') === MenuType::PARENT_NODE;
        });
        $this->assertSame('Groupware', array_get($raw, 'title'));
    }

    /**
     * shown() gives the names of the languages on an OFF page, and only inside it; raw() inside
     * it still gives the stored names.
     */
    public function testShownOnAnOffPage(): void
    {
        app()->instance('request', Request::create(admin_url('auth/menu')));
        NameLocales::reset();
        $options = [NameLocales::key('en') => 'Name (en)'];
        $this->assertSame('stored', NameLocales::pick($options, 'stored', 'en'));
        $this->assertSame('Name (en)', NameLocales::shown(function () use ($options) {
            return NameLocales::pick($options, 'stored', 'en');
        }));
        $this->assertSame('stored', NameLocales::shown(function () use ($options) {
            return NameLocales::raw(function () use ($options) {
                return NameLocales::pick($options, 'stored', 'en');
            });
        }));
        $this->assertSame('stored', NameLocales::pick($options, 'stored', 'en'));

        $row = ['menu_type' => MenuType::CUSTOM, 'menu_name' => 'x', 'title' => '私のリンク', 'options' => $options];
        $this->assertSame('Name (en)', MenuTitle::shownTitle($row, 'en'));
        $this->assertSame('私のリンク', MenuTitle::localizeRows([$row], 'en')[0]['title'], 'localizeRows stays as stored on the page');
    }
}
