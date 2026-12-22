<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\MenuTitle;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestTrait;
use Illuminate\Support\Facades\DB;

/**
 * The arrangement of the menu of 8.0.0 is for new sites. A site updated to 8.0.0 keeps every row of
 * its menu as it is: the names, the icons, the order and the places, whether Exment or an
 * administrator gave them; a menu removed does not come back. Only the menus of the pages that are
 * new in 8.0.0 are added, at the end of "Settings: System".
 */
class UpgradedSiteKeepsItsMenuTest extends FeatureTestBase
{
    use TestTrait;
    use DatabaseTransactions;

    /** The migrations of 8.0.0 about the menu (a site of 7.3 runs them with its update), in their order. */
    protected const MIGRATIONS = [
        '2026_12_04_000000_add_storage_conversion_menu_under_admin',
        '2027_03_01_000002_add_automations_menu_under_admin',
        '2027_03_26_000001_add_storage_usage_menu_under_admin',
        '2027_03_27_000001_add_menus_of_admin_pages_without_one',
        '2027_03_29_000001_admin_menu_order_and_names',
        '2027_03_30_000001_admin_menu_distinct_icons',
        '2027_03_31_000001_admin_menu_icons_guest_and_logs',
        '2027_03_31_000002_add_pack_menu_name_locales',
        '2027_03_31_000003_add_plugin_menu_name_locales',
    ];

    /** The pages that are new in 8.0.0. */
    protected const ADDED = ['storage_conversion', 'automations', 'storage_usage'];

    /** The pages 7.3 had without a menu while their feature is off. */
    protected const NOT_ADDED = ['log_alerts', 'log_integrity', 'country_filter', 'document_layout', 'document_issuer'];

    /** The menu of a site installed with 7.3.20 (ja): id, parent_id, order, menu_type, menu_name, title, icon. */
    protected const MENU_7320 = [
        [1, 0, 1, 'system', 'home', 'ダッシュボード', 'fa-home'],
        [2, 0, 2, 'parent_node', 'groupware', 'グループウェア', 'fa-comments'],
        [3, 0, 90, 'parent_node', 'master', 'マスタ', 'fa-database'],
        [4, 0, 91, 'parent_node', 'admin_data', '設定：データと画面', 'fa-th-large'],
        [5, 0, 92, 'parent_node', 'admin_user', '設定：ユーザーと権限', 'fa-user-circle'],
        [6, 0, 93, 'parent_node', 'admin', '設定：システム', 'fa-cogs'],
        [7, 2, 1, 'system', 'file_server', 'ファイル共有', 'fa-folder-open'],
        [8, 3, 1, 'table', 'base_info', '基本情報', 'fa-building'],
        [9, 3, 2, 'table', 'organization', '組織', 'fa-sitemap'],
        [10, 3, 3, 'table', 'user', 'ユーザー', 'fa-user'],
        [11, 3, 4, 'table', 'information', 'お知らせ', 'fa-exclamation'],
        [12, 4, 1, 'system', 'custom_table', 'カスタムテーブル', 'fa-table'],
        [13, 4, 2, 'system', 'studio', 'スタジオ', 'fa-th-large'],
        [14, 4, 3, 'system', 'menu', 'メニュー', 'fa-bars'],
        [15, 4, 4, 'system', 'workflow', 'ワークフロー', 'fa-share-alt'],
        [16, 4, 5, 'table', 'mail_template', '通知テンプレート', 'fa-bell-o'],
        [17, 4, 7, 'system', 'cell_style_preset', '表示プリセット', 'fa-eyedropper'],
        [18, 4, 8, 'system', 'template', 'テンプレート', 'fa-clone'],
        [19, 4, 9, 'system', 'trash', 'ゴミ箱', 'fa-trash'],
        [20, 5, 1, 'system', 'loginuser', 'ログインユーザー', 'fa-user-plus'],
        [21, 5, 2, 'system', 'role_group', '役割グループ', 'fa-user-secret'],
        [22, 5, 3, 'system', 'login_setting', 'ログイン設定', 'fa-sign-in'],
        [23, 5, 4, 'system', 'api_setting', 'APIアプリ設定', 'fa-code-fork'],
        [24, 5, 5, 'system', 'operation_log', '操作ログ', 'fa-file-text'],
        [25, 6, 1, 'system', 'system', 'システム設定', 'fa-cogs'],
        [26, 6, 2, 'system', 'safety_check_setting', '安否確認設定', 'fa-sliders'],
        [27, 6, 3, 'system', 'meili_setting', '全文検索設定', 'fa-search'],
        [28, 6, 4, 'system', 'feature', '機能の管理', 'fa-toggle-on'],
        [29, 6, 5, 'system', 'plugin', 'プラグイン', 'fa-plug'],
        [30, 6, 6, 'system', 'backup', 'バックアップ', 'fa-floppy-o'],
        [31, 6, 6, 'system', 'version_thinning', 'バージョンの間引き', 'fa-scissors'],
        [32, 6, 7, 'system', 'tuning', 'チューニング', 'fa-tachometer'],
        [33, 6, 8, 'system', 'security_check', 'セキュリティチェック', 'fa-shield'],
        [34, 6, 9, 'system', 'scheduled_jobs', 'スケジュール処理', 'fa-clock-o'],
        [35, 6, 10, 'system', 'sync', 'データ同期', 'fa-refresh'],
        [36, 6, 10, 'system', 'guests', 'ゲスト', 'fa-id-card-o'],
        [37, 6, 10, 'system', 'account_inactivity', '使っていないアカウント', 'fa-user-times'],
        [38, 6, 10, 'system', 'access_reviews', '権限の見直し', 'fa-check-square-o'],
        [39, 6, 11, 'system', 'log_management', 'ログの管理', 'fa-archive'],
        [40, 6, 12, 'system', 'mail_queue', 'メールの再送とキュー', 'fa-envelope'],
        [41, 6, 13, 'system', 'insights', 'インサイト', 'fa-line-chart'],
        [42, 6, 14, 'system', 'maintenance', 'メンテナンスモード', 'fa-wrench'],
        [43, 6, 15, 'system', 'appearance', '外観', 'fa-paint-brush'],
        [44, 6, 16, 'custom', 'safety_check', '安否確認管理', 'fa-heartbeat'],
    ];

    /** The same site after the update to a release candidate of 8.0.0 that rearranged it (rc22). */
    protected const MENU_RC = [
        [1, 0, 1, 'system', 'home', 'ダッシュボード', 'fa-home'],
        [2, 0, 2, 'parent_node', 'groupware', 'グループウェア', 'fa-comments'],
        [3, 0, 90, 'parent_node', 'master', 'マスタ', 'fa-database'],
        [4, 0, 91, 'parent_node', 'admin_data', '設定：データと画面', 'fa-th-large'],
        [5, 0, 92, 'parent_node', 'admin_user', '設定：ユーザーと権限', 'fa-user-circle'],
        [6, 0, 93, 'parent_node', 'admin', '設定：システム', 'fa-cogs'],
        [7, 2, 1, 'system', 'file_server', 'ファイル共有', 'fa-folder-open'],
        [8, 3, 1, 'table', 'base_info', '基本情報', 'fa-building'],
        [9, 3, 2, 'table', 'organization', '組織', 'fa-sitemap'],
        [10, 3, 3, 'table', 'user', 'ユーザー', 'fa-user'],
        [11, 3, 4, 'table', 'information', 'お知らせ', 'fa-exclamation'],
        [12, 4, 1, 'system', 'custom_table', 'カスタムテーブル', 'fa-table'],
        [13, 4, 2, 'system', 'studio', 'スタジオ', 'fa-th-large'],
        [14, 4, 3, 'system', 'menu', 'メニュー', 'fa-bars'],
        [15, 4, 4, 'system', 'workflow', 'ワークフロー', 'fa-share-alt'],
        [16, 4, 5, 'table', 'mail_template', '通知テンプレート', 'fa-bell-o'],
        [17, 4, 7, 'system', 'cell_style_preset', '表示プリセット', 'fa-eyedropper'],
        [18, 4, 8, 'system', 'template', 'テンプレート', 'fa-clone'],
        [19, 0, 89, 'system', 'trash', 'ゴミ箱', 'fa-trash'],
        [20, 5, 1, 'system', 'loginuser', 'ログインユーザー', 'fa-user-plus'],
        [21, 5, 2, 'system', 'role_group', '役割グループ', 'fa-user-secret'],
        [22, 5, 3, 'system', 'login_setting', 'ログインの設定', 'fa-sign-in'],
        [23, 5, 4, 'system', 'api_setting', 'API アプリの設定', 'fa-code-fork'],
        [24, 5, 5, 'system', 'operation_log', '操作ログ', 'fa-file-text'],
        [25, 6, 1, 'system', 'system', 'システム設定', 'fa-cogs'],
        [26, 6, 6, 'system', 'safety_check_setting', '安否確認の設定', 'fa-sliders'],
        [27, 6, 7, 'system', 'meili_setting', '全文検索の設定', 'fa-search'],
        [28, 6, 2, 'system', 'feature', '機能の管理', 'fa-toggle-on'],
        [29, 6, 3, 'system', 'plugin', 'プラグイン', 'fa-plug'],
        [30, 6, 5, 'system', 'backup', 'バックアップ', 'fa-floppy-o'],
        [31, 6, 12, 'system', 'version_thinning', 'ファイルの古い版の間引き', 'fa-scissors'],
        [32, 6, 8, 'system', 'tuning', 'チューニング', 'fa-tachometer'],
        [33, 6, 21, 'system', 'security_check', 'セキュリティチェック', 'fa-shield'],
        [34, 6, 10, 'system', 'scheduled_jobs', 'スケジュール処理', 'fa-clock-o'],
        [35, 6, 14, 'system', 'sync', 'データ同期', 'fa-refresh'],
        [36, 6, 16, 'system', 'guests', 'ゲスト', 'fa-street-view'],
        [37, 6, 17, 'system', 'account_inactivity', '使っていないアカウント', 'fa-user-times'],
        [38, 6, 18, 'system', 'access_reviews', '権限の見直し', 'fa-calendar-check-o'],
        [39, 6, 19, 'system', 'log_management', 'ログの管理', 'fa-list-alt'],
        [40, 6, 11, 'system', 'mail_queue', 'メールの再送とキュー', 'fa-envelope'],
        [41, 6, 20, 'system', 'insights', 'インサイト', 'fa-line-chart'],
        [42, 6, 9, 'system', 'maintenance', 'メンテナンスモード', 'fa-pause'],
        [43, 6, 4, 'system', 'appearance', '外観', 'fa-paint-brush'],
        [44, 0, 51, 'custom', 'safety_check', '安否確認', 'fa-heartbeat'],
        [45, 6, 22, 'system', 'storage_conversion', 'テーブル保存方式の変換', 'fa-exchange'],
        [46, 6, 15, 'system', 'automations', '業務の自動化', 'fa-magic'],
        [47, 6, 13, 'system', 'storage_usage', 'ストレージの使用量', 'fa-hdd-o'],
        [48, 6, 23, 'system', 'log_alerts', 'ログの警告', 'fa-exclamation-triangle'],
        [49, 6, 24, 'system', 'log_integrity', 'ログの改ざんの検知', 'fa-lock'],
        [50, 5, 6, 'system', 'country_filter', '国別のアクセス制限', 'fa-globe'],
        [51, 4, 10, 'system', 'document_layout', '帳票のレイアウト', 'fa-columns'],
        [52, 4, 11, 'system', 'document_issuer', '発行元の設定', 'fa-address-card'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        MenuTitle::reset();
    }

    protected function tearDown(): void
    {
        MenuTitle::reset();
        parent::tearDown();
    }

    /**
     * @param array<int, array{0: int, 1: int, 2: int, 3: string, 4: string, 5: string, 6: string}> $menu
     */
    protected function makeMenu(array $menu): void
    {
        DB::table('admin_menu')->delete();
        foreach ($menu as [$id, $parent, $order, $type, $name, $title, $icon]) {
            DB::table('admin_menu')->insert([
                'id' => $id, 'parent_id' => $parent, 'order' => $order, 'title' => $title, 'icon' => $icon, 'uri' => $name === '' ? null : $name,
                'menu_type' => $type, 'menu_name' => $name, 'menu_target' => $name, 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00',
            ]);
        }
    }

    protected function migrate(string $direction = 'up'): void
    {
        foreach ($direction === 'up' ? static::MIGRATIONS : array_reverse(static::MIGRATIONS) as $file) {
            $migration = require exment_package_path('database/migrations/' . $file . '.php');
            $migration->{$direction}();
        }
    }

    /**
     * @return array<int, array<string, mixed>> id => the whole row
     */
    protected function snapshot(): array
    {
        $rows = [];
        foreach (DB::table('admin_menu')->orderBy('id')->get() as $row) {
            $rows[intval($row->id)] = (array) $row;
        }
        return $rows;
    }

    protected function idOf(string $name): int
    {
        return intval(DB::table('admin_menu')->where('menu_name', $name)->value('id'));
    }

    /**
     * The update: every row there before is the same (all its columns), and only $added are new, at the end of their group.
     *
     * @param string[] $added
     */
    protected function assertTheUpdateKeepsTheMenu(array $added): void
    {
        $before = $this->snapshot();
        $this->migrate();
        $after = $this->snapshot();
        $this->assertEquals($before, array_intersect_key($after, $before));
        $new = array_values(array_diff_key($after, $before));
        $this->assertSame($added, array_column($new, 'menu_name'));
        $admin = $this->idOf('admin');
        foreach ($new as $row) {
            $this->assertSame($admin, intval($row['parent_id']), $row['menu_name']);
            foreach ($before as $other) {
                if (intval($other['parent_id']) === $admin) {
                    $this->assertGreaterThan(intval($other['order']), intval($row['order']), $row['menu_name']);
                }
            }
        }
        // again: nothing more
        $this->migrate();
        $this->assertEquals($after, $this->snapshot());
    }

    public function testASiteOf73KeepsItsMenu(): void
    {
        $this->makeMenu(static::MENU_7320);
        $this->assertTheUpdateKeepsTheMenu(static::ADDED);
    }

    public function testWhatTheAdministratorChangedStays(): void
    {
        $this->makeMenu(static::MENU_7320);
        $menu = DB::table('admin_menu');
        // renamed, with the icon of Exment; another icon, with the name of Exment
        (clone $menu)->where('menu_name', 'login_setting')->update(['title' => '入口の設定']);
        (clone $menu)->where('menu_name', 'guests')->update(['title' => '社外の人']);
        (clone $menu)->where('menu_name', 'maintenance')->update(['icon' => 'fa-life-ring']);
        // renamed and left in its place
        (clone $menu)->where('menu_name', 'trash')->update(['title' => 'ごみばこ']);
        // moved to another group
        (clone $menu)->where('menu_name', 'sync')->update(['parent_id' => $this->idOf('master'), 'order' => 9]);
        // a page of another group among the ones of "Settings: System"
        (clone $menu)->where('parent_id', $this->idOf('admin'))->where('order', '>', 1)->increment('order');
        (clone $menu)->where('menu_name', 'loginuser')->update(['parent_id' => $this->idOf('admin'), 'order' => 2]);
        // removed
        (clone $menu)->whereIn('menu_name', ['insights', 'security_check'])->delete();
        // a group and pages of their own
        $group = (clone $menu)->insertGetId(['parent_id' => 0, 'order' => 50, 'title' => '自社', 'icon' => 'fa-star', 'uri' => null, 'menu_type' => 'parent_node', 'menu_name' => 'our_group']);
        (clone $menu)->insert(['parent_id' => $group, 'order' => 1, 'title' => '社内サイト', 'icon' => 'fa-link', 'uri' => 'https://example.com', 'menu_type' => 'custom', 'menu_name' => 'intra']);

        $this->assertTheUpdateKeepsTheMenu(static::ADDED);
    }

    /**
     * "Login user" among the settings, everything else as Exment left it: an earlier build of
     * 8.0.0 did not see that as an order of the administrator and put it at the end.
     */
    public function testAPageOfAnotherGroupInAdminSettingStays(): void
    {
        $this->makeMenu(static::MENU_7320);
        $admin = $this->idOf('admin');
        DB::table('admin_menu')->where('parent_id', $admin)->where('order', '>', 1)->increment('order');
        DB::table('admin_menu')->where('menu_name', 'loginuser')->update(['parent_id' => $admin, 'order' => 2]);
        $this->assertTheUpdateKeepsTheMenu(static::ADDED);
    }

    /**
     * A site of 7.1 before the groups: everything in "Admin Setting", the trash where the administrator put it.
     */
    public function testASiteWithoutTheGroupsKeepsItsMenu(): void
    {
        $this->makeMenu(static::MENU_7320);
        $admin = $this->idOf('admin');
        $groups = [$this->idOf('admin_data'), $this->idOf('admin_user')];
        DB::table('admin_menu')->whereIn('parent_id', $groups)->update(['parent_id' => $admin]);
        DB::table('admin_menu')->whereIn('id', $groups)->delete();
        DB::table('admin_menu')->where('menu_name', 'trash')->update(['order' => 0]);
        $this->assertTheUpdateKeepsTheMenu(static::ADDED);
    }

    /**
     * The group renamed and put in another one: the new menus go into it, where it is.
     */
    public function testAdminSettingRenamedAndMoved(): void
    {
        $this->makeMenu(static::MENU_7320);
        DB::table('admin_menu')->where('menu_name', 'admin')->update(['title' => '情シス用', 'parent_id' => $this->idOf('master'), 'order' => 30]);
        $this->assertTheUpdateKeepsTheMenu(static::ADDED);
        $this->assertSame($this->idOf('master'), intval(DB::table('admin_menu')->where('menu_name', 'admin')->value('parent_id')));
    }

    /**
     * The group removed: no menu is added (turning a feature on makes its menu, next to the home).
     */
    public function testASiteWithoutAdminSettingGetsNothing(): void
    {
        $this->makeMenu(static::MENU_7320);
        DB::table('admin_menu')->where('menu_name', 'admin')->update(['menu_name' => 'ours']);
        $before = $this->snapshot();
        $this->migrate();
        $this->assertEquals($before, $this->snapshot());
    }

    /**
     * A site that used the alerts of the logs in 7.3 keeps its row, where it is; one that turned a
     * feature on and has no menu of it does not get one.
     */
    public function testTheMenusOfTheFeaturesOf73(): void
    {
        $this->makeMenu(static::MENU_7320);
        $on = ['enabled' => true, 'role_groups' => null, 'menu' => true];
        Features::save(['log_alerts' => $on, 'log_integrity' => $on]);
        DB::table('admin_menu')->insert(['parent_id' => $this->idOf('admin_user'), 'order' => 2, 'title' => 'ログの見張り', 'icon' => 'fa-bell', 'uri' => 'log_alerts', 'menu_type' => 'system', 'menu_name' => 'log_alerts', 'menu_target' => 'log_alerts']);
        $this->assertTheUpdateKeepsTheMenu(static::ADDED);
        $this->assertSame(1, DB::table('admin_menu')->whereIn('menu_name', static::NOT_ADDED)->count());
    }

    /**
     * The menus added are not shown while their feature is off (as it is on a site updated, but
     * the storage conversion, which the update turns on where the database can use it).
     */
    public function testTheMenusAddedAreHiddenWhileTheirFeatureIsOff(): void
    {
        $off = ['enabled' => false, 'role_groups' => null, 'menu' => true];
        Features::save(array_fill_keys(static::ADDED, $off));
        foreach (static::ADDED as $name) {
            $this->assertTrue(Features::hidesSystemMenu($name) || Features::forSystemMenu($name) === null, $name);
        }
    }

    /**
     * A site that ran the migrations of a release candidate is not arranged again (a later update
     * does not run them; also when they run).
     */
    public function testASiteOfAReleaseCandidateStaysAsItIs(): void
    {
        $this->makeMenu(static::MENU_RC);
        $this->assertTheUpdateKeepsTheMenu([]);
    }

    /**
     * An install: the migrations run while the menu has no row, and the arrangement of 8.0.0 comes
     * from system_template after them.
     */
    public function testAnInstallHasNoMenuYet(): void
    {
        DB::table('admin_menu')->delete();
        $this->migrate();
        $this->assertSame(0, DB::table('admin_menu')->count());
    }

    public function testDownKeepsTheMenuOfTheSite(): void
    {
        $this->makeMenu(static::MENU_7320);
        $before = $this->snapshot();
        $this->migrate();
        $this->migrate('down');
        $after = $this->snapshot();
        $this->assertEquals($before, array_intersect_key($after, $before));
        $this->assertNotContains('automations', array_column($after, 'menu_name'), 'its page is not in the version before');
        $this->migrate();
        $this->assertEquals($before, array_intersect_key($this->snapshot(), $before));
    }

    /**
     * The tables of the sales pack keep their icons too.
     */
    public function testTheIconsOfTheTablesStay(): void
    {
        $this->makeMenu(static::MENU_7320);
        $options = json_encode(['icon' => 'fa-comments', 'search_enabled' => '1']);
        DB::table('custom_tables')->where('table_name', 'sales_activity')->delete();
        $id = DB::table('custom_tables')->insertGetId(['suuid' => substr(md5(uniqid()), 0, 20), 'table_name' => 'sales_activity', 'table_view_name' => '活動', 'options' => $options, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('admin_menu')->insert(['parent_id' => 0, 'order' => 40, 'title' => '活動', 'icon' => 'fa-comments', 'uri' => 'sales_activity', 'menu_type' => 'table', 'menu_name' => 'sales_activity', 'menu_target' => strval($id)]);
        $this->assertTheUpdateKeepsTheMenu(static::ADDED);
        $this->assertSame('fa-comments', json_decode(strval(DB::table('custom_tables')->where('id', $id)->value('options')), true)['icon'] ?? null);
    }

    /**
     * The names on the screen: the titles the site has, to a user of the language of the site.
     */
    public function testTheNamesShownStay(): void
    {
        foreach (static::MENU_7320 as [, , , $type, $name, $title]) {
            $this->assertSame($title, MenuTitle::localize(['menu_type' => $type, 'menu_name' => $name, 'title' => $title], 'ja'), $name);
        }
        $this->assertSame('Login Setting', MenuTitle::localize(['menu_type' => 'system', 'menu_name' => 'login_setting', 'title' => 'ログイン設定'], 'en'));
    }
}
