<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\IconSet;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * One set of icons for the modern design (ISS00357, stage 3): off at first (Font Awesome, no class,
 * no stylesheet); on, <body> gets "exm-icons-lucide" and icons-lucide.css is loaded after modern.css;
 * never with the classic design. The stylesheet: each Font Awesome name has its Lucide icon, and the
 * license of Lucide is in it.
 */
class IconSetTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        config(['exment.features_locked' => '', 'exment.ui_design' => 'modern']);
        $this->turn(false);
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1));
    }

    protected function tearDown(): void
    {
        $this->turn(false);
        parent::tearDown();
    }

    protected function turn(bool $on): void
    {
        Features::save([IconSet::FEATURE => ['enabled' => $on, 'role_groups' => null]]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
    }

    protected function page(): string
    {
        System::clearRequestSession();
        return strval($this->get(admin_url())->getContent());
    }

    protected function bodyClass(string $html): string
    {
        $this->assertSame(1, preg_match('/<body class="([^"]*)"/', $html, $m));
        return strval($m[1] ?? '');
    }

    public function testOffAtFirst(): void
    {
        $this->assertFalse(IconSet::on());
        $html = $this->page();
        $this->assertStringNotContainsString(IconSet::CLASS_LUCIDE, $this->bodyClass($html));
        $this->assertStringNotContainsString(IconSet::STYLESHEET, $html);
    }

    public function testOnForTheWholeSite(): void
    {
        $this->turn(true);
        $this->assertTrue(IconSet::on());
        $html = $this->page();
        $this->assertStringContainsString(IconSet::CLASS_LUCIDE, $this->bodyClass($html));
        $this->assertStringContainsString(IconSet::STYLESHEET, $html);
        // after modern.css, so that its rules are the last
        $this->assertGreaterThan(strpos($html, 'vendor/exment/css/modern.css'), strpos($html, IconSet::STYLESHEET));
    }

    public function testNeverWithTheClassicDesign(): void
    {
        $this->turn(true);
        config(['exment.ui_design' => 'classic']);
        $this->assertFalse(IconSet::on());
        $html = $this->page();
        $this->assertStringNotContainsString(IconSet::CLASS_LUCIDE, $this->bodyClass($html));
        $this->assertStringNotContainsString(IconSet::STYLESHEET, $html);
    }

    public function testTheStylesheet(): void
    {
        $css = strval(file_get_contents(dirname(__DIR__, 2) . '/public/' . IconSet::STYLESHEET));
        // the license of Lucide (ISC) goes with it
        $this->assertStringContainsString('ISC License', $css);
        // the icons used most in Exment's own pages each have their Lucide icon
        foreach (['trash', 'plus', 'check', 'times', 'search', 'eye', 'cog', 'lock', 'download', 'table', 'copy', 'list', 'info-circle', 'exclamation-triangle', 'bell', 'user', 'home', 'edit', 'pencil', 'filter', 'spinner'] as $name) {
            $this->assertMatchesRegularExpression('/\.' . IconSet::CLASS_LUCIDE . ' \.fa-' . preg_quote($name, '/') . '::before[^{]*\{ --exm-lu: url\("data:image\/svg\+xml,/', $css, $name);
        }
        // every icon has its value, and nothing breaks the data in the URLs
        preg_match_all('/url\("([^"]*)"\)/', $css, $urls);
        $this->assertGreaterThan(150, count($urls[1]));
        foreach ($urls[1] as $url) {
            $this->assertStringStartsWith('data:image/svg+xml,%3Csvg', $url);
            $this->assertStringNotContainsString('#', $url);
            $this->assertStringEndsWith('%3C/svg%3E', $url);
        }
        $body = strval(preg_replace('/\/\*.*?\*\//s', '', $css));
        // on screens only: printed, the icons are Font Awesome (the backgrounds are often not printed)
        $this->assertStringStartsWith('@media screen {', trim($body));
        $this->assertSame(1, substr_count($body, '@media screen'));
        $this->assertStringNotContainsString('@media print', $body);
        // the high contrast of Windows (forced colors): drawn in the color of the text there
        $this->assertMatchesRegularExpression('/@media \(forced-colors: active\) \{[^}]*forced-color-adjust: none;\s*background-color: CanvasText;/s', $body);
        // the note for a site with a Content-Security-Policy
        $this->assertStringContainsString('img-src data:', $css);
        // only under the class of <body>: off, nothing changes
        foreach (preg_split('/\}\s*/', strval(preg_replace('/@media[^{]*\{/', '', $body))) ?: [] as $rule) {
            if (trim($rule) === '') {
                continue;
            }
            foreach (explode(',', strval(strstr($rule, '{', true))) as $selector) {
                $this->assertStringStartsWith('.' . IconSet::CLASS_LUCIDE . ' ', trim($selector));
            }
        }
    }
}
