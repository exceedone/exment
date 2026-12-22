<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ConditionType;
use Exceedone\Exment\Enums\CopyColumnType;
use Exceedone\Exment\Enums\FileType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomCopy;
use Exceedone\Exment\Model\CustomCopyColumn;
use Exceedone\Exment\Model\CustomForm;
use Exceedone\Exment\Model\CustomFormColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\File as ExmentFile;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\PublicForm;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Model\UserSetting;
use Exceedone\Exment\Services\UserLocale;
use Exceedone\Exment\Services\UserTimezone;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * Read-only columns of the data form keep their values with files, with the time zone of the
 * user and when a new record starts from other values: a record with a file in a read-only file
 * column is saved (the file kept), a read-only date and time does not move when a user in another
 * time zone saves the record, and a copy (copy_id, "copy from") or a public form with the values
 * of its URL saves the value the form showed.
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

    protected function table(string $name = TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL): CustomTable
    {
        /** @var CustomTable $table */
        $table = CustomTable::getEloquent($name);
        return $table;
    }

    protected function readOnly(string $name, string $table_name = TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL): void
    {
        $form = CustomForm::getDefault($this->table($table_name));
        $column = CustomColumn::getEloquent($name, $this->table($table_name));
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

        $made = $this->create(['value' => ['text' => 'new', 'file' => 'other/path.txt']]);

        $this->assertSame('new', $made->getValue('text'));
        $this->assertNull($made->getValue('file', false));
    }

    /**
     * A record of the table with every column type (it has a date and time column).
     */
    protected function datetimeRecord(): CustomValue
    {
        $table = $this->table(TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS);
        $this->readOnly('datetime', TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS);
        $record = $table->getValueModel();
        $record->setValue(['text' => 'before', 'datetime' => '2026-01-15 09:30:00']);
        $record->save();
        return $record;
    }

    /**
     * @param array<string, mixed> $values
     */
    protected function editDatetimeRecord(CustomValue $record, array $values): void
    {
        System::clearRequestSession();
        $this->put(admin_url('data/' . TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS . '/' . $record->id), ['value' => $values]);
    }

    protected function reloadDatetimeRecord(CustomValue $record): CustomValue
    {
        System::clearRequestSession();
        $reloaded = $this->table(TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS)->getValueModel()->query()->withoutGlobalScopes()->find($record->id);
        $this->assertInstanceOf(CustomValue::class, $reloaded);
        return $reloaded;
    }

    public function testAReadOnlyDatetimeDoesNotMoveForAUserInAnotherTimeZone(): void
    {
        $this->userTimezone(static::USER_TZ);
        $record = $this->datetimeRecord();

        $this->editDatetimeRecord($record, ['text' => 'after', 'datetime' => '2020-01-01 00:00:00']);
        $this->editDatetimeRecord($record, ['text' => 'again']);

        $reloaded = $this->reloadDatetimeRecord($record);
        $this->assertSame('again', $reloaded->getValue('text'));
        $this->assertSame('2026-01-15 09:30:00', $reloaded->getValue('datetime', false));
    }

    public function testAReadOnlyDatetimeDoesNotMoveInTheTimeZoneOfTheSite(): void
    {
        $record = $this->datetimeRecord();

        $this->editDatetimeRecord($record, ['text' => 'after', 'datetime' => '2020-01-01 00:00:00']);

        $reloaded = $this->reloadDatetimeRecord($record);
        $this->assertSame('after', $reloaded->getValue('text'));
        $this->assertSame('2026-01-15 09:30:00', $reloaded->getValue('datetime', false));
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function create(array $data, string $table_name = TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL): CustomValue
    {
        $model = $this->table($table_name)->getValueModel();
        $max = intval($model->query()->withoutGlobalScopes()->max('id'));
        System::clearRequestSession();
        // the form first: a request that starts with "value" is read as a has-one relation and
        // saves no value (a browser sends other inputs first)
        $data = array_merge(['formid' => CustomForm::getDefault($this->table($table_name))->suuid], $data);
        $response = $this->post(admin_url('data/' . $table_name), $data);
        $this->assertLessThan(500, $response->getStatusCode(), 'the save did not fail');
        System::clearRequestSession();
        $made = $model->query()->withoutGlobalScopes()->where('id', '>', $max)->orderByDesc('id')->first();
        $this->assertNotNull($made, 'the record was made');
        return $made;
    }

    public function testACopyKeepsTheValueOfAReadOnlyColumn(): void
    {
        $this->readOnly('text');
        $source = $this->record(['text' => 'the source']);

        System::clearRequestSession();
        $this->get(admin_url('data/' . $this->table()->table_name . '/create?copy_id=' . $source->id))
            ->assertOk()
            ->assertSee('readonly_copy_id', false);

        $made = $this->create(['readonly_copy_id' => strval($source->id), 'value' => ['text' => 'sent']]);

        $this->assertSame('the source', $made->getValue('text'));
    }

    public function testANewRecordNotFromACopyKeepsTheDefault(): void
    {
        $this->readOnly('text');

        $made = $this->create(['value' => ['text' => 'sent']]);

        $this->assertNotSame('sent', $made->getValue('text'));
    }

    public function testACopyOfARecordThatDoesNotExistKeepsTheDefault(): void
    {
        $this->readOnly('text');

        $made = $this->create(['readonly_copy_id' => '99999999', 'value' => ['text' => 'sent']]);

        $this->assertNotSame('sent', $made->getValue('text'));
    }

    public function testCopyFromKeepsTheValueOfAReadOnlyColumn(): void
    {
        CustomCopy::query()->get()->each(function ($copy) {
            $copy->delete();
        });
        $from = $this->table(TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL);
        $to = $this->table();
        $copy = CustomCopy::create([
            'from_custom_table_id' => $from->id,
            'to_custom_table_id' => $to->id,
            'options' => ['label' => 'copy read-only', 'use_on_create' => '1'],
        ]);
        CustomCopyColumn::create([
            'custom_copy_id' => $copy->id,
            'from_column_type' => ConditionType::COLUMN,
            'from_column_table_id' => $from->id,
            'from_column_target_id' => CustomColumn::getEloquent('text', $from)->id,
            'to_column_type' => ConditionType::COLUMN,
            'to_column_table_id' => $to->id,
            'to_column_target_id' => CustomColumn::getEloquent('text', $to)->id,
            'copy_column_type' => CopyColumnType::DEFAULT,
        ]);
        /** @var CustomCopy $copy */
        $copy = CustomCopy::find($copy->id);
        $this->readOnly('text');
        $source = $from->getValueModel();
        $source->setValue(['text' => 'copied from']);
        $source->save();

        System::clearRequestSession();
        $this->get(admin_url('data/' . $to->table_name . '/create?copy_from=' . $copy->suuid . '&copy_from_id=' . $source->id))
            ->assertOk()
            ->assertSee('readonly_copy_from', false);

        $made = $this->create([
            'readonly_copy_from' => $copy->suuid,
            'readonly_copy_from_id' => strval($source->id),
            'value' => ['text' => 'sent'],
        ]);

        $this->assertSame('copied from', $made->getValue('text'));
    }

    protected function publicForm(): PublicForm
    {
        $form = CustomForm::getDefault($this->table(TestDefine::TESTDATA_TABLE_NAME_EDIT));
        /** @var PublicForm|null $public */
        $public = PublicForm::query()->where('custom_form_id', $form->id)->where('active_flg', 1)->orderBy('id')->first();
        if (!isset($public)) {
            $this->markTestSkipped('no public form in the test data');
        }
        $public->setOption('use_default_query', '1');
        $public->setOption('use_confirm', '0');
        $public->save();
        $this->readOnly('text', TestDefine::TESTDATA_TABLE_NAME_EDIT);
        \Auth::guard('admin')->logout();
        System::clearRequestSession();
        return $public;
    }

    /**
     * The hidden inputs of a public form page (not the values).
     *
     * @return array<string, mixed>
     */
    protected function hiddenInputs(string $page): array
    {
        $data = [];
        preg_match_all('/<input[^>]*type="hidden"[^>]*>/', $page, $inputs);
        foreach ($inputs[0] as $input) {
            if (preg_match('/name="([^"]+)"/', $input, $name) && strpos($name[1], 'value[') !== 0) {
                preg_match('/value="([^"]*)"/', $input, $value);
                $data[html_entity_decode($name[1])] = html_entity_decode($value[1] ?? '');
            }
        }
        return $data;
    }

    protected function postPublic(PublicForm $public, string $url, string $text): ?CustomValue
    {
        $table = $this->table(TestDefine::TESTDATA_TABLE_NAME_EDIT);
        $page = strval($this->get($public->getUrl() . '?value_text=from-url')->getContent());
        $data = $this->hiddenInputs($page);
        $data['value'] = ['text' => $text];

        $model = $table->getValueModel();
        $max = intval($model->query()->withoutGlobalScopes()->max('id'));
        System::clearRequestSession();
        $this->post($url, $data);

        return $model->query()->withoutGlobalScopes()->where('id', '>', $max)->orderByDesc('id')->first();
    }

    public function testAPublicFormWithTheValuesOfItsUrlKeepsThem(): void
    {
        $public = $this->publicForm();

        $page = strval($this->get($public->getUrl() . '?value_text=from-url')->getContent());
        $this->assertStringContainsString('from-url', $page);
        $this->assertStringContainsString('create?value_text=from-url', $page, 'the address the form sends to keeps the values of the URL');

        // the value of the URL is saved, not the one sent
        $made = $this->postPublic($public, $public->getUrl('create') . '?value_text=from-url', 'sent');

        $this->assertNotNull($made, 'the public form saved a record');
        $this->assertSame('from-url', $made->getValue('text'));
    }

    public function testAPublicFormSentWithoutTheValuesOfTheUrlKeepsTheDefault(): void
    {
        $public = $this->publicForm();

        $made = $this->postPublic($public, $public->getUrl('create'), 'sent');

        $this->assertNotNull($made, 'the public form saved a record');
        $this->assertNotSame('sent', $made->getValue('text'));
    }

    public function testACopyKeepsTheResultOfAFormulaThePageShowed(): void
    {
        $column = CustomColumn::getEloquent('integer', $this->table());
        $this->assertInstanceOf(CustomColumn::class, $column);
        $column->setOption('calc_formula', '${value:decimal} * 2');
        $column->save();
        $this->readOnly('integer');
        // not the result of now (20)
        $source = $this->record(['decimal' => 10, 'integer' => 7]);

        $saved = [];
        foreach ([['decimal' => '10', 'integer' => '7'], ['decimal' => '11', 'integer' => '22']] as $values) {
            $made = $this->create(['readonly_copy_id' => strval($source->id), 'value' => array_merge(['text' => 'copy'], $values)]);
            $saved[] = $made->value['integer'];
        }

        $this->assertEquals([7, 22], $saved);
    }
}
