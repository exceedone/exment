<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\ConditionType;
use Exceedone\Exment\Enums\CopyColumnType;
use Exceedone\Exment\Enums\CustomOperationType;
use Exceedone\Exment\Enums\FormBlockType;
use Exceedone\Exment\Enums\FormColumnType;
use Exceedone\Exment\Enums\RelationType;
use Exceedone\Exment\Enums\StorageMode;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Grid\Tools\GridInlineEditor;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomForm;
use Exceedone\Exment\Model\CustomFormBlock;
use Exceedone\Exment\Model\CustomFormColumn;
use Exceedone\Exment\Model\CustomOperation;
use Exceedone\Exment\Model\CustomOperationColumn;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\CustomValueModelScope;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\NewTableStorage;
use Exceedone\Exment\Services\Storage\StorageDefaults;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;

/**
 * A record points at records the user who saves may not see: they stay (HiddenReferences). JSON tables and tables with typed
 * columns only. ISOLATED test database only; NOT transactional (creates tables, runs DDL).
 */
class StorageHiddenReferencesTest extends FeatureTestBase
{
    use IsolatedStorageFixture;

    /** @var array<int, string> two records the user may see */
    private array $seen = [];
    /** @var array<int, string> two records the user may not see */
    private array $hidden = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolatedStorageSetUp();
        if (!StorageDefaults::driverSupported()) {
            $this->markTestSkipped('MySQL / MariaDB only');
        }
        config(['queue.default' => 'sync', 'exment.storage_new_table_mode' => 'column']);
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $model = $this->fresh(TestDefine::TESTDATA_TABLE_NAME_EDIT)->getValueModel();
        $texts = fn ($ids): array => $ids->map(fn ($id) => strval($id))->all();
        $visible = $texts($model->newQuery()->orderBy('id')->pluck('id'));
        $all = $texts($model->newQuery()->withoutGlobalScope(CustomValueModelScope::class)->orderBy('id')->pluck('id'));
        $this->seen = array_slice($visible, 0, 2);
        $this->hidden = array_slice(array_values(array_diff($all, $visible)), 0, 2);
        $this->assertSame([2, 2], [count($this->seen), count($this->hidden)]);
    }

    private function login(string $id): void
    {
        $this->be(LoginUser::findOrFail($id), 'admin');
        System::clearRequestSession();
    }

    private function fresh(string $name): CustomTable
    {
        System::clearCache();
        System::clearRequestSession();
        $table = CustomTable::getEloquent($name);
        $this->assertInstanceOf(CustomTable::class, $table);
        return $table;
    }

    /**
     * A table and its child, with "title" and the references "many" and "one".
     *
     * @return array{0: CustomTable, 1: CustomTable, 2: CustomRelation}
     */
    private function tables(string $state, bool $required = false): array
    {
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        config(['exment.storage_physical_only' => $state === StorageState::CLEANED]);
        $name = 'hyb_hid_' . substr(md5(uniqid('', true)), 0, 6);
        foreach ([$name, $name . '_c'] as $table_name) {
            CustomTable::create(['table_name' => $table_name, 'table_view_name' => $table_name, 'options' => ['search_enabled' => 1, 'all_user_editable_flg' => '1']]);
            $table = $this->fresh($table_name);
            /** @var class-string<\Illuminate\Database\Eloquent\Model> $modelClass */
            $modelClass = ltrim(strval(getModelName($table, true)), '\\');
            \Illuminate\Database\Eloquent\Relations\Relation::morphMap([$table_name => $modelClass]);
            $table->createTable();
        }
        $relation = CustomRelation::create([
            'parent_custom_table_id' => $this->fresh($name)->id, 'child_custom_table_id' => $this->fresh($name . '_c')->id, 'relation_type' => RelationType::ONE_TO_MANY,
        ]);
        $target = $this->fresh(TestDefine::TESTDATA_TABLE_NAME_EDIT)->id;
        foreach ([$name, $name . '_c'] as $table_name) {
            if ($state !== StorageState::JSON) {
                $this->assertNull(NewTableStorage::apply($this->fresh($table_name), StorageMode::PHYSICAL, 1));
            }
            foreach (['title' => [ColumnType::TEXT, []], 'many' => [ColumnType::SELECT_TABLE, ['select_target_table' => $target, 'multiple_enabled' => '1']],
                'one' => [ColumnType::SELECT_TABLE, ['select_target_table' => $target]]] as $column_name => [$type, $options]) {
                CustomColumn::create(['custom_table_id' => $this->fresh($table_name)->id, 'column_name' => $column_name, 'column_view_name' => $column_name,
                    'column_type' => $type, 'options' => $options + ($required && $type !== ColumnType::TEXT ? ['required' => '1'] : [])]);
            }
        }
        $parent = $this->fresh($name);
        $child = $this->fresh($name . '_c');
        $form = CustomForm::getDefault($parent);
        CustomFormColumn::whereIn('custom_form_block_id', CustomFormBlock::where('custom_form_id', $form->id)->pluck('id'))->delete();
        foreach ([[$parent, FormBlockType::DEFAULT], [$child, FormBlockType::ONE_TO_MANY]] as [$table, $type]) {
            $block = CustomFormBlock::where('custom_form_id', $form->id)->where('form_block_type', $type)->where('form_block_target_table_id', $table->id)->first()
                ?? CustomFormBlock::create(['custom_form_id' => $form->id, 'form_block_type' => $type, 'form_block_target_table_id' => $table->id, 'available' => 1]);
            DB::table('custom_form_blocks')->where('id', $block->id)->update(['available' => 1]);
            foreach (['title', 'many', 'one'] as $order => $column_name) {
                $shown = CustomColumn::getEloquent($column_name, $table);
                $this->assertInstanceOf(CustomColumn::class, $shown);
                CustomFormColumn::create(['custom_form_block_id' => $block->id, 'form_column_type' => FormColumnType::COLUMN, 'form_column_target_id' => $shown->id,
                    'row_no' => 1, 'column_no' => 1, 'width' => 4, 'order' => $order + 1, 'options' => ['field_showing_type' => 'default']]);
            }
        }
        return [$this->fresh($name), $this->fresh($name . '_c'), $relation];
    }

    /**
     * @param array<string, mixed> $values
     */
    private function row(CustomTable $table, array $values, ?CustomValue $parent = null): CustomValue
    {
        $row = $table->getValueModel();
        if (isset($parent)) {
            $row->setAttribute('parent_id', $parent->id);
            $row->setAttribute('parent_type', $parent->custom_table->table_name);
        }
        $row->setValue($values)->save();
        return $row;
    }

    /**
     * The values of the record as it is stored, read by an administrator.
     *
     * @return array{0: array<int, string>, 1: string|null}
     */
    private function stored(string $table, CustomValue $row): array
    {
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $record = $this->fresh($table)->getValueModel($row->id);
        $this->assertInstanceOf(CustomValue::class, $record);
        $value = $record->value;
        $one = $value['one'] ?? null;
        // an operation sent empty leaves one empty entry, as before
        $many = array_filter(array_map('strval', toArray($value['many'] ?? [])), fn ($id) => $id !== '');
        return [array_values($many), is_nullorempty($one) ? null : strval($one)];
    }

    /**
     * Sent by the user as the form sends it: a box of several with nothing chosen sends one empty entry.
     *
     * @param array<string, mixed> $input
     */
    private function save(CustomTable $table, CustomValue $row, array $input): void
    {
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $this->put(admin_url("data/{$table->table_name}/{$row->id}"), $input)->assertRedirect();
        $this->assertNull(session('errors'), strval(json_encode(session('errors'))));
    }

    /** @return array<string, array{0: string}> */
    public static function states(): array
    {
        return ['JSON' => [StorageState::JSON], 'typed columns only' => [StorageState::CLEANED]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('states')]
    public function testTheHiddenOnesStayWhenTheFormIsSaved(string $state): void
    {
        [$table, $child, $relation] = $this->tables($state);
        $name = $table->table_name;
        [$a, $b] = $this->seen;
        [$x, $y] = $this->hidden;
        $row = $this->row($table, ['title' => 't', 'many' => [$a, $x, $b, $y], 'one' => $x]);
        $line = $this->row($child, ['title' => 'c', 'many' => [$x, $a], 'one' => $y], $row);
        $key = $relation->getRelationName();
        $rows = fn (array $value) => [$key => [$line->id => ['id' => $line->id, '_remove_' => 0, 'value' => $value + ['title' => 'c']]]];

        // the page: the hidden ones are counted, not named
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $page = strval($this->get(admin_url("data/$name/{$row->id}/edit"))->assertOk()->getContent());
        $this->assertStringContainsString(esc_html(exmtrans('custom_value.help.hidden_references', ['count' => 2])), $page);
        $this->assertStringContainsString(esc_html(exmtrans('custom_value.help.hidden_reference')), $page);
        $this->assertStringNotContainsString('<option value="' . $x . '"', $page);

        // saved as it is shown
        $revisions = fn () => DB::table('revisions')->where('revisionable_type', $name)->where('revisionable_id', $row->id)->count();
        $before = $revisions();
        $this->save($table, $row, ['value' => ['title' => 't', 'many' => ['', $a, $b], 'one' => '']] + $rows(['many' => ['', $a], 'one' => '']));
        $this->assertSame([[$a, $x, $b, $y], $x], $this->stored($name, $row));
        $this->assertSame([[$x, $a], $y], $this->stored($child->table_name, $line));
        $this->assertSame($before, $revisions(), 'nothing changed: no history');

        // one taken out; every one the user sees taken out; another added
        $this->save($table, $row, ['value' => ['title' => 't', 'many' => ['', $b], 'one' => '']] + $rows(['many' => [''], 'one' => '']));
        $this->assertSame([[$x, $b, $y], $x], $this->stored($name, $row));
        $this->assertSame([[$x], $y], $this->stored($child->table_name, $line));
        $this->save($table, $row, ['value' => ['title' => 't', 'many' => [''], 'one' => '']] + $rows(['many' => [''], 'one' => '']));
        $this->assertSame([[$x, $y], $x], $this->stored($name, $row));
        $this->save($table, $row, ['value' => ['title' => 't', 'many' => ['', $a], 'one' => $b]] + $rows(['many' => ['', $b], 'one' => $a]));
        $this->assertSame([[$x, $y, $a], $b], $this->stored($name, $row), 'the one chosen takes the place of the hidden one');
        $this->assertSame([[$x, $b], $a], $this->stored($child->table_name, $line));

        // what a user may see goes when it is taken out, also the last one
        $this->save($table, $row, ['value' => ['title' => 't', 'many' => ['', $a], 'one' => '']] + $rows(['many' => ['', $b], 'one' => '']));
        $this->assertSame([[$x, $y, $a], null], $this->stored($name, $row));
        $this->assertSame([[$x, $b], null], $this->stored($child->table_name, $line));
    }

    /** Given to the API as a text of ids ("1,2"), stored as one element: every hidden one in it stays, on every screen. */
    #[\PHPUnit\Framework\Attributes\DataProvider('states')]
    public function testTheHiddenOnesOfATextOfIdsStay(string $state): void
    {
        [$table, $child, $relation] = $this->tables($state);
        $name = $table->table_name;
        [$a, $b] = $this->seen;
        [$x, $y] = $this->hidden;
        $text = "$a,$x, $b,$y";
        $row = $this->row($table, ['title' => 't', 'many' => $text]);
        $line = $this->row($child, ['title' => 'c', 'many' => "$x,$a"], $row);
        $this->assertSame([$text], $this->stored($name, $row)[0], 'stored as it was given');
        $this->assertSame(["$x,$a"], $this->stored($child->table_name, $line)[0]);
        $key = $relation->getRelationName();
        $rows = fn (array $many) => [$key => [$line->id => ['id' => $line->id, '_remove_' => 0, 'value' => ['title' => 'c', 'many' => $many, 'one' => '']]]];

        // the form and the rows of the child table: counted, and kept in their places. Saved, the text is a list
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $count = esc_html(exmtrans('custom_value.help.hidden_references', ['count' => 2]));
        $this->assertStringContainsString($count, strval($this->get(admin_url("data/$name/{$row->id}/edit"))->assertOk()->getContent()));
        $this->save($table, $row, ['value' => ['title' => 't', 'many' => ['', $a, $b], 'one' => '']] + $rows(['', $a]));
        $this->assertSame([$a, $x, $b, $y], $this->stored($name, $row)[0]);
        $this->assertSame([$x, $a], $this->stored($child->table_name, $line)[0]);

        // one taken out of a text; a text with hidden ones only, sent empty
        [$row, $only] = [$this->row($table, ['title' => 't', 'many' => $text]), $this->row($table, ['title' => 't', 'many' => "$x,$y"])];
        $this->save($table, $row, ['value' => ['title' => 't', 'many' => ['', $b], 'one' => '']]);
        $this->assertSame([$x, $b, $y], $this->stored($name, $row)[0]);
        $this->save($table, $only, ['value' => ['title' => 't', 'many' => [''], 'one' => '']]);
        $this->assertSame([$x, $y], $this->stored($name, $only)[0]);

        // the quick change of the board
        $row = $this->row($table, ['title' => 't', 'many' => $text]);
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $this->put(admin_url("webapi/data/$name/{$row->id}"), ['value' => ['many' => [$b]], GridInlineEditor::SCREEN_WRITE_KEY => 1])->assertOk();
        $this->assertSame([$x, $b, $y], $this->stored($name, $row)[0]);

        // the dialog of a button
        $row = $this->row($table, ['title' => 't', 'many' => $text]);
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $button = CustomOperation::create(['custom_table_id' => $table->id, 'operation_name' => 'text', 'operation_type' => [CustomOperationType::BUTTON],
            'options' => ['condition_join' => 'and', 'active_flg' => 1]]);
        $column = CustomColumn::getEloquent('many', $table);
        $this->assertInstanceOf(CustomColumn::class, $column);
        CustomOperationColumn::create(['custom_operation_id' => $button->id, 'view_column_type' => ConditionType::COLUMN, 'view_column_target_id' => $column->id,
            'operation_column_type' => CopyColumnType::INPUT, 'options' => ['operation_update_type' => 'default']]);
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $ajax = ['X-Requested-With' => 'XMLHttpRequest'];
        $dialog = $this->get(admin_url("data/$name/operationModal") . '?' . http_build_query(['suuid' => $button->suuid, 'id' => $row->id]), $ajax)->assertOk();
        $this->assertStringContainsString($count, strval($dialog->json('body')));
        $this->post(admin_url("data/$name/{$row->id}/operationClick"), ['suuid' => $button->suuid, 'many' => [$b]], $ajax)->assertOk()->assertJson(['result' => true]);
        $this->assertSame([$x, $b, $y], $this->stored($name, $row)[0]);
    }

    /** The administrator sees them all: what is taken out goes. A deleted record is not a hidden one. */
    public function testWhoSeesThemTakesThemOut(): void
    {
        [$table] = $this->tables(StorageState::JSON);
        [$a] = $this->seen;
        [$x] = $this->hidden;
        $row = $this->row($table, ['title' => 't', 'many' => [$a, $x, '99999999'], 'one' => $x]);
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $page = strval($this->get(admin_url("data/{$table->table_name}/{$row->id}/edit"))->assertOk()->getContent());
        $this->assertStringNotContainsString(esc_html(exmtrans('custom_value.help.hidden_reference')), $page);
        $this->put(admin_url("data/{$table->table_name}/{$row->id}"), ['value' => ['title' => 't', 'many' => ['', $a], 'one' => '']])->assertRedirect();
        $this->assertSame([[$a], null], $this->stored($table->table_name, $row));
    }

    /** A required column that has a hidden one only: saved as it is. A new record needs one. */
    public function testARequiredColumnWithAHiddenOneOnly(): void
    {
        [$table] = $this->tables(StorageState::JSON, true);
        [$x] = $this->hidden;
        $row = $this->row($table, ['title' => 't', 'many' => [$x], 'one' => $x]);
        $this->save($table, $row, ['value' => ['title' => 'changed', 'many' => [''], 'one' => '']]);
        $this->assertSame([[$x], $x], $this->stored($table->table_name, $row));
        $this->assertSame('changed', $this->fresh($table->table_name)->getValueModel($row->id)?->getValue('title'));

        $seen = $this->row($table, ['title' => 't', 'many' => [$this->seen[0]], 'one' => $this->seen[0]]);
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $this->put(admin_url("data/{$table->table_name}/{$seen->id}"), ['value' => ['title' => 'changed', 'many' => [''], 'one' => '']]);
        $this->assertNotNull(session('errors'), 'nothing hidden: required as before');
        $this->assertSame([[$this->seen[0]], $this->seen[0]], $this->stored($table->table_name, $seen));
    }

    /** The quick change on the board writes by the web API with a key: kept there. The API itself writes what it is given. */
    public function testTheBoardKeepsThemAndTheApiDoesNot(): void
    {
        [$table] = $this->tables(StorageState::JSON);
        [$a, $b] = $this->seen;
        [$x] = $this->hidden;
        $row = $this->row($table, ['title' => 't', 'many' => [$a, $x]]);
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $url = admin_url("webapi/data/{$table->table_name}/{$row->id}");
        $this->put($url, ['value' => ['many' => [$b]], GridInlineEditor::SCREEN_WRITE_KEY => 1])->assertOk();
        $this->assertSame([$x, $b], $this->stored($table->table_name, $row)[0]);
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $this->put($url, ['value' => ['many' => [$b]]])->assertOk();
        $this->assertSame([$b], $this->stored($table->table_name, $row)[0]);
    }

    /**
     * A button that updates many records at once: what is entered in its dialog keeps them, in every record; a value set in the
     * button is written as it is. (The bulk edit of the list writes like the board: the test above.)
     */
    public function testAButtonForManyRecordsKeepsThem(): void
    {
        [$table] = $this->tables(StorageState::JSON);
        [$a, $b] = $this->seen;
        [$x, $y] = $this->hidden;
        $first = $this->row($table, ['title' => 't', 'many' => [$a, $x]]);
        $second = $this->row($table, ['title' => 't', 'many' => [$y]]);
        $ids = $first->id . ',' . $second->id;
        $button = function (int $type, ?string $value) use ($table): CustomOperation {
            $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
            $operation = CustomOperation::create(['custom_table_id' => $table->id, 'operation_name' => 'many', 'operation_type' => [CustomOperationType::BUTTON, CustomOperationType::BULK_UPDATE],
                'options' => ['condition_join' => 'and', 'active_flg' => 1]]);
            $column = CustomColumn::getEloquent('many', $table);
            $this->assertInstanceOf(CustomColumn::class, $column);
            CustomOperationColumn::create(['custom_operation_id' => $operation->id, 'view_column_type' => ConditionType::COLUMN,
                'view_column_target_id' => $column->id, 'operation_column_type' => $type, 'update_value_text' => $value, 'options' => ['operation_update_type' => 'default']]);
            $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
            return CustomOperation::query()->where('id', $operation->id)->firstOrFail();
        };
        $input = $button(CopyColumnType::INPUT, null);
        $dialog = fn ($id): string => strval($this->get(admin_url("data/{$table->table_name}/operationModal") . '?' . http_build_query(['suuid' => $input->suuid, 'id' => $id]),
            ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->json('body'));
        $line = fn (int $count): string => esc_html(exmtrans('custom_value.help.hidden_references', ['count' => $count]));
        $this->assertStringContainsString($line(2), $dialog($ids), 'the hidden ones of both records');
        $this->assertStringContainsString($line(1), $dialog($first->id));
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->assertStringNotContainsString($line(2), $dialog($ids), 'who sees them is told nothing');
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $this->assertTrue($input->execute($this->fresh($table->table_name), $ids, ['many' => [$b]]));
        $this->assertSame([$x, $b], $this->stored($table->table_name, $first)[0]);
        $this->assertSame([$y, $b], $this->stored($table->table_name, $second)[0]);
        // the dialog opens empty. Sent so, a box of several empties the column, as it did: what the person sees goes, the hidden ones stay
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $plain = $this->row($table, ['title' => 't', 'many' => [$a, $b]]);
        foreach ([[$first, [$x]], [$plain, []]] as [$record, $left]) {
            $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
            $this->post(admin_url("data/{$table->table_name}/{$record->id}/operationClick"), ['suuid' => $input->suuid, 'many' => ['']], ['X-Requested-With' => 'XMLHttpRequest'])
                ->assertOk()->assertJson(['result' => true]);
            $this->assertSame($left, $this->stored($table->table_name, $record)[0]);
        }
        $operation = $button(CopyColumnType::DEFAULT, $a);
        $this->assertTrue($operation->execute($this->fresh($table->table_name), $ids));
        $this->assertSame([$a], $this->stored($table->table_name, $first)[0]);
    }

    /** A column that took several and takes one now (SeveralToOne): the list of a record stays, also with a hidden one in it. */
    public function testAnOldListOfAColumnThatTakesOneNowStays(): void
    {
        [$table] = $this->tables(StorageState::JSON);
        [$a, $b] = $this->seen;
        [$x] = $this->hidden;
        $lists = [[$a, $x], [$x]];
        $rows = array_map(fn ($list) => $this->row($table, ['title' => 't', 'many' => $list]), $lists);
        $column = CustomColumn::getEloquent('many', $table);
        $this->assertInstanceOf(CustomColumn::class, $column);
        $options = json_decode(strval(DB::table('custom_columns')->where('id', $column->id)->value('options')), true);
        DB::table('custom_columns')->where('id', $column->id)->update(['options' => json_encode(array_merge($options, ['multiple_enabled' => '0']))]);
        foreach ($rows as $i => $row) {
            $this->save($table, $row, ['value' => ['title' => 'changed', 'many' => '', 'one' => '']]);
            $this->assertSame($lists[$i], $this->stored($table->table_name, $row)[0]);
        }
        // another one chosen takes the place of the list
        $this->save($table, $rows[0], ['value' => ['title' => 'changed', 'many' => $b, 'one' => '']]);
        $this->assertSame([$b], $this->stored($table->table_name, $rows[0])[0]);
    }
}
