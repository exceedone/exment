<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\FilterOption;
use Exceedone\Exment\Enums\SummaryCondition;
use Exceedone\Exment\Enums\ViewKindType;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Dashboard\FilterValue;
use Exceedone\Exment\Services\DataImportExport\Actions\Import\CustomTableAction;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\ReferenceCells;
use Exceedone\Exment\Services\Storage\StorageBulkWrite;
use Exceedone\Exment\Services\Storage\StorageConversionStatus;
use Exceedone\Exment\Services\Storage\UnfitCells;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;
use Exceedone\Exment\Tests\Support\TablesOfEveryStorage;
use Exceedone\Exment\Tests\Unit\CustomViewTrait;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A reference (a row of another table, a user, an organization) given as a number in another form ("1.0", "01") is that id:
 * saved as it, found by it, on the three kinds of tables; what is no id ("1.5", "abc") is refused with the reason, and one
 * that is there already is listed with its value, never emptied.
 *
 * ISOLATED test database only (DDL, not transactional): run by tests/Support/run-storage-tests.sh.
 */
class StorageReferenceNumberTest extends ApiTestBase
{
    use IsolatedStorageFixture;
    use TablesOfEveryStorage;
    use CustomViewTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTablesOfEveryStorage();
    }

    /** @return array{0: CustomTable, 1: array<int, string>} the table, and the ids of the records it refers to */
    private function references(string $kind): array
    {
        $target = $this->makeTable($kind, 'hyb_rnt_', [['title', ColumnType::TEXT, []]]);
        $ids = [];
        for ($i = 0; $i < 3; $i++) {
            $model = $target->getValueModel();
            $model->setValue(['title' => "name $i"])->save();
            $ids[] = strval($model->id);
        }
        $index = ['index_enabled' => '1'];
        return [$this->makeTable($kind, 'hyb_rnf_', [
            ['title', ColumnType::TEXT, []],
            ['amount', ColumnType::INTEGER, []],
            ['ref', ColumnType::SELECT_TABLE, $index + ['select_target_table_name' => $target->table_name]],
            ['many', ColumnType::SELECT_TABLE, $index + ['select_target_table_name' => $target->table_name, 'multiple_enabled' => '1']],
            ['person', ColumnType::USER, $index],
            ['team', ColumnType::ORGANIZATION, $index],
        ]), $ids];
    }

    /** @return mixed */
    private function shown(CustomTable $table, int $id, string $name)
    {
        return array_get($this->fresh($table->table_name)->getValueModel($id)->value, $name);
    }

    /** @return mixed the typed column as it is in the database (null on a JSON table) */
    private function typed(string $kind, CustomTable $table, int $id, string $name)
    {
        return $kind === 'json' ? null : DB::table(getDBTableName($table))->where('id', $id)->value(PhysicalNaming::stagingColumn($this->column($table, $name)));
    }

    /** @return array<int, int> */
    private function found(CustomTable $table, string $name, string $id): array
    {
        $query = $table->getValueQuery();
        FilterValue::apply($query, $this->column($table, $name), ['in' => [$id]]);
        return $query->orderBy('id')->pluck('id')->map(fn ($v) => intval($v))->all();
    }

    /**
     * a value written around Exment, as an earlier version or a program left it (projected as a save does)
     *
     * @param mixed $value
     */
    private function written(string $kind, CustomTable $table, int $id, string $name, $value): void
    {
        $db = getDBTableName($table);
        // a list stays in the JSON
        $json = fn () => DB::table($db)->where('id', $id)->update(['value' => json_encode([$name => $value] + (json_decode(strval(DB::table($db)->where('id', $id)->value('value')), true) ?: []))]);
        if ($kind === 'only') {
            StorageBulkWrite::run($db, fn () => 0, null, fn () => null, fn ($storage) => StorageBulkWrite::writeKey($storage, $db, $id, $name, $value, $json));
            return;
        }
        $json = json_decode(strval(DB::table($db)->where('id', $id)->value('value')), true);
        $write = fn () => DB::table($db)->where('id', $id)->update(['value' => json_encode([$name => $value] + $json)]);
        StorageBulkWrite::run($db, $write, null, fn ($storage) => StorageBulkWrite::projectKey($storage, $db, $id, $name));
    }

    /** the API: the id is saved, shown and found; no id is refused with the reason, and nothing is saved */
    #[DataProvider('kinds')]
    public function testTheApiSavesTheId(string $kind): void
    {
        [$table, $ids] = $this->references($kind);
        $headers = ['Authorization' => 'Bearer ' . $this->getAdminAccessToken([ApiScope::VALUE_WRITE])];
        $url = exment_api_urls('api', 'data', $table->table_name);
        $db = getDBTableName($table);
        foreach (['ref' => $ids[1], 'person' => '1', 'team' => '1'] as $name => $id) {
            foreach (["$id.0", "0$id", floatval($id)] as $value) {
                $what = "$name " . json_encode($value, JSON_PRESERVE_ZERO_FRACTION);
                $this->withHeaders($headers)->postJson($url, ['value' => ['title' => 'a', $name => $value]])->assertStatus(201);
                $row = intval(DB::table($db)->max('id'));
                $this->assertSame($id, $this->shown($table, $row, $name), $what);
                if ($kind !== 'json') {
                    $this->assertSame(intval($id), intval($this->typed($kind, $table, $row, $name)), $what);
                }
                $this->assertContains($row, $this->found($table, $name, $id), "$what is found");
                // an update to it
                $this->withHeaders($headers)->putJson("$url/$row", ['value' => [$name => null]])->assertStatus(200);
                $this->withHeaders($headers)->putJson("$url/$row", ['value' => [$name => $value]])->assertStatus(200);
                $this->assertSame($id, $this->shown($table, $row, $name), "$what, updated");
            }
            $before = DB::table($db)->count();
            foreach (['1.5' => 'validation.integer', 'abc' => 'validation.numeric'] as $value => $reason) {
                $response = $this->withHeaders($headers)->postJson($url, ['value' => ['title' => 'a', $name => $value]]);
                $this->assertSame(400, $response->baseResponse->getStatusCode(), "$name $value");
                $text = strval(json_encode(json_decode(strval($response->baseResponse->getContent()), true)['errors'] ?? null, JSON_UNESCAPED_UNICODE));
                $message = trans($reason);
                $this->assertIsString($message);
                $this->assertStringContainsString(trim(str_replace(':attribute', '', $message), ' 「」'), $text);
            }
            $this->assertSame($before, DB::table($db)->count());
        }
        // a column that takes several: each id; it stays a list in the JSON
        $this->withHeaders($headers)->postJson($url, ['value' => ['title' => 'a', 'many' => ["$ids[0].0", $ids[2]]]])->assertStatus(201);
        $row = intval(DB::table($db)->max('id'));
        $this->assertSame([$ids[0], $ids[2]], $this->shown($table, $row, 'many'));
        // no such record: the same answer in both forms
        foreach (['9999999', '9999999.0'] as $value) {
            $this->assertSame(400, $this->withHeaders($headers)->postJson($url, ['value' => ['title' => 'a', 'ref' => $value]])->baseResponse->getStatusCode(), $value);
        }
    }

    /** an import: the id saved, a value that is no id reported; a file imported again by the reference updates the record */
    #[DataProvider('kinds')]
    public function testAnImport(string $kind): void
    {
        [$table, $ids] = $this->references($kind);
        $db = getDBTableName($table);
        $import = function (string $ref, string $title, ?string $key = null) use ($table): bool {
            $action = new CustomTableAction(['custom_table' => $this->fresh($table->table_name), 'primary_key' => $key ?? 'id']);
            $result = $action->import([$table->table_name => [['id', 'value.title', 'value.ref'], ['ID', 't', 'r'], ['', $title, $ref]]]);
            return is_array($result) && ($result['result'] ?? false) === true;
        };
        $this->assertTrue($import("$ids[1].0", 'first'));
        $this->assertFalse($import('1.5', 'none'));
        $this->assertFalse($import('abc', 'none'));
        $this->assertSame(1, DB::table($db)->count());
        $row = intval(DB::table($db)->max('id'));
        $this->assertSame($ids[1], $this->shown($table, $row, 'ref'));

        // the reference as the key of the import, in the form of the file before, and as the id
        $this->assertTrue($import("$ids[1].0", 'second', 'value.ref'));
        $this->assertTrue($import($ids[1], 'third', 'value.ref'));
        $this->assertSame(1, DB::table($db)->count(), 'the same record');
        $this->assertSame('third', $this->shown($table, $row, 'title'));

        // a record of before, with the text it was given: found by that text (and by the id on a typed column)
        $this->written($kind, $table, $row, 'ref', "$ids[1].0");
        $this->assertTrue($import("$ids[1].0", 'fourth', 'value.ref'));
        $this->assertSame(1, DB::table($db)->count(), 'the same record');
        $this->assertSame('fourth', $this->shown($table, $row, 'title'));
    }

    /** a save that does not touch the reference leaves its text, and no history of it; one that sets the id changes it */
    #[DataProvider('kinds')]
    public function testAnUntouchedReferenceStays(string $kind): void
    {
        [$table, $ids] = $this->references($kind);
        $model = $table->getValueModel();
        $model->setValue(['title' => 'a', 'ref' => $ids[1], 'many' => [$ids[0]]])->save();
        $id = intval($model->id);
        $this->written($kind, $table, $id, 'ref', "$ids[1].0");
        $this->assertSame("$ids[1].0", $this->shown($table, $id, 'ref'));

        $headers = ['Authorization' => 'Bearer ' . $this->getAdminAccessToken([ApiScope::VALUE_WRITE])];
        $url = exment_api_urls('api', 'data', $table->table_name) . "/$id";
        foreach ([['title' => 'b'], ['title' => 'c', 'ref' => "$ids[1].0"]] as $value) {
            $this->withHeaders($headers)->putJson($url, ['value' => $value])->assertStatus(200);
            $this->assertSame("$ids[1].0", $this->shown($table, $id, 'ref'), strval(json_encode($value)));
        }
        foreach (DB::table('revisions')->where('revisionable_type', $table->table_name)->where('revisionable_id', $id)->where('key', 'value')->orderByDesc('id')->limit(2)->get() as $revision) {
            $this->assertSame("$ids[1].0", json_decode(strval($revision->new_value), true)['ref'] ?? null);
        }
        $this->withHeaders($headers)->putJson($url, ['value' => ['ref' => $ids[1]]])->assertStatus(200);
        $this->assertSame($ids[1], $this->shown($table, $id, 'ref'));
        $this->withHeaders($headers)->putJson($url, ['value' => ['ref' => "$ids[2].0"]])->assertStatus(200);
        $this->assertSame($ids[2], $this->shown($table, $id, 'ref'));
    }

    /** a column that takes each reference once: "1.0" is the 1 another record has */
    #[DataProvider('kinds')]
    public function testAUniqueReference(string $kind): void
    {
        [$table, $ids] = $this->references($kind);
        $column = $this->column($table, 'ref');
        $column->setOption('unique', '1');
        $column->save();
        $table = $this->fresh($table->table_name);
        $headers = ['Authorization' => 'Bearer ' . $this->getAdminAccessToken([ApiScope::VALUE_WRITE])];
        $url = exment_api_urls('api', 'data', $table->table_name);
        $this->withHeaders($headers)->postJson($url, ['value' => ['title' => 'a', 'ref' => $ids[0]]])->assertStatus(201);
        foreach ([$ids[0], "$ids[0].0", "0$ids[0]"] as $value) {
            $this->assertSame(400, $this->withHeaders($headers)->postJson($url, ['value' => ['title' => 'b', 'ref' => $value]])->baseResponse->getStatusCode(), $value);
        }

        // two records that have the same reference in two forms from before: each can still be saved, with the reference sent or not
        $db = getDBTableName($table);
        $first = intval(DB::table($db)->max('id'));
        $this->withHeaders($headers)->postJson($url, ['value' => ['title' => 'b', 'ref' => $ids[1]]])->assertStatus(201);
        $second = intval(DB::table($db)->max('id'));
        $this->written($kind, $table, $second, 'ref', "$ids[0].0");
        foreach ([$first => $ids[0], $second => "$ids[0].0"] as $id => $value) {
            foreach ([['title' => 'c'], ['title' => 'd', 'ref' => $value]] as $sent) {
                $response = $this->withHeaders($headers)->putJson("$url/$id", ['value' => $sent]);
                $this->assertSame(200, $response->baseResponse->getStatusCode(), "$value " . json_encode($sent) . ' ' . $response->baseResponse->getContent());
                $this->assertSame($value, $this->shown($table, $id, 'ref'));
            }
        }
        // but not set to the one the other has
        $this->withHeaders($headers)->putJson("$url/$second", ['value' => ['ref' => $ids[2]]])->assertStatus(200);
        $this->assertSame(400, $this->withHeaders($headers)->putJson("$url/$second", ['value' => ['ref' => "$ids[0].0"]])->baseResponse->getStatusCode());
    }

    /**
     * The records that have "1.0" from before: the summary by the reference has a row for each record it refers to (not one
     * nameless row for all of them), and a view filtered by a column of the referenced table finds them.
     */
    #[DataProvider('kinds')]
    public function testTheSummaryAndTheFilterByTheReferencedRecord(string $kind): void
    {
        [$table, $ids] = $this->references($kind);
        $rows = [1 => [], 2 => []];
        foreach ([[1, 7], [1, 3], [2, 1]] as [$to, $amount]) {
            $model = $table->getValueModel();
            $model->setValue(['title' => 'a', 'amount' => $amount])->save();
            $this->written($kind, $table, intval($model->id), 'ref', "$ids[$to].0");
            $rows[$to][] = intval($model->id);
        }
        $table = $this->fresh($table->table_name);
        $target = CustomTable::getEloquent($this->column($table, 'ref')->getOption('select_target_table'));
        $this->assertInstanceOf(CustomTable::class, $target);
        // the record it refers to, as a screen asks for it (its name in the list)
        foreach (["$ids[1].0" => intval($ids[1]), "0$ids[1]" => intval($ids[1]), '1.5' => null, 'abc' => null, '1e9999' => null] as $given => $id) {
            $given = strval($given);
            $this->assertSame($id, $target->getValueModel($given)?->id, $given);
            $this->assertSame($id, $target->getValueModelWithTrashedForDisplay($given)?->id, $given);
            $this->assertSame($id !== null, $target->hasCustomValueInDB($given), $given);
        }
        $target->setCustomValueModels(["$ids[1].0", '1.5', 'abc', $ids[2]]);
        $list = $this->get(admin_urls('data', $table->table_name));
        $list->assertStatus(200);
        $this->assertStringContainsString('name 2', strval($list->getContent()));

        $data = $this->getCustomViewData([
            'target_table_name' => $table->table_name,
            'column_settings' => [['column_name' => 'ref']],
            'summary_settings' => [['column_name' => 'amount', 'summary_condition' => SummaryCondition::SUM]],
        ], ViewKindType::AGGREGATE);
        $sums = [];
        foreach ($data as $row) {
            $values = array_values(array_filter($row->getAttributes(), fn ($value, $name) => is_numeric($value) && $name !== 'id', ARRAY_FILTER_USE_BOTH));
            sort($values);
            $sums[] = array_map('floatval', $values);
        }
        $this->assertCount(2, $sums, strval(json_encode($sums)));
        foreach ([10.0, 1.0] as $sum) {
            $this->assertCount(1, array_filter($sums, fn ($values) => in_array($sum, $values, true)), "$sum in " . json_encode($sums));
        }

        foreach ([1, 2] as $to) {
            $found = $this->getCustomViewData([
                'target_table_name' => $table->table_name,
                'filter_settings' => [['reference_table' => $target->table_name, 'reference_column' => 'ref', 'column_name' => 'title', 'filter_condition' => FilterOption::EQ, 'filter_value_text' => "name $to"]],
            ])->map(fn ($row) => intval($row->id))->sort()->values()->all();
            $this->assertSame($rows[$to], $found, "name $to");
        }
    }

    /**
     * A summary of the referenced table with a number of its own and the numbers of the records that refer to it: the ones
     * written "2", "02" and "2.0" are the records of 2, and the numbers of 2 are counted once. "1.5", "abc" and an empty
     * reference are of no record.
     */
    #[DataProvider('kinds')]
    public function testTheSummaryOfTheReferencedTable(string $kind): void
    {
        $target = $this->makeTable($kind, 'hyb_rnt_', [['title', ColumnType::TEXT, []], ['weight', ColumnType::INTEGER, []]]);
        $ids = [];
        foreach ([100, 200, 300] as $weight) {
            $model = $target->getValueModel();
            $model->setValue(['title' => "name $weight", 'weight' => $weight])->save();
            $ids[] = strval($model->id);
        }
        $to = ['select_target_table_name' => $target->table_name];
        $table = $this->makeTable($kind, 'hyb_rnf_', [
            ['title', ColumnType::TEXT, []],
            ['amount', ColumnType::INTEGER, []],
            ['ref', ColumnType::SELECT_TABLE, ['index_enabled' => '1'] + $to],
            ['plain', ColumnType::SELECT_TABLE, $to],
        ]);
        foreach ([$ids[1], "0$ids[1]", "$ids[1].0", $ids[2], $ids[1], "$ids[0].5", 'abc', ''] as $i => $value) {
            $model = $table->getValueModel();
            $model->setValue(['title' => 'a', 'amount' => 2 ** $i])->save();
            if ($value !== '') {
                $this->written($kind, $table, intval($model->id), 'ref', $value);
                $this->written($kind, $table, intval($model->id), 'plain', $value);
            }
        }
        $table = $this->fresh($table->table_name);
        foreach (['ref', 'plain'] as $name) {
            $of = ['reference_table' => $table->table_name, 'reference_column' => $name, 'is_refer' => true, 'column_name' => 'amount'];
            $data = $this->getCustomViewData([
                'target_table_name' => $target->table_name,
                'column_settings' => [['column_name' => 'title']],
                'summary_settings' => [
                    ['column_name' => 'weight', 'summary_condition' => SummaryCondition::SUM],
                    $of + ['summary_condition' => SummaryCondition::SUM],
                    $of + ['summary_condition' => SummaryCondition::COUNT],
                    $of + ['summary_condition' => SummaryCondition::MIN],
                    $of + ['summary_condition' => SummaryCondition::MAX],
                ],
            ], ViewKindType::AGGREGATE);
            $found = [];
            foreach ($data as $row) {
                $values = array_values(array_filter($row->getAttributes(), fn ($key) => str_starts_with(strval($key), 'ckey_'), ARRAY_FILTER_USE_KEY));
                $title = array_shift($values);
                $found[strval($title)] = array_map('floatval', $values);
            }
            ksort($found);
            // 1 + 2 + 4 + 16 of the second, 8 of the third
            $this->assertSame([
                'name 100' => [100.0, 0.0, 0.0, 0.0, 0.0],
                'name 200' => [200.0, 23.0, 4.0, 1.0, 16.0],
                'name 300' => [300.0, 8.0, 1.0, 8.0, 8.0],
            ], $found, $name);
        }
    }

    /** The edit page of a record with "1.0" has its record selected, one with "1.5" or a text has none; also when the choices are too many to be listed. */
    #[DataProvider('kinds')]
    public function testTheEditPage(string $kind): void
    {
        [$table, $ids] = $this->references($kind);
        $rows = [];
        foreach (["$ids[1].0" => [$ids[1]], "0$ids[1]" => [$ids[1]], $ids[2] => [$ids[2]], "$ids[1].5" => [], '12345678901' => [], 'abc' => []] as $value => $selected) {
            $model = $table->getValueModel();
            $model->setValue(['title' => 'a'])->save();
            $this->written($kind, $table, intval($model->id), 'ref', strval($value));
            $this->written($kind, $table, intval($model->id), 'many', [strval($value), $ids[0]]);
            $rows[intval($model->id)] = [strval($value), $selected];
        }
        foreach (['listed' => 100, 'asked for' => 2] as $choices => $limit) {
            config(['exment.select_table_limit_count' => $limit]);
            foreach ($rows as $id => [$value, $selected]) {
                System::clearRequestSession();
                $page = $this->get(admin_url("data/{$table->table_name}/$id/edit"));
                $page->assertStatus(200);
                $html = strval($page->baseResponse->getContent());
                $this->assertStringNotContainsString('SQLSTATE', $html, "$choices $value");
                $this->assertSame([$choices === 'listed' ? 3 : count($selected), $selected], $this->choices($html, 'ref'), "$choices $value");
                $this->assertSame(array_merge($selected, [$ids[0]]), array_values(array_reverse($this->choices($html, 'many')[1])), "$choices $value in a list");
            }
        }
    }

    /** @return array{0: int, 1: array<int, string>} the number of records in the select of a field, and the ids selected */
    private function choices(string $html, string $name): array
    {
        $this->assertSame(1, preg_match('/<select[^>]*name="value\[' . $name . '\](?:\[\])?"[^>]*>(.*?)<\/select>/s', $html, $select), $name);
        preg_match_all('/<option[^>]*value="(\d+)"[^>]*>/', $select[1], $options);
        $selected = array_filter($options[0], fn ($option) => str_contains($option, 'selected'));
        return [count($options[0]), array_values(array_intersect_key($options[1], $selected))];
    }

    /** An import by the ID: "1.0" is the record 1; an ID that cannot be one is refused with its row, and nothing is written. */
    #[DataProvider('kinds')]
    public function testAnImportByTheId(string $kind): void
    {
        [$table] = $this->references($kind);
        $db = getDBTableName($table);
        $records = [];
        foreach (['a', 'b'] as $title) {
            $model = $table->getValueModel();
            $model->setValue(['title' => $title])->save();
            $records[] = intval($model->id);
        }
        $import = function ($id) use ($table, $records) {
            System::clearRequestSession();
            return (new CustomTableAction(['custom_table' => $table, 'primary_key' => 'id']))->import([$table->table_name => [
                ['id', 'suuid', 'value.title'], ['ID', 'suuid', 'title'], [strval($records[0]), '', 'first'], [$id, '', 'second'],
            ]]);
        };
        foreach (['abc', "$records[1].5", '12345678901', '-1', 1.5] as $id) {
            $result = $import($id);
            $this->assertInstanceOf(\Symfony\Component\HttpFoundation\Response::class, $result, strval($id));
            $message = strval(json_decode(strval($result->getContent()), true)['errors']['import_error_message']['message'] ?? '');
            $this->assertStringContainsString(sprintf(exmtrans('custom_value.import.import_error_format'), 2, ''), $message, strval($id));
            $this->assertSame(['a', 'b'], array_map(fn ($record) => $this->shown($table, $record, 'title'), $records), strval($id));
            $this->assertSame(2, DB::table($db)->count(), strval($id));
        }
        foreach (["$records[1].0", floatval($records[1]), "0$records[1]", $records[1]] as $id) {
            $this->assertTrue(is_array($result = $import($id)) && ($result['result'] ?? false) === true, strval($id));
            $this->assertSame(['first', 'second'], array_map(fn ($record) => $this->shown($table, $record, 'title'), $records), strval($id));
            $this->assertSame(2, DB::table($db)->count(), strval($id));
            $table->getValueModel($records[1])?->setValue(['title' => 'b'])->save();
        }
    }

    /** the first conversion of a table that has "1.0" already: the id in the typed column, what is shown as it was; no id is listed */
    public function testTheConversionTakesTheId(): void
    {
        [$table, $ids] = $this->references('json');
        $rows = [];
        foreach (["$ids[1].0" => intval($ids[1]), "0$ids[1]" => intval($ids[1]), $ids[2] => intval($ids[2]), '1.5' => null, 'abc' => null] as $value => $typed) {
            $model = $table->getValueModel();
            $model->setValue(['title' => 'a'])->save();
            $this->written('json', $table, intval($model->id), 'ref', strval($value));
            $this->written('json', $table, intval($model->id), 'many', [strval($value)]);
            $rows[intval($model->id)] = [strval($value), $typed];
        }
        $this->toPhysicalRead($this->fresh($table->table_name));
        $table = $this->fresh($table->table_name);
        $wrong = [];
        foreach ($rows as $id => [$value, $typed]) {
            $now = $this->typed('copy', $table, $id, 'ref');
            $this->assertSame($typed, $now === null ? null : intval($now), $value);
            $this->assertSame([$value, [$value]], [$this->shown($table, $id, 'ref'), $this->shown($table, $id, 'many')], 'shown as it was');
            if ($typed === null) {
                $wrong[$id] = $value;
            }
        }
        // while the JSON copy is there, an indexed column is compared with its text, as on a JSON table: found by the id after the cleanup
        $this->assertSame([], $this->found($table, 'ref', $ids[1]));
        // the page of the conversion says which records, and what they have
        $status = app(StorageConversionStatus::class)->table($table);
        $this->assertSame($wrong, $status['unfit']['groups']['ref']['invalid']['values'] ?? null);
        $page = $this->get(admin_url("storage_conversion/{$table->id}"));
        $page->assertStatus(200);
        $page->assertSee('(1.5)');
        $page->assertSee('(abc)');
        $csv = $this->get(admin_url("storage_conversion/{$table->id}/unfit_rows"))->streamedContent();
        foreach ($wrong as $id => $value) {
            $this->assertStringContainsString("$id,ref,invalid,0,$value", $csv);
        }
    }

    /** references a release candidate left without an id: written by exment:update, with and without the JSON copy, once */
    #[DataProvider('kinds')]
    public function testTheUpdateFillsTheIds(string $kind): void
    {
        [$table, $ids] = $this->references($kind);
        $db = getDBTableName($table);
        $rows = [];
        foreach (["$ids[1].0" => intval($ids[1]), 'abc' => null, '1.5' => null, $ids[2] => intval($ids[2])] as $value => $typed) {
            $model = $table->getValueModel();
            $model->setValue(['title' => 'a'])->save();
            $this->written($kind, $table, intval($model->id), 'ref', strval($value));
            $rows[intval($model->id)] = [strval($value), $typed];
        }
        $first = array_key_first($rows);
        if ($kind === 'json') {
            $this->assertSame(0, ReferenceCells::fill($table));
            $this->assertSame("$ids[1].0", $this->shown($table, $first, 'ref'));
            return;
        }
        $pcol = PhysicalNaming::stagingColumn($this->column($table, 'ref'));
        DB::table($db)->where('id', $first)->update([$pcol => null]);
        if (!ReferenceCells::supported()) {
            // SQL Server: said, and nothing written
            $this->assertSame(0, ReferenceCells::fill($table));
            $this->assertSame(1, Artisan::call('exment:storage-late-rows', ['table' => $table->table_name, '--references' => true]));
            $this->assertNull($this->typed($kind, $table, $first, 'ref'));
            return;
        }
        $this->assertNotContains($first, $this->found($table, 'ref', $ids[1]));

        if ($kind === 'copy') {
            // before: the cleanup finds the cell and stops; after the update it goes through
            $this->assertNotSame(0, Artisan::call('exment:storage-clean', ['table' => $table->table_name, '--force' => true]), Artisan::output());
        }
        // no time left: it says that it did not reach every row
        $all = true;
        $this->assertSame(0, ReferenceCells::fillAll(0.0, $all));
        $this->assertFalse($all);
        $this->assertSame(0, Artisan::call('exment:storage-late-rows', ['table' => $table->table_name, '--references' => true]));
        $this->assertStringContainsString('1 references were given the id', Artisan::output());
        $this->assertSame(0, ReferenceCells::fill($table), 'nothing left');
        $this->assertSame(0, Artisan::call('exment:storage-late-rows', ['--references' => true]), 'again, and for every table');
        foreach ($rows as $id => [$value, $typed]) {
            $this->assertSame($value, $this->shown($table, $id, 'ref'), 'what is shown is as it was');
            $now = $this->typed($kind, $table, $id, 'ref');
            $this->assertSame($typed, $now === null ? null : intval($now), $value);
        }
        if ($kind === 'copy') {
            // the JSON copy is what an indexed column is compared with, until the cleanup
            $this->assertNotContains($first, $this->found($table, 'ref', $ids[1]));
            $code = Artisan::call('exment:storage-clean', ['table' => $table->table_name, '--force' => true]);
            $output = Artisan::output();
            $this->assertSame(0, $code, $output);
            // the ones that are no id are said, with how many and which; the others are not
            $none = array_keys(array_filter($rows, fn ($row) => $row[1] === null));
            $this->assertStringContainsString("{$table->table_name}.ref (invalid): 2 rows have a value the typed column does not hold (ids " . implode(', ', $none) . ')', $output);
            $this->assertSame(1, substr_count($output, 'does not hold'));
            foreach ($rows as $id => [$value]) {
                $this->assertSame($value, $this->shown($table, $id, 'ref'), 'without the JSON copy');
            }
        }

        $this->assertContains($first, $this->found($this->fresh($table->table_name), 'ref', $ids[1]), 'found by the id');

        // the ones that are no id: listed with what they are
        $listed = [];
        UnfitCells::each($this->fresh($table->table_name), function (int $id, string $column, string $reason, bool $deleted, ?string $value) use (&$listed) {
            $listed[$id] = [$column, $reason, $value];
        });
        $expected = [];
        foreach ($rows as $id => [$value, $typed]) {
            if ($value !== $ids[2]) {
                $expected[$id] = ['ref', $typed === null ? 'invalid' : 'text_form', $typed === null ? $value : null];
            }
        }
        $this->assertSame($expected, $listed);
    }
}
