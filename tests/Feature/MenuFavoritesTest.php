<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\Menu;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\MenuFavorites;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The favorites of the left menu (ISS00357, stage 1): off at first (no star, no box, the URL not
 * there); on, a star put on an item shows it under "Favorites" and taken off removes it; only an
 * item the user sees; at most MAX.
 */
class MenuFavoritesTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        // the views of the package (a site gets them published on its update: exment:update)
        \Illuminate\Support\Facades\View::prependNamespace('admin', exment_package_path('resources/views/vendor/admin'));
        config(['exment.features_locked' => '']);
        $this->turn(false);
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function tearDown(): void
    {
        $this->turn(false);
        parent::tearDown();
    }

    protected function turn(bool $on): void
    {
        Features::save([MenuFavorites::FEATURE => ['enabled' => $on, 'role_groups' => null]]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
    }

    /** @return array<string, string> */
    protected function ajax(): array
    {
        return ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];
    }

    public function testOffAtFirst(): void
    {
        $page = strval($this->get(admin_url())->getContent());
        $this->assertStringNotContainsString('id="exm-menu-favorites"', $page);
        $this->assertStringNotContainsString('id="exm-menu-search"', $page);
        $this->assertStringNotContainsString('id="exm-menu-recent"', $page, 'the items used last come with the favorites');
        $id = array_key_first(MenuFavorites::leaves(\Exment::menu()));
        $this->withHeaders($this->ajax())->post(admin_url('webapi/menu_favorites/toggle'), ['id' => $id])->assertNotFound();
    }

    public function testAStarPutOnAndTakenOff(): void
    {
        $this->turn(true);
        $leaves = MenuFavorites::leaves(\Exment::menu());
        $this->assertNotEmpty($leaves);
        $id = intval(array_key_first($leaves));

        $this->assertTrue(MenuFavorites::on());
        $page = strval($this->get(admin_url())->getContent());
        $this->assertStringContainsString('id="exm-menu-favorites"', $page);
        $this->assertStringContainsString('id="exm-menu-search"', $page);
        // the box of the items used last (drawn in the browser), hidden until it has one
        $this->assertStringContainsString('id="exm-menu-recent" data-max="' . MenuFavorites::RECENT_MAX . '" hidden', $page);
        $this->assertStringContainsString('data-menu-id="' . $id . '"', $page);
        $this->assertStringNotContainsString('data-menu-favorite="' . $id . '"', $page);

        $on = $this->withHeaders($this->ajax())->post(admin_url('webapi/menu_favorites/toggle'), ['id' => $id])->assertOk();
        $this->assertTrue($on->json('favorite'));
        $this->assertSame([$id], $on->json('ids'));
        $this->assertStringContainsString('data-menu-favorite="' . $id . '"', strval($on->json('html')));
        $this->flushHeaders();
        System::clearRequestSession();
        $page = strval($this->get(admin_url())->getContent());
        $this->assertStringContainsString('data-menu-favorite="' . $id . '"', $page);

        $off = $this->withHeaders($this->ajax())->post(admin_url('webapi/menu_favorites/toggle'), ['id' => $id])->assertOk();
        $this->assertFalse($off->json('favorite'));
        $this->assertSame([], $off->json('ids'));
    }

    public function testOnlyAnItemTheUserSeesAndAtMostTen(): void
    {
        $this->turn(true);
        // nothing there
        $this->withHeaders($this->ajax())->post(admin_url('webapi/menu_favorites/toggle'), ['id' => 99999999])->assertStatus(422);

        // a group is not a favorite
        $group = Menu::query()->where('menu_type', 'parent_node')->value('id');
        if (isset($group)) {
            $this->withHeaders($this->ajax())->post(admin_url('webapi/menu_favorites/toggle'), ['id' => $group])->assertStatus(422);
        }

        // a menu of the system settings: not for a user who is not an administrator
        $systemMenu = Menu::query()->where('menu_type', 'system')->where('menu_name', 'system')->value('id');
        $this->flushHeaders();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER2));
        System::clearRequestSession();
        if (isset($systemMenu)) {
            $this->withHeaders($this->ajax())->post(admin_url('webapi/menu_favorites/toggle'), ['id' => $systemMenu])->assertStatus(422);
        }
        $this->flushHeaders();

        // at most MAX
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        System::clearRequestSession();
        $leaves = array_keys(MenuFavorites::leaves(\Exment::menu()));
        $this->assertGreaterThan(MenuFavorites::MAX, count($leaves));
        \Exment::user()->setSettingValue(MenuFavorites::SETTING_KEY, array_slice($leaves, 0, MenuFavorites::MAX));
        $this->withHeaders($this->ajax())->post(admin_url('webapi/menu_favorites/toggle'), ['id' => $leaves[MenuFavorites::MAX]])->assertStatus(422);
        $this->assertCount(MenuFavorites::MAX, MenuFavorites::items());
    }
}
