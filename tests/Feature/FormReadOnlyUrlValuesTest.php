<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomForm;
use Exceedone\Exment\Model\CustomFormColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\PublicForm;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A public form with "use URL values as defaults": the value of the URL for a read-only column is
 * saved as the page shows it. A value the page does not show (a choice that is not in the list, an
 * unreadable date) or that the check of the column refuses is empty, and the record is saved.
 */
class FormReadOnlyUrlValuesTest extends FeatureTestBase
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
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS_FORTEST);
        return $table;
    }

    /**
     * The public form of the table, the column read-only.
     */
    protected function publicForm(string $name): PublicForm
    {
        $form = CustomForm::getDefault($this->table());
        $column = CustomColumn::getEloquent($name, $this->table());
        $this->assertNotNull($column);
        foreach ($form->custom_form_blocks as $block) {
            /** @var CustomFormColumn $formColumn */
            foreach ($block->custom_form_columns as $formColumn) {
                if ($formColumn->form_column_target_id == $column->id && $formColumn->form_column_type == 0) {
                    $formColumn->options = array_merge($formColumn->options ?? [], ['field_showing_type' => 'read_only', 'read_only' => '1', 'view_only' => '0']);
                    $formColumn->save();
                }
            }
        }
        /** @var PublicForm|null $public */
        $public = PublicForm::query()->where('custom_form_id', $form->id)->where('active_flg', 1)->orderBy('id')->first();
        $this->assertInstanceOf(PublicForm::class, $public);
        $public->setOption('use_default_query', '1');
        $public->setOption('use_confirm', '0');
        $public->save();
        \Auth::guard('admin')->logout();
        System::clearCache();
        System::clearRequestSession();
        return $public;
    }

    /**
     * The value saved with the value of the URL, nothing sent for the column.
     *
     * @param mixed $value
     * @return mixed
     */
    protected function saved(PublicForm $public, string $name, $value)
    {
        $model = $this->table()->getValueModel();
        $max = intval($model->query()->withoutGlobalScopes()->max('id'));
        System::clearRequestSession();
        $this->post($public->getUrl('create') . '?' . http_build_query(['value_' . $name => $value]), [
            '_token' => 'test',
            'value' => $name === 'textarea' ? ['integer' => rand(1, 99999999)] : ['textarea' => 'sent'],
        ]);
        System::clearRequestSession();
        $made = $model->query()->withoutGlobalScopes()->where('id', '>', $max)->orderByDesc('id')->first();
        $this->assertInstanceOf(CustomValue::class, $made, 'the public form saved a record');
        return array_get($made->value, $name);
    }

    /**
     * The column, the value of the URL, and what is saved: what the page shows in the browser,
     * empty when the check of the column refuses it.
     *
     * @return array<string, array<int, mixed>>
     */
    public static function values(): array
    {
        $cases = [
            ['select', 'foo', 'foo'],
            ['select', 'zzz', null],
            ['select', 'foo,bar', null],
            ['select', '<b>x</b>', null],
            ['select', ['foo'], null],
            ['select_multiple', 'foo', ['foo']],
            ['select_multiple', ['foo', 'bar'], ['foo', 'bar']],
            ['select_multiple', ['foo', 'zzz'], ['foo']],
            ['select_multiple', 'zzz', null],
            // the page takes a text with commas as one value: nothing is chosen
            ['select_multiple', 'foo,bar', null],
            ['select_valtext', 'foo', 'foo'],
            ['select_valtext', 'FOO', 'foo'],
            ['select_valtext', 'zzz', null],
            ['select_valtext_multiple', ['FOO', 'bar'], ['foo', 'bar']],
            ['select_valtext_multiple', 'zzz', null],
            ['select_table', '1', '1'],
            ['select_table', '99999', null],
            ['select_table', 'abc', null],
            ['select_table_multiple', ['1', '2'], ['1', '2']],
            ['select_table_multiple', ['1', '99999'], ['1']],
            ['user', '1', '1'],
            ['user', '99999', null],
            ['user', 'abc', null],
            ['organization', '1', '1'],
            ['organization', '99999', null],
            ['yesno', '1', 1],
            ['yesno', 'YES', 1],
            ['yesno', 'true', 1],
            ['yesno', 'NO', 0],
            ['yesno', 'false', 0],
            ['yesno', 'zzz', 0],
            ['boolean', 'ok', 'ok'],
            ['boolean', 'OK', 'ok'],
            ['boolean', 'zzz', 'ng'],
            ['date', '2026-01-05', '2026-01-05'],
            ['date', '2026/1/5', '2026-01-05'],
            ['date', 'tomorrow', null],
            ['date', '2026-13-45', null],
            ['date', 'zzz', null],
            ['time', '9:30', '09:30:00'],
            ['time', 'zzz', null],
            ['datetime', '2026/1/5 9:30', '2026-01-05 09:30:00'],
            ['datetime', 'zzz', null],
            ['integer', '5', '5'],
            ['integer', '-3', '-3'],
            ['integer', '1,000', null],
            ['integer', '5.5', null],
            ['integer', 'abc', null],
            ['decimal', '5.25', '5.25'],
            ['decimal', 'abc', null],
            ['currency', '1,000', '1000'],
            ['currency', 'abc', null],
            ['text', 'a b', 'a b'],
            ['text', '<b>x</b>', '<b>x</b>'],
            ['text', ['x'], null],
            ['textarea', 'a b', 'a b'],
            ['email', 'a@example.com', 'a@example.com'],
            ['email', 'zzz', null],
            ['url', 'https://example.com', 'https://example.com'],
            ['url', 'javascript:alert(1)', null],
        ];
        $result = [];
        foreach ($cases as $case) {
            $result[$case[0] . ' ' . json_encode($case[1])] = $case;
        }
        return $result;
    }

    /**
     * @param mixed $value
     * @param mixed $expected
     */
    #[DataProvider('values')]
    public function testAValueOfTheUrlIsSavedAsThePageShowsIt(string $name, $value, $expected): void
    {
        $public = $this->publicForm($name);

        $saved = $this->saved($public, $name, $value);

        if (is_null($expected)) {
            $this->assertEmpty($saved);
        } elseif (is_array($expected)) {
            $this->assertSame($expected, $saved);
        } else {
            $this->assertSame(strval($expected), strval($saved));
        }
    }

    public function testAListForAColumnWithOneValueOpensThePage(): void
    {
        foreach (['text', 'select', 'select_table', 'date', 'yesno', 'integer'] as $name) {
            $public = $this->publicForm($name);
            $page = strval($this->get($public->getUrl() . '?value_' . $name . '[]=x')->getContent());
            $this->assertStringContainsString('name="value[' . $name . ']"', $page, $name);
        }
    }

    public function testAListOfTheUrlStaysInTheAddressOfTheForm(): void
    {
        $public = $this->publicForm('select_multiple');

        $page = strval($this->get($public->getUrl() . '?value_select_multiple[]=foo&value_select_multiple[]=bar')->getContent());

        $this->assertStringContainsString('create?value_select_multiple%5B0%5D=foo&value_select_multiple%5B1%5D=bar', html_entity_decode($page));
    }

    public function testWithoutAValueInTheUrlTheDefaultOfTheColumnIsSaved(): void
    {
        $column = CustomColumn::getEloquent('select', $this->table());
        $this->assertInstanceOf(CustomColumn::class, $column);
        $column->setOption('default', 'bar');
        $column->save();
        $public = $this->publicForm('select');

        $this->assertSame('bar', $this->saved($public, 'select', ''));
        // the page shows the value of the URL, not the default: nothing is chosen
        $this->assertEmpty($this->saved($public, 'select', 'zzz'));
    }

    public function testAChoiceNotInTheListIsNotShownOnThePage(): void
    {
        $public = $this->publicForm('select');

        $page = strval($this->get($public->getUrl() . '?value_select=bar')->getContent());
        $this->assertMatchesRegularExpression('/<option value="bar" selected/', $page);

        System::clearRequestSession();
        $page = strval($this->get($public->getUrl() . '?value_select=zzz')->getContent());
        $this->assertDoesNotMatchRegularExpression('/<option value="[^"]*" selected/', $page);
    }
}
