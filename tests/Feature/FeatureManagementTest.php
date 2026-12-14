<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\RoleType;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\Menu;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Model\RoleGroup;
use Exceedone\Exment\Model\RoleGroupPermission;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Exceedone\Exment\Tests\TestTrait;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Admin setting → Feature management: a new feature is off until a system
 * administrator turns it on; when it is off its pages and menus are not there
 * (even by the URL) and its data stays; the plugins keep what they had; an
 * update does not change what the users of a site see.
 */
class FeatureManagementTest extends FeatureTestBase
{
    use TestTrait;
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        Features::reset();
        config(['exment.features_locked' => '']);
    }

    protected function tearDown(): void
    {
        Features::reset();
        parent::tearDown();
    }

    protected function login(string $loginId): LoginUser
    {
        System::clearRequestSession();
        $user = LoginUser::findOrFail($loginId);
        $this->be($user);
        return $user;
    }

    /**
     * @param array<string, mixed> $settings
     */
    protected function setFeatures(array $settings): void
    {
        System::features($settings);
        System::clearRequestSession();
        Features::reset();
    }

    /**
     * @return string[] the system menus the login user sees
     */
    protected function systemMenus(): array
    {
        return collect((new Menu())->allNodes())->where('menu_type', 'system')->pluck('menu_target')->map('strval')->all();
    }

    /**
     * A role group user1 is in and user2 is not.
     */
    protected function groupOfUser1Only(): int
    {
        $user1 = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $user2 = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $only1 = array_values(array_diff(Features::roleGroupIds($user1), Features::roleGroupIds($user2)));
        $this->assertNotEmpty($only1, 'user1 has a role group user2 does not have');
        return $only1[0];
    }

    public function testFeaturesAreOffUntilTurnedOn(): void
    {
        $this->setFeatures([]);
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->assertFalse(Features::enabled(Features::STUDIO));
        $this->assertFalse(Features::allowed(Features::STUDIO));
        $this->assertTrue(Features::isNew(Features::STUDIO));
        $this->assertFalse(Features::enabled('not_a_feature'));
        // the file server only when Exment has it
        $this->assertSame(class_exists('\Exceedone\Exment\Services\FileServer\Library'), Features::exists(Features::FILE_SERVER));

        Features::save(['studio' => ['enabled' => true]]);
        $this->assertTrue(Features::enabled(Features::STUDIO));
        $this->assertTrue(Features::allowed(Features::STUDIO));
        $this->assertFalse(Features::isNew(Features::STUDIO));
        // the others are kept when one is saved
        Features::save(['plugin:x' => ['menu' => false]]);
        $this->assertTrue(Features::enabled(Features::STUDIO));
    }

    public function testRoleGroups(): void
    {
        $group = $this->groupOfUser1Only();
        $user1 = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $user2 = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $admin = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN);

        $this->setFeatures(['studio' => ['enabled' => true, 'role_groups' => [$group], 'menu' => true]]);
        $this->assertTrue(Features::allowed(Features::STUDIO, $user1));
        $this->assertFalse(Features::allowed(Features::STUDIO, $user2));
        // a system administrator always may (when it is used)
        $this->assertTrue(Features::allowed(Features::STUDIO, $admin));

        // none chosen: the system administrators only (not "all")
        $this->setFeatures(['studio' => ['enabled' => true, 'role_groups' => [], 'menu' => true]]);
        $this->assertSame([], Features::setting(Features::STUDIO)['role_groups']);
        $this->assertFalse(Features::allowed(Features::STUDIO, $user1));
        $this->assertTrue(Features::allowed(Features::STUDIO, $admin));
        Features::save(['studio' => ['enabled' => true, 'role_groups' => []]]);
        $this->assertSame([], Features::setting(Features::STUDIO)['role_groups']);
        Features::save(['studio' => ['enabled' => true, 'role_groups' => null]]);
        $this->assertNull(Features::setting(Features::STUDIO)['role_groups']);
        $this->assertTrue(Features::allowed(Features::STUDIO, $user2));

        $this->setFeatures(['studio' => ['enabled' => false, 'role_groups' => null, 'menu' => true]]);
        $this->assertFalse(Features::allowed(Features::STUDIO, $admin));
    }

    public function testTheServerKeepsFeaturesOff(): void
    {
        $this->setFeatures(['studio' => ['enabled' => true, 'role_groups' => null, 'menu' => true]]);
        config(['exment.features_locked' => 'file_server, studio']);
        $this->assertTrue(Features::locked(Features::STUDIO));
        $this->assertFalse(Features::enabled(Features::STUDIO));
        $this->assertSame('locked', Features::reason(Features::STUDIO));
        // the page does not change it
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->post(admin_url('feature'), ['features' => ['studio' => ['present' => '1', 'all' => '1', 'menu' => '1']], 'complete' => '1'])->assertRedirect();
        System::clearRequestSession();
        $this->assertTrue(Features::setting(Features::STUDIO)['enabled']);
        config(['exment.features_locked' => '']);
        $this->assertTrue(Features::enabled(Features::STUDIO));
    }

    public function testTheUrlOfAFeature(): void
    {
        $headers = ['X-Requested-With' => 'XMLHttpRequest'];
        $this->setFeatures(['studio' => ['enabled' => true, 'role_groups' => null, 'menu' => true]]);
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->get(admin_url('studio'), $headers)->assertOk();
        $this->get(admin_url('app/manifest.webmanifest'))->assertOk();

        // off: not found, also for the system administrators
        $this->setFeatures(['studio' => ['enabled' => false, 'role_groups' => null, 'menu' => true]]);
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->get(admin_url('studio'), $headers)->assertNotFound()->assertJson(['message' => exmtrans('feature.message_not_used')]);
        $this->get(admin_url('studio/create'), $headers)->assertNotFound();
        $page = $this->get(admin_url('app'));
        $page->assertNotFound();
        $page->assertSee(exmtrans('feature.message_not_used'));
        $page->assertSee(admin_url('feature'), false);
        // the same answer from a plugin's own page, returned or thrown
        $this->assertSame(404, Features::deny(Features::STUDIO)->getStatusCode());
        // the callback of the handler (its docblock says a response)
        // @phpstan-ignore-next-line
        $thrown = app(\Exceedone\Exment\Exment::class)->error(request(), new \Illuminate\Http\Exceptions\HttpResponseException(Features::deny(Features::STUDIO)), function () {
            return response('callback', 500);
        });
        $this->assertSame(404, $thrown->getStatusCode());
        $this->get(admin_url('app/sw.js'))->assertNotFound();
        // encoded URLs are the same pages
        $this->get(admin_url('%73tudio'), $headers)->assertNotFound();
        $this->get(admin_url('%61pp'))->assertNotFound();
        // the API (its sign-in comes first): the guard with an encoded path
        $prefix = trim(strval(config('admin.route.prefix')), '/');
        $api = \Illuminate\Http\Request::create('/' . trim($prefix . '/api/%73tudio/screens', '/'), 'GET', [], [], [], ['HTTP_ACCEPT' => 'application/json']);
        $answer = (new \Exceedone\Exment\Middleware\FeatureGuard())->handle($api, function () {
            return response('passed', 200);
        });
        $this->assertSame(404, $answer->getStatusCode());
        // pages of other names are not touched
        $this->assertNotSame(404, $this->get(admin_url('dashboard'), $headers)->getStatusCode());

        // used, but not for this user: forbidden
        $this->setFeatures(['studio' => ['enabled' => true, 'role_groups' => [$this->groupOfUser1Only()], 'menu' => true]]);
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $this->get(admin_url('app'))->assertForbidden()->assertSee(exmtrans('feature.message_not_allowed'))->assertSee(exmtrans('feature.message_not_used_user'))->assertDontSee(exmtrans('feature.open_feature'));
    }

    /**
     * The setting screens of the tables user and organization ask for the cell style
     * presets (webapi/user/cellstylepreset). The API of the members being off must not
     * answer them with 404.
     */
    public function testTheScreensApiOfUserAndOrganizationWithoutTheMemberApi(): void
    {
        $this->setFeatures([\Exceedone\Exment\Controllers\ApiMemberController::FEATURE => ['enabled' => false, 'role_groups' => null, 'menu' => true]]);
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        foreach (['user', 'organization'] as $table) {
            $this->getJson(admin_urls('webapi', $table, 'cellstylepreset'))->assertOk()->assertJsonStructure(['presets']);
        }
    }

    public function testTheRequestsOfAFeature(): void
    {
        $prefix = trim(strval(config('admin.route.prefix')), '/');
        $make = function (string $path) use ($prefix) {
            return Request::create('/' . trim($prefix . '/' . $path, '/'));
        };
        $this->assertSame(Features::STUDIO, Features::forRequest($make('studio')));
        $this->assertSame(Features::STUDIO, Features::forRequest($make('studio/create')));
        $this->assertSame(Features::STUDIO, Features::forRequest($make('app/manifest.webmanifest')));
        $this->assertSame(Features::STUDIO, Features::forRequest($make('api/studio/screens')));
        $this->assertNull(Features::forRequest($make('studios')));
        $this->assertNull(Features::forRequest($make('application')));
        $this->assertNull(Features::forRequest($make('data/information')));
        $this->assertNull(Features::forRequest($make('api/data/information')));
        // encoded: the routes match the decoded path
        $this->assertSame(Features::STUDIO, Features::forRequest($make('%73tudio')));
        $this->assertSame(Features::STUDIO, Features::forRequest($make('api/%73tudio/screens')));
        $this->assertSame(Features::STUDIO, Features::forRequest($make('%61pp/sw.js')));

        // the API of the members: its own paths only ("*" is one part), not the screens' API
        // of the tables user and organization
        $members = \Exceedone\Exment\Controllers\ApiMemberController::FEATURE;
        $this->assertSame($members, Features::forRequest($make('api/user/5/organizations')));
        $this->assertSame($members, Features::forRequest($make('webapi/organization/3/users')));
        $this->assertSame($members, Features::forRequest($make('api/role_group')));
        $this->assertSame($members, Features::forRequest($make('api/role_group/2/members')));
        $this->assertNull(Features::forRequest($make('webapi/user/cellstylepreset')));
        $this->assertNull(Features::forRequest($make('webapi/user/cellstylepreset/modal')));
        $this->assertNull(Features::forRequest($make('webapi/organization/filter-value')));
        $this->assertNull(Features::forRequest($make('webapi/user/5/organizationsx')));
        $this->assertNull(Features::forRequest($make('webapi/user_organization/select')));

        // the features of a plugin: off until turned on; the longest endpoint wins
        Features::register('exment_test.desk', ['label' => 'Desk', 'endpoints' => ['plugins/exment_test']]);
        Features::register('exment_test.mail', ['label' => 'Mail', 'endpoints' => ['plugins/exment_test/mail'], 'api' => ['plugins/exment_test/mail']]);
        $this->assertTrue(Features::exists('exment_test.mail'));
        $this->assertFalse(Features::allowed('exment_test.mail'));
        $this->assertSame('exment_test.mail', Features::forRequest($make('plugins/exment_test/mail/inbox')));
        $this->assertSame('exment_test.mail', Features::forRequest($make('api/plugins/exment_test/mail/send')));
        $this->assertSame('exment_test.desk', Features::forRequest($make('plugins/exment_test/other')));
        $this->assertSame('exment_test.mail', Features::forRequest($make('plugins/exment_test/%6dail/1')));
        // the API of a plugin that gave only its pages
        $this->assertSame('exment_test.desk', Features::forRequest($make('api/plugins/exment_test/other')));
        $this->assertNull(Features::forRequest($make('plugins/exment_other')));
        // the menus go with the pages (a plugin's menu, or a custom menu to the URL)
        $this->assertTrue(Features::hidesMenuUri('plugins/exment_test/mail'));
        $this->assertTrue(Features::hidesMenuUri('plugins/exment_test/mail/inbox?x=1'));
        $this->assertFalse(Features::hidesMenuUri('plugins/exment_other'));
        $this->assertFalse(Features::hidesMenuUri('https://example.com/plugins/exment_test/mail'));
        $this->assertFalse(Features::hidesMenuUri(null));

        // the names of Exment's features, "plugin:" and "_" are not taken
        Features::register('studio', ['label' => 'x']);
        Features::register('plugin:x', ['label' => 'x']);
        Features::register('_since', ['label' => 'x']);
        $this->assertNotSame('x', Features::label('studio'));
        $this->assertArrayNotHasKey('plugin:x', Features::definitions());
        $this->assertArrayNotHasKey('_since', Features::definitions());
        // a key of the translations is translated when shown
        Features::register('exment_test.lang', ['label' => 'exment::exment.feature.header']);
        $this->assertSame(exmtrans('feature.header'), Features::label('exment_test.lang'));
        Features::register('exment_test.plain', ['label' => 'a::b c']);
        $this->assertSame('a::b c', Features::label('exment_test.plain'));
    }

    /**
     * No plugin of the machine's database: one whose class cannot be made there (its files are not
     * on that machine) keeps the set from being cached. The transaction of the test puts them back.
     */
    protected function noPluginsOfTheMachine(): void
    {
        DB::table('plugins')->update(['active_flg' => false]);
        Features::forgetPluginsCache();
        Features::reset();
    }

    public function testWithTheRoutesCachedThePluginsAreNotMadeEachTime(): void
    {
        $this->noPluginsOfTheMachine();
        // the routes cached (php artisan route:cache)
        Features::routesCachedForTests(true);
        try {
            $key = Features::pluginsCacheKey();
            // what the plugins registered is taken from the cache (no class made)
            $kept = ['exment_test.kept' => ['label' => 'Kept', 'description' => '', 'endpoints' => ['plugins/exment_test'], 'api' => [],
                'menu' => null, 'plugin' => 'exment_test', 'existing' => false, 'default' => false, 'who' => true, 'requires' => null]];
            \Cache::put($key, $kept, 60);
            Features::reset();
            $this->assertArrayHasKey('exment_test.kept', Features::definitions());
            $this->assertSame('exment_test.kept', Features::forRequest(Request::create(admin_url('plugins/exment_test'))));

            // a plugin changed: another key, the classes are made again and kept
            $plugin = Plugin::query()->orderBy('id')->first();
            if ($plugin !== null) {
                DB::table('plugins')->where('id', $plugin->id)->update(['updated_at' => now()->addMinute()]);
                $this->assertNotSame($key, Features::pluginsCacheKey());
            }
            \Cache::forget(Features::pluginsCacheKey());
            Features::reset();
            $this->assertArrayNotHasKey('exment_test.kept', Features::definitions());
            $this->assertIsArray(\Cache::get(Features::pluginsCacheKey()), 'what the plugins registered is kept');
        } finally {
            \Cache::forget($key ?? '');
            Features::routesCachedForTests(null);
            Features::reset();
        }
    }

    public function testTheCacheOfThePluginsIsKeptOnlyWhenAll(): void
    {
        $this->noPluginsOfTheMachine();
        Features::routesCachedForTests(true);
        $broken = null;
        $cache = null;
        try {
            // a plugin forgotten: the key changes
            $key = Features::pluginsCacheKey();
            Features::forgetPluginsCache();
            $this->assertNotSame($key, Features::pluginsCacheKey());

            // a page plugin whose class cannot be made (its files are not there): not kept
            $broken = new Plugin();
            $broken->uuid = (string)\Illuminate\Support\Str::uuid();
            $broken->plugin_name = 'TestBroken' . uniqid();
            $broken->plugin_view_name = 'Broken';
            $broken->plugin_types = \Exceedone\Exment\Enums\PluginType::PAGE;
            $broken->active_flg = true;
            $broken->version = '1.0.0';
            $broken->save();
            Features::reset();
            Features::routesCachedForTests(true);
            Features::definitions();
            $this->assertNull(\Cache::get(Features::pluginsCacheKey()), 'a set without a plugin was kept');

            // what was registered before in the request is kept too
            $broken->active_flg = false;
            $broken->save();
            Features::reset();
            Features::routesCachedForTests(true);
            Features::register('exment_test.before', ['label' => 'Before', 'endpoints' => ['plugins/exment_test']]);
            Features::definitions();
            /** @var mixed $kept */
            $kept = \Cache::store()->get(Features::pluginsCacheKey());
            $this->assertTrue(is_array($kept), 'the features were not kept');
            $this->assertArrayHasKey('exment_test.before', (array)$kept);

            // the cache cannot be read: the features are made as without it
            $cache = app('cache');
            \Cache::partialMock()->shouldReceive('get')->andThrow(new \RuntimeException('the store is down'));
            Features::reset();
            Features::routesCachedForTests(true);
            Features::register('exment_test.desk', ['label' => 'Desk', 'endpoints' => ['plugins/exment_test']]);
            $this->assertArrayHasKey('exment_test.desk', Features::definitions());
        } finally {
            if (isset($cache)) {
                \Illuminate\Support\Facades\Cache::swap($cache);
            }
            if (isset($broken) && $broken->exists) {
                $broken->delete();
            }
            Features::routesCachedForTests(null);
            Features::reset();
        }
    }

    public function testTheManualsOfTheFeatures(): void
    {
        try {
            // Exment's own: a page of the manual
            $this->assertSame(getManualUrl('studio'), Features::manualUrl(Features::STUDIO));
            $this->assertSame(getManualUrl('file_server'), Features::manualUrl(Features::FILE_SERVER));
            $this->assertSame(getManualUrl('mcp'), Features::manualUrl(Features::MCP));
            $this->assertNull(Features::manualUrl(\Exceedone\Exment\Services\Automation\Automations::FEATURE), 'a feature without a manual');

            // a plugin's: its own URL, or a page; anything else is dropped
            Features::register('exment_test.own', ['label' => 'Own', 'endpoints' => ['plugins/exment_test/own'], 'manual' => 'https://example.com/manual/own']);
            Features::register('exment_test.page', ['label' => 'Page', 'endpoints' => ['plugins/exment_test/page'], 'manual' => 'plugin?id=setting']);
            Features::register('exment_test.script', ['label' => 'Script', 'endpoints' => ['plugins/exment_test/script'], 'manual' => 'javascript:alert(1)']);
            Features::register('exment_test.quote', ['label' => 'Quote', 'endpoints' => ['plugins/exment_test/quote'], 'manual' => 'https://example.com/"onmouseover="x']);
            $this->assertSame('https://example.com/manual/own', Features::manualUrl('exment_test.own'));
            $this->assertSame(getManualUrl('plugin?id=setting'), Features::manualUrl('exment_test.page'));
            $this->assertNull(Features::manualUrl('exment_test.script'));
            $this->assertNull(Features::manualUrl('exment_test.quote'));

            // the help button: the pages of the features come first
            $html = strval(new \Exceedone\Exment\Form\Navbar\HelpNav());
            $this->assertSame(1, preg_match('/value="([^"]*)" id="help_urls"/', $html, $m));
            $urls = json_decode(html_entity_decode($m[1] ?? '', ENT_QUOTES), true);
            $this->assertTrue(is_array($urls));
            $uris = array_column($urls, 'help_uri', 'uri');
            $this->assertSame('https://example.com/manual/own', $uris['plugins/exment_test/own'] ?? null);
            $this->assertSame('studio', $uris['studio'] ?? null);
            $this->assertArrayNotHasKey('plugins/exment_test/script', $uris);
            $first = array_search('studio', array_column($urls, 'uri'), true);
            $table = array_search('table', array_column($urls, 'uri'), true);
            $this->assertTrue($first !== false && $table !== false && $first < $table, 'the features are not first');
            $this->assertSame('feature', $uris['feature'] ?? null);

            // the page of Feature management: a link to the manual of each feature that has one
            Features::reset();
            $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
            $this->get(admin_url('feature'), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()
                ->assertSee('href="' . e(getManualUrl('studio')) . '"', false)
                ->assertSee('data-feature-manual', false);
        } finally {
            Features::reset();
        }
    }

    public function testTheActionOfAFeature(): void
    {
        try {
            Features::register('exment_test.editor', ['label' => 'Editor', 'action' => ['label' => 'Install the editor', 'url' => '/admin/plugins/exment_test']]);
            Features::register('exment_test.away', ['label' => 'Away', 'action' => ['label' => 'Go', 'url' => 'https://example.com/setup']]);
            Features::register('exment_test.script', ['label' => 'Script', 'action' => ['label' => 'Run', 'url' => 'javascript:alert(1)']]);
            Features::register('exment_test.quote', ['label' => 'Quote', 'action' => ['label' => 'Q', 'url' => '/x" onmouseover="y']]);
            Features::register('exment_test.other', ['label' => 'Other', 'action' => ['label' => 'Other site', 'url' => '//evil.example.com/']]);
            Features::register('exment_test.empty', ['label' => 'Empty', 'action' => ['label' => '', 'url' => '/admin']]);
            Features::register('exment_test.none', ['label' => 'None']);
            $this->assertSame(['label' => 'Install the editor', 'url' => '/admin/plugins/exment_test'], Features::action('exment_test.editor'));
            $this->assertSame(['label' => 'Go', 'url' => 'https://example.com/setup'], Features::action('exment_test.away'));
            foreach (['script', 'quote', 'other', 'empty', 'none'] as $name) {
                $this->assertNull(Features::action('exment_test.' . $name), $name);
            }

            // its row shows it as a button (the page lists a plugin's features under the plugin,
            // and there is no plugin exment_test: the row is drawn as the page draws it)
            $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
            $controller = app(\Exceedone\Exment\Controllers\FeatureController::class);
            $method = new \ReflectionMethod($controller, 'featureRow');
            $draw = function (string $key) use ($controller, $method) {
                $row = $method->invoke($controller, $key, Features::definitions()[$key]);
                return view('exment::feature._row', ['f' => $row, 'child' => false, 'muted' => false, 'role_groups' => [], 'menu_url' => admin_url('menu')])->render();
            };
            $this->assertStringContainsString('href="/admin/plugins/exment_test" data-feature-action>Install the editor</a>', $draw('exment_test.editor'));
            $this->assertStringNotContainsString('data-feature-action', $draw('exment_test.script'));
            $this->assertStringNotContainsString('javascript:alert(1)', $draw('exment_test.script'));
        } finally {
            Features::reset();
        }
    }

    /**
     * The buttons of AI-OCR and of the chatbot go to the guard of the AI agents, which answers
     * "not found" while the AI agents are off: then the row has a note to turn them on instead.
     */
    public function testTheButtonToAPageOfAFeatureThatIsOffIsANote(): void
    {
        config(['exment.ai_enable' => true]);
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $controller = app(\Exceedone\Exment\Controllers\FeatureController::class);
        $method = new \ReflectionMethod($controller, 'featureRow');
        $draw = function (string $key) use ($controller, $method) {
            $row = $method->invoke($controller, $key, Features::definitions()[$key]);
            return view('exment::feature._row', ['f' => $row, 'child' => false, 'muted' => false, 'role_groups' => [], 'menu_url' => admin_url('menu')])->render();
        };
        $guard = 'href="' . admin_url('ai_guard') . '" data-feature-action';
        $note = e(strval(exmtrans('feature.action_requires', ['name' => Features::label(Features::AI_AGENT)])));
        $this->assertStringContainsString(Features::label(Features::AI_AGENT), $note);

        foreach ([false, true] as $agents) {
            $this->setFeatures([
                Features::AI_AGENT => ['enabled' => $agents, 'role_groups' => null, 'menu' => true],
                Features::BYO_AI_OCR => ['enabled' => false, 'role_groups' => null, 'menu' => true],
                Features::BYO_AI_CHAT => ['enabled' => false, 'role_groups' => null, 'menu' => true],
            ]);
            $this->assertSame($agents, Features::enabled(Features::AI_AGENT));
            foreach ([Features::BYO_AI_OCR, Features::BYO_AI_CHAT] as $key) {
                $html = $draw($key);
                if ($agents) {
                    $this->assertStringContainsString($guard, $html, $key);
                    $this->assertStringNotContainsString('data-feature-action-requires', $html, $key);
                } else {
                    $this->assertStringNotContainsString('data-feature-action>', $html, $key . ': no button');
                    $this->assertStringNotContainsString(admin_url('ai_guard'), $html, $key);
                    $this->assertStringContainsString('data-feature-action-requires>' . $note . '</p>', $html, $key);
                }
            }

            // the page itself
            $page = strval($this->get(admin_url('feature'))->assertOk()->getContent());
            if ($agents) {
                $this->assertStringContainsString($guard, $page);
                $this->assertStringNotContainsString('data-feature-action-requires>' . $note, $page);
            } else {
                $this->assertStringNotContainsString($guard, $page);
                $this->assertSame(2, substr_count($page, 'data-feature-action-requires>' . $note));
            }
        }
    }

    public function testRequiresAndWho(): void
    {
        Features::register('exment_test.desk', ['label' => 'Desk', 'endpoints' => ['plugins/exment_test']]);
        Features::register('exment_test.portal', ['label' => 'Portal', 'endpoints' => ['plugins/exment_test/portal'], 'requires' => 'exment_test.desk', 'who' => false]);
        $group = $this->groupOfUser1Only();
        $user1 = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $user2 = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $register = function () {
            Features::register('exment_test.desk', ['label' => 'Desk', 'endpoints' => ['plugins/exment_test']]);
            Features::register('exment_test.portal', ['label' => 'Portal', 'endpoints' => ['plugins/exment_test/portal'], 'requires' => 'exment_test.desk', 'who' => false]);
        };

        $this->setFeatures(['exment_test.portal' => ['enabled' => true, 'role_groups' => [$group], 'menu' => true]]);
        $register();
        $this->assertFalse(Features::enabled('exment_test.portal'), 'the feature it needs is off');
        $this->assertSame('requires', Features::reason('exment_test.portal'));

        $this->setFeatures([
            'exment_test.desk' => ['enabled' => true, 'role_groups' => [$group], 'menu' => true],
            'exment_test.portal' => ['enabled' => true, 'role_groups' => [$group], 'menu' => true],
        ]);
        $register();
        $this->assertTrue(Features::enabled('exment_test.portal'));
        // "who" is not asked for the portal: all who may use the desk
        $this->assertTrue(Features::allowed('exment_test.portal', $user1));
        $this->assertFalse(Features::allowed('exment_test.portal', $user2), 'not when the user may not use what it needs');
    }

    /**
     * A feature whose page has a system menu declares that menu: Feature management shows "show" for it, not
     * "no menu", and the menu follows the feature (the storage conversion had its menu without saying so).
     */
    public function testAFeatureDeclaresTheSystemMenuOfItsPage(): void
    {
        // all the features of Exment, the storage conversion too (listed only when the server allows it)
        $server = config('exment.storage_conversion_enabled');
        config(['exment.storage_conversion_enabled' => true]);
        Features::reset();
        try {
            $menus = \Exceedone\Exment\Services\CoreExtensions::systemMenus();
            foreach (Features::core() as $key => $definition) {
                foreach ($menus as $menuName => $menu) {
                    $uri = trim(strval(array_get($menu, 'uri')), '/');
                    if ($menuName !== $key && !in_array($uri, $definition['endpoints'], true)) {
                        continue;
                    }
                    $this->assertContains($menuName, Features::menusOf($definition), "the feature $key has the menu $menuName");
                }
            }
        } finally {
            config(['exment.storage_conversion_enabled' => $server]);
            Features::reset();
        }
    }

    public function testAFeatureWithTwoMenus(): void
    {
        // the document layouts: two rows under the system settings (the layouts and the issuer)
        $key = \Exceedone\Exment\Services\Document\DocumentLayouts::FEATURE;
        DB::table('admin_menu')->where('menu_type', 'system')->whereIn('menu_name', ['document_layout', 'document_issuer'])->delete();
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->post(admin_url('feature'), ['features' => [$key => ['present' => '1', 'enabled' => '1', 'all' => '1', 'menu' => '1']], 'complete' => '1'])->assertRedirect();
        foreach (['document_layout', 'document_issuer'] as $menu) {
            $this->assertTrue(DB::table('admin_menu')->where('menu_type', 'system')->where('menu_name', $menu)->exists(), $menu);
            $this->assertSame($key, Features::forSystemMenu($menu));
        }
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->assertContains('document_layout', $this->systemMenus());
        $this->assertContains('document_issuer', $this->systemMenus());
        // off: both hidden, the rows kept
        $this->setFeatures([$key => ['enabled' => false, 'role_groups' => null, 'menu' => true]]);
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->assertNotContains('document_layout', $this->systemMenus());
        $this->assertNotContains('document_issuer', $this->systemMenus());
        $this->assertTrue(Features::hidesSystemMenu('document_issuer'));
    }

    public function testMenus(): void
    {
        $this->setFeatures(['studio' => ['enabled' => true, 'role_groups' => null, 'menu' => true]]);
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->assertContains('studio', $this->systemMenus());

        $this->setFeatures(['studio' => ['enabled' => true, 'role_groups' => null, 'menu' => false]]);
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->assertNotContains('studio', $this->systemMenus());

        $this->setFeatures(['studio' => ['enabled' => false, 'role_groups' => null, 'menu' => true]]);
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->assertNotContains('studio', $this->systemMenus());
        // the row of the menu stays (it comes back when the feature is on again)
        $this->assertTrue(DB::table('admin_menu')->where('menu_type', 'system')->where('menu_name', 'studio')->exists());

        // turned on with its menu on the page: the menu is made again when it was removed
        DB::table('admin_menu')->where('menu_type', 'system')->where('menu_name', 'studio')->delete();
        $this->post(admin_url('feature'), ['features' => ['studio' => ['present' => '1', 'enabled' => '1', 'all' => '1', 'menu' => '1']], 'complete' => '1'])->assertRedirect();
        $this->assertTrue(DB::table('admin_menu')->where('menu_type', 'system')->where('menu_name', 'studio')->exists());
        // the message says what was saved: one feature changed
        $this->assertSame([exmtrans('feature.message_saved_count', ['count' => 1])], (array) session('toastr')?->get('message'));
        // the same again: nothing changed
        System::clearRequestSession();
        $this->post(admin_url('feature'), ['features' => ['studio' => ['present' => '1', 'enabled' => '1', 'all' => '1', 'menu' => '1']], 'complete' => '1'])->assertRedirect();
        $this->assertSame([exmtrans('feature.message_saved')], (array) session('toastr')?->get('message'));

        // a form cut on the way (no "complete"): nothing is saved
        $this->post(admin_url('feature'), ['features' => ['studio' => ['present' => '1', 'all' => '1', 'menu' => '1']]])->assertRedirect();
        System::clearRequestSession();
        $this->assertTrue(Features::setting(Features::STUDIO)['enabled'], 'not turned off by a cut form');
    }

    public function testTheChangesNotSavedAreCounted(): void
    {
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        // a counter by each save button (top, the floating one, the bar at the bottom), filled by the script
        $page = $this->get(admin_url('feature'), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk();
        $this->assertSame(3, substr_count((string) $page->getContent(), '<span class="exm-feature-changes" aria-live="polite" hidden></span>'));
        $page->assertSee('<div class="exm-feature-float" hidden>', false);
        $page->assertSee(strval(json_encode(exmtrans('feature.changes'))), false)
            ->assertSee('el.checked !== el.defaultChecked', false)
            ->assertSee('.exm-feature tr.exm-feature-changed > td:first-child', false);
    }

    public function testThePageIsShortAndCanBeSearched(): void
    {
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $page = $this->get(admin_url('feature'), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk();
        $html = (string) $page->getContent();
        // a search and a filter above the tables
        $page->assertSee('data-feature-search', false)
            ->assertSee('data-feature-filter="on"', false)
            ->assertSee('data-feature-filter="off"', false)
            ->assertSee('data-feature-filter="new"', false)
            ->assertSee(e(exmtrans('feature.filter_on')), false);
        // each feature can be found by its name
        $this->assertStringContainsString('data-feature-text="' . e(mb_strtolower(Features::label('studio'))), $html);
        // "who": one select a row, not two radio buttons
        $this->assertMatchesRegularExpression('/<select class="form-control input-sm exm-feature-who" name="features\[studio\]\[all\]"/', $html);
        $this->assertStringNotContainsString('type="radio" name="features[studio][all]"', $html);
        // "the system administrators can always use it": once in the header of the column of each table
        // of a category (the tabs, ISS01828), not on each row
        $tables = count(array_unique(array_filter(array_column(Features::definitions(), 'category'), fn ($c) => $c !== Features::CATEGORY_PLUGIN)));
        $this->assertSame($tables, substr_count($html, '<div class="exm-feature-help">' . e(exmtrans('feature.who_admin_help')) . '</div>'));
        $this->assertSame(0, substr_count($html, '<p class="exm-feature-help">' . e(exmtrans('feature.who_admin_help')) . '</p>'));
        // the text of a feature is cut at two lines
        $page->assertSee('-webkit-line-clamp: 2', false)->assertSee('data-feature-desc', false);
        // what goes to the server is the same: "all" is 1 or 0
        $this->assertStringContainsString('<option value="1"', $html);
        $this->assertStringContainsString('<option value="0"', $html);
    }

    public function testOnAPhoneTheRowsAreCards(): void
    {
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        // each cell has its header, shown above it when the rows are cards
        $this->get(admin_url('feature'), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()
            ->assertSee('<td data-label="' . e(exmtrans('feature.status')) . '">', false)
            ->assertSee('<td data-label="' . e(exmtrans('feature.who')) . '">', false)
            ->assertSee('<td data-label="' . e(exmtrans('feature.menu')) . '">', false)
            ->assertSee('.exm-feature td[data-label]::before { content: attr(data-label);', false)
            ->assertDontSee('.exm-feature table { table-layout: auto; }', false);
    }

    public function testThePageKeepsThePluginsAsTheyAre(): void
    {
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $before = $this->pluginState();
        $this->get(admin_url('feature'), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->assertSee(exmtrans('feature.header'));

        // save the page as it is shown: the plugins stay as they were (the
        // page does not change whether a plugin is active)
        $plugins = $this->pluginInput();
        foreach ($plugins as $name => $row) {
            unset($plugins[$name]['menu']);
        }
        $this->post(admin_url('feature'), ['plugins' => $this->pluginInput(), 'complete' => '1'])->assertRedirect();
        $this->assertSame($before, $this->pluginState());
        $this->post(admin_url('feature'), ['plugins' => $plugins, 'complete' => '1'])->assertRedirect();
        $this->assertSame($before['plugins'], $this->pluginState()['plugins'], 'menus off do not make plugins inactive');

        // a group checked on the page gets plugin_access; a change made
        // meanwhile on the page of the role groups stays
        $plugin = Plugin::query()->get()->first(function ($plugin) {
            $types = (array)$plugin->plugin_types;
            return count(array_intersect($types, \Exceedone\Exment\Enums\PluginType::PLUGIN_TYPE_FILTER_ACCESSIBLE())) > 0
                && !boolval($plugin->getOption('all_user_enabled'));
        });
        $this->assertNotNull($plugin);
        $input = $this->pluginInput();
        $groups = RoleGroup::query()->pluck('id')->map(function ($id) {
                return intval($id);
            })->all();
        $shown = json_decode($input[$plugin->plugin_name]['shown'], true);
        $free = array_values(array_diff($groups, $shown));
        if (count($free) < 2) {
            $this->markTestIncomplete('the test data needs two role groups without the plugin');
        }
        // meanwhile, on the page of the role groups: free[1] gets it
        RoleGroupPermission::create(['role_group_id' => $free[1], 'role_group_permission_type' => RoleType::PLUGIN, 'role_group_target_id' => $plugin->id, 'permissions' => ['plugin_access']]);
        $input[$plugin->plugin_name]['role_groups'] = array_merge($shown, [$free[0]]);
        $this->post(admin_url('feature'), ['plugins' => $input, 'complete' => '1'])->assertRedirect();
        $now = $this->pluginAccess($plugin);
        $this->assertContains($free[0], $now);
        $this->assertContains($free[1], $now, 'not taken off: it was not on the page');
    }

    /**
     * The input of the page for the plugins, as it is shown.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function pluginInput(): array
    {
        $plugins = [];
        foreach (Plugin::query()->get() as $plugin) {
            $groups = $this->pluginAccess($plugin);
            $plugins[$plugin->plugin_name] = ['present' => '1', 'menu' => '1', 'role_groups' => $groups, 'shown' => json_encode($groups)];
        }
        return $plugins;
    }

    /**
     * @return int[]
     */
    protected function pluginAccess(Plugin $plugin): array
    {
        return RoleGroupPermission::query()->where('role_group_permission_type', RoleType::PLUGIN)->where('role_group_target_id', $plugin->id)->get()
            ->filter(function ($p) {
                return in_array('plugin_access', (array)$p->permissions, true);
            })->pluck('role_group_id')->map(function ($id) {
                return intval($id);
            })->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    protected function pluginState(): array
    {
        return [
            'plugins' => Plugin::query()->orderBy('id')->get(['id', 'active_flg'])->map(function ($p) {
                return [intval($p->id), boolval($p->active_flg)];
            })->all(),
            'permissions' => RoleGroupPermission::query()->where('role_group_permission_type', RoleType::PLUGIN)->orderBy('id')->get()
                ->map(function ($p) {
                    $list = (array)$p->permissions;
                    sort($list);
                    return [intval($p->role_group_id), intval($p->role_group_target_id), $list];
                })->filter(function ($row) {
                    return count($row[2]) > 0;
                })->values()->all(),
        ];
    }

    public function testTheUpdateKeepsWhatTheSiteHad(): void
    {
        $migration = require base_path('vendor/exceedone/exment/database/migrations/2026_11_23_000001_add_feature_management.php');
        $plugins = $this->pluginState();
        $logTable = config('admin.database.operation_log_table', 'admin_operation_log');
        $prefix = trim(strval(config('admin.route.prefix')), '/');
        $run = function () use ($migration) {
            DB::table('systems')->where('system_name', 'features')->delete();
            $migration->up();
            System::clearRequestSession();
            Features::reset();
        };

        // no log at all (not written, or removed): taken as used (the safe side)
        DB::table($logTable)->delete();
        $run();
        $this->assertTrue(Features::enabled(Features::STUDIO));

        // a menu alone (an update adds it) does not make Studio on
        DB::table($logTable)->insert(['user_id' => 1, 'path' => trim($prefix . '/dashboard', '/'), 'method' => 'GET', 'ip' => '127.0.0.1', 'input' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        $run();
        $this->assertFalse(Features::enabled(Features::STUDIO));
        $this->assertTrue(DB::table('admin_menu')->where('menu_type', 'system')->where('menu_name', 'feature')->exists());
        $this->assertSame($plugins, $this->pluginState(), 'the plugins stay as they are');

        // someone used Studio: it stays on
        DB::table($logTable)->insert(['user_id' => 1, 'path' => trim($prefix . '/studio', '/'), 'method' => 'GET', 'ip' => '127.0.0.1', 'input' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        $run();
        $this->assertTrue(Features::enabled(Features::STUDIO));
        $this->assertFalse(Features::isNew(Features::STUDIO));

        // the features the plugins had before stay on, for a plugin installed before the update
        $plugin = Plugin::query()->first();
        $this->assertNotNull($plugin);
        Plugin::query()->whereKey($plugin->id)->update(['created_at' => now()->subDays(10)]);
        System::clearRequestSession();
        $uri = strval($plugin->getOption('uri') ?: $plugin->plugin_name);
        $register = function () use ($uri) {
            Features::register($uri . '.old', ['label' => 'Old', 'existing' => true]);
            Features::register($uri . '.new', ['label' => 'New']);
        };
        $register();
        $this->assertTrue(Features::enabled($uri . '.old'));
        $this->assertFalse(Features::enabled($uri . '.new'));
        // a plugin installed after it: off
        Plugin::query()->whereKey($plugin->id)->update(['created_at' => now()->addDay()]);
        System::clearRequestSession();
        Features::reset();
        $register();
        $this->assertFalse(Features::enabled($uri . '.old'));

        // a second run changes nothing
        Features::save(['studio' => ['enabled' => false]]);
        $migration->up();
        System::clearRequestSession();
        $this->assertFalse(Features::enabled(Features::STUDIO));
        $this->assertSame(1, DB::table('admin_menu')->where('menu_type', 'system')->where('menu_name', 'feature')->count());

        // a new site: the migration writes "_since" there too; every plugin comes after it
        $this->setFeatures(['_since' => now()->subDay()->toIso8601String()]);
        Plugin::query()->whereKey($plugin->id)->update(['created_at' => now()]);
        System::clearRequestSession();
        $register();
        $this->assertFalse(Features::enabled($uri . '.old'));
        $this->assertFalse(Features::enabled($uri . '.new'));

        // no "_since" (written by hand, restored from a backup): the safe side, what plugins had stays on
        $this->setFeatures(['studio' => ['enabled' => true, 'role_groups' => null, 'menu' => true]]);
        $register();
        $this->assertTrue(Features::enabled($uri . '.old'));
        $this->assertFalse(Features::enabled($uri . '.new'));

        // the migration of a new site (no menus yet) writes "_since" and the features it has ("_known": not new to it)
        DB::table('systems')->where('system_name', 'features')->delete();
        $menus = DB::table('admin_menu')->get()->map(function ($row) {
            return (array)$row;
        })->all();
        DB::table('admin_menu')->delete();
        $migration->up();
        DB::table('admin_menu')->insert($menus);
        System::clearRequestSession();
        Features::reset();
        $settings = Features::settings();
        $this->assertSame(['_since', '_known'], array_keys($settings));
        $this->assertSame(array_keys(Features::core()), $settings['_known']);
        $this->assertSame([], \Exceedone\Exment\Services\PluginDistribution\AdminNotices::newFeatures());
        $this->assertFalse(Features::enabled(Features::STUDIO));
    }

    public function testAFeatureOfAiNeedsTheAgreementToTheAiDataPolicyTheFirstTime(): void
    {
        $this->setFeatures([Features::MCP => ['enabled' => false, 'role_groups' => null, 'menu' => false]]);
        System::ai_policy_consents([]);
        System::clearCache();
        $user = $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->assertTrue(Features::isAi(Features::MCP));
        $this->assertFalse(Features::isAi(Features::STUDIO));

        // the page shows the policy and the check box
        $page = strval($this->get(admin_url('feature'))->assertOk()->getContent());
        $this->assertStringContainsString(Features::aiPolicyUrl(), $page);
        $this->assertStringContainsString('name="features[' . Features::MCP . '][ai_consent]"', $page);

        // turned on without the agreement: nothing saved
        $this->post(admin_url('feature'), ['features' => [Features::MCP => ['present' => '1', 'enabled' => '1', 'all' => '1']], 'complete' => '1'])->assertRedirect();
        System::clearRequestSession();
        Features::reset();
        $this->assertFalse(Features::setting(Features::MCP)['enabled']);
        $this->assertNull(Features::aiConsent(Features::MCP));

        // with it: saved, and who agreed and when kept
        $this->post(admin_url('feature'), ['features' => [Features::MCP => ['present' => '1', 'enabled' => '1', 'all' => '1', 'ai_consent' => '1']], 'complete' => '1'])->assertRedirect();
        System::clearRequestSession();
        System::clearCache();
        Features::reset();
        $this->assertTrue(Features::setting(Features::MCP)['enabled']);
        $consent = Features::aiConsent(Features::MCP);
        $this->assertNotNull($consent);
        $this->assertSame(intval($user->getUserId()), intval($consent['user_id']));
        $this->assertSame(Features::aiPolicyUrl(), $consent['url']);

        // off and on again: agreed once, not asked again
        $this->post(admin_url('feature'), ['features' => [Features::MCP => ['present' => '1', 'all' => '1']], 'complete' => '1'])->assertRedirect();
        $this->post(admin_url('feature'), ['features' => [Features::MCP => ['present' => '1', 'enabled' => '1', 'all' => '1']], 'complete' => '1'])->assertRedirect();
        System::clearRequestSession();
        Features::reset();
        $this->assertTrue(Features::setting(Features::MCP)['enabled']);
        $page = strval($this->get(admin_url('feature'))->assertOk()->getContent());
        $this->assertStringNotContainsString('name="features[' . Features::MCP . '][ai_consent]"', $page);
    }

    public function testThePolicyInTheLanguageOfTheUser(): void
    {
        $this->assertSame('https://exment.net/ai-data-policy/', Features::aiPolicyUrl('ja'));
        $this->assertSame('https://exment.net/en/ai-data-policy/', Features::aiPolicyUrl('en'));
        // a language without its page: the English one
        $this->assertSame('https://exment.net/en/ai-data-policy/', Features::aiPolicyUrl('vi'));
    }

    /**
     * The log of MCP keeps the calls on this site and sends nothing to an AI: turned on without an
     * agreement to the AI data policy. Feature management asks the agreement on the very features
     * the save asks it for: one of the category "ai" that says nothing shows the check box too.
     */
    public function testTheLogOfMcpNeedsNoAgreementAndTheRowsMatchTheSave(): void
    {
        $log = \Exceedone\Exment\Services\LogManagement\McpLogs::FEATURE;
        $this->setFeatures([$log => ['enabled' => false, 'role_groups' => null, 'menu' => false]]);
        System::ai_policy_consents([]);
        System::clearCache();
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->assertFalse(Features::isAi($log));

        $page = strval($this->get(admin_url('feature'))->assertOk()->getContent());
        $this->assertStringNotContainsString('name="features[' . $log . '][ai_consent]"', $page);

        $this->post(admin_url('feature'), ['features' => [$log => ['present' => '1', 'enabled' => '1', 'all' => '1']], 'complete' => '1'])->assertRedirect();
        System::clearRequestSession();
        Features::reset();
        $this->assertTrue(Features::setting($log)['enabled'], 'turned on without the agreement');
        $this->assertNull(Features::aiConsent($log));

        // a feature of the site in the category "ai" that does not say: asked, and the row shows the check box
        Features::register('exment_test_ai', ['label' => 'AI of the site', 'plugin' => false, 'category' => Features::CATEGORY_AI]);
        $this->assertTrue(Features::isAi('exment_test_ai'));
        $page = strval($this->get(admin_url('feature'))->assertOk()->getContent());
        $this->assertStringContainsString('name="features[exment_test_ai][ai_consent]"', $page);
        Features::reset();
    }
}
