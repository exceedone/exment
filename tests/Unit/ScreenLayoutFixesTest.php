<?php

namespace Exceedone\Exment\Tests\Unit;

class ScreenLayoutFixesTest extends UnitTestBase
{
    protected function source(string $path): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $path);
    }

    public function testTheNameInTheUserMenuHasAColorThatGoesWithItsPanel(): void
    {
        $selector = '.main-header .navbar-nav > .user-menu > .dropdown-menu > li.user-header';

        // classic: the panel is dark with white text, whatever the skin paints
        $common = $this->source('public/vendor/exment/css/common.css');
        $this->assertStringContainsString($selector . " {\n  background-color: #263544;\n  color: #fff;", $common);
        $this->assertStringContainsString($selector . ' > p,', $common);

        // modern: the panel is light with dark text, with selectors stronger than the ones above
        $modern = $this->source('public/vendor/exment/css/modern.css');
        $this->assertStringContainsString('body[class*="skin-"] ' . $selector . " > p {\n  color: var(--exm-ui-text);", $modern);
        $this->assertStringContainsString('body[class*="skin-"] ' . $selector . ' > p > small,', $modern);
    }
}
