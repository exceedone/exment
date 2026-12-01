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

    /**
     * The stylesheet: every skin has its accent in both modes (the choice of the user, and following
     * the OS), readable on the dark ground (4.5:1 or more), and the two modes have the same rules.
     */
    public function testTheSixSkinsAndTheTwoModes(): void
    {
        $css = strval(file_get_contents(dirname(__DIR__, 2) . '/public/vendor/exment/css/modern-dark.css'));
        $luminance = function (string $hex): float {
            $hex = ltrim($hex, '#');
            $rgb = array_map(fn ($c) => hexdec($c) / 255, str_split(strlen($hex) === 3 ? preg_replace('/(.)/', '$1$1', $hex) : $hex, 2));
            $lin = array_map(fn ($c) => $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4, $rgb);
            return 0.2126 * $lin[0] + 0.7152 * $lin[1] + 0.0722 * $lin[2];
        };
        $contrast = function (string $a, string $b) use ($luminance): float {
            [$l1, $l2] = [$luminance($a), $luminance($b)];
            return (max($l1, $l2) + 0.05) / (min($l1, $l2) + 0.05);
        };
        $this->assertSame(1, preg_match('/--exm-ui-bg:\s*(#[0-9a-fA-F]{3,6})/', $css, $bg));
        $skins = array_values(array_unique(array_map(fn ($skin) => preg_replace('/^skin-|-light$/', '', $skin), \Exceedone\Exment\Model\Define::SYSTEM_SKIN)));
        $this->assertCount(6, $skins);
        foreach ($skins as $skin) {
            foreach (['exm-dark', 'exm-dark-auto'] as $mode) {
                if ($skin === 'blue') {
                    // the blue of the variables themselves
                    $this->assertSame(1, preg_match('/body\.' . $mode . '\s*\{[^}]*--exm-ui-accent:\s*(#[0-9a-fA-F]{3,6})/s', $css, $m), "$mode $skin");
                } else {
                    $this->assertSame(1, preg_match('/body\.' . $mode . '\[class\*="skin-' . $skin . '"\]\s*\{\s*--exm-ui-accent:\s*(#[0-9a-fA-F]{3,6})/', $css, $m), "$mode $skin");
                }
                $this->assertGreaterThanOrEqual(4.5, $contrast(strval($m[1] ?? ''), strval($bg[1] ?? '')), "the accent of $skin on the dark ground ($mode)");
            }
        }
        // the same rules for the two modes (the stylesheet is written from one list)
        $this->assertSame(substr_count($css, 'body.exm-dark ') + substr_count($css, 'body.exm-dark['),
            substr_count($css, 'body.exm-dark-auto ') + substr_count($css, 'body.exm-dark-auto['));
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
