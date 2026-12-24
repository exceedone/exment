<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * The search of a column referring to one record of another table (select_table, user, organization) finds the
 * records pointing to every referenced record whose label matches the word, not only to the first one; the free word
 * search (searchValue) and the search of the list (setSearchQueryOrWhere) alike. A value stored in another form of the
 * id ("01", "1.0", " 1"; "1abc", which the database compares as 1) is found as before. The permission of the
 * referenced table is the one of the user: a referenced record the user does not see gives no hit.
 */
class SelectTableSearchAllMatchesTest extends FeatureTestBase
{
    private string $ref = '';
    private string $main = '';

    /** @var array<string, int> the id of each referenced record by its name */
    private array $refIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        System::clearRequestSession();
    }

    private function makeTables(): CustomTable
    {
        $suffix = strtolower(substr(uniqid(), -8));
        $this->ref = 'stsr_' . $suffix;
        $this->main = 'stsm_' . $suffix;
        $ref = CustomTable::create(['table_name' => $this->ref, 'table_view_name' => $this->ref, 'options' => ['search_enabled' => 1, 'all_user_editable_flg' => '1']]);
        CustomColumn::create(['custom_table_id' => $ref->id, 'column_name' => 'name', 'column_view_name' => 'name', 'column_type' => ColumnType::TEXT, 'options' => ['index_enabled' => '1']]);
        $main = CustomTable::create(['table_name' => $this->main, 'table_view_name' => $this->main, 'options' => ['search_enabled' => 1, 'all_user_editable_flg' => '1']]);
        CustomColumn::create(['custom_table_id' => $main->id, 'column_name' => 'ref', 'column_view_name' => 'ref', 'column_type' => ColumnType::SELECT_TABLE,
            'options' => ['index_enabled' => '1', 'freeword_search' => '1', 'select_target_table' => $ref->id]]);
        CustomColumn::create(['custom_table_id' => $main->id, 'column_name' => 'note', 'column_view_name' => 'note', 'column_type' => ColumnType::TEXT, 'options' => []]);
        System::clearCache();
        foreach ([$this->ref, $this->main] as $name) {
            $model = CustomTable::getEloquent($name)->getValueModel();
            Relation::morphMap([$name => get_class($model)]);
        }

        $this->refIds = [];
        foreach (['取引先A', '取引先B', '取引先C', 'その他'] as $name) {
            $row = CustomTable::getEloquent($this->ref)->getValueModel();
            $row->setValue('name', $name);
            $row->save();
            $this->refIds[$name] = intval($row->id);
        }
        foreach (['取引先A' => 'a', '取引先B' => 'b', '取引先C' => 'c', 'その他' => 'other'] as $name => $note) {
            $this->row($this->refIds[$name], $note);
        }
        return CustomTable::getEloquent($this->main);
    }

    private function row(int $refId, string $note): CustomValue
    {
        $row = CustomTable::getEloquent($this->main)->getValueModel();
        $row->setValue(['ref' => $refId, 'note' => $note]);
        $row->save();
        return $row;
    }

    /**
     * @return array<int, string> the notes of the rows the free word search finds
     */
    private function freeWord(CustomTable $table, string $q): array
    {
        System::clearRequestSession();
        $found = $table->searchValue($q, ['maxCount' => 100, 'searchColumns' => [CustomColumn::getEloquent('ref', $table)]]) ?? [];
        return $this->notes($found);
    }

    /**
     * @return array<int, string> the notes of the rows the search of the list finds
     */
    private function listSearch(CustomTable $table, string $q): array
    {
        System::clearRequestSession();
        $query = $table->getValueQuery();
        $table->getValueModel()->setSearchQueryOrWhere($query, $q, ['searchColumns' => [CustomColumn::getEloquent('ref', $table)]]);
        return $this->notes($query->get());
    }

    /**
     * @param iterable<mixed> $rows
     * @return array<int, string>
     */
    private function notes($rows): array
    {
        $notes = [];
        foreach ($rows as $row) {
            $notes[] = strval($row->getValue('note'));
        }
        sort($notes);
        return $notes;
    }

    public function testEveryMatchingReferenceIsFound(): void
    {
        $table = $this->makeTables();
        $this->assertSame(['a', 'b', 'c'], $this->freeWord($table, '取引先'), 'free word search');
        $this->assertSame(['a', 'b', 'c'], $this->listSearch($table, '取引先'), 'search of the list');
        $this->assertSame(['b'], $this->freeWord($table, '取引先B'));
        $this->assertSame(['other'], $this->listSearch($table, 'その'));
        $this->assertSame([], $this->freeWord($table, 'none'));
        $this->assertSame([], $this->listSearch($table, 'none'));
    }

    /**
     * A value stored in another form of the id is found as before (the database compared it with the id as a number):
     * "01", "1.0", " 1", and "1abc" (MySQL and MariaDB take it for 1; kept as it was found before).
     */
    public function testAReferenceStoredInAnotherFormIsFoundAsBefore(): void
    {
        $table = $this->makeTables();
        if (\Exceedone\Exment\Services\Storage\TableStorage::fromModel($table)->readsPhysical() || \DB::connection()->getDriverName() === 'sqlsrv') {
            $this->markTestSkipped('a typed column holds the id as a number; SQL Server refused such a text before too');
        }
        $id = $this->refIds['取引先A'];
        $db = getDBTableName($table);
        foreach (['0' . $id => 'zero', $id . '.0' => 'point', ' ' . $id => 'space', $id . 'abc' => 'letters'] as $stored => $note) {
            $row = $this->row($id, $note);
            \DB::table($db)->where('id', $row->id)->update(['value' => \DB::raw("JSON_SET(value, '$.ref', " . \DB::getPdo()->quote(strval($stored)) . ')')]);
        }
        $expected = ['a', 'b', 'c', 'letters', 'point', 'space', 'zero'];
        $this->assertSame($expected, $this->freeWord($table, '取引先'), 'free word search');
        $this->assertSame($expected, $this->listSearch($table, '取引先'), 'search of the list');
    }

    /**
     * The referenced records the user cannot see give no hit, as before (the lookup of the referenced table has the
     * permission scope of the user): every hit points to a referenced record the user sees whose label matches, and
     * every record of the table the user sees that points to one is found (the hits are not cut to the first).
     */
    public function testTheHitsAreTheReferencesTheUserSees(): void
    {
        $users = [TestDefine::TESTDATA_USER_LOGINID_ADMIN, TestDefine::TESTDATA_USER_LOGINID_USER1, TestDefine::TESTDATA_USER_LOGINID_USER2,
            TestDefine::TESTDATA_USER_LOGINID_DEV_USERB, TestDefine::TESTDATA_USER_LOGINID_DEV1_USERC, TestDefine::TESTDATA_USER_LOGINID_DEV1_USERD];
        $checked = 0;
        foreach ($users as $loginId) {
            // a table, a user and an organization column (User and Organization are SelectTable too)
            foreach (['select_table_2', 'user', 'organization'] as $columnName) {
                if ($this->checkTheHitsOf(strval($loginId), $columnName)) {
                    $checked++;
                }
            }
        }
        $this->assertGreaterThan(0, $checked, 'at least one user had matching references');
    }

    /**
     * Whether the hits of the user for a word of the labels of the column were checked (false: no matching label).
     */
    private function checkTheHitsOf(string $loginId, string $columnName): bool
    {
        $this->be(LoginUser::find($loginId));
        System::clearRequestSession();
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS_FORTEST);
        $column = CustomColumn::getEloquent($columnName, $table);
        $this->assertInstanceOf(CustomColumn::class, $column);
        $target = $column->select_target_table;
        $this->assertInstanceOf(CustomTable::class, $target);
        // the label the search looks at, as getPureValue() picks it (one label column, or the first column)
        $labels = $target->getLabelColumns();
        if (is_string($labels) || count($labels) > 1 || boolval($target->getOption('use_label_id_flg', false))) {
            return false;
        }
        $label = count($labels) == 1 ? CustomColumn::getEloquent(array_get($labels->first(), 'table_label_id')) : $target->custom_columns_cache->first();
        $this->assertInstanceOf(CustomColumn::class, $label);
        $key = $label->getQueryKeyFor(CustomColumn::QUERY_PURPOSE_GENERAL);

        // a word that several referenced records have: the first characters of a label
        $first = $target->getValueModel()::query()->withoutGlobalScopes()->orderBy('id')->first();
        $word = mb_substr(strval($first?->getValue($label->column_name)), 0, 2);
        if ($word === '') {
            return false;
        }
        $like = System::filter_search_type() == \Exceedone\Exment\Enums\FilterSearchType::ALL ? '%' . $word . '%' : $word . '%';
        // the referenced records the user sees whose label matches
        $matching = $target->getValueModel()::query()->where($key, 'LIKE', $like)->pluck('id')->map(fn ($id) => strval($id))->all();
        if (count($matching) === 0) {
            return false;
        }
        // the records of the table the user sees that point to one of them
        $expected = [];
        foreach ($table->getValueQuery()->get() as $row) {
            if (in_array(strval(array_get($row->value, $columnName)), $matching, true)) {
                $expected[] = intval($row->id);
            }
        }
        sort($expected);

        System::clearRequestSession();
        $found = ($table->searchValue($word, ['maxCount' => 10000, 'searchColumns' => [$column]]) ?? collect())->pluck('id')->map(fn ($id) => intval($id))->all();
        sort($found);
        $this->assertSame($expected, $found, "user $loginId, $columnName, word $word: free word search");

        System::clearRequestSession();
        $query = $table->getValueQuery();
        $table->getValueModel()->setSearchQueryOrWhere($query, $word, ['searchColumns' => [$column]]);
        $listed = $query->pluck('id')->map(fn ($id) => intval($id))->all();
        sort($listed);
        $this->assertSame($expected, $listed, "user $loginId, $columnName, word $word: search of the list");
        return true;
    }
}
