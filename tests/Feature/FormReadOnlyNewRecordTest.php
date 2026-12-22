<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomForm;
use Exceedone\Exment\Model\CustomFormColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\PublicForm;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * Read-only columns of a new record that starts from other values: a copy (create?copy_id=) and a
 * public form with the values of its URL save the value the form showed, not the default and not
 * the value sent.
 */
class FormReadOnlyNewRecordTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function tearDown(): void
    {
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
        $this->assertInstanceOf(CustomValue::class, $made, 'the record was made');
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

    public function testACopyKeepsTheResultOfAFormulaThePageShowed(): void
    {
        $column = CustomColumn::getEloquent('integer', $this->table());
        $this->assertInstanceOf(CustomColumn::class, $column);
        $column->setOption('calc_formula', '${value:decimal} * 2');
        $column->save();
        $this->readOnly('integer');
        // not the result of now (20)
        $source = $this->record(['decimal' => 10, 'integer' => 7]);

        $same = $this->create(['readonly_copy_id' => strval($source->id), 'value' => ['text' => 'copy', 'decimal' => '10', 'integer' => '7']]);
        $changed = $this->create(['readonly_copy_id' => strval($source->id), 'value' => ['text' => 'copy', 'decimal' => '11', 'integer' => '22']]);

        $this->assertEquals(7, $same->value['integer']);
        $this->assertEquals(22, $changed->value['integer']);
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

    public function testACopyOfARecordTheUserMayNotSeeKeepsTheDefault(): void
    {
        $this->readOnly('text', TestDefine::TESTDATA_TABLE_NAME_EDIT);
        $source = $this->table(TestDefine::TESTDATA_TABLE_NAME_EDIT)->getValueModel();
        $source->setValue(['text' => 'the source']);
        $source->save();
        // may edit the own records of the table only, and this one is of the administrator
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_DEV_USERB));
        $this->assertNotTrue($source->enableAccess());

        $made = $this->create(['readonly_copy_id' => strval($source->id), 'value' => ['text' => 'sent']], TestDefine::TESTDATA_TABLE_NAME_EDIT);

        $this->assertNotSame('the source', $made->getValue('text'));
        $this->assertNotSame('sent', $made->getValue('text'));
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

        $made = $model->query()->withoutGlobalScopes()->where('id', '>', $max)->orderByDesc('id')->first();
        return $made instanceof CustomValue ? $made : null;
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
}
