<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomForm;
use Exceedone\Exment\Model\CustomFormColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\PublicForm;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The columns a form shows as read-only keep their values when the form is saved: the record's on
 * an edit, the default on a new record (the data page and the public form).
 */
class FormReadOnlyColumnsTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
    }

    protected function tearDown(): void
    {
        System::clearCache();
        parent::tearDown();
    }

    protected function table(): CustomTable
    {
        /** @var CustomTable $table */
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT);
        return $table;
    }

    protected function formColumn(string $name): CustomFormColumn
    {
        $form = CustomForm::getDefault($this->table());
        $column = CustomColumn::getEloquent($name, $this->table());
        foreach ($form->custom_form_blocks as $block) {
            foreach ($block->custom_form_columns as $formColumn) {
                if ($formColumn->form_column_target_id == $column->id && $formColumn->form_column_type == 0) {
                    return $formColumn;
                }
            }
        }
        $this->fail('the form has no column ' . $name);
    }

    /**
     * @param array<string, mixed> $more
     */
    protected function showAs(string $name, string $type, array $more = []): void
    {
        $formColumn = $this->formColumn($name);
        $options = $formColumn->options ?? [];
        $options['field_showing_type'] = $type;
        $options['read_only'] = $type === 'read_only' ? '1' : '0';
        $options['view_only'] = '0';
        $formColumn->options = array_merge($options, $more);
        $formColumn->save();
        System::clearCache();
    }

    protected function record(string $text): \Exceedone\Exment\Model\CustomValue
    {
        $value = $this->table()->getValueModel();
        $value->setValue('text', $text);
        $value->save();
        return $value;
    }

    protected function textOf(int $id): ?string
    {
        System::clearRequestSession();
        /** @var \Exceedone\Exment\Model\CustomValue|null $value */
        $value = $this->table()->getValueModel()->query()->withoutGlobalScopes()->find($id);
        return isset($value) ? $value->getValue('text') : null;
    }

    protected function edit(int $id, string $text): void
    {
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $this->put(admin_url('data/' . $this->table()->table_name . '/' . $id), ['value' => ['text' => $text]]);
    }

    public function testAnEditKeepsTheValueOfAReadOnlyColumn(): void
    {
        $this->showAs('text', 'read_only');
        $record = $this->record('before');

        $this->edit($record->id, 'sent');

        $this->assertSame('before', $this->textOf($record->id));
    }

    public function testAColumnNotReadOnlyIsSavedAsBefore(): void
    {
        $this->showAs('text', 'default');
        $record = $this->record('before');

        $this->edit($record->id, 'sent');

        $this->assertSame('sent', $this->textOf($record->id));
    }

    public function testAColumnFilledByTheDataLinkageIsSavedAsSent(): void
    {
        // its value comes from the page (another column chosen), so it is taken as sent
        $this->showAs('text', 'read_only', ['changedata_target_column_id' => '1', 'changedata_column_id' => '1']);
        $record = $this->record('before');

        $this->edit($record->id, 'sent');

        $this->assertSame('sent', $this->textOf($record->id));
    }

    public function testThePublicFormKeepsTheDefaultOfAReadOnlyColumn(): void
    {
        $form = CustomForm::getDefault($this->table());
        $public = PublicForm::query()->where('custom_form_id', $form->id)->where('active_flg', 1)->orderBy('id')->first();
        if (!isset($public)) {
            $this->markTestSkipped('no public form in the test data');
        }
        $this->showAs('text', 'read_only');

        \Auth::guard('admin')->logout();
        System::clearRequestSession();
        $page = strval($this->get($public->getUrl())->getContent());
        $data = [];
        preg_match_all('/<input[^>]*type="hidden"[^>]*>/', $page, $inputs);
        foreach ($inputs[0] as $input) {
            if (preg_match('/name="([^"]+)"/', $input, $name) && !str_starts_with($name[1], 'value[')) {
                preg_match('/value="([^"]*)"/', $input, $value);
                $data[html_entity_decode($name[1])] = html_entity_decode($value[1] ?? '');
            }
        }
        $data['value'] = ['text' => 'sent'];

        $model = $this->table()->getValueModel();
        $max = intval($model->query()->withoutGlobalScopes()->max('id'));
        $this->post($public->getUrl('create'), $data);

        /** @var \Exceedone\Exment\Model\CustomValue|null $made */
        $made = $model->query()->withoutGlobalScopes()->where('id', '>', $max)->orderByDesc('id')->first();
        $this->assertNotNull($made, 'the public form saved a record');
        $this->assertNotSame('sent', $made->getValue('text'));
    }
}
