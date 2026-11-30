<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\DarkMode;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The dark mode of the modern design (ISS00357, stage 2): off at first (no class, no stylesheet);
 * on, the page follows the OS by default (exm-dark-auto), or is dark (exm-dark) or light as the
 * user chooses in the personal settings; only with the modern design.
 */
class DarkModeTest extends FeatureTestBase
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
        Features::save([DarkMode::FEATURE => ['enabled' => $on, 'role_groups' => null]]);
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
        $this->assertStringNotContainsString('exm-dark', $page);
        $this->assertStringNotContainsString('modern-dark.css', $page);
    }

    public function testTheChoiceOfTheUser(): void
    {
        $this->turn(true);
        // following the OS by default
        $this->assertSame(DarkMode::AUTO, DarkMode::current());
        $page = $this->page();
        $this->assertStringContainsString('modern-dark.css', $page);
        $this->assertMatchesRegularExpression('/<body[^>]*class="[^"]*exm-dark-auto/', $page);

        DarkMode::save(DarkMode::DARK);
        $page = $this->page();
        $this->assertMatchesRegularExpression('/<body[^>]*class="[^"]*\bexm-dark\b/', $page);
        $this->assertDoesNotMatchRegularExpression('/<body[^>]*class="[^"]*exm-dark-auto/', $page);

        DarkMode::save(DarkMode::LIGHT);
        $this->assertDoesNotMatchRegularExpression('/<body[^>]*class="[^"]*exm-dark/', $this->page());

        // the classic design: never
        config(['exment.ui_design' => 'classic']);
        DarkMode::save(DarkMode::DARK);
        $this->assertFalse(DarkMode::on());
        $this->assertDoesNotMatchRegularExpression('/<body[^>]*class="[^"]*exm-dark/', $this->page());
    }
}
