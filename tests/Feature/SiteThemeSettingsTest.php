<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Site\Theme;
use Exceedone\Exment\Services\Site\ThemeSettings;
use Exceedone\Exment\Tests\TestDefine;

/**
 * ISS03027: the settings of a theme. theme.json "settings" names the values the site sets on the
 * appearance page; they are kept for each theme, checked by their type, and read by the views of
 * the theme with Theme::setting(). A child theme adds to its parent's settings.
 */
class SiteThemeSettingsTest extends FeatureTestBase
{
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
        config(['exment.site_theme' => null]);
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

    /**
     * @param array<string, mixed> $settings
     */
    protected function makeTheme(string $name, array $settings, string $parent = Theme::STANDARD): void
    {
        if (is_null($this->dir)) {
            $this->dir = sys_get_temp_dir() . '/exment-themes-' . bin2hex(random_bytes(4));
            mkdir($this->dir, 0700);
        }
        $folder = $this->dir . '/' . $name;
        mkdir($folder, 0700, true);
        file_put_contents($folder . '/theme.json', json_encode(['name' => $name, 'label' => 'Look ' . $name, 'areas' => ['site'], 'parent' => $parent, 'settings' => $settings]));
        $paths = config('exment.site_theme_paths', []);
        $paths[$name] = $folder;
        config(['exment.site_theme_paths' => $paths]);
    }

    protected function useTheme(string $name): void
    {
        $settings = Features::settings();
        $settings[Features::SITE_THEME] = ['enabled' => true, 'role_groups' => null, 'menu' => true];
        System::features($settings);
        System::site_theme($name);
        System::clearRequestSession();
        System::clearCache();
        Features::reset();
    }

    /** @return array<string, mixed> */
    protected function corporate(): array
    {
        return [
            'company_name' => ['type' => 'text', 'label' => '会社名', 'label_en' => 'Company name', 'default' => 'Example Inc.'],
            'footer_links' => ['type' => 'links', 'label' => 'フッターのリンク'],
            'accent' => ['type' => 'color', 'label' => '色', 'default' => '#0F4C81'],
            'show_badge' => ['type' => 'boolean', 'label' => 'バッジ'],
            'support_url' => ['type' => 'url', 'label' => 'サポート'],
            'Bad-Key' => ['type' => 'text'],
            'unknown_type' => ['type' => 'script'],
        ];
    }

    public function testTheDefinitionsAndTheDefaults(): void
    {
        $this->makeTheme('corp', $this->corporate());
        $definitions = ThemeSettings::definitions('corp');
        $this->assertSame(['company_name', 'footer_links', 'accent', 'show_badge', 'support_url'], array_keys($definitions), 'a bad key and an unknown type are left out');
        $this->assertSame(
            ['company_name' => 'Example Inc.', 'footer_links' => [], 'accent' => '#0f4c81', 'show_badge' => false, 'support_url' => ''],
            ThemeSettings::values('corp')
        );
        // the standard theme has none
        $this->assertSame([], ThemeSettings::definitions(Theme::STANDARD));
    }

    public function testTheValuesAreCheckedByTheirType(): void
    {
        $this->makeTheme('corp', $this->corporate());
        ThemeSettings::save('corp', [
            'company_name' => str_repeat('あ', 300),
            'footer_links' => "会社案内 | https://example.com/about\nお問い合わせ | /contact\n危ない | javascript:alert(1)\nほかのホスト | //evil.example\nバックスラッシュ | /\\evil.example\nバックスラッシュ2 | https://example.com\\@evil.example\n名前だけ |\n",
            'accent' => 'red; background:url(x)',
            'show_badge' => '1',
            'support_url' => 'data:text/html,hi',
            'not_a_setting' => 'dropped',
        ]);
        $values = ThemeSettings::values('corp');
        $this->assertSame(ThemeSettings::MAX_TEXT, mb_strlen($values['company_name']));
        $this->assertSame([['label' => '会社案内', 'url' => 'https://example.com/about'], ['label' => 'お問い合わせ', 'url' => '/contact']], $values['footer_links']);
        $this->assertSame('', $values['accent']);
        $this->assertTrue($values['show_badge']);
        $this->assertSame('', $values['support_url']);
        $this->assertArrayNotHasKey('not_a_setting', $values);
        $this->assertArrayNotHasKey('not_a_setting', (array) (json_decode(strval(json_encode(System::site_theme_settings())), true)['corp'] ?? []));

        // a value of another type saved by hand is checked again when read
        System::site_theme_settings(['corp' => ['footer_links' => 'not a list', 'accent' => '#ABC', 'company_name' => ['x']]]);
        System::clearCache();
        $values = ThemeSettings::values('corp');
        $this->assertSame([], $values['footer_links']);
        $this->assertSame('#abc', $values['accent']);
        $this->assertSame('', $values['company_name']);
    }

    public function testAChildAddsToItsParentAndEachThemeKeepsItsOwnValues(): void
    {
        $this->makeTheme('corp', $this->corporate());
        $this->makeTheme('corp_child', ['company_name' => ['type' => 'text', 'default' => 'Child Ltd.'], 'tagline' => ['type' => 'textarea']], 'corp');
        $this->assertSame(['company_name', 'footer_links', 'accent', 'show_badge', 'support_url', 'tagline'], array_keys(ThemeSettings::definitions('corp_child')));
        $this->assertSame('Child Ltd.', ThemeSettings::values('corp_child')['company_name']);

        ThemeSettings::save('corp', ['company_name' => 'Parent']);
        ThemeSettings::save('corp_child', ['company_name' => 'Child', 'tagline' => "line 1\nline 2"]);
        $this->assertSame('Parent', ThemeSettings::values('corp')['company_name']);
        $this->assertSame('Child', ThemeSettings::values('corp_child')['company_name']);
        $this->assertSame("line 1\nline 2", ThemeSettings::values('corp_child')['tagline']);

        // the views read the values of the theme used
        $this->useTheme('corp_child');
        $this->assertSame('Child', Theme::setting('company_name'));
        $this->assertSame('none', Theme::setting('no_such_setting', 'none'));
    }

    public function testTheAppearancePageSetsThem(): void
    {
        $this->makeTheme('corp', $this->corporate());
        $this->useTheme('corp');
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));

        $html = strval($this->get(admin_url('appearance'))->assertStatus(200)->getContent());
        $this->assertStringContainsString(exmtrans('appearance.settings.header', ['name' => 'Look corp']), $html);
        $this->assertStringContainsString('name="company_name"', $html);
        $this->assertStringContainsString('name="footer_links"', $html);

        $this->post(admin_urls('appearance', 'settings'), ['company_name' => 'Saved Co.', 'footer_links' => 'Top | /', 'show_badge' => '0'])
            ->assertRedirect(admin_url('appearance'));
        System::clearCache();
        $this->assertSame('Saved Co.', Theme::setting('company_name'));
        $this->assertSame([['label' => 'Top', 'url' => '/']], Theme::setting('footer_links'));

        // the links are shown again as their lines
        $html = strval($this->get(admin_url('appearance'))->assertStatus(200)->getContent());
        $this->assertStringContainsString('Top | /', $html);
    }

    public function testNoBoxForAThemeWithoutSettings(): void
    {
        $this->useTheme(Theme::STANDARD);
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $html = strval($this->get(admin_url('appearance'))->assertStatus(200)->getContent());
        $this->assertStringNotContainsString('name="company_name"', $html);
        $this->assertStringNotContainsString(admin_urls('appearance', 'settings'), $html);
    }
}
