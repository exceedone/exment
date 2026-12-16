<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\DashboardBoxType;
use Exceedone\Exment\Enums\DashboardType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\Dashboard;
use Exceedone\Exment\Model\DashboardBox;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\DashboardGuide;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The dashboard made at the install (Services\DashboardGuide):
 * - on a site installed with this version or later (the system setting written at the install),
 *   the boxes "Guidelines" and "Exment News" are for the system administrators; the other users
 *   do not get them there (the other boxes stay), and get them on any other dashboard;
 * - a site installed before (no value of the setting) shows them to everyone as before;
 * - the server may say either way (config exment.dashboard_guide_for_all);
 * - a system administrator of a site with no table of its own gets "3 ways to start" at the
 *   top of "Guidelines", each with one link.
 *
 * What a test writes or deletes (boxes, feature settings, the rows of the tables) is rolled back.
 */
class DashboardGuideTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected const ROW = 3;
    protected const OTHER_HTML = 's14-other-box-body';

    /** @var array<string, mixed> */
    protected $featureSettings = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        config(['exment.features_locked' => '', 'exment.dashboard_guide_for_all' => null]);
        $this->featureSettings = Features::settings();
        $this->clear();
    }

    protected function tearDown(): void
    {
        // as it was (the settings of the features are also rolled back with the transaction)
        System::features($this->featureSettings);
        $this->clear();
        parent::tearDown();
    }

    protected function clear(): void
    {
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
    }

    /**
     * A new PHP process serves every request in production; here every request gets new
     * controllers and an empty request cache.
     *
     * @param string $method
     * @param string $uri
     * @param array<mixed> $parameters
     * @param array<mixed> $cookies
     * @param array<mixed> $files
     * @param array<mixed> $server
     * @param string|null $content
     * @return TestResponse<Response>
     */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        foreach ($this->app['router']->getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }
        System::clearRequestSession();
        return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
    }

    protected function login(string $id): void
    {
        $this->be(LoginUser::findOrFail($id));
        System::clearRequestSession();
    }

    /**
     * A system dashboard with a row of three boxes: guidelines, news, and a box of HTML.
     *
     * @param string $name the name of the dashboard (made when the site has none of the name)
     * @return array{0: Dashboard, 1: DashboardBox, 2: DashboardBox, 3: DashboardBox} the user is the administrator after it
     */
    protected function dashboardWithBoxes(string $name): array
    {
        // made by a system administrator
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $dashboard = Dashboard::query()->withoutGlobalScopes()->where('dashboard_name', $name)->first();
        if (!isset($dashboard)) {
            $dashboard = new Dashboard();
            $dashboard->dashboard_type = DashboardType::SYSTEM;
            $dashboard->dashboard_name = $name;
            $dashboard->dashboard_view_name = $name;
            $dashboard->options = ['row1' => 0, 'row2' => 0, 'row3' => 0, 'row4' => 0];
        }
        $this->assertEquals(DashboardType::SYSTEM, $dashboard->dashboard_type);
        $options = is_array($dashboard->options) ? $dashboard->options : [];
        $options['row' . static::ROW] = 3;
        $dashboard->options = $options;
        $dashboard->save();
        DashboardBox::query()->where('dashboard_id', $dashboard->id)->where('row_no', static::ROW)->delete();

        $boxes = [];
        foreach ([['guideline', ['target_system_id' => 1]], ['news', ['target_system_id' => 2]], ['other', ['target_system_id' => 4, 'html' => static::OTHER_HTML]]] as $i => $item) {
            $box = new DashboardBox();
            $box->dashboard_id = $dashboard->id;
            $box->dashboard_box_type = DashboardBoxType::SYSTEM;
            $box->dashboard_box_view_name = 's14 ' . $item[0];
            $box->row_no = static::ROW;
            $box->column_no = $i + 1;
            $box->options = $item[1];
            $box->save();
            $boxes[] = $box;
        }
        $this->clear();
        return [$dashboard, $boxes[0], $boxes[1], $boxes[2]];
    }

    /**
     * @return TestResponse<Response>
     */
    protected function openDashboard(Dashboard $dashboard): TestResponse
    {
        return $this->get(admin_url('') . '?dashboard=' . $dashboard->suuid)->assertOk();
    }

    protected function boxBody(DashboardBox $box): ?string
    {
        $body = $this->get(admin_url('dashboardbox/html/' . $box->suuid))->assertOk()->json('body');
        return is_null($body) ? null : strval($body);
    }

    protected function drawn(DashboardBox $box): string
    {
        return 'data-suuid="' . $box->suuid . '"';
    }

    /**
     * The system setting "the guidelines and the news for the system administrators only".
     *
     * @param bool|null $value null: no value, as on a site installed before the setting existed
     */
    protected function adminOnlySetting(?bool $value): void
    {
        \DB::table('systems')->where('system_name', 'dashboard_guide_admin_only')->delete();
        $this->clear();
        if (!is_null($value)) {
            System::dashboard_guide_admin_only($value);
            $this->clear();
        }
    }

    protected function migrate(): void
    {
        $migration = require base_path('vendor/exceedone/exment/database/migrations/2027_04_03_000001_dashboard_guide_admin_only_on_new_sites.php');
        $migration->up();
        $this->clear();
    }

    /**
     * The tables as the installer leaves them. The database of the tests was installed by the
     * installer itself (the import of the system template), and the test data came after: the
     * rows of custom_tables up to "information" (the last table of the system template) are the
     * ones the install made, as it made them (their system flags too). The tables made after
     * without the system flag (the test data) are taken away here (rolled back with the test),
     * but for the ones to keep; the ones the install makes after the system template (LINE, the
     * safety check: with the system flag) stay, as on a real new site.
     *
     * @param string[] $keep the names of tables made after the install that stay
     */
    protected function tablesAsInstalled(array $keep = []): void
    {
        $information = \DB::table(SystemTableName::CUSTOM_TABLE)->where('table_name', 'information')->first();
        $this->assertNotNull($information, 'the install makes the table "information"');
        // what CI did not have in the first version of this test: the install makes this table
        // with system_flg = 0, so "no table without the system flag" is never true on a real site
        $this->assertSame(0, intval($information->system_flg));
        $installed = \DB::table(SystemTableName::CUSTOM_TABLE)->where('id', '<=', $information->id)->orderBy('id')->pluck('table_name')->all();
        // these rows are what the import of the installer made: the tables of system_template, in its order
        $json = json_decode(strval(file_get_contents(exment_package_path('system_template/config.json'))), true);
        $this->assertSame(array_column($json['custom_tables'], 'table_name'), $installed);

        Schema::disableForeignKeyConstraints();
        try {
            \DB::table(SystemTableName::CUSTOM_TABLE)->where('id', '>', $information->id)->where('system_flg', 0)->whereNotIn('table_name', $keep)->delete();
        } finally {
            Schema::enableForeignKeyConstraints();
        }
        $this->clear();
    }

    /** The body of the box "Guidelines" for the login user, as the box endpoint gives it. */
    protected function guidelineBody(): string
    {
        return strval((new \Exceedone\Exment\DashboardBoxItems\SystemItems\Guideline())->body());
    }

    public function testOnARealNewInstallTheAdministratorGetsTheThreeWaysUntilTheSiteHasATable(): void
    {
        Features::save([
            Features::STUDIO => ['enabled' => false, 'role_groups' => null],
            Features::MCP => ['enabled' => false, 'role_groups' => null],
            Features::MCP_BUILD => ['enabled' => false, 'role_groups' => null],
        ]);
        $this->clear();

        // the install, and one table somebody made: no guide
        $this->tablesAsInstalled([TestDefine::TESTDATA_TABLE_NAME_EDIT]);
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->assertTrue(DashboardGuide::hasOwnTables());
        $this->assertSame([], DashboardGuide::firstSteps());
        $this->assertStringNotContainsString('exm-first-steps', $this->guidelineBody());

        // the install alone: the guide, with its three links
        $this->tablesAsInstalled();
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->assertFalse(DashboardGuide::hasOwnTables(), 'the tables of the install are not tables of the site');
        $body = $this->guidelineBody();
        $this->assertStringContainsString('exm-first-steps', $body);
        $this->assertStringContainsString(e(exmtrans('dashboard.first_steps.title')), $body);
        $expected = ['pack' => admin_url('feature') . '#core', 'studio' => admin_url('feature') . '#core'];
        if (Features::aiEnabled()) {
            $expected['ai'] = admin_url('feature') . '#ai';
        }
        $this->assertSame($expected, $this->stepLinks($body));
        // the guidelines themselves stay under it
        $this->assertStringContainsString(e(exmtrans('dashboard.guideline.intro')), $body);

        // a user who is not a system administrator never gets it
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->assertFalse(DashboardGuide::isSystemAdministrator());
        $this->assertSame([], DashboardGuide::firstSteps());
        $this->assertStringNotContainsString('exm-first-steps', $this->guidelineBody());

        // a pack is in (Feature management imports its tables without the system flag,
        // FeaturePacks::installNow): no guide
        $this->tablesAsInstalled([TestDefine::TESTDATA_TABLE_NAME_EDIT]);
        \DB::table(SystemTableName::CUSTOM_TABLE)->where('table_name', TestDefine::TESTDATA_TABLE_NAME_EDIT)
            ->update(['table_name' => 'sales_customer', 'system_flg' => 0]);
        $this->clear();
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->assertTrue(DashboardGuide::hasOwnTables());
        $this->assertStringNotContainsString('exm-first-steps', $this->guidelineBody());
    }

    public function testTheTablesOfTheInstallAreReadFromTheTemplatesAndAPackIsATableOfTheSite(): void
    {
        $installed = DashboardGuide::installedTableNames();
        foreach (['document', 'comment', 'base_info', 'user', 'organization', 'mail_template', 'mail_send_log', 'information', 'system_logs'] as $name) {
            $this->assertContains($name, $installed);
        }
        // the tables of a pack are the site's: the guide goes away once a pack is in
        foreach (['sales_pack', 'asset_pack', 'hr_pack', 'request_pack', 'contract_pack', 'general_pack'] as $pack) {
            $json = json_decode(strval(file_get_contents(exment_package_path('templates/' . $pack . '/config.json'))), true);
            $names = array_column(is_array($json) ? ($json['custom_tables'] ?? []) : [], 'table_name');
            $this->assertNotEmpty($names, $pack);
            $this->assertSame([], array_values(array_intersect($names, $installed)), $pack);
        }
    }

    public function testASiteInstalledBeforeShowsThemToEveryoneAsBefore(): void
    {
        [$dashboard, $guideline, $news, $other] = $this->dashboardWithBoxes(DashboardGuide::DEFAULT_DASHBOARD);
        // no value of the setting: an update writes none
        $this->adminOnlySetting(null);
        $this->assertFalse(DashboardGuide::adminOnly());

        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->assertFalse(DashboardGuide::isSystemAdministrator());
        $this->openDashboard($dashboard)
            ->assertSee($this->drawn($guideline), false)
            ->assertSee($this->drawn($news), false)
            ->assertSee($this->drawn($other), false);
        $body = strval($this->boxBody($guideline));
        $this->assertStringContainsString(e(exmtrans('dashboard.guideline.intro')), $body);
        $this->assertStringNotContainsString('exm-first-steps', $body);
    }

    public function testTheUpdateOfASiteWritesNoSettingAndANewSiteGetsIt(): void
    {
        // a site updated: it has its menu
        $this->adminOnlySetting(null);
        $this->assertTrue(\DB::table('admin_menu')->exists());
        $this->migrate();
        $this->assertFalse(\DB::table('systems')->where('system_name', 'dashboard_guide_admin_only')->exists());
        $this->assertFalse(DashboardGuide::adminOnly());

        // a value an administrator chose is not touched
        $this->adminOnlySetting(false);
        $this->migrate();
        $this->assertFalse(DashboardGuide::adminOnly());

        // a new site: the migrations run before the system template makes the menu
        $this->adminOnlySetting(null);
        \DB::table('admin_menu')->delete();
        $this->migrate();
        $this->assertSame('1', strval(\DB::table('systems')->where('system_name', 'dashboard_guide_admin_only')->value('system_value')));
        $this->assertTrue(DashboardGuide::adminOnly());
    }

    public function testOnANewSiteAnOrdinaryUserDoesNotGetGuidelinesAndNewsOnTheDefaultDashboard(): void
    {
        [$dashboard, $guideline, $news, $other] = $this->dashboardWithBoxes(DashboardGuide::DEFAULT_DASHBOARD);
        $this->adminOnlySetting(true);

        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->assertFalse(DashboardGuide::isSystemAdministrator());
        $this->openDashboard($dashboard)
            ->assertDontSee($this->drawn($guideline), false)
            ->assertDontSee($this->drawn($news), false)
            // the other boxes stay
            ->assertSee($this->drawn($other), false);

        // asked for by its address: as a box that is not there
        $this->assertNull($this->boxBody($guideline));
        $this->assertNull($this->boxBody($news));
        $this->assertStringContainsString(static::OTHER_HTML, strval($this->boxBody($other)));
    }

    public function testASystemAdministratorGetsThemAsBefore(): void
    {
        [$dashboard, $guideline, $news, $other] = $this->dashboardWithBoxes(DashboardGuide::DEFAULT_DASHBOARD);
        $this->adminOnlySetting(true);

        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->assertTrue(DashboardGuide::isSystemAdministrator());
        $this->openDashboard($dashboard)
            ->assertSee($this->drawn($guideline), false)
            ->assertSee($this->drawn($news), false)
            ->assertSee($this->drawn($other), false);
        $this->assertStringContainsString(e(exmtrans('dashboard.guideline.intro')), strval($this->boxBody($guideline)));
    }

    public function testOnAnotherDashboardEveryoneGetsThem(): void
    {
        [$dashboard, $guideline, $news] = $this->dashboardWithBoxes('s14_another_dashboard');
        $this->adminOnlySetting(true);

        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->openDashboard($dashboard)
            ->assertSee($this->drawn($guideline), false)
            ->assertSee($this->drawn($news), false);
        $body = strval($this->boxBody($guideline));
        $this->assertStringContainsString(e(exmtrans('dashboard.guideline.intro')), $body);
        // "3 ways to start" is for the system administrators
        $this->assertStringNotContainsString('exm-first-steps', $body);
    }

    public function testTheServerSaysEitherWayWhateverTheSetting(): void
    {
        [$dashboard, $guideline, $news] = $this->dashboardWithBoxes(DashboardGuide::DEFAULT_DASHBOARD);

        // a new site that wants them for everyone
        $this->adminOnlySetting(true);
        config(['exment.dashboard_guide_for_all' => true]);
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->openDashboard($dashboard)
            ->assertSee($this->drawn($guideline), false)
            ->assertSee($this->drawn($news), false);
        $this->assertStringContainsString(e(exmtrans('dashboard.guideline.intro')), strval($this->boxBody($guideline)));

        // a site installed before that wants them for the system administrators only
        $this->adminOnlySetting(null);
        config(['exment.dashboard_guide_for_all' => false]);
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->openDashboard($dashboard)
            ->assertDontSee($this->drawn($guideline), false)
            ->assertDontSee($this->drawn($news), false);
        $this->assertNull($this->boxBody($guideline));

        // as a text, and not set
        config(['exment.dashboard_guide_for_all' => 'false']);
        $this->assertTrue(DashboardGuide::adminOnly());
        config(['exment.dashboard_guide_for_all' => 'true']);
        $this->assertFalse(DashboardGuide::adminOnly());
        config(['exment.dashboard_guide_for_all' => null]);
        $this->assertFalse(DashboardGuide::adminOnly(), 'not set: the setting (none here)');
        $this->adminOnlySetting(true);
        $this->assertTrue(DashboardGuide::adminOnly(), 'not set: the setting');
    }

    public function testTheSwitchIsOnTheSystemSettingAndTheManualLinkFollowsTheLanguage(): void
    {
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->get(admin_url('system') . '?advanced=1')->assertOk()
            ->assertSee('name="dashboard_guide_admin_only"', false)
            ->assertSee(exmtrans('system.dashboard_guide_admin_only'));

        // the manual: by the helper of the help links (the Japanese manual for ja), not a fixed address
        $locale = config('app.locale');
        try {
            foreach (['ja', 'en'] as $language) {
                config(['app.locale' => $language]);
                $html = view('exment::dashboard.system.guideline')->render();
                $this->assertStringContainsString('<a href="' . e(getManualUrl()) . '" target="_blank">', $html, $language);
            }
            config(['app.locale' => 'ja']);
            $this->assertStringContainsString('/ja', getManualUrl());
        } finally {
            config(['app.locale' => $locale]);
        }
    }

    public function testASiteWithTablesHasNoThreeWays(): void
    {
        [, $guideline] = $this->dashboardWithBoxes(DashboardGuide::DEFAULT_DASHBOARD);
        // whatever the setting: a site installed before, with its tables
        $this->adminOnlySetting(null);

        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->assertTrue(DashboardGuide::hasOwnTables(), 'the test data has tables of its own');
        $this->assertSame([], DashboardGuide::firstSteps());
        $body = strval($this->boxBody($guideline));
        $this->assertStringContainsString(e(exmtrans('dashboard.guideline.intro')), $body);
        $this->assertStringNotContainsString('exm-first-steps', $body);
    }

    public function testAnAdministratorOfAnEmptySiteGetsThreeWaysThatLeadToFeatureManagement(): void
    {
        $this->tablesAsInstalled();
        Features::save([
            Features::STUDIO => ['enabled' => false, 'role_groups' => null],
            Features::MCP => ['enabled' => false, 'role_groups' => null],
            Features::MCP_BUILD => ['enabled' => false, 'role_groups' => null],
        ]);
        $this->clear();

        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->assertFalse(DashboardGuide::hasOwnTables());
        $body = $this->guidelineBody();
        $this->assertStringContainsString('exm-first-steps', $body);
        $this->assertStringContainsString(e(exmtrans('dashboard.first_steps.title')), $body);
        $this->assertSame([
            'pack' => admin_url('feature') . '#core',
            'studio' => admin_url('feature') . '#core',
            'ai' => admin_url('feature') . '#ai',
        ], $this->stepLinks($body));
        // the guidelines themselves stay under it
        $this->assertStringContainsString(e(exmtrans('dashboard.guideline.intro')), $body);

        // an ordinary user never gets it
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->assertStringNotContainsString('exm-first-steps', $this->guidelineBody());
    }

    public function testTheWaysThatAreOnLeadToTheirScreens(): void
    {
        $this->tablesAsInstalled();
        Features::save([
            Features::STUDIO => ['enabled' => true, 'role_groups' => null],
            Features::API_KEYS => ['enabled' => true, 'role_groups' => null],
            Features::MCP => ['enabled' => true, 'role_groups' => null],
            Features::MCP_BUILD => ['enabled' => true, 'role_groups' => null],
        ]);
        $this->clear();

        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $expected = [
            'pack' => admin_url('feature') . '#core',
            'studio' => admin_url('studio/create'),
        ];
        // a site without the AI (EXMENT_AI_ENABLE=false) has no third way
        if (Features::aiEnabled()) {
            $this->assertTrue(Features::enabled(Features::MCP_BUILD));
            $expected['ai'] = admin_url('auth/api_keys');
        }
        $this->assertSame($expected, $this->stepLinks($this->guidelineBody()));
    }

    /**
     * @param string $body
     * @return array<string, string> the key of each way => the address of its link
     */
    protected function stepLinks(string $body): array
    {
        $links = [];
        preg_match_all('/<li class="exm-first-step" data-first-step="([a-z]+)"[^>]*>.*?<a href="([^"]*)">/su', $body, $matches, PREG_SET_ORDER);
        foreach ($matches as $m) {
            $this->assertSame(1, substr_count($m[0], '<a '), 'one link in a line');
            $links[$m[1]] = html_entity_decode($m[2]);
        }
        return $links;
    }
}
