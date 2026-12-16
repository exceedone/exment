<?php

namespace Exceedone\Exment\Tests\Unit;

/**
 * The date pickers of the form fields are made when a field is first used
 * (src/Web/ts/datepicker_lazy.ts; the behaviour is tested in tests/js/lazy_date_picker.test.js).
 * The parts have to fit: the attribute the date columns put on their input is the one the script
 * looks for, and the script is loaded before the scripts of a page.
 *
 * The scripts are javascript the test runner does not execute; this reads the sources.
 */
class LazyDatePickerTest extends UnitTestBase
{
    protected function read(string $path): string
    {
        // a Windows checkout (core.autocrlf) has CRLF: the checks below are made on LF
        return str_replace("\r\n", "\n", (string) file_get_contents(exment_package_path($path)));
    }

    public function testTheDateColumnsMarkTheirInput(): void
    {
        foreach (['src/Web/ts/datepicker_lazy.ts', 'public/vendor/exment/js/datepicker_lazy.js'] as $path) {
            $this->assertSame(1, preg_match("/ATTRIBUTE = '([a-z-]+)';/", $this->read($path), $m), $path);
            $this->assertSame('data-exment-lazy-picker', $m[1] ?? null, $path);
        }

        // date, datetime and time: Datetime and Time extend Date and keep its options
        $date = $this->read('src/ColumnItems/CustomColumns/Date.php');
        $this->assertStringContainsString("\$field->attribute('data-exment-lazy-picker', '1');", $date);
        $this->assertStringContainsString('parent::setAdminOptions($field);', $this->read('src/ColumnItems/CustomColumns/Datetime.php'));
        $this->assertStringNotContainsString('function setAdminOptions', $this->read('src/ColumnItems/CustomColumns/Time.php'));
    }

    public function testTheScriptIsLoadedBeforeTheScriptsOfThePage(): void
    {
        // after flatpickr (the base scripts of admin-core come first), with the scripts of Exment
        foreach (['src/Middleware/Bootstrap.php', 'src/Middleware/BootstrapPublicForm.php'] as $path) {
            $source = $this->read($path);
            $lazy = strpos($source, "'vendor/exment/js/datepicker_lazy.js'");
            $this->assertNotFalse($lazy, $path);
            $this->assertLessThan(strpos($source, "'vendor/exment/js/common.js'"), $lazy, $path);
        }

        $js = $this->read('public/vendor/exment/js/datepicker_lazy.js');
        // put in front of window.flatpickr when the file is loaded, not when the page is ready
        $this->assertStringEndsWith("Exment.LazyDatePicker.install();\n", $js);
        $this->assertStringContainsString('win.flatpickr = front;', $js);
    }
}
