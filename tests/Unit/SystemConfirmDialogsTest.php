<?php

namespace Exceedone\Exment\Tests\Unit;

/**
 * The questions before the forms of the system pages that change or remove something:
 * one way (data-exment-confirm, asked by confirm_submit.js with SweetAlert), not the
 * browser's confirm() written in each page.
 */
class SystemConfirmDialogsTest extends UnitTestBase
{
    private function read(string $relative): string
    {
        $content = file_get_contents(dirname(__DIR__, 2) . '/' . $relative);
        $this->assertNotFalse($content, $relative);
        return strval($content);
    }

    /**
     * @return array<string, array{string, int, int}> view, questions, red ones
     */
    public static function viewProvider(): array
    {
        return [
            'maintenance' => ['resources/views/maintenance/index.blade.php', 2, 2],
            'data archive' => ['resources/views/data_archive/index.blade.php', 4, 2],
            'mail queue' => ['resources/views/mail_queue/index.blade.php', 4, 1],
            'scheduled jobs' => ['resources/views/scheduled_jobs/index.blade.php', 1, 0],
            'data maintenance' => ['resources/views/data_maintenance/index.blade.php', 1, 1],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('viewProvider')]
    public function testTheViewsAskTheSameWay(string $view, int $questions, int $red): void
    {
        $html = $this->read($view);
        $this->assertStringNotContainsString('confirm(', $html, $view);
        $this->assertSame($questions, substr_count($html, 'data-exment-confirm="'), $view);
        $this->assertSame($questions, substr_count($html, 'data-exment-confirm-cancel="'), $view);
        $this->assertSame($red, substr_count($html, 'data-exment-confirm-danger="1"'), $view);
    }

    public function testTheScriptIsOnEveryPage(): void
    {
        $this->assertStringContainsString("'vendor/exment/js/confirm_submit.js'", $this->read('src/Middleware/Bootstrap.php'));
        $js = $this->read('public/vendor/exment/js/confirm_submit.js');
        // sent again with the same button (its formaction, its name and value)
        $this->assertStringContainsString('form.requestSubmit(submitter)', $js);
        // the browser's own question when SweetAlert is not there
        $this->assertStringContainsString('window.confirm(text)', $js);
        // the cancel button in the language of the user, given by every page (not "Cancel" always)
        $this->assertStringContainsString('window.exmentCancelLabel', $js);
        $this->assertStringContainsString('window.exmentCancelLabel = $cancel_label;', $this->read('src/Middleware/Bootstrap.php'));
    }
}
