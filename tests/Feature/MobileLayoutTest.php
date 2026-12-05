<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\MobileLayout;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * Phones and tablets with the modern design (ISS00357, stage 4): off at first (no class, no
 * files); on, <body> gets "exm-mobile" with the stylesheet and the script; only with the modern
 * design. The stylesheet changes only widths below 768px.
 */
class MobileLayoutTest extends FeatureTestBase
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
        Features::save([MobileLayout::FEATURE => ['enabled' => $on, 'role_groups' => null]]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
    }

    protected function page(): string
    {
        System::clearRequestSession();
        return strval($this->get(admin_url())->getContent());
    }

    public function testOffAtFirst(): void
    {
        $page = $this->page();
        $this->assertDoesNotMatchRegularExpression('/<body[^>]*class="[^"]*\bexm-mobile\b/', $page);
        $this->assertStringNotContainsString('modern-mobile.css', $page);
        $this->assertStringNotContainsString('mobile-layout.js', $page);
    }

    public function testOnWithTheModernDesignOnly(): void
    {
        $this->turn(true);
        $this->assertTrue(MobileLayout::on());
        $page = $this->page();
        $this->assertMatchesRegularExpression('/<body[^>]*class="[^"]*\bexm-mobile\b/', $page);
        $this->assertStringContainsString('modern-mobile.css', $page);
        $this->assertStringContainsString('mobile-layout.js', $page);

        // the classic design: never
        config(['exment.ui_design' => 'classic']);
        $this->assertFalse(MobileLayout::on());
        $page = $this->page();
        // (the list of the files of a page is kept between the requests of one test: the class only)
        $this->assertDoesNotMatchRegularExpression('/<body[^>]*class="[^"]*\bexm-mobile\b/', $page);
    }

    public function testTheStylesheetIsForNarrowScreensOnly(): void
    {
        $css = strval(file_get_contents(exment_package_path('public/vendor/exment/css/modern-mobile.css')));
        // every rule is inside the one block for below 768px, and only for <body class="exm-mobile">
        $body = trim(preg_replace('#/\*.*?\*/#s', '', $css) ?? '');
        $this->assertStringStartsWith('@media (max-width: 767px) {', $body);
        $this->assertSame(1, substr_count($body, '@media'));
        preg_match_all('/(^|[{}])\s*([^{}@]+)\{/', $body, $m);
        foreach ($m[2] as $selector) {
            foreach (explode(',', $selector) as $one) {
                $this->assertStringStartsWith('body.exm-mobile', trim($one), 'only for exm-mobile: ' . trim($one));
            }
        }
    }
}
