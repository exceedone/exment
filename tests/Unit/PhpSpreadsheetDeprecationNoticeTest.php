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
        $this->assertTrue(defined('PHPSPREADSHEET_SILENCE_DEPRECATION'));
        $this->assertTrue(constant('PHPSPREADSHEET_SILENCE_DEPRECATION'));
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
