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
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The dashboard made at the install (Services\DashboardGuide):
 * - the boxes "Guidelines" and "Exment News" are for the system administrators; the other
 *   users do not get them there (the other boxes stay), and get them on any other dashboard;
 * - a system administrator of a site with no table of its own gets "3 ways to start" at the
 *   top of "Guidelines", each with one link.
 *
 * What a test writes (boxes, feature settings, the flags of the tables) is rolled back.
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
        config(['exment.features_locked' => '', 'exment.dashboard_guide_for_all' => false]);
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

    /** No table of the site's own: every table is one of Exment's. */
    protected function noOwnTables(): void
    {
        \DB::table(SystemTableName::CUSTOM_TABLE)->update(['system_flg' => 1]);
        $this->clear();
    }

    public function testAnOrdinaryUserDoesNotGetGuidelinesAndNewsOnTheDefaultDashboard(): void
    {
        [$dashboard, $guideline, $news, $other] = $this->dashboardWithBoxes(DashboardGuide::DEFAULT_DASHBOARD);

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

        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->openDashboard($dashboard)
            ->assertSee($this->drawn($guideline), false)
            ->assertSee($this->drawn($news), false);
        $body = strval($this->boxBody($guideline));
        $this->assertStringContainsString(e(exmtrans('dashboard.guideline.intro')), $body);
        // "3 ways to start" is for the system administrators
        $this->assertStringNotContainsString('exm-first-steps', $body);
    }

    public function testTheConfigShowsThemToEveryoneAsBefore(): void
    {
        [$dashboard, $guideline, $news] = $this->dashboardWithBoxes(DashboardGuide::DEFAULT_DASHBOARD);
        config(['exment.dashboard_guide_for_all' => true]);

        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->openDashboard($dashboard)
            ->assertSee($this->drawn($guideline), false)
            ->assertSee($this->drawn($news), false);
        $this->assertStringContainsString(e(exmtrans('dashboard.guideline.intro')), strval($this->boxBody($guideline)));
    }

    public function testASiteWithTablesHasNoThreeWays(): void
    {
        [, $guideline] = $this->dashboardWithBoxes(DashboardGuide::DEFAULT_DASHBOARD);

        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->assertTrue(DashboardGuide::hasOwnTables(), 'the test data has tables of its own');
        $this->assertSame([], DashboardGuide::firstSteps());
        $body = strval($this->boxBody($guideline));
        $this->assertStringContainsString(e(exmtrans('dashboard.guideline.intro')), $body);
        $this->assertStringNotContainsString('exm-first-steps', $body);
    }

    public function testAnAdministratorOfAnEmptySiteGetsThreeWaysThatLeadToFeatureManagement(): void
    {
        [, $guideline] = $this->dashboardWithBoxes(DashboardGuide::DEFAULT_DASHBOARD);
        $this->noOwnTables();
        Features::save([
            Features::STUDIO => ['enabled' => false, 'role_groups' => null],
            Features::MCP => ['enabled' => false, 'role_groups' => null],
            Features::MCP_BUILD => ['enabled' => false, 'role_groups' => null],
        ]);
        $this->clear();

        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->assertFalse(DashboardGuide::hasOwnTables());
        $body = strval($this->boxBody($guideline));
        $this->assertStringContainsString('exm-first-steps', $body);
        $this->assertStringContainsString(e(exmtrans('dashboard.first_steps.title')), $body);
        $this->assertSame([
            'pack' => admin_url('feature') . '#core',
            'studio' => admin_url('feature') . '#core',
            'ai' => admin_url('feature') . '#ai',
        ], $this->stepLinks($body));
        // the guidelines themselves stay under it
        $this->assertStringContainsString(e(exmtrans('dashboard.guideline.intro')), $body);

        // an ordinary user never gets it (here: by the address of the box on another dashboard)
        [, $elsewhere] = $this->dashboardWithBoxes('s14_another_dashboard');
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->assertStringNotContainsString('exm-first-steps', strval($this->boxBody($elsewhere)));
    }

    public function testTheWaysThatAreOnLeadToTheirScreens(): void
    {
        [, $guideline] = $this->dashboardWithBoxes(DashboardGuide::DEFAULT_DASHBOARD);
        $this->noOwnTables();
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
        $this->assertSame($expected, $this->stepLinks(strval($this->boxBody($guideline))));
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
