<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Controllers\AppearanceController;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Site\AreaMap;
use Exceedone\Exment\Services\Site\Theme;
use Exceedone\Exment\Tests\TestDefine;

/**
 * ISS03011 stage 1 (5): Appearance. The system administrators choose the theme of the site;
 * the server can decide it instead (EXMENT_SITE_THEME). Only with the feature "site_theme".
 */
class SiteAppearanceTest extends FeatureTestBase
{
    /** @var array<string, mixed> */
    protected $featuresBefore = [];

    /** @var mixed */
    protected $themeBefore = null;

    /** @var string|null */
    protected $dir = null;

    protected function setUp(): void
    {
        parent::setUp();
        // the settings as they are in the database, not as a test before left them in the cache
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
        $this->featuresBefore = Features::settings();
        // a test before that stopped half way may have left the feature on: off at the start
        unset($this->featuresBefore[Features::SITE_THEME]);
        $this->themeBefore = System::site_theme();
    }

    protected function tearDown(): void
    {
        Theme::reset();
        System::site_theme($this->themeBefore);
        System::features($this->featuresBefore);
        System::clearRequestSession();
        System::clearCache();
        Features::reset();
        if (!is_null($this->dir)) {
            \File::deleteDirectory($this->dir);
        }
        parent::tearDown();
    }

    public function testAppearanceIsASettingAndOffAtFirst(): void
    {
        $this->assertSame(AreaMap::ADMIN, AreaMap::areaOfPath(trim(strval(parse_url(admin_url('appearance'), PHP_URL_PATH)), '/')));
        $this->useFeature(false);
        $this->asAdmin();
        $response = $this->get(admin_url('appearance'), ['X-Requested-With' => 'XMLHttpRequest']);
        $this->assertNotSame(200, $response->getStatusCode(), 'the feature off: no page');
    }

    public function testTheThemesAreListedAndOneIsChosen(): void
    {
        $this->makeTheme('testlook');
        $this->useFeature(true);
        $this->asAdmin();
        config(['exment.site_theme' => null]);

        $themes = Theme::available();
        $this->assertSame(Theme::STANDARD, array_key_first($themes), 'standard first');
        $this->assertArrayHasKey('testlook', $themes);
        $this->assertSame(Theme::STANDARD, Theme::activeName());

        $this->post(admin_urls('appearance', 'theme'), ['theme' => 'testlook'])->assertRedirect(admin_url('appearance'));
        System::clearCache();
        $this->assertSame('testlook', System::site_theme());
        $this->assertSame('testlook', Theme::activeName());

        // back to standard: nothing kept
        $this->post(admin_urls('appearance', 'theme'), ['theme' => Theme::STANDARD]);
        System::clearCache();
        $this->assertNull(System::site_theme());
        $this->assertSame(Theme::STANDARD, Theme::activeName());

        // not a theme: refused
        $this->post(admin_urls('appearance', 'theme'), ['theme' => '../../etc']);
        System::clearCache();
        $this->assertNull(System::site_theme());
    }

    public function testAThemeThatIsGoneFallsBackToStandard(): void
    {
        $this->useFeature(true);
        config(['exment.site_theme' => null]);
        System::site_theme('not-there');
        System::clearCache();
        $this->assertSame(Theme::STANDARD, Theme::activeName());
    }

    public function testTheServerDecides(): void
    {
        $this->makeTheme('testlook');
        $this->useFeature(true);
        $this->asAdmin();
        config(['exment.site_theme' => 'testlook']);
        $this->assertSame('testlook', Theme::forcedName());
        $this->assertSame('testlook', Theme::activeName());

        $this->post(admin_urls('appearance', 'theme'), ['theme' => Theme::STANDARD]);
        System::clearCache();
        $this->assertNull(System::site_theme(), 'not saved while the server decides');
    }

    public function testOnlyTheSystemAdministrators(): void
    {
        $this->makeTheme('testlook');
        $this->useFeature(true);
        config(['exment.site_theme' => null]);
        System::clearRequestSession();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER2));
        $response = $this->post(admin_urls('appearance', 'theme'), ['theme' => 'testlook'], ['X-Requested-With' => 'XMLHttpRequest']);
        $this->assertNotSame(302, $response->getStatusCode());
        System::clearCache();
        $this->assertNull(System::site_theme());
    }

    public function testTheLookIsSavedOnAppearance(): void
    {
        $before = ['site_skin' => System::site_skin(), 'site_layout' => System::site_layout(), 'ui_design' => System::ui_design()];
        try {
            $this->useFeature(true);
            $this->asAdmin();
            $this->post(admin_urls('appearance', 'design'), ['site_skin' => 'skin-red', 'site_layout' => 'layout_mini', 'ui_design' => 'classic'])
                ->assertRedirect(admin_url('appearance'));
            System::clearCache();
            $this->assertSame('skin-red', System::site_skin());
            $this->assertSame('layout_mini', System::site_layout());
            $this->assertSame('classic', System::ui_design());

            // a value that is not one of the choices is not saved; a field not sent stays
            $this->post(admin_urls('appearance', 'design'), ['site_skin' => 'skin-<script>']);
            System::clearCache();
            $this->assertSame('skin-red', System::site_skin());
            $this->assertSame('layout_mini', System::site_layout());
        } finally {
            foreach ($before as $key => $value) {
                System::{$key}($value);
            }
            System::clearCache();
        }
    }

    public function testTheSystemSettingsDoNotEmptyTheLookWhileAppearanceIsUsed(): void
    {
        $before = ['site_skin' => System::site_skin(), 'site_layout' => System::site_layout(), 'ui_design' => System::ui_design(), 'site_name' => System::site_name()];
        try {
            System::site_skin('skin-green');
            System::site_layout('layout_mini');
            System::clearCache();
            $this->useFeature(true);
            $this->asAdmin();

            // the system settings without the fields of the look (they are on Appearance)
            $input = [];
            foreach (System::get_system_values(['initialize']) as $key => $value) {
                if (in_array($key, AppearanceController::DESIGN_KEYS, true)) {
                    continue;
                }
                $input[$key] = is_bool($value) ? ($value ? '1' : '0') : $value;
            }
            $input['site_name'] = 'Appearance test';
            $input['system_admin_users'] = System::system_admin_users();
            $this->post(admin_url('system'), $input);
            System::clearCache();
            $this->assertSame('Appearance test', System::site_name(), 'the system settings were saved');
            $this->assertSame('skin-green', System::site_skin(), 'the skin is kept');
            $this->assertSame('layout_mini', System::site_layout(), 'the layout is kept');
        } finally {
            foreach ($before as $key => $value) {
                System::{$key}($value);
            }
            System::clearCache();
        }
    }

    protected function asAdmin(): void
    {
        System::clearRequestSession();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function makeTheme(string $name): void
    {
        if (is_null($this->dir)) {
            $this->dir = sys_get_temp_dir() . '/exment-themes-' . bin2hex(random_bytes(4));
            mkdir($this->dir, 0700);
        }
        $folder = $this->dir . '/' . $name;
        mkdir($folder, 0700, true);
        file_put_contents($folder . '/theme.json', json_encode(['name' => $name, 'label' => 'Test look', 'areas' => ['site'], 'parent' => Theme::STANDARD]));
        $paths = config('exment.site_theme_paths', []);
        $paths[$name] = $folder;
        config(['exment.site_theme_paths' => $paths]);
    }

    protected function useFeature(bool $enabled): void
    {
        $settings = Features::settings();
        $settings[Features::SITE_THEME] = ['enabled' => $enabled, 'role_groups' => null, 'menu' => true];
        System::features($settings);
        System::clearRequestSession();
        System::clearCache();
        Features::reset();
    }
}
