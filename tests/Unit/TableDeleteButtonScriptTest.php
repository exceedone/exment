<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Controllers\CustomTableController;
use Exceedone\Exment\Model\Define;
use ExmentAdminCore\Admin\Admin;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The delete button of the table settings writes its words into a script. A translation that holds
 * a double quote (vi, es, ko: 'nhập "%s"') ended the JavaScript string, and the whole script of the
 * page stopped ("Unexpected token 'delete'"). The words are now JavaScript strings (json).
 */
class TableDeleteButtonScriptTest extends UnitTestBase
{
    private string $before = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->before = app()->getLocale();
        Admin::$script = [];
    }

    protected function tearDown(): void
    {
        app()->setLocale($this->before);
        Admin::$script = [];
        parent::tearDown();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function localeProvider(): array
    {
        return ['vi' => ['vi'], 'es' => ['es'], 'ko' => ['ko'], 'en' => ['en'], 'ja' => ['ja'], 'de' => ['de'], 'zh_CN' => ['zh_CN']];
    }

    #[DataProvider('localeProvider')]
    public function testTheWordsAreJavaScriptStrings(string $locale): void
    {
        app()->setLocale($locale);
        $controller = new CustomTableController();
        $method = new \ReflectionMethod($controller, 'confirmDeleteButton');
        $method->setAccessible(true);
        $html = $method->invoke($controller, 1);
        $script = implode("\n", Admin::$script);

        $guide = sprintf(exmtrans('custom_table.help.delete_confirm_message'), Define::DELETE_CONFIRM_KEYWORD);
        $this->assertSame(1, preg_match('/text: ("(?:[^"\\\\]|\\\\.)*"),/', $script, $match), $script);
        $this->assertSame($guide, json_decode($match[1] ?? ''), 'the guide reads as it was translated');
        if (str_contains($guide, '"')) {
            // vi, es, ko: the double quote of the translation is escaped, not left to end the string
            $this->assertStringNotContainsString('"' . $guide . '"', $script, 'the translation is not put between quotes as it is');
        }

        // every string literal of the script closes where it should: no word is left outside a string
        $outside = preg_replace('/"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'/', '""', $script);
        $this->assertStringNotContainsString(Define::DELETE_CONFIRM_KEYWORD, strval($outside));
        $this->assertStringContainsString('btn-danger', strval($html));
    }
}
