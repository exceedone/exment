<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Encryption\DataKeys;
use Exceedone\Exment\Services\ReplaceFormat\ReplaceFormatService;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Foundation\Testing\DatabaseTransactions;

/**
 * An encrypted column (ISS00148) in a format text (a document template, a mail, a form's HTML):
 * ${value:...} gives it masked, and ${file:...} must not give its plain value either.
 * ${file:...} is for the path of a file or an image column only.
 */
class EncryptedColumnsReplaceFormatTest extends UnitTestBase
{
    use DatabaseTransactions;

    protected const TABLE = TestDefine::TESTDATA_TABLE_NAME_EDIT;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        config(['exment.data_encryption_keys' => 'k1:' . base64_encode(str_repeat('a', 32))]);
        DataKeys::reset();
        /** @var CustomColumn $column */
        $column = CustomColumn::getEloquent('text', $this->table());
        $column->setOption('encrypted', '1');
        $column->save();
        System::clearCache();
    }

    protected function tearDown(): void
    {
        config(['exment.data_encryption_keys' => '']);
        DataKeys::reset();
        System::clearCache();
        parent::tearDown();
    }

    protected function table(): CustomTable
    {
        /** @var CustomTable $table */
        $table = CustomTable::getEloquent(static::TABLE);
        return $table;
    }

    protected function record(): CustomValue
    {
        $record = $this->table()->getValueModel();
        $record->setValue('text', 'customer-0001-9876');
        $record->save();
        System::clearRequestSession();
        /** @var CustomValue $fresh */
        $fresh = $this->table()->getValueModel($record->id);
        return $fresh;
    }

    public function testValueFormatGivesItMasked(): void
    {
        $this->assertSame('****9876', ReplaceFormatService::replaceTextFromFormat('${value:text}', $this->record()));
    }

    public function testFileFormatDoesNotGiveThePlainValue(): void
    {
        $text = ReplaceFormatService::replaceTextFromFormat('[${file:text}]', $this->record());
        $this->assertStringNotContainsString('customer-0001', strval($text));
        $this->assertSame('[]', $text);
    }

    public function testFileFormatGivesNothingForAColumnNotAFile(): void
    {
        $record = $this->record();
        $record->setValue('integer', 12)->save();
        $this->assertSame('[]', ReplaceFormatService::replaceTextFromFormat('[${file:integer}]', $record));
    }
}
