<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\FormBlockType;
use Exceedone\Exment\Enums\FormColumnType;
use Exceedone\Exment\Model\CustomForm;
use Exceedone\Exment\Model\CustomFormBlock;
use Exceedone\Exment\Model\CustomFormColumn;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\StorageCleanup;
use Exceedone\Exment\Services\Storage\StorageRunRepository;
use Exceedone\Exment\Services\Storage\StorageTransitions;
use Exceedone\Exment\Services\Storage\StorageVerifier;
use Exceedone\Exment\Services\Storage\UnfitCells;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;
use Exceedone\Exment\Tests\Support\TablesOfEveryStorage;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A column that takes several records, users or organizations, given a text of ids separated by commas ("1,2") by the API,
 * keeps it as one element (["1,2"]). Every one of them is shown, in the list, the detail, the API and getValue(), each with
 * the permission of the viewer, and chosen in the edit form; what is stored stays as it is until a user saves the form.
 * ISOLATED test database only (DDL, not transactional).
 */
class StorageReferenceListTextTest extends ApiTestBase
{
    use IsolatedStorageFixture;
    use TablesOfEveryStorage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTablesOfEveryStorage();
    }

    private function table(string $kind): CustomTable
    {
        $several = ['multiple_enabled' => '1'];
        return $this->makeTable($kind, 'reflist', [
            ['refs', ColumnType::SELECT_TABLE, $several + ['select_target_table_name' => TestDefine::TESTDATA_TABLE_NAME_EDIT]],
            ['users', ColumnType::USER, $several],
            ['orgs', ColumnType::ORGANIZATION, $several],
            ['memo', ColumnType::TEXT, []],
        ]);
    }

    private function as(string $user): void
    {
        app('auth')->forgetGuards();
        // a call of the API before leaves its own login as the one Exment asks
        \Exment::setGuard(\Exceedone\Exment\Model\Define::AUTHENTICATE_KEY_WEB);
        System::clearRequestSession();
        $this->actingAs(LoginUser::findOrFail($user), 'admin');
        $this->assertSame($user, strval(\Exment::user()?->id));
    }

    /**
     * A record of the table referred to that the user sees, and one the user does not.
     *
     * @return array{0: int, 1: int}
     */
    private function seenAndHidden(string $user): array
    {
        $target = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT);
        $ids = DB::table(getDBTableName($target))->whereNull('deleted_at')->orderBy('id')->limit(200)->pluck('id')->all();
        $this->as($user);
        $found = [true => null, false => null];
        foreach ($ids as $id) {
            $found[$target->getValueModel($id) !== null] ??= intval($id);
        }
        $this->as(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->assertNotNull($found[true], 'a record the user sees');
        $this->assertNotNull($found[false], 'a record the user does not see');
        return [$found[true], $found[false]];
    }

    private function row(CustomTable $table, int $id): CustomValue
    {
        $row = $this->fresh($table->table_name)->getValueModel($id);
        $this->assertInstanceOf(CustomValue::class, $row);
        return $row;
    }

    /** @return array<int, int> the ids; -1 for the words "no permission" */
    private static function idsOf(mixed $values): array
    {
        return collect(is_list($values) ? $values : [$values])->filter()->map(fn ($value) => $value instanceof CustomValue ? intval($value->id) : -1)->values()->all();
    }

    #[DataProvider('kinds')]
    public function testEveryRecordOfTheTextIsShown(string $kind): void
    {
        [$seen, $hidden] = $this->seenAndHidden(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $table = $this->table($kind);
        $token = $this->getAdminAccessToken([ApiScope::VALUE_READ, ApiScope::VALUE_WRITE]);
        $ids = ['text' => 0, 'list' => 0];
        foreach (['text' => ["$seen,$hidden", '2,3', '1, 2'], 'list' => [["$seen", "$hidden"], ['2', '3'], ['1', '2']]] as $form => [$refs, $users, $orgs]) {
            $response = $this->withHeaders(['Authorization' => "Bearer $token"])->post(admin_urls('api', 'data', $table->table_name), ['value' => ['refs' => $refs, 'users' => $users, 'orgs' => $orgs, 'memo' => $form]]);
            $response->assertStatus(201);
            $ids[$form] = intval($response->json('id'));
        }
        $this->as(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $text = $this->row($table, $ids['text']);
        $this->assertSame(["$seen,$hidden"], array_values(toArray($text->value['refs'])), 'stored as it was given');
        $list = $this->row($table, $ids['list']);
        foreach (['refs' => [$seen, $hidden], 'users' => [2, 3], 'orgs' => [1, 2]] as $column => $expected) {
            foreach ([TestDefine::TESTDATA_USER_LOGINID_ADMIN, TestDefine::TESTDATA_USER_LOGINID_USER2] as $user) {
                $this->as($user);
                [$text, $list] = [$this->row($table, $ids['text']), $this->row($table, $ids['list'])];
                $this->assertNotSame('', strval($list->getValue($column, true)), $column);
                $this->assertSame($list->getValue($column, true), $text->getValue($column, true), "$column: the text, user $user");
                $this->assertSame(self::idsOf($list->getValue($column)), self::idsOf($text->getValue($column)), "$column: getValue(), user $user");
                foreach (['html', 'text'] as $way) {
                    $item = fn (CustomValue $row) => strval($this->column($table, $column)->column_item->setCustomValue($row)->{$way}());
                    $this->assertSame($item($list), $item($text), "$column: $way, user $user");
                }
                if ($user === TestDefine::TESTDATA_USER_LOGINID_ADMIN) {
                    $this->assertSame($expected, self::idsOf($text->getValue($column)), $column);
                }
            }
        }
        $this->as(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $text = $this->row($table, $ids['text']);
        $this->assertSame([$seen, -1], self::idsOf($text->getValue('refs')), 'the record the user sees, and the words for the other');
        $this->assertStringContainsString(exmtrans('common.message.no_permission'), strval($text->getValue('refs', true)));
        $page = $this->get(admin_url("data/{$table->table_name}"));
        $page->assertStatus(200);
        $this->assertSame(2, substr_count((string)$page->getContent(), exmtrans('common.message.no_permission')), 'the list says so for both rows');
        // read, not written: the same text is stored, and other values are read as before
        $this->as(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->assertSame(["$seen,$hidden"], array_values(toArray($this->row($table, $ids['text'])->value['refs'])));
        foreach (['x,y', '1,,2', '1;2', '1.5,2'] as $other) {
            $row = $this->fresh($table->table_name)->getValueModel();
            $row->setValue(['refs' => [$other, "$seen"]]);
            $this->assertSame([$seen], self::idsOf($row->getValue('refs')), "'$other' is no list of ids");
        }
    }

    /**
     * The options chosen in the boxes of a page, by the name of the column.
     *
     * @return array<string, array<int, string>>
     */
    private function chosen(string $address): array
    {
        $response = $this->get(admin_url($address));
        $response->assertStatus(200);
        $page = new \DOMDocument();
        $this->assertTrue(@$page->loadHTML('<?xml encoding="UTF-8"?>' . $response->getContent()));
        $chosen = [];
        foreach ($page->getElementsByTagName('select') as $select) {
            if (preg_match('/\[(refs|users|orgs)\]\[\]$/', $select->getAttribute('name'), $m) !== 1) {
                continue;
            }
            // of every row: the row a form keeps for a new line has none chosen
            $chosen[$m[1]] ??= [];
            foreach ($select->getElementsByTagName('option') as $option) {
                if ($option->hasAttribute('selected')) {
                    $chosen[$m[1]][] = $option->getAttribute('value');
                }
            }
        }
        ksort($chosen);
        return $chosen;
    }

    /** The edit form has every record of the text chosen, as for the same ids given as a list; saved unchanged, it is that list. */
    #[DataProvider('kinds')]
    public function testTheEditFormKeepsEveryRecord(string $kind): void
    {
        [$seen, $hidden] = $this->seenAndHidden(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $table = $this->table($kind);
        $make = function (array $values) use ($table): int {
            $row = $this->fresh($table->table_name)->getValueModel();
            $row->setValue($values)->save();
            return intval($row->id);
        };
        $asText = ['refs' => "$seen,$hidden", 'users' => '2,3', 'orgs' => '1,2', 'memo' => 'x'];
        $asList = ['refs' => ["$seen", "$hidden"], 'users' => ['2', '3'], 'orgs' => ['1', '2'], 'memo' => 'x'];
        [$text, $list] = [$make($asText), $make($asList)];
        $form = CustomForm::getDefault($this->fresh($table->table_name));
        $as = [];
        foreach ([TestDefine::TESTDATA_USER_LOGINID_USER2, TestDefine::TESTDATA_USER_LOGINID_ADMIN] as $user) {
            $this->as($user);
            $as[$user] = $this->chosen("data/{$table->table_name}/$text/edit");
            $this->assertSame($this->chosen("data/{$table->table_name}/$list/edit"), $as[$user], "as the list, user $user");
        }
        $chosen = $as[TestDefine::TESTDATA_USER_LOGINID_ADMIN];
        $this->assertEqualsCanonicalizing(["$seen", "$hidden"], $chosen['refs'] ?? null);
        $this->assertEqualsCanonicalizing(['2', '3'], $chosen['users'] ?? null);
        $this->assertEqualsCanonicalizing(['1', '2'], $chosen['orgs'] ?? null);

        // saved as opened by the user who does not see the second record: as for the list
        $this->as(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $after = [];
        foreach ([$make($asText), $make($asList)] as $id) {
            $this->put(admin_url("data/{$table->table_name}/$id"), ['formid' => $form->suuid, 'value' => $as[TestDefine::TESTDATA_USER_LOGINID_USER2] + ['memo' => 'user2']])->assertStatus(302);
            $value = $this->row($table, $id)->value;
            $this->assertSame('user2', $value['memo'] ?? null, 'saved');
            $after[] = array_map('strval', array_values(toArray($value['refs'] ?? null)));
        }
        $this->assertSame($after[1], $after[0], 'the text after the save is the list after the save');
        $this->as(TestDefine::TESTDATA_USER_LOGINID_ADMIN);

        // only another column saved: what is stored stays
        $row = $this->row($table, $text);
        $row->setValue('memo', 'other')->save();
        $this->assertSame(["$seen,$hidden"], array_values(toArray($this->row($table, $text)->value['refs'])));
        // saved as the form was opened
        $this->put(admin_url("data/{$table->table_name}/$text"), ['formid' => $form->suuid, 'value' => $chosen + ['memo' => 'saved']])->assertStatus(302);
        $value = $this->row($table, $text)->value;
        $this->assertSame('saved', $value['memo'] ?? null);
        foreach ($chosen as $column => $ids) {
            $this->assertEqualsCanonicalizing($ids, array_values(toArray($value[$column] ?? null)), "$column is a list now");
        }
    }

    /** The same in the rows of a child table in the form of the parent. */
    public function testTheRowsOfAChildTableToo(): void
    {
        // of the test data: the class of a table made here does not learn of a relation made after it
        $parent = $this->fresh(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE);
        $child = $this->fresh(TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE);
        $target = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT);
        foreach (['refs' => ColumnType::SELECT_TABLE, 'users' => ColumnType::USER, 'orgs' => ColumnType::ORGANIZATION] as $name => $type) {
            CustomColumn::create(['custom_table_id' => $child->id, 'column_name' => $name, 'column_view_name' => $name, 'column_type' => $type, 'options' => ['multiple_enabled' => '1'] + ($name === 'refs' ? ['select_target_table' => $target?->id] : [])]);
        }
        $child = $this->fresh($child->table_name);
        $this->as(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $form = $this->fresh($parent->table_name)->getPriorityForm();
        $block = CustomFormBlock::where('custom_form_id', $form->id)->where('form_block_type', FormBlockType::ONE_TO_MANY)->where('form_block_target_table_id', $child->id)->first()
            ?? CustomFormBlock::create(['custom_form_id' => $form->id, 'form_block_view_name' => 'rows', 'form_block_type' => FormBlockType::ONE_TO_MANY, 'form_block_target_table_id' => $child->id, 'available' => 1]);
        DB::table('custom_form_blocks')->where('id', $block->id)->update(['available' => 1]);
        foreach (['refs', 'users', 'orgs'] as $i => $name) {
            $column = CustomFormColumn::where('custom_form_block_id', $block->id)->where('form_column_target_id', $this->column($child, $name)->id)->first() ?? new CustomFormColumn();
            $column->forceFill(['custom_form_block_id' => $block->id, 'form_column_type' => FormColumnType::COLUMN, 'form_column_target_id' => $this->column($child, $name)->id, 'row_no' => 1, 'column_no' => 1, 'order' => $i + 1])->save();
        }
        $row = $this->fresh($parent->table_name)->getValueModel();
        $row->setValue(['text' => 'parent'])->save();
        $line = $this->fresh($child->table_name)->getValueModel();
        $line->setValue(['refs' => '1,2', 'users' => '2,3', 'orgs' => '1,2']);
        $line->parent_id = $row->id;
        $line->parent_type = $parent->table_name;
        $line->save();
        $this->as(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $chosen = $this->chosen("data/{$parent->table_name}/{$row->id}/edit");
        $this->assertEqualsCanonicalizing(['1', '2'], $chosen['refs'] ?? null);
        $this->assertEqualsCanonicalizing(['2', '3'], $chosen['users'] ?? null);
        $this->assertEqualsCanonicalizing(['1', '2'], $chosen['orgs'] ?? null);
    }

    /** A table with such a text is converted: nothing is refused, counted as not fitting or lost, on the way to typed columns only. */
    public function testTheTextGoesThroughTheConversion(): void
    {
        $table = $this->table('json');
        $token = $this->getAdminAccessToken([ApiScope::VALUE_READ, ApiScope::VALUE_WRITE]);
        $response = $this->withHeaders(['Authorization' => "Bearer $token"])->post(admin_urls('api', 'data', $table->table_name), ['value' => ['refs' => '1,2', 'users' => '2,3', 'orgs' => '1,2', 'memo' => 'x']]);
        $response->assertStatus(201);
        $id = intval($response->json('id'));
        $this->as(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $columns = ['refs', 'users', 'orgs'];
        $stored = function () use ($table, $id, $columns): array {
            $value = json_decode(strval(DB::table(getDBTableName($table))->where('id', $id)->value('value')), true);
            return array_map(fn ($column) => $value[$column] ?? null, array_combine($columns, $columns));
        };
        $shown = fn () => array_map(fn ($column) => $this->row($table, $id)->getValue($column, true), array_combine($columns, $columns));
        [$before, $names] = [$stored(), $shown()];
        $this->assertSame(['refs' => ['1,2'], 'users' => ['2,3'], 'orgs' => ['1,2']], $before);

        $this->toPhysicalRead($this->fresh($table->table_name));
        $this->assertSame($before, $stored(), 'with the copy');
        $this->assertSame($names, $shown(), 'with the copy');
        $summary = UnfitCells::summary($this->fresh($table->table_name));
        $this->assertTrue($summary['complete']);
        $this->assertSame([0, []], [$summary['out_of_range_rows'], $summary['groups']], 'every value fits');

        $verify = app(StorageVerifier::class)->run($this->fresh($table->table_name), 500);
        $this->assertSame(StorageRunRepository::RESULT_PASSED, $verify['result'], (string)json_encode($verify));
        app(StorageTransitions::class)->startCleanup($this->fresh($table->table_name), $this->attestation());
        $clean = app(StorageCleanup::class)->run($this->fresh($table->table_name), 500);
        $this->assertSame(StorageRunRepository::RESULT_PASSED, $clean['result'], (string)json_encode($clean));
        app(StorageTransitions::class)->finishCleanup($this->fresh($table->table_name));
        $this->assertSame($before, $stored(), 'without the copy');
        $this->assertSame($names, $shown(), 'without the copy');
    }
}
