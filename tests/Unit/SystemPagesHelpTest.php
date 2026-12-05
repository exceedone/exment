<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Form\Navbar\HelpNav;
use Exceedone\Exment\Model\Define;

/**
 * The "?" (manual) of the system pages: the pages of their own, a name for screen readers,
 * and the manual in the user menu on narrow screens (where the button of the header is not shown).
 */
class SystemPagesHelpTest extends UnitTestBase
{
    private function read(string $relative): string
    {
        $content = file_get_contents(dirname(__DIR__, 2) . '/' . $relative);
        $this->assertNotFalse($content, $relative);
        return strval($content);
    }

    public function testThePagesOfTheManual(): void
    {
        $helps = array_column(Define::HELP_URLS, 'help_uri', 'uri');
        $this->assertSame('maintenance', array_get($helps, 'maintenance'));
        $this->assertSame('trash', array_get($helps, 'trash'));
        $this->assertSame('lookup', array_get($helps, 'lookup_setting'));
        $this->assertSame('additional_queue', array_get($helps, 'mail_queue'));

        // before "/" (the dashboard), which matches every page
        $uris = array_column(Define::HELP_URLS, 'uri');
        $root = array_search('/', $uris, true);
        foreach (['maintenance', 'trash', 'lookup_setting', 'mail_queue'] as $uri) {
            $this->assertLessThan($root, array_search($uri, $uris, true), $uri);
        }
    }

    public function testTheButtonHasAName(): void
    {
        $html = strval(new HelpNav());
        $label = exmtrans('common.manual');
        $this->assertStringContainsString('aria-label="' . $label . '"', $html);
        $this->assertStringContainsString('title="' . $label . '"', $html);
        $this->assertStringContainsString('<i class="fa fa-question-circle" aria-hidden="true"></i>', $html);
    }

    public function testTheManualInTheUserMenu(): void
    {
        $header = $this->read('resources/views/vendor/admin/partials/header.blade.php');
        $this->assertStringContainsString('id="manual_link_menu"', $header);
        $this->assertStringContainsString('d-lg-none', $header);

        // the script sets the page of the manual on both
        foreach (['src/Web/ts/common.ts', 'public/vendor/exment/js/common.js'] as $file) {
            $this->assertStringContainsString("$('#manual_link, #manual_link_menu')", $this->read($file), $file);
        }
    }
}
