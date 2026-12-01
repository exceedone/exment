<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Form\Tools\SwalInputButton;
use Exceedone\Exment\Grid\Tools\BatchDelete;
use Exceedone\Exment\Grid\Tools\BatchHardDelete;
use Exceedone\Exment\Services\JsString;
use ExmentAdminCore\Admin\Admin;
use ExmentAdminCore\Admin\Grid;

/**
 * The confirm dialogs of the batch delete, the hard delete and the buttons that ask for a word write
 * their texts into a script. A " in a translation ended the JavaScript string and stopped the
 * script of the list. The texts are now JavaScript strings (JsString).
 */
class ConfirmDialogScriptTest extends UnitTestBase
{
    /** a translation as bad as it can be: both quotes, the end of a script, a line break */
    public const NASTY = 'Xoá "tất cả" l\'élément </script><b>x</b>' . "\n" . 'ok';

    private string $before = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->before = app()->getLocale();
        app()->setLocale('en');
        Admin::$script = [];
        $translator = app('translator');
        foreach (['delete_confirm', 'confirm', 'cancel'] as $key) {
            $translator->addLines(['admin.' . $key => static::NASTY], 'en');
        }
        $translator->addLines(['exment.custom_value.hard_delete' => static::NASTY, 'exment.custom_value.message.hard_delete' => static::NASTY], 'en', 'exment');
    }

    protected function tearDown(): void
    {
        app()->setLocale($this->before);
        Admin::$script = [];
        parent::tearDown();
    }

    protected function grid(): Grid
    {
        $grid = $this->getMockBuilder(Grid::class)->disableOriginalConstructor()->onlyMethods(['resource', 'getGridBatchName'])->getMock();
        $grid->method('resource')->willReturn('/admin/data/information');
        $grid->method('getGridBatchName')->willReturn('grid-batch');
        return $grid;
    }

    /**
     * The translation is in the script only as a JavaScript string, and every string of the script
     * closes where it should.
     */
    protected function assertScriptHolds(string $script, int $times): void
    {
        $this->assertSame($times, substr_count($script, JsString::of(static::NASTY)), $script);
        $this->assertStringNotContainsString('</script>', $script);
        $this->assertStringNotContainsString('"tất cả"', $script);
        // no line break inside a string, and nothing of the translation left outside one
        $outside = strval(preg_replace('/"(?:[^"\\\\\n]|\\\\.)*"|\'(?:[^\'\\\\\n]|\\\\.)*\'/', '""', $script));
        $this->assertStringNotContainsString('tất', $outside, $outside);
        $this->assertStringNotContainsString('élément', $outside, $outside);
        $this->assertSame(substr_count($outside, '{'), substr_count($outside, '}'));
        $this->assertSame(substr_count($outside, '('), substr_count($outside, ')'));
    }

    public function testJsString(): void
    {
        $this->assertSame(static::NASTY, json_decode(JsString::of(static::NASTY)));
        $this->assertSame('""', JsString::of(null));
        $this->assertSame('"1"', JsString::of(true));
        $this->assertSame('""', JsString::of(['an array']));
        $this->assertStringNotContainsString("\n", JsString::of(static::NASTY));
    }

    public function testBatchDelete(): void
    {
        $action = new BatchDelete('delete');
        $action->setId(1);
        $action->setGrid($this->grid());
        $this->assertScriptHolds($action->script(), 3);
    }

    public function testBatchHardDelete(): void
    {
        $action = new BatchHardDelete('hard delete');
        $action->setId(2);
        $action->setGrid($this->grid());
        $this->assertScriptHolds($action->script(), 4);
    }

    public function testTheButtonsThatAskForAWord(): void
    {
        $button = new SwalInputButton([
            'url' => 'http://localhost/admin/data/information/1?trashed=1',
            'label' => 'delete',
            'title' => static::NASTY,
            'text' => static::NASTY,
            'input' => 'text',
            'confirmKeyword' => 'delete me',
            'method' => 'delete',
            'redirectUrl' => 'http://localhost/admin/data/information',
        ]);
        $method = new \ReflectionMethod($button, 'script');
        $method->setAccessible(true);
        $method->invoke($button, 'abc');
        $script = implode("\n", Admin::$script);
        // the title, the text, and the words of the two buttons
        $this->assertScriptHolds($script, 4);
        $this->assertStringContainsString('if (input != "delete me")', $script);
        $this->assertStringContainsString('if(!true)', $script);
    }
}
