<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\FileType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomForm;
use Exceedone\Exment\Model\CustomFormColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\File as ExmentFile;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Model\UserSetting;
use Exceedone\Exment\Services\UserLocale;
use Exceedone\Exment\Services\UserTimezone;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * Read-only columns of the data form keep their values with files and with the time zone of the
 * user: a record with a file in a read-only file column is saved (the file kept), and a read-only
 * date and time does not move when a user in another time zone saves the record.
 */
class FormReadOnlyKeptValuesTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected const SITE_TZ = 'Asia/Tokyo';
    protected const USER_TZ = 'America/New_York';

    /** @var array<string, mixed> */
    protected $configBefore = [];
    /** @var string */
    protected $phpTimezoneBefore;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->configBefore = [
            'exment.timezone' => config('exment.timezone'),
            'app.timezone' => config('app.timezone'),
        ];
        $this->phpTimezoneBefore = date_default_timezone_get();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function tearDown(): void
    {
        UserTimezone::setCurrent(null);
        date_default_timezone_set($this->phpTimezoneBefore);
        config($this->configBefore);
        UserLocale::clearCache();
        System::clearCache();
        parent::tearDown();
    }

    protected function table(): CustomTable
    {
        /** @var CustomTable $table */
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL);
        return $table;
    }

    protected function readOnly(string $name): void
    {
        $form = CustomForm::getDefault($this->table());
        $column = CustomColumn::getEloquent($name, $this->table());
        foreach ($form->custom_form_blocks as $block) {
            /** @var CustomFormColumn $formColumn */
            foreach ($block->custom_form_columns as $formColumn) {
                if ($formColumn->form_column_target_id == $column->id && $formColumn->form_column_type == 0) {
                    $options = $formColumn->options ?? [];
                    $options['field_showing_type'] = 'read_only';
                    $options['read_only'] = '1';
                    $options['view_only'] = '0';
                    $formColumn->options = $options;
                    $formColumn->save();
                    System::clearCache();
                    return;
                }
            }
        }
        $this->fail('the form has no column ' . $name);
    }

    protected function reload(int $id): CustomValue
    {
        System::clearRequestSession();
        $record = $this->table()->getValueModel()->query()->withoutGlobalScopes()->find($id);
        $this->assertNotNull($record);
        return $record;
    }

    /**
     * @param array<string, mixed> $values
     */
    protected function record(array $values): CustomValue
    {
        $record = $this->table()->getValueModel();
        $record->setValue(array_merge(['text' => 'before'], $values));
        $record->save();
        return $record;
    }

    protected function withFile(CustomValue $record): string
    {
        $column = CustomColumn::getEloquent('file', $this->table());
        $file = ExmentFile::storeAs(FileType::CUSTOM_VALUE_COLUMN, 'read-only body', $this->table()->table_name, 'read-only.txt');
        $file->saveCustomValueAndColumn($record->id, $column, $this->table());
        $record->setValue('file', $file->path)->save();
        return strval($file->path);
    }

    protected function userTimezone(string $timezone): void
    {
        config(['exment.timezone' => static::SITE_TZ, 'app.timezone' => static::SITE_TZ]);
        date_default_timezone_set(static::SITE_TZ);
        $login = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        /** @var UserSetting $setting */
        $setting = UserSetting::firstOrCreate(['base_user_id' => $login->base_user_id]);
        $settings = $setting->settings ?? [];
        array_set($settings, UserTimezone::SETTING_KEY, $timezone);
        $setting->settings = $settings;
        $setting->save();
        UserLocale::clearCache();
        System::clearRequestSession();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    public function testAnEditWithAReadOnlyFileColumnIsSaved(): void
    {
        $this->readOnly('file');
        $record = $this->record([]);
        $path = $this->withFile($record);

        System::clearRequestSession();
        $response = $this->put(admin_url('data/' . $this->table()->table_name . '/' . $record->id), ['value' => ['text' => 'after']]);

        $this->assertLessThan(500, $response->getStatusCode(), 'the save did not fail');
        $reloaded = $this->reload($record->id);
        $this->assertSame('after', $reloaded->getValue('text'));
        $this->assertSame($path, $reloaded->getValue('file', false));
    }

    public function testAPathSentForAReadOnlyFileColumnIsNotUsed(): void
    {
        $this->readOnly('file');
        $record = $this->record([]);
        $path = $this->withFile($record);

        System::clearRequestSession();
        $response = $this->put(admin_url('data/' . $this->table()->table_name . '/' . $record->id), ['value' => ['text' => 'after', 'file' => 'other/path.txt']]);

        $this->assertLessThan(500, $response->getStatusCode(), 'the save did not fail');
        $this->assertSame($path, $this->reload($record->id)->getValue('file', false));
    }

    public function testANewRecordWithAReadOnlyFileColumnIsSaved(): void
    {
        $this->readOnly('file');
        $model = $this->table()->getValueModel();
        $max = intval($model->query()->withoutGlobalScopes()->max('id'));

        $response = $this->post(admin_url('data/' . $this->table()->table_name), ['value' => ['text' => 'new', 'file' => 'other/path.txt']]);

        $this->assertLessThan(500, $response->getStatusCode(), 'the save did not fail');
        $made = $model->query()->withoutGlobalScopes()->where('id', '>', $max)->orderByDesc('id')->first();
        $this->assertNotNull($made, 'the record was made');
        $this->assertSame('new', $made->getValue('text'));
        $this->assertNull($made->getValue('file', false));
    }

    public function testAReadOnlyDatetimeDoesNotMoveForAUserInAnotherTimeZone(): void
    {
        $this->readOnly('datetime');
        $this->userTimezone(static::USER_TZ);
        $record = $this->record(['datetime' => '2026-01-15 09:30:00']);

        System::clearRequestSession();
        $this->put(admin_url('data/' . $this->table()->table_name . '/' . $record->id), ['value' => ['text' => 'after', 'datetime' => '2020-01-01 00:00:00']]);
        System::clearRequestSession();
        $this->put(admin_url('data/' . $this->table()->table_name . '/' . $record->id), ['value' => ['text' => 'again']]);

        $reloaded = $this->reload($record->id);
        $this->assertSame('again', $reloaded->getValue('text'));
        $this->assertSame('2026-01-15 09:30:00', $reloaded->getValue('datetime', false));
    }

    public function testAReadOnlyDatetimeDoesNotMoveInTheTimeZoneOfTheSite(): void
    {
        $this->readOnly('datetime');
        $record = $this->record(['datetime' => '2026-01-15 09:30:00']);

        System::clearRequestSession();
        $this->put(admin_url('data/' . $this->table()->table_name . '/' . $record->id), ['value' => ['text' => 'after', 'datetime' => '2020-01-01 00:00:00']]);

        $reloaded = $this->reload($record->id);
        $this->assertSame('after', $reloaded->getValue('text'));
        $this->assertSame('2026-01-15 09:30:00', $reloaded->getValue('datetime', false));
    }
}
