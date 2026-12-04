<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Site\Theme;
use Exceedone\Exment\Tests\TestDefine;

/**
 * ISS03027: the values a theme lets the administrators set (theme.json "settings"), saved on
 * Appearance and read by the views of the theme with Theme::setting().
 */
class ThemeSettingsTest extends FeatureTestBase
{
    /** as the screens send it: a page that refuses answers without ending the process */
    protected const AJAX = ['X-Requested-With' => 'XMLHttpRequest'];

    /** @var array<string, mixed> */
    protected $featuresBefore = [];

    /** @var mixed */
    protected $themeBefore = null;

    /** @var mixed */
    protected $settingsBefore = null;

    /** @var string|null */
    protected $dir = null;

    protected function setUp(): void
    {
        parent::setUp();
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
        $this->featuresBefore = Features::settings();
        unset($this->featuresBefore[Features::SITE_THEME]);
        $this->themeBefore = System::site_theme();
        $this->settingsBefore = System::site_theme_settings();
    }

    protected function tearDown(): void
    {
        Theme::reset();
        System::site_theme($this->themeBefore);
        System::site_theme_settings($this->settingsBefore);
        System::features($this->featuresBefore);
        System::clearRequestSession();
        System::clearCache();
        Features::reset();
        if (!is_null($this->dir)) {
            \File::deleteDirectory($this->dir);
        }
        parent::tearDown();
    }

    public function testTheDefinitionsOfAThemeAndItsParent(): void
    {
        $this->makeTheme('settings_parent', Theme::STANDARD, [
            'company' => ['type' => 'text', 'label' => 'Company', 'label_ja' => '会社名', 'default' => 'Example Inc.'],
            'footer_links' => ['type' => 'links', 'label' => 'Links'],
            'Bad-Key' => ['type' => 'text'],
            'unknown' => ['type' => 'color'],
            // the form of the Corporate theme of 7.3.3: a list of values, not a definition
            'old_links' => [['label' => 'Privacy', 'url' => '#']],
        ]);
        $this->makeTheme('settings_child', 'settings_parent', [
            'company' => ['type' => 'text', 'label' => 'Company name', 'default' => 'Child Inc.'],
            'note' => ['type' => 'textarea'],
        ]);
        $definitions = Theme::settingDefinitions('settings_child');
        $this->assertSame(['company', 'footer_links', 'note'], array_keys($definitions));
        $this->assertSame('Company name', $definitions['company']['label'], 'the child is over its parent');
        $this->assertSame('note', $definitions['note']['label'], 'no label: the key');

        $values = Theme::settings('settings_child');
        $this->assertSame('Child Inc.', $values['company']);
        $this->assertSame([], $values['footer_links']);
        $this->assertSame('', $values['note']);
    }

    public function testValuesAreCleanedForTheirType(): void
    {
        $this->assertSame('a b', Theme::cleanSetting('text', "a\nb"));
        $this->assertSame(200, mb_strlen(Theme::cleanSetting('text', str_repeat('あ', 300))));
        $this->assertSame("line 1\nline 2", Theme::cleanSetting('textarea', "line 1\r\nline 2"));
        $this->assertSame('', Theme::cleanSetting('text', ['an array']));

        $this->assertSame('https://exment.net/', Theme::cleanSetting('url', 'https://exment.net/'));
        $this->assertSame('/admin/data', Theme::cleanSetting('url', '/admin/data'));
        $this->assertSame('#top', Theme::cleanSetting('url', '#top'));
        foreach (['javascript:alert(1)', '//evil.example', '/\\evil.example', 'https://a b', 'https://x"onmouseover', 'ftp://x', 'data:text/html,x', 'http://'] as $bad) {
            $this->assertSame('', Theme::cleanSetting('url', $bad), $bad);
        }

        $links = Theme::cleanSetting('links', [
            ['label' => 'Exment', 'url' => 'https://exment.net/'],
            ['label' => '', 'url' => 'https://exment.net/'],
            ['label' => 'Bad', 'url' => 'javascript:alert(1)'],
            'not a link',
        ]);
        $this->assertSame([['label' => 'Exment', 'url' => 'https://exment.net/']], $links);
        $many = array_fill(0, 15, ['label' => 'x', 'url' => '/x']);
        $this->assertCount(Theme::SETTING_TYPES['links'], Theme::cleanSetting('links', $many));

        $parsed = Theme::parseLinks("Exment | https://exment.net/\nno bar\nA | B | /path\r\n");
        $this->assertSame([['label' => 'Exment', 'url' => 'https://exment.net/'], ['label' => 'A | B', 'url' => '/path']], $parsed);
        $this->assertSame("Exment | https://exment.net/\nA | B | /path", Theme::formatLinks($parsed));
    }

    public function testTheSettingsAreSavedOnAppearanceForTheActiveTheme(): void
    {
        $this->makeTheme('settings_saved', Theme::STANDARD, [
            'company' => ['type' => 'text', 'default' => 'Example Inc.'],
            'footer_links' => ['type' => 'links'],
            'site' => ['type' => 'url'],
        ]);
        $this->useFeature(true);
        System::site_theme('settings_saved');
        System::clearCache();
        $this->asAdmin();

        $page = $this->get(admin_url('appearance'), static::AJAX);
        $page->assertStatus(200);
        $page->assertSee('name="settings[company]"', false);
        $page->assertSee('Example Inc.');

        $this->post(admin_urls('appearance', 'settings'), ['settings' => [
            'company' => 'ACME & Sons',
            'footer_links' => "Home | /\nBad | javascript:alert(1)\nExment | https://exment.net/",
            'site' => 'javascript:alert(1)',
            'not_a_setting' => 'x',
        ]], static::AJAX)->assertRedirect(admin_url('appearance'));
        System::clearCache();
        System::clearRequestSession();

        $this->assertSame('ACME & Sons', Theme::setting('company'));
        $this->assertSame([['label' => 'Home', 'url' => '/'], ['label' => 'Exment', 'url' => 'https://exment.net/']], Theme::setting('footer_links'));
        $this->assertSame('', Theme::setting('site'));
        $this->assertSame('fallback', Theme::setting('not_a_setting', 'fallback'));
        $stored = json_decode(strval(json_encode(System::site_theme_settings())), true);
        $this->assertArrayNotHasKey('not_a_setting', $stored['settings_saved']);

        // a field not sent keeps its value; the page writes the values escaped
        $this->post(admin_urls('appearance', 'settings'), ['settings' => ['site' => 'https://example.com/']], static::AJAX);
        System::clearCache();
        System::clearRequestSession();
        $this->assertSame('ACME & Sons', Theme::setting('company'));
        $this->assertSame('https://example.com/', Theme::setting('site'));

        // a value with markup (saved by a plugin, say) is kept as text and written escaped
        Theme::saveSettings('settings_saved', ['company' => 'ACME <b>Co</b>']);
        System::clearCache();
        System::clearRequestSession();
        $this->assertSame('ACME <b>Co</b>', Theme::setting('company'));
        $page = $this->get(admin_url('appearance'), static::AJAX);
        $page->assertSee('ACME &lt;b&gt;Co&lt;/b&gt;', false);
        $page->assertDontSee('ACME <b>Co</b>', false);
    }

    public function testTheValuesAViewMayUse(): void
    {
        $this->makeTheme('settings_values', Theme::STANDARD, [
            'footer_links' => ['type' => 'links', 'default' => [['label' => 'Privacy', 'url' => '/privacy']]],
        ]);
        $this->useFeature(true);
        System::site_theme('settings_values');
        System::clearCache();
        $values = Theme::values();
        $this->assertSame(['site_name', 'site_name_short', 'logo', 'logo_mini', 'year', 'settings'], array_keys($values));
        $this->assertSame(strval(System::site_name()), $values['site_name']);
        $this->assertSame(date('Y'), $values['year']);
        $this->assertSame([['label' => 'Privacy', 'url' => '/privacy']], $values['settings']['footer_links']);
    }

    public function testOnlyTheSystemAdministratorsSave(): void
    {
        $this->makeTheme('settings_admin', Theme::STANDARD, ['company' => ['type' => 'text']]);
        $this->useFeature(true);
        System::site_theme('settings_admin');
        System::clearCache();
        System::clearRequestSession();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1));
        $response = $this->post(admin_urls('appearance', 'settings'), ['settings' => ['company' => 'x']], static::AJAX);
        $this->assertNotSame(302, $response->getStatusCode());
        System::clearCache();
        $this->assertSame('', Theme::settings('settings_admin')['company']);
    }

    public function testAThemeWithoutSettingsShowsNoBox(): void
    {
        $this->useFeature(true);
        System::site_theme(null);
        System::clearCache();
        $this->asAdmin();
        $this->assertSame([], Theme::settingDefinitions(Theme::STANDARD));
        $this->get(admin_url('appearance'), static::AJAX)->assertStatus(200)->assertDontSee('exment-appearance-settings', false);
    }

    protected function asAdmin(): void
    {
        System::clearRequestSession();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    /**
     * @param array<string, mixed> $settings
     */
    protected function makeTheme(string $name, string $parent, array $settings): void
    {
        if (is_null($this->dir)) {
            $this->dir = sys_get_temp_dir() . '/exment-themes-' . bin2hex(random_bytes(4));
            mkdir($this->dir, 0700);
        }
        $folder = $this->dir . '/' . $name;
        mkdir($folder, 0700, true);
        file_put_contents($folder . '/theme.json', json_encode(['name' => $name, 'label' => 'Test ' . $name, 'areas' => ['site'], 'parent' => $parent, 'settings' => $settings]));
        $paths = config('exment.site_theme_paths', []);
        $paths[$name] = $folder;
        config(['exment.site_theme_paths' => $paths]);
        Theme::reset();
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
