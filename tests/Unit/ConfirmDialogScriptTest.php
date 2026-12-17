<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Form\Tools\DeleteButton;

/**
 * The words of the confirm dialogs written into scripts (ISS02997, after #2440): a translation or a
 * name that holds a quote must not end the JavaScript string (the script of the page would stop).
 * They are JavaScript strings (esc_js_string), and no script of src puts a word of a dialog between
 * quotes as it is any more.
 */
class ConfirmDialogScriptTest extends UnitTestBase
{
    private string $before = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->before = app()->getLocale();
    }

    protected function tearDown(): void
    {
        app()->setLocale($this->before);
        parent::tearDown();
    }

    public function testEscJsString(): void
    {
        // a string literal that reads back as the text, with no quote, "<", ">" or "&" inside it
        foreach (['nhập "x"', "</script> 'a' &", 'o"k', ''] as $text) {
            $literal = esc_js_string($text);
            $this->assertSame($text, json_decode($literal));
            $inside = substr($literal, 1, -1);
            foreach (['"', "'", '<', '>', '&'] as $char) {
                $this->assertStringNotContainsString($char, $inside, $text);
            }
        }
        $this->assertSame(2, strlen(esc_js_string(null)));
    }

    public function testTheDeleteButtonWithAQuoteInItsWords(): void
    {
        app()->setLocale('en');
        app('translator')->addLines(['admin.delete_confirm' => 'Delete "it"?', 'admin.confirm' => 'O"K', 'admin.cancel' => "Can't"], 'en');
        $button = new DeleteButton('https://ex.example/data/t/1');
        $method = new \ReflectionMethod($button, 'script');
        $method->setAccessible(true);
        $script = strval($method->invoke($button, 'btn1'));

        $this->assertStringContainsString('title: ' . esc_js_string('Delete "it"?'), $script);
        $this->assertStringContainsString(esc_js_string('O"K'), $script);
        $this->assertStringContainsString(esc_js_string("Can't"), $script);
        // every string literal closes where it should: no word is left outside a string
        $outside = strval(preg_replace('/"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'/', '""', $script));
        $this->assertStringNotContainsString('Delete', $outside);
        $this->assertStringNotContainsString('Can', $outside);
    }

    /**
     * #3039: the text of the confirm dialog of an operation, a plugin, a copy and so on, as the script
     * reads it back, has no "\r\n" left as letters in any language.
     */
    public function testTheConfirmExecuteTextInEveryLanguage(): void
    {
        $dirs = glob(dirname(__DIR__, 2) . '/resources/lang/*', GLOB_ONLYDIR) ?: [];
        $this->assertNotEmpty($dirs);
        foreach ($dirs as $dir) {
            $locale = basename($dir);
            app()->setLocale($locale);
            $text = sprintf(exmtrans('common.message.confirm_execute'), 'X');
            $this->assertStringContainsString('X', $text, $locale);
            $this->assertStringNotContainsString('\\', strval(json_decode(esc_js_string($text))), $locale);
        }
    }

    public function testNoWordOfADialogIsPutBetweenQuotesAsItIs(): void
    {
        $src = dirname(__DIR__, 2) . '/src';
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            /** @var \SplFileInfo $file */
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $text = strval(file_get_contents($file->getPathname()));
            if (!str_contains($text, 'swal') && !str_contains($text, 'ShowSwal')) {
                continue;
            }
            // title: "$x", text: "{$x}", confirm:"$x", cancelButtonText: '$x' ... in a script
            if (preg_match_all('/\b(title|text|html|confirm|cancel|confirmButtonText|cancelButtonText)\s*:\s*(["\'])\{?\$[A-Za-z_]/', $text, $m) > 0) {
                $found[] = substr($file->getPathname(), strlen($src) + 1) . ' (' . implode(', ', $m[1]) . ')';
            }
        }
        $this->assertSame([], $found, 'words of a dialog put between quotes as they are');
    }
}
