<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Auth\MenuPermissionIndex;
use Exceedone\Exment\Auth\Permission;
use Exceedone\Exment\Enums\Permission as PermissionEnum;
use Exceedone\Exment\Enums\RoleType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\Menu;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Model\RoleGroup;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\MenuVisibility;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Exceedone\Exment\Tests\TestTrait;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The left menu asks the permissions of a user in groups (Auth\MenuPermissionIndex): one of
 * each kind, not every permission for every menu. The answers must be the same as when every
 * permission is asked (the oracle, the way before), for every endpoint the permissions know,
 * for the menus of the tables and plugins, for many sets of permissions and for the users of
 * the test data. And the roles of a user (HasPermissions::getPermissions()), read with the
 * permissions of the role groups decoded once, are the same as before.
 */
class MenuPermissionIndexTest extends FeatureTestBase
{
    use TestTrait;
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        Features::reset();
        System::clearRequestSession();
    }

    protected function tearDown(): void
    {
        MenuVisibility::reset();
        Features::reset();
        System::clearRequestSession();
        parent::tearDown();
    }

    protected function login(string $loginId): LoginUser
    {
        System::clearRequestSession();
        Features::reset();
        $user = LoginUser::findOrFail($loginId);
        $this->be($user);
        return $user;
    }

    // the oracle ------------------------------------------------------------------------------

    /**
     * Every permission asked, as MenuVisibility did before (Permission::shouldPassEndpoint()).
     *
     * @param array<int, Permission> $permissions
     */
    protected function oracle(array $permissions, ?string $uri): bool
    {
        foreach ($permissions as $permission) {
            if ($permission->shouldPassEndpoint($uri)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The uris of the menus to ask: every endpoint written in Permission (its "case"s), the
     * pages of the tables and the plugins, and some odd ones.
     *
     * @return array<int, string|null>
     */
    protected function uris(): array
    {
        $source = strval(file_get_contents(__DIR__ . '/../../src/Auth/Permission.php'));
        preg_match_all('/case\s+"([^"]*)"\s*:/', $source, $m);
        $uris = $m[1];
        $this->assertGreaterThan(80, count($uris), 'the endpoints of Permission are read');

        $tables = CustomTable::allRecords()->pluck('table_name')->map(function ($name) {
            return strval($name);
        })->all();
        $this->assertGreaterThan(5, count($tables));
        foreach ($tables as $table) {
            $uris[] = 'data/' . $table;
        }
        $some = array_slice($tables, 0, 4);
        $some[] = SystemTableName::ORGANIZATION;
        foreach ($some as $table) {
            foreach (['view', 'form', 'formpriority', 'formpublic', 'column', 'relation', 'copy', 'operation', 'data_maintenance', 'table', 'notify', 'studio'] as $prefix) {
                $uris[] = $prefix . '/' . $table;
            }
            $uris[] = 'data/' . $table . '?view=1';
            $uris[] = 'data/' . $table . '/1/edit';
            $uris[] = admin_url('data/' . $table);
        }
        foreach (CustomTable::allRecords()->take(3) as $table) {
            $uris[] = 'data/' . $table->id;
        }
        /** @var \Illuminate\Support\Collection<int, Plugin> $plugins */
        $plugins = Plugin::allRecords();
        foreach ($plugins as $plugin) {
            $uris[] = 'plugins/' . strval($plugin->getOption('uri'));
            $uris[] = 'plugins/' . strval($plugin->getOption('uri')) . '/page';
        }
        return array_merge($uris, [
            null, '', '/', 'data', 'plugins', 'plugin', 'plugins/no_such_plugin', 'data/no_such_table',
            'view/no_such_table', 'contracts', 'sales_board', 'auth/no_such_page', 'no_such_page',
            'https://example.com/mvis', 'https://example.com/data/' . $tables[0], admin_url('auth/menu'),
            admin_url(''), 'auth/menu?x=1', 'saml/login', 'trash', 'notify', 'access_reviews',
        ]);
    }

    /**
     * Sets of permissions: of kinds, details, tables and plugins picked at random (always the
     * same), with the same details for many tables as the users have them.
     *
     * @return array<int, array<int, Permission>>
     */
    protected function permissionSets(int $count): array
    {
        mt_srand(3340);
        $details = array_values((new \ReflectionClass(PermissionEnum::class))->getConstants());
        $details = array_values(array_unique(array_filter($details, 'is_string')));
        $tables = CustomTable::allRecords()->pluck('table_name')->map(function ($name) {
            return strval($name);
        })->all();
        $tables[] = 'no_such_table';
        $plugins = Plugin::allRecords()->pluck('id')->all();
        $plugins[] = 999999;

        $pick = function (array $from, int $max) {
            $result = [];
            $n = mt_rand(0, $max);
            for ($i = 0; $i < $n; $i++) {
                $result[$from[mt_rand(0, count($from) - 1)]] = '1';
            }
            return $result;
        };

        $sets = [];
        for ($s = 0; $s < $count; $s++) {
            $set = [];
            // the system permission first, as allPermissions() makes it; sometimes not there
            if (mt_rand(0, 4) > 0) {
                $set[] = new Permission(['role_type' => RoleType::SYSTEM, 'table_name' => null, 'permission_details' => $pick($details, 3)]);
            }
            // tables: a few kinds of details shared by many tables
            $kinds = [];
            for ($k = 0, $n = mt_rand(1, 3); $k < $n; $k++) {
                $kinds[] = $pick($details, 3);
            }
            for ($t = 0, $n = mt_rand(0, 20); $t < $n; $t++) {
                $set[] = new Permission([
                    'role_type' => RoleType::TABLE,
                    'table_name' => mt_rand(0, 15) === 0 ? null : $tables[mt_rand(0, count($tables) - 1)],
                    'permission_details' => $kinds[mt_rand(0, count($kinds) - 1)],
                ]);
            }
            for ($p = 0, $n = mt_rand(0, 2); $p < $n; $p++) {
                $set[] = new Permission([
                    'role_type' => RoleType::PLUGIN,
                    'table_name' => null,
                    'plugin_id' => $plugins[mt_rand(0, count($plugins) - 1)],
                    'permission_details' => $pick([PermissionEnum::PLUGIN_ACCESS, PermissionEnum::PLUGIN_SETTING, PermissionEnum::PLUGIN_ALL], 2),
                ]);
            }
            if (count($set) > 0) {
                $sets[] = $set;
            }
        }
        return $sets;
    }

    /**
     * @param array<int, array<int, Permission>> $sets
     * @param array<int, string|null> $uris
     */
    protected function assertSameAnswers(array $sets, array $uris, string $label): int
    {
        $asked = 0;
        foreach ($sets as $s => $set) {
            $index = MenuPermissionIndex::of($set);
            $this->assertNotNull($index);
            foreach ($uris as $uri) {
                $expected = $this->oracle($set, $uri);
                $this->assertSame($expected, $index->passesMenu($uri), "{$label}: set {$s}, uri " . var_export($uri, true));
                $asked++;
            }
        }
        return $asked;
    }

    // the tests -----------------------------------------------------------------------------------

    /**
     * Many sets of permissions, every endpoint: the same answers as asking every permission.
     */
    public function testTheSameAnswersAsEveryPermission(): void
    {
        $uris = $this->uris();
        $sets = $this->permissionSets(30);
        foreach ([TestDefine::TESTDATA_USER_LOGINID_USER1, TestDefine::TESTDATA_USER_LOGINID_ADMIN] as $loginId) {
            $this->login($loginId);
            $asked = $this->assertSameAnswers($sets, $uris, "user {$loginId}");
            $this->assertGreaterThan(1000, $asked);
        }
    }

    /**
     * Without permissions (System::permission_available() off), and with the organizations off.
     */
    public function testTheSameAnswersWithTheSettingsOff(): void
    {
        $uris = $this->uris();
        $sets = $this->permissionSets(10);
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $permission = System::permission_available();
        $organization = System::organization_available();
        try {
            System::permission_available(false);
            System::clearRequestSession();
            $this->assertSameAnswers($sets, $uris, 'permission off');
            System::permission_available(true);
            System::organization_available(false);
            System::clearRequestSession();
            $this->assertSameAnswers($sets, $uris, 'organization off');
        } finally {
            System::permission_available($permission);
            System::organization_available($organization);
            System::clearRequestSession();
        }
    }

    /**
     * The permissions of the users of the test data (allPermissions()): the same answers.
     */
    public function testTheSameAnswersForTheUsers(): void
    {
        $uris = $this->uris();
        foreach (LoginUser::all() as $user) {
            $this->login(strval($user->id));
            $set = $user->allPermissions()->all();
            if (count($set) === 0) {
                continue;
            }
            $this->assertSameAnswers([$set], $uris, 'login user ' . $user->id);
        }
    }

    /**
     * The left menu of each user of the test data, node by node, and the tree: the same with the
     * permissions in groups as with every permission asked. With a group for some role groups.
     */
    public function testTheSameMenuForTheUsers(): void
    {
        $roleGroup = RoleGroup::query()->first();
        $this->assertNotNull($roleGroup);
        $parent = intval(DB::table('admin_menu')->insertGetId([
            'parent_id' => 0, 'order' => 990, 'title' => 'mpi-limited', 'icon' => 'fa-star', 'uri' => null,
            'menu_type' => 'parent_node', 'menu_name' => 'mpi_limited', 'menu_target' => null,
            'options' => json_encode(['visible_role_groups' => [$roleGroup->id]]),
            'created_at' => now(), 'updated_at' => now(),
        ]));
        $order = 1;
        foreach (CustomTable::allRecords()->take(6) as $table) {
            DB::table('admin_menu')->insert([
                'parent_id' => $parent, 'order' => $order++, 'title' => 'mpi-' . $table->table_name, 'icon' => 'fa-star', 'uri' => null,
                'menu_type' => 'table', 'menu_name' => 'mpi_' . $table->table_name, 'menu_target' => $table->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $nodes = 0;
        foreach (LoginUser::all() as $user) {
            $answers = [];
            foreach ([false, true] as $grouped) {
                $this->login(strval($user->id));
                MenuVisibility::groupPermissions($grouped);
                $visibility = MenuVisibility::forUser($user);
                $each = [];
                $walk = function (array $items, string $path) use (&$walk, &$each, $visibility) {
                    foreach ($items as $i => $node) {
                        $key = $path . '/' . $i . ':' . strval($node['menu_name'] ?? $node['title'] ?? '');
                        $each[$key] = $visibility->isVisible($node);
                        if (isset($node['children']) && is_array($node['children'])) {
                            $walk($node['children'], $key);
                        }
                    }
                };
                $walk((new Menu())->toTree(), '');
                $answers[] = [$each, MenuVisibility::forUser($user)->tree()];
            }
            $this->assertSame($answers[0][0], $answers[1][0], 'the nodes of login user ' . $user->id);
            $this->assertSame(json_encode($answers[0][1]), json_encode($answers[1][1]), 'the left menu of login user ' . $user->id);
            $nodes += count($answers[0][0]);
        }
        MenuVisibility::groupPermissions(true);
        $this->assertGreaterThan(50, $nodes);
    }

    /**
     * Fewer questions: a user with 20 tables of the same details is asked 3 permissions for the
     * menu of a table (the system one, one of its table, one of another), 2 for a page of the
     * system - not 21.
     */
    public function testOneOfEachGroupIsAsked(): void
    {
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $tables = CustomTable::allRecords()->pluck('table_name')->map(function ($name) {
            return strval($name);
        })->all();
        $set = [new Permission(['role_type' => RoleType::SYSTEM, 'table_name' => null, 'permission_details' => []])];
        for ($i = 0; $i < 20; $i++) {
            $set[] = new Permission([
                'role_type' => RoleType::TABLE,
                'table_name' => $tables[$i % count($tables)],
                'permission_details' => [PermissionEnum::CUSTOM_VALUE_VIEW_ALL => '1'],
            ]);
        }
        $index = MenuPermissionIndex::of($set);
        $this->assertNotNull($index);
        $this->assertCount(3, $index->toAsk('data/' . $tables[0]));
        $this->assertCount(2, $index->toAsk('data/no_such_table'));
        $this->assertCount(2, $index->toAsk('loginuser'));
        $this->assertCount(2, $index->toAsk('dashboard'));

        // a callback of bootingShouldPass(), a rule of an application: every permission, as before
        $this->assertCount(21, $index->toAsk('contracts'));
        $property = new \ReflectionProperty(Permission::class, 'bootingShouldPasses');
        $property->setAccessible(true);
        $before = $property->getValue();
        try {
            Permission::bootingShouldPass(function ($endpoint) {
                return null;
            });
            $this->assertCount(21, $index->toAsk('data/' . $tables[0]));
            $this->assertSame($this->oracle($set, 'data/' . $tables[0]), $index->passesMenu('data/' . $tables[0]));
        } finally {
            $property->setValue(null, $before);
        }

        // not a Permission of the class itself: not in groups
        $this->assertNull(MenuPermissionIndex::of([]));
        $this->assertNull(MenuPermissionIndex::of(array_merge($set, [new class () extends Permission {
        }])));
    }

    /**
     * Every case of Permission::hasPermissionByEndpoint() that reads the table of the permission
     * (matchEndPointTable(), validateCustomValuePermission()) is in TABLE_MATCHED_ENDPOINTS: the
     * groups ask the tables apart only for those.
     */
    public function testTheEndpointsThatReadTheTableAreListed(): void
    {
        $source = strval(file_get_contents(__DIR__ . '/../../src/Auth/Permission.php'));
        $start = strpos($source, 'protected function hasPermissionByEndpoint(');
        $this->assertNotFalse($start);
        $end = strpos($source, 'protected function getEndPoint(', intval($start));
        $this->assertNotFalse($end);
        $body = substr($source, intval($start), intval($end) - intval($start));

        $reading = [];
        $labels = [];
        $inBody = false;
        foreach (preg_split('/\R/u', $body) ?: [] as $line) {
            if (preg_match('/^\s*case\s+"([^"]*)"\s*:/', $line, $m)) {
                if ($inBody) {
                    $labels = [];
                    $inBody = false;
                }
                $labels[] = $m[1];
                continue;
            }
            if (trim($line) === '' || str_starts_with(trim($line), '//')) {
                continue;
            }
            $inBody = true;
            if (str_contains($line, 'matchEndPointTable(') || str_contains($line, 'validateCustomValuePermission(')) {
                $reading = array_merge($reading, $labels);
            }
        }
        $reading = array_values(array_unique($reading));
        $this->assertContains('data', $reading);
        $this->assertContains('view', $reading);
        foreach ($reading as $label) {
            $this->assertContains($label, Permission::TABLE_MATCHED_ENDPOINTS, "the case \"{$label}\" reads the table");
        }
    }

    /**
     * The queries of a page and of the left menu: not more with the groups than with every
     * permission asked (a table looked up and not found is read from the database again).
     */
    public function testNoMoreQueries(): void
    {
        $count = function (\Closure $callback): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $callback();
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();
            DB::flushQueryLog();
            return $queries;
        };
        $results = [];
        foreach ([TestDefine::TESTDATA_USER_LOGINID_USER1, TestDefine::TESTDATA_USER_LOGINID_ADMIN] as $loginId) {
            // once before, so that both are counted with the caches warm
            $this->login($loginId);
            $this->get(admin_url(''))->assertOk();
            foreach ([false, true] as $grouped) {
                $user = $this->login($loginId);
                MenuVisibility::groupPermissions($grouped);
                // the menu alone: the permissions read first, as a page reads them before the menu
                $user->allPermissions();
                (new Menu())->toTree();
                $menu = $count(function () use ($user) {
                    MenuVisibility::forUser($user)->tree();
                });
                // a page with the menu
                $this->login($loginId);
                MenuVisibility::groupPermissions($grouped);
                $page = $count(function () {
                    $this->get(admin_url(''))->assertOk();
                });
                $results[$loginId][$grouped ? 'grouped' : 'every'] = ['menu' => $menu, 'page' => $page];
            }
        }
        MenuVisibility::groupPermissions(true);
        foreach ($results as $loginId => $result) {
            $message = 'login user ' . $loginId . ': ' . json_encode($results);
            $this->assertLessThanOrEqual($result['every']['menu'], $result['grouped']['menu'], $message);
            $this->assertLessThanOrEqual($result['every']['page'], $result['grouped']['page'], $message);
        }
        fwrite(STDERR, "\nMenuPermissionIndexTest queries: " . json_encode($results) . "\n");
    }

    /**
     * The left menu uses the groups (not every permission for every menu).
     */
    public function testTheMenuUsesTheGroups(): void
    {
        $user = $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $visibility = MenuVisibility::forUser($user);
        $visibility->isVisible(['uri' => 'data/' . TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL, 'menu_type' => 'table', 'table_name' => TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL]);
        $property = new \ReflectionProperty(MenuVisibility::class, 'permissionIndex');
        $property->setAccessible(true);
        $this->assertInstanceOf(MenuPermissionIndex::class, $property->getValue($visibility));

        MenuVisibility::groupPermissions(false);
        $old = MenuVisibility::forUser($user);
        $old->isVisible(['uri' => 'data/' . TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL, 'menu_type' => 'table', 'table_name' => TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL]);
        $this->assertNull($property->getValue($old));
        MenuVisibility::groupPermissions(true);
    }

    /**
     * The roles of each user (getPermissions()): the same as read the way before (each permission
     * of a role group decoded for each check, the options of a table read for each flag).
     */
    public function testTheRolesOfTheUsersAreTheSame(): void
    {
        $users = 0;
        foreach (LoginUser::all() as $user) {
            $this->login(strval($user->id));
            $method = new \ReflectionMethod($user, 'getPermissions');
            $method->setAccessible(true);
            $now = $method->invoke($user);

            $items = new \ReflectionMethod($user, 'getPermissionItems');
            $items->setAccessible(true);
            $roles = $items->invoke($user);
            $this->assertEquals($this->rolesAsBefore($user, $roles), $now, 'login user ' . $user->id);
            $users++;
        }
        $this->assertGreaterThan(3, $users);
    }

    /**
     * HasPermissions::getSystemPermissions(), getCustomTablePermissions() and getPluginPermissions()
     * as they were before this change.
     *
     * @param Collection<int, mixed> $roles
     * @return array<int|string, mixed>
     */
    protected function rolesAsBefore(LoginUser $user, $roles): array
    {
        // system
        $system = [];
        if (!\Exceedone\Exment\Services\Guest\GuestPolicy::is($user)) {
            foreach ($roles as $role) {
                /** @var \Exceedone\Exment\Model\RoleGroupPermission $rgp */
                foreach ($role->role_group_permissions as $rgp) {
                    if (is_null($rgp->permissions)) {
                        continue;
                    }
                    if ($rgp->role_group_permission_type != RoleType::SYSTEM) {
                        continue;
                    }
                    foreach ($rgp->permissions as $value) {
                        if (!array_key_exists($value, $system)) {
                            $system[$value] = "1";
                        }
                    }
                }
            }
            if (!array_has($system, 'system') && collect(System::system_admin_users())->first(function ($admin) use ($user) {
                return $admin == $user->getUserId();
            })) {
                $system['system'] = "1";
            }
        }

        // tables
        $tablePermissions = [];
        $tables = CustomTable::allRecords();
        $tablesById = $tables->keyBy('id');
        foreach ($roles as $role) {
            /** @var \Exceedone\Exment\Model\RoleGroupPermission $rgp */
            foreach ($role->role_group_permissions as $rgp) {
                if (!isset($rgp->permissions)) {
                    continue;
                }
                if ($rgp->role_group_permission_type != RoleType::TABLE) {
                    continue;
                }
                $table = $tablesById->get($rgp->role_group_target_id);
                if (!isset($table)) {
                    continue;
                }
                foreach ($rgp->permissions as $value) {
                    if (!isset($tablePermissions[$table->table_name])) {
                        $tablePermissions[$table->table_name] = [];
                    }
                    if (!array_key_exists($value, $tablePermissions[$table->table_name])) {
                        $tablePermissions[$table->table_name][$value] = 1;
                    }
                }
            }
        }
        $guest = \Exceedone\Exment\Services\Guest\GuestPolicy::is($user);
        foreach ($tables as $table) {
            if ($guest) {
                break;
            }
            if (boolval($table->getOption('all_user_editable_flg'))) {
                $tablePermissions[$table->table_name][PermissionEnum::CUSTOM_VALUE_EDIT_ALL] = "1";
            }
            if (boolval($table->getOption('all_user_viewable_flg'))) {
                $tablePermissions[$table->table_name][PermissionEnum::CUSTOM_VALUE_VIEW_ALL] = "1";
            }
            if (boolval($table->getOption('all_user_accessable_flg'))) {
                $tablePermissions[$table->table_name][PermissionEnum::CUSTOM_VALUE_ACCESS_ALL] = "1";
            }
        }

        // plugins
        $pluginPermissions = [];
        $plugins = Plugin::allRecords();
        foreach ($roles as $role) {
            /** @var \Exceedone\Exment\Model\RoleGroupPermission $rgp */
            foreach ($role->role_group_permissions as $rgp) {
                if (!isset($rgp->permissions)) {
                    continue;
                }
                if ($rgp->role_group_permission_type != RoleType::PLUGIN) {
                    continue;
                }
                $plugin = $plugins->first(function ($item) use ($rgp) {
                    return $item->id == $rgp->role_group_target_id;
                });
                if (!isset($plugin)) {
                    continue;
                }
                foreach ($rgp->permissions as $value) {
                    if (!isset($pluginPermissions[$plugin->id])) {
                        $pluginPermissions[$plugin->id] = [];
                    }
                    if (!array_key_exists($value, $pluginPermissions[$plugin->id])) {
                        $pluginPermissions[$plugin->id][$value] = 1;
                    }
                }
            }
        }

        return [
            RoleType::SYSTEM => $system,
            RoleType::TABLE => $tablePermissions,
            RoleType::PLUGIN => $pluginPermissions,
        ];
    }
}
