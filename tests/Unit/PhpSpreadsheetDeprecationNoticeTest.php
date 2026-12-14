<?php

namespace Exceedone\Exment\Tests\Unit;

use PhpOffice\PhpSpreadsheet\Spreadsheet;

/**
 * PhpSpreadsheet 1.x prints a one-time "This branch of PhpSpreadsheet is deprecated" notice;
 * ExmentServiceProvider::register() turns it off with PhpSpreadsheet's own switch.
 */
class PhpSpreadsheetDeprecationNoticeTest extends UnitTestBase
{
    public function testTheSwitchIsOnAfterBoot(): void
    {
        $name = static::constantName();
        $this->assertTrue(defined($name));
        $this->assertSame(true, constant($name));
    }

    /**
     * The name, as a plain string (PHPStan already knows the constant from the provider).
     */
    protected static function constantName(): string
    {
        return 'PHPSPREADSHEET_SILENCE_DEPRECATION';
    }

    public function testNewSpreadsheetGivesNoNotice(): void
    {
        $messages = [];
        set_error_handler(function (int $errno, string $errstr) use (&$messages) {
            if (stripos($errstr, 'PhpSpreadsheet') !== false) {
                $messages[] = $errstr;
            }
            return true;
        }, E_USER_DEPRECATED);
        try {
            $spreadsheet = new Spreadsheet();
            $spreadsheet->disconnectWorksheets();
        } finally {
            restore_error_handler();
        }
        $this->assertSame([], $messages);
    }
}
