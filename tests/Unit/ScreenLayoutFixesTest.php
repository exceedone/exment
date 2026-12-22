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

    /**
     * A picture of a rich text (the editor writes its width and its height) made smaller to fit the
     * column keeps its ratio: the height follows the width. In the scss and in the css made of it.
     */
    public function testAPictureOfARichTextKeepsItsRatio(): void
    {
        $scss = $this->source('src/Web/scss/common.scss');
        $this->assertMatchesRegularExpression('/\.show-tinymce img\{\s*max-width: 100%;\s*object-fit: contain;\s*&\[width\], &\[style\^="width:"\], &\[style\*=";width:"\], &\[style\*=" width:"\]\{\s*height: auto !important;\s*\}\s*\}/', $scss);

        $compact = function (string $css): string {
            return strval(preg_replace(['/\s*([{},;])\s*/', '/:\s+/', '/;}/'], ['$1', ':', '}'], $css));
        };
        $rules = '.show-tinymce img{max-width:100%;object-fit:contain}.show-tinymce img[width],.show-tinymce img[style^="width:"],.show-tinymce img[style*=";width:"],.show-tinymce img[style*=" width:"]{height:auto !important}';
        foreach (['common.css', 'common.min.css'] as $file) {
            $this->assertStringContainsString($compact($rules), $compact($this->source('public/vendor/exment/css/' . $file)), $file);
        }
    }
}
