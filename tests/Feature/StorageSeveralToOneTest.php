<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Exceptions\StorageConversionException;
use Exceedone\Exment\Exceptions\StorageTypeChangeRefusedException;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomForm;
use Exceedone\Exment\Model\CustomFormBlock;
use Exceedone\Exment\Model\CustomFormColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Enums\FilterOption;
use Exceedone\Exment\Enums\FormBlockType;
use Exceedone\Exment\Enums\FormColumnType;
use Exceedone\Exment\Services\Dashboard\FilterValue;
use Exceedone\Exment\Services\DataImportExport\Actions\Import\CustomTableAction;
use Exceedone\Exment\Services\TemplateImportExport\TemplateImporter;
use Exceedone\Exment\Services\ViewFilter\ViewFilterBase;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;
use Exceedone\Exment\Tests\Support\TablesOfEveryStorage;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * "Allow multiple select" of a column turned off: refused while a record has a list, for every kind of table and by every
 * way that saves the setting. A column changed before that check has lists in its records: they are shown, a list of one is
 * chosen in the form and saved as its value, a list of several stays until one of them is chosen. The other direction keeps
 * every value.
 * ISOLATED test database only (DDL, not transactional).
 */
class StorageSeveralToOneTest extends ApiTestBase
{
    use IsolatedStorageFixture;
    use TablesOfEveryStorage;

    private const ONE = ['ref' => ['1'], 'usr' => ['2'], 'org' => ['1'], 'sel' => ['あ'], 'val' => ['b']];
    private const TWO = ['ref' => ['1', '2'], 'usr' => ['2', '3'], 'org' => ['1', '2'], 'sel' => ['あ', 'い'], 'val' => ['b', '0']];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTablesOfEveryStorage();
    }

    private function table(string $kind, bool $several = true): CustomTable
    {
        $options = ['multiple_enabled' => $several ? '1' : '0'];
        return $this->makeTable($kind, 'sevone', [
            ['ref', ColumnType::SELECT_TABLE, $options + ['index_enabled' => '1', 'select_target_table_name' => TestDefine::TESTDATA_TABLE_NAME_EDIT]],
            ['usr', ColumnType::USER, $options + ['index_enabled' => '1']],
            ['org', ColumnType::ORGANIZATION, $options + ['index_enabled' => '1']],
            ['sel', ColumnType::SELECT, $options + ['index_enabled' => '1', 'select_item' => "あ\r\nい\r\nう"]],
            ['val', ColumnType::SELECT_VALTEXT, $options + ['index_enabled' => '1', 'select_item_valtext' => "0,ゼロ\r\nb,ビー\r\nc,シー"]],
            ['doc', ColumnType::FILE, $options],
            ['pic', ColumnType::IMAGE, $options],
            ['memo', ColumnType::TEXT, []],
        ]);
    }

    private function asWeb(): void
    {
        app('auth')->forgetGuards();
        // a call of the API before leaves its own login as the one Exment asks
        \Exment::setGuard(Define::AUTHENTICATE_KEY_WEB);
        System::clearRequestSession();
        $this->actingAs(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
    }

    /** @param array<string, mixed> $value */
    private function newRow(CustomTable $table, array $value): int
    {
        $row = $this->fresh($table->table_name)->getValueModel();
        $row->setValue($value)->save();
        return intval($row->id);
    }

    private function row(CustomTable $table, int $id): CustomValue
    {
        $row = $this->fresh($table->table_name)->getValueModel($id);
        $this->assertInstanceOf(CustomValue::class, $row);
        return $row;
    }

    /** @return array<string, mixed> what the record has in these columns */
    private function values(CustomTable $table, int $id): array
    {
        $value = json_decode(strval(json_encode($this->row($table, $id)->value)), true);
        return array_map(fn ($column) => $value[$column] ?? null, array_combine(array_keys(self::ONE), array_keys(self::ONE)));
    }

    /** The columns set to take one without the check, as an older version did it. */
    private function changedByAnOlderVersion(CustomTable $table): void
    {
        foreach (CustomColumn::where('custom_table_id', $table->id)->get() as $column) {
            $options = json_decode(strval(DB::table('custom_columns')->where('id', $column->id)->value('options')), true);
            if (isset($options['multiple_enabled'])) {
                DB::table('custom_columns')->where('id', $column->id)->update(['options' => json_encode(['multiple_enabled' => '0'] + $options)]);
            }
        }
        $this->assertFalse($this->column($this->fresh($table->table_name), 'ref')->isMultipleEnabled());
    }

    private function switchTo(CustomTable $table, string $name, string $several): void
    {
        $this->column($this->fresh($table->table_name), $name)->setOption('multiple_enabled', $several)->save();
    }

    private function refusal(string $column, int $count): string
    {
        return strval(exmtrans('custom_column.multiple_to_single_refused', ['column' => $column, 'count' => $count]));
    }

    #[DataProvider('kinds')]
    public function testRefusedWhileARecordHasAList(string $kind): void
    {
        $table = $this->table($kind);
        $this->newRow($table, ['memo' => 'no value']);
        $kept = $this->newRow($table, self::ONE + ['doc' => ['a/x.txt'], 'pic' => ['a/x.png']]);
        $this->row($table, $this->newRow($table, self::TWO + ['doc' => ['a/y.txt'], 'pic' => ['a/y.png']]))->delete();

        foreach (['ref', 'usr', 'org', 'sel', 'val', 'doc', 'pic'] as $name) {
            try {
                $this->switchTo($table, $name, '0');
                $this->fail("$name: not refused");
            } catch (StorageTypeChangeRefusedException $ex) {
                $this->assertSame($this->refusal($name, 2), $ex->reason(), 'with the record in the trash');
            }
            $column = $this->column($this->fresh($table->table_name), $name);
            $this->assertTrue($column->isMultipleEnabled(), "$name: as it was");
            // another setting of the column is saved
            $column->setOption('help', 'changed')->save();
        }
        $this->assertSame(self::ONE, $this->values($table, $kept));

        // the setting screen
        $column = $this->column($this->fresh($table->table_name), 'sel');
        $this->put(admin_url("column/{$table->table_name}/{$column->id}"), ['column_view_name' => 'sel', 'order' => 0, 'options' => ['select_item' => "あ\r\nい\r\nう", 'multiple_enabled' => '0', 'index_enabled' => '1']])->assertStatus(302);
        $this->assertStringContainsString($this->refusal('sel', 2), strval(json_encode(session('toastr'), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . strval(session('toastr')?->first('message')));
        $this->assertTrue($this->column($this->fresh($table->table_name), 'sel')->isMultipleEnabled());

        // a template: nothing of it is imported
        $other = 'sevone_new' . substr(md5(uniqid('', true)), 0, 6);
        $template = fn (array $options) => ['custom_tables' => [
            ['table_name' => $other, 'table_view_name' => $other, 'custom_columns' => []],
            ['table_name' => $table->table_name, 'table_view_name' => $table->table_name, 'custom_columns' => [['column_name' => 'sel', 'column_view_name' => 'sel', 'column_type' => 'select', 'options' => $options]]],
        ]];
        try {
            (new TemplateImporter())->import($template(['multiple_enabled' => '0']));
            $this->fail('the template: not refused');
        } catch (StorageTypeChangeRefusedException $ex) {
            $this->assertSame($this->refusal('sel', 2), $ex->reason());
        }
        $this->assertSame(0, DB::table('custom_tables')->where('table_name', $other)->count(), 'stopped before anything was written');
        // a template that does not name the setting
        (new TemplateImporter())->import($template(['help' => 'from the template']));
        $this->assertTrue($this->column($this->fresh($table->table_name), 'sel')->isMultipleEnabled());
        // an update leaves the column
        (new TemplateImporter())->import($template(['multiple_enabled' => '0']), false, true);
        $this->assertTrue($this->column($this->fresh($table->table_name), 'sel')->isMultipleEnabled());

        // no record has a value any more
        DB::table(getDBTableName($table))->delete();
        $this->newRow($table, ['memo' => 'no value']);
        foreach (['ref', 'sel', 'doc'] as $name) {
            $this->switchTo($table, $name, '0');
            $this->assertFalse($this->column($this->fresh($table->table_name), $name)->isMultipleEnabled(), $name);
        }
    }

    /**
     * What is chosen in the boxes of a page, by column ('' when it says so or nothing does).
     *
     * @return array<string, array<int, string>>
     */
    private function chosen(string $html): array
    {
        $page = new \DOMDocument();
        $this->assertTrue(@$page->loadHTML('<?xml encoding="UTF-8"?>' . $html));
        $chosen = [];
        foreach ($page->getElementsByTagName('select') as $select) {
            if (preg_match('/\[(ref|usr|org|sel|val)\]$/', $select->getAttribute('name'), $m) !== 1) {
                continue;
            }
            $chosen[$m[1]] ??= [];
            foreach ($select->getElementsByTagName('option') as $option) {
                if ($option->hasAttribute('selected') && $option->getAttribute('value') !== '') {
                    $chosen[$m[1]][] = $option->getAttribute('value');
                }
            }
        }
        return $chosen;
    }

    /** @return array<string, array{0: bool}> */
    public static function converted(): array
    {
        return ['json' => [false], 'converted to typed columns' => [true]];
    }

    #[DataProvider('converted')]
    public function testTheListsOfAColumnChangedBefore(bool $converted): void
    {
        $table = $this->table('json');
        [$one, $two] = [$this->newRow($table, self::ONE + ['memo' => 'one']), $this->newRow($table, self::TWO + ['memo' => 'two'])];
        [$byForm, $byApi, $byImport] = [$this->newRow($table, self::ONE), $this->newRow($table, self::TWO), $this->newRow($table, self::TWO)];
        $names = array_map(fn ($column) => $this->row($table, $two)->getValue($column, true), array_combine(array_keys(self::TWO), array_keys(self::TWO)));
        $this->assertSame('あ、い', str_replace(exmtrans('common.separate_word'), '、', $names['sel']));
        $this->changedByAnOlderVersion($table);
        if ($converted) {
            $this->toPhysicalRead($this->fresh($table->table_name));
        }
        $table = $this->fresh($table->table_name);
        $this->assertSame([self::ONE, self::TWO], [$this->values($table, $one), $this->values($table, $two)]);

        // the list, the detail and getValue() show every value
        foreach (["data/{$table->table_name}", "data/{$table->table_name}/$two"] as $address) {
            $html = html_entity_decode(strip_tags(strval($this->get(admin_url($address))->assertStatus(200)->getContent())));
            foreach ($names as $column => $text) {
                foreach (explode(exmtrans('common.separate_word'), $text) as $name) {
                    $this->assertTrue(str_contains($html, $name), "$address: $column '$name'");
                }
            }
        }
        foreach ($names as $column => $text) {
            $this->assertSame($text, $this->row($table, $two)->getValue($column, true), $column);
        }

        // other columns only: the model, the API, an import
        $token = $this->getAdminAccessToken([ApiScope::VALUE_READ, ApiScope::VALUE_WRITE]);
        $ways = [
            'model' => fn (int $id) => $this->row($table, $id)->setValue('memo', 'by model')->save(),
            'api' => function (int $id) use ($table, $token) {
                $this->withHeaders(['Authorization' => "Bearer $token"])->put(admin_urls('api', 'data', $table->table_name, $id), ['value' => ['memo' => 'by api']])->assertStatus(200);
                $this->asWeb();
            },
            'import' => function (int $id) use ($table) {
                $sheet = [['id', 'value.memo'], ['ID', 'memo'], [strval($id), 'by import']];
                $result = (new CustomTableAction(['custom_table' => $this->fresh($table->table_name)]))->import([$table->table_name => $sheet]);
                $this->assertTrue(is_array($result) && ($result['result'] ?? false) === true, strval(json_encode($result)));
            },
        ];
        $asValues = array_map(fn ($list) => $list[0], self::ONE);
        foreach ($ways as $way => $save) {
            $save($two);
            $this->assertSame("by $way", $this->row($table, $two)->getValue('memo'));
            $this->assertSame(self::TWO, $this->values($table, $two), "$way: the lists stay");
            $save($one);
            $this->assertEquals($asValues, $this->values($table, $one), "$way: the only value");
        }

        // emptied on purpose, by the API and by a file with the column: emptied
        $this->withHeaders(['Authorization' => "Bearer $token"])->put(admin_urls('api', 'data', $table->table_name, $byApi), ['value' => ['ref' => null, 'usr' => '', 'org' => null, 'sel' => null, 'val' => '']])->assertStatus(200);
        $this->asWeb();
        $sheet = [['id', 'value.ref', 'value.usr', 'value.org', 'value.sel', 'value.val'], ['ID', 'ref', 'usr', 'org', 'sel', 'val'], [strval($byImport), null, null, null, null, null]];
        $result = (new CustomTableAction(['custom_table' => $this->fresh($table->table_name)]))->import([$table->table_name => $sheet]);
        $this->assertTrue(is_array($result) && ($result['result'] ?? false) === true, strval(json_encode($result)));
        foreach (['the API' => $byApi, 'an import' => $byImport] as $way => $id) {
            $this->assertSame([], array_filter($this->values($table, $id), fn ($v) => !is_nullorempty($v)), $way);
        }

        // the form
        $form = CustomForm::getDefault($this->fresh($table->table_name));
        foreach (['one' => $byForm, 'two' => $two] as $case => $id) {
            $html = strval($this->get(admin_url("data/{$table->table_name}/$id/edit"))->assertStatus(200)->getContent());
            $chosen = $this->chosen($html);
            $this->assertEqualsCanonicalizing(array_keys(self::ONE), array_keys($chosen));
            $kept = html_entity_decode($html);
            foreach ($chosen as $column => $values) {
                $this->assertSame($case === 'one' ? [strval($asValues[$column])] : [], $values, "$case: $column");
                $text = strval(exmtrans('custom_value.help.several_values_kept', ['count' => 2, 'values' => $names[$column]]));
                $this->assertSame($case === 'two', str_contains($kept, $text), "$case: $text");
            }
            // saved as it was opened
            $this->put(admin_url("data/{$table->table_name}/$id"), ['formid' => $form->suuid, 'value' => array_map(fn ($values) => $values[0] ?? '', $chosen) + ['memo' => 'by form']])->assertStatus(302);
            $this->assertSame('by form', $this->row($table, $id)->getValue('memo'));
            $case === 'one' ? $this->assertEquals($asValues, $this->values($table, $id)) : $this->assertSame(self::TWO, $this->values($table, $id));
        }
        // one is chosen
        $choice = ['ref' => '2', 'usr' => '3', 'org' => '2', 'sel' => 'い', 'val' => '0'];
        $this->put(admin_url("data/{$table->table_name}/$two"), ['formid' => $form->suuid, 'value' => $choice + ['memo' => 'chosen']])->assertStatus(302);
        $this->assertEquals($choice, $this->values($table, $two));
        // and can be emptied then
        $this->put(admin_url("data/{$table->table_name}/$two"), ['formid' => $form->suuid, 'value' => array_fill_keys(array_keys($choice), '') + ['memo' => 'emptied']])->assertStatus(302);
        $this->assertSame([], array_filter($this->values($table, $two), fn ($v) => !is_nullorempty($v)));
    }

    /** The rows of a child table in the form of the parent: each with its own value. */
    public function testTheRowsOfAChildTable(): void
    {
        // of the test data: the class of a table made here does not learn of a relation made after it
        $parent = $this->fresh(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE);
        $child = $this->fresh(TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE);
        // the database is not rolled back: of an earlier run
        CustomColumn::where('custom_table_id', $child->id)->whereIn('column_name', ['sel', 'usr'])->get()->each(fn (CustomColumn $column) => $column->delete());
        CustomColumn::create(['custom_table_id' => $child->id, 'column_name' => 'sel', 'column_view_name' => 'sel', 'column_type' => ColumnType::SELECT, 'options' => ['select_item' => "あ\r\nい\r\nう"]]);
        CustomColumn::create(['custom_table_id' => $child->id, 'column_name' => 'usr', 'column_view_name' => 'usr', 'column_type' => ColumnType::USER, 'options' => []]);
        $child = $this->fresh($child->table_name);
        $form = $this->fresh($parent->table_name)->getPriorityForm();
        $block = CustomFormBlock::where('custom_form_id', $form->id)->where('form_block_type', FormBlockType::ONE_TO_MANY)->where('form_block_target_table_id', $child->id)->first()
            ?? CustomFormBlock::create(['custom_form_id' => $form->id, 'form_block_view_name' => 'rows', 'form_block_type' => FormBlockType::ONE_TO_MANY, 'form_block_target_table_id' => $child->id, 'available' => 1]);
        DB::table('custom_form_blocks')->where('id', $block->id)->update(['available' => 1]);
        foreach (['sel', 'usr'] as $i => $name) {
            (new CustomFormColumn())->forceFill(['custom_form_block_id' => $block->id, 'form_column_type' => FormColumnType::COLUMN, 'form_column_target_id' => $this->column($child, $name)->id, 'row_no' => 1, 'column_no' => 1, 'order' => $i + 1])->save();
        }
        $row = $this->fresh($parent->table_name)->getValueModel();
        $row->setValue(['text' => 'parent'])->save();
        $lines = [];
        foreach ([['sel' => ['い'], 'usr' => ['3']], ['sel' => ['あ', 'う'], 'usr' => ['2', '3']]] as $lists) {
            $line = $this->fresh($child->table_name)->getValueModel();
            $line->setValue('text', 'line');
            $line->parent_id = $row->id;
            $line->parent_type = $parent->table_name;
            $line->save();
            DB::table(getDBTableName($child))->where('id', $line->id)->update(['value' => json_encode($lists + ['text' => 'line'])]);
            $lines[] = $line->id;
        }
        $this->asWeb();
        $html = strval($this->get(admin_url("data/{$parent->table_name}/{$row->id}/edit"))->assertStatus(200)->getContent());
        $chosen = $this->chosen($html);
        $this->assertSame([['い'], ['3']], [$chosen['sel'] ?? null, $chosen['usr'] ?? null]);
        $text = strval(exmtrans('custom_value.help.several_values_kept', ['count' => 2, 'values' => 'あ' . exmtrans('common.separate_word') . 'う']));
        $this->assertTrue(str_contains(html_entity_decode($html), $text), $text);

        // shown only: every value
        $showing = function (string $type) use ($block) {
            foreach (CustomFormColumn::where('custom_form_block_id', $block->id)->get() as $formColumn) {
                $formColumn->options = array_merge((array)$formColumn->options, ['field_showing_type' => $type]);
                $formColumn->save();
            }
            System::clearCache();
            System::clearRequestSession();
        };
        $showing('view_only');
        $shown = html_entity_decode(strip_tags(strval($this->get(admin_url("data/{$parent->table_name}/{$row->id}/edit"))->assertStatus(200)->getContent())));
        $users = $this->row($child, intval($lines[1]));
        foreach (['sel', 'usr'] as $name) {
            $this->assertTrue(str_contains($shown, strval($users->getValue($name, true))), "$name: " . strval($users->getValue($name, true)));
        }
        $showing('default');

        // the form is sent as it was opened: the only value, and the list
        preg_match('/name="([^"]+)\[' . $lines[0] . '\]\[value\]\[sel\]"/', $html, $m);
        $this->assertNotEmpty($m[1] ?? null, 'the name of the rows');
        $rows = [];
        foreach ([['い', '3'], ['', '']] as $i => [$sel, $usr]) {
            $rows[$lines[$i]] = ['id' => $lines[$i], '_remove_' => 0, 'value' => ['sel' => $sel, 'usr' => $usr]];
        }
        $this->put(admin_url("data/{$parent->table_name}/{$row->id}"), ['formid' => $form->suuid, 'value' => ['text' => 'saved'], $m[1] => $rows])->assertStatus(302);
        $this->assertSame('saved', $this->row($parent, intval($row->id))->getValue('text'));
        $stored = array_map(fn ($id) => array_intersect_key((array)json_decode(strval(DB::table(getDBTableName($child))->where('id', $id)->value('value')), true), ['sel' => 1, 'usr' => 1]), $lines);
        $this->assertEquals([['sel' => 'い', 'usr' => '3'], ['sel' => ['あ', 'う'], 'usr' => ['2', '3']]], $stored);
    }

    /** What the refusal says to do: a new column, the values moved by a CSV file, the old column deleted. */
    #[DataProvider('kinds')]
    public function testMovedToANewColumnByCsv(string $kind): void
    {
        $table = $this->table($kind);
        $several = ['val' => ['b', 'c']] + self::TWO;
        [$one, $two] = [$this->newRow($table, self::ONE + ['memo' => 'one']), $this->newRow($table, $several + ['memo' => 'two'])];
        $columns = ['ref' => ['select_target_table' => CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT)?->id], 'usr' => [], 'org' => [], 'sel' => ['select_item' => "あ\r\nい\r\nう"], 'val' => ['select_item_valtext' => "0,ゼロ\r\nb,ビー\r\nc,シー"]];
        foreach ($columns as $name => $options) {
            CustomColumn::create(['custom_table_id' => $table->id, 'column_name' => "{$name}_new", 'column_view_name' => "{$name}_new", 'column_type' => $this->column($this->fresh($table->table_name), $name)->column_type, 'options' => $options]);
        }
        $dir = storage_path('app/export/several_' . substr(md5(uniqid('', true)), 0, 6));
        $this->assertSame(0, \Artisan::call('exment:export', ['table_name' => $table->table_name, '--dirpath' => $dir, '--format' => 'csv']));
        $file = fopen("$dir/{$table->table_name}.csv", 'r');
        $this->assertNotFalse($file);
        $sheet = [];
        while (($line = fgetcsv($file, null, ',', '"', '')) !== false) {
            $sheet[] = array_map(fn ($cell) => preg_replace('/^\x{FEFF}/u', '', strval($cell)), $line);
        }
        fclose($file);
        // the columns of the values and the id only, under the names of the new columns
        $kept = array_map(fn ($name) => array_search($name, $sheet[0], true), array_merge(['id'], array_map(fn ($name) => "value.$name", array_keys($columns))));
        $this->assertNotContains(false, $kept, strval(json_encode($sheet[0])));
        $sheet = array_map(fn ($line) => array_map(fn ($i) => $line[$i], $kept), $sheet);
        $sheet[0] = array_map(fn ($name) => $name === 'id' ? $name : "{$name}_new", $sheet[0]);
        // two values are in one cell, separated by a comma: the user leaves one of them
        $cells = 0;
        foreach (array_slice(array_keys($sheet), 2) as $i) {
            foreach ($sheet[$i] as $k => $cell) {
                if (str_contains($cell, ',')) {
                    $cells++;
                    $sheet[$i][$k] = explode(',', $cell)[1];
                }
            }
        }
        $this->assertSame(5, $cells);
        $result = (new CustomTableAction(['custom_table' => $this->fresh($table->table_name)]))->import([$table->table_name => $sheet]);
        $this->assertTrue(is_array($result) && ($result['result'] ?? false) === true, strval(json_encode($result, JSON_UNESCAPED_UNICODE)));
        foreach ($columns as $name => $options) {
            $this->assertSame([strval(self::ONE[$name][0]), strval($several[$name][1])], [strval($this->row($table, $one)->value["{$name}_new"] ?? null), strval($this->row($table, $two)->value["{$name}_new"] ?? null)], $name);
            $this->column($this->fresh($table->table_name), $name)->delete();
        }
        $this->assertSame('two', $this->row($table, $two)->getValue('memo'));
        $this->assertSame('い', $this->row($table, $two)->getValue('sel_new', true));
    }

    /**
     * A choice with an emoji, a rare kanji or a "?", saved while the column took one value and in a list since: the filter of
     * a view and the one of a dashboard find both, and neither finds another choice (the index column holds "?" for them).
     */
    public function testTheFiltersFindAChoiceWithAnEmoji(): void
    {
        $choices = ['😀', '😁', '𠮷野', '?', '東京', 'a/b', 'plain'];
        $table = $this->makeTable('json', 'sevwide', [['sel', ColumnType::SELECT, ['index_enabled' => '1', 'select_item' => implode("\r\n", $choices)]]]);
        $alone = array_map(fn (string $choice) => $this->newRow($table, ['sel' => $choice]), array_combine($choices, $choices));
        $this->switchTo($table, 'sel', '1');
        $listed = array_map(fn (string $choice) => $this->newRow($table, ['sel' => ['plain', $choice]]), array_combine($choices, $choices));
        $table = $this->fresh($table->table_name);
        $column = $this->column($table, 'sel');
        $ids = fn ($query) => $query->orderBy('id')->pluck('id')->map(fn ($id) => intval($id))->all();
        foreach ($choices as $choice) {
            $found = $choice === 'plain' ? array_merge([$alone['plain']], array_values($listed)) : [$alone[$choice], $listed[$choice]];
            $all = $ids($table->getValueModel()->query());

            $query = $table->getValueModel()->query();
            $column->column_item->getAdminFilterWhereQuery($query, [$choice]);
            $this->assertSame($found, $ids($query), "a view: $choice");

            $query = $table->getValueModel()->query();
            /** @phpstan-ignore argument.type (the query of the model, as a view passes it) */
            ViewFilterBase::make(FilterOption::SELECT_NOT_EXISTS, $column->column_item)?->setFilter($query, [$choice]);
            $this->assertSame(array_values(array_diff($all, $found)), $ids($query), "a view, is none of: $choice");

            $query = $table->getValueQuery();
            FilterValue::apply($query, $column, ['in' => [$choice]]);
            $this->assertSame($found, $ids($query), "a dashboard: $choice");
        }
    }

    /** Turned on by mistake and off again: nothing is in the way until a record is saved in between. */
    public function testFromOneToSeveralAndBack(): void
    {
        $table = $this->table('json', false);
        $asValues = array_map(fn ($list) => $list[0], self::ONE);
        $id = $this->newRow($table, $asValues + ['memo' => 'before']);
        $this->newRow($table, ['memo' => 'no value']);
        foreach (['1', '0', '1'] as $several) {
            foreach (array_keys($asValues) as $name) {
                $this->switchTo($table, $name, $several);
                $this->assertSame($several === '1', $this->column($this->fresh($table->table_name), $name)->isMultipleEnabled(), $name);
            }
            $this->assertEquals($asValues, $this->values($table, $id));
        }
        $empty = $this->newRow($table, ['memo' => 'emptied']);
        DB::table(getDBTableName($table))->where('id', $empty)->update(['value' => json_encode(['ref' => [], 'memo' => 'emptied'])]);
        $this->switchTo($table, 'ref', '0');
        $this->switchTo($table, 'ref', '1');
        $this->row($table, $id)->setValue('ref', ['1'])->save();
        try {
            $this->switchTo($table, 'ref', '0');
            $this->fail('not refused');
        } catch (StorageTypeChangeRefusedException $ex) {
            $this->assertSame($this->refusal('ref', 1), $ex->reason());
        }
    }

    /** From one to several: every value stays, is found by the filter and is chosen in the form. */
    public function testFromOneToSeveral(): void
    {
        $table = $this->table('json', false);
        $asValues = array_map(fn ($list) => $list[0], self::ONE);
        $before = $this->newRow($table, $asValues + ['memo' => 'before']);
        foreach (array_keys($asValues) as $name) {
            $this->switchTo($table, $name, '1');
        }
        $after = $this->newRow($table, self::TWO + ['memo' => 'after']);
        foreach (['ref' => '1', 'sel' => 'あ', 'val' => 'b'] as $name => $value) {
            $table = $this->fresh($table->table_name);
            $query = $table->getValueModel()->query();
            $this->column($table, $name)->column_item->getAdminFilterWhereQuery($query, [$value]);
            $this->assertSame([$before, $after], $query->orderBy('id')->pluck('id')->map(fn ($id) => intval($id))->all(), "$name: the filter");
        }
        $this->row($table, $before)->setValue('memo', 'again')->save();
        foreach ($this->values($table, $before) as $name => $value) {
            $this->assertSame([strval($asValues[$name])], array_map('strval', array_values(toArray($value))), $name);
        }
    }

    /** The columns of a table that keeps its values in typed columns: from one to several is refused as before. */
    public function testFromOneToSeveralOnTypedColumns(): void
    {
        $table = $this->table('copy', false);
        $this->newRow($table, ['sel' => 'あ']);
        $this->expectException(StorageConversionException::class);
        $this->switchTo($table, 'sel', '1');
    }
}
