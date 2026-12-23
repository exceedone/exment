<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\RelationType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Model\Workflow;
use Exceedone\Exment\Services\DataImportExport\Actions\Import\CustomTableAction;
use Exceedone\Exment\Tests\Support\TablesOfEveryStorage;
use Illuminate\Console\Command;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * A record an import finds by a key column keeps its ID and its SUUID, whatever the file says (a file of another site has
 * other ones). What points to the ID - child rows, relations, shares, files, workflow, history - stays with the record, and
 * the other sheets of the file follow it. On the three kinds of tables.
 *
 * ISOLATED test database only; NOT transactional (creates tables, runs DDL).
 */
class ImportKeyKeepsIdTest extends FeatureTestBase
{
    use TablesOfEveryStorage;

    private CustomTable $main;

    private CustomTable $child;

    private CustomTable $tag;

    private CustomRelation $links;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTablesOfEveryStorage();
    }

    /** The tables, the records A and B, and everything that points to A. */
    private function prepare(string $kind): void
    {
        $key = ['index_enabled' => '1', 'unique' => '1'];
        $main = $this->makeTable($kind, 'ikm', [['code', ColumnType::TEXT, $key], ['name', ColumnType::TEXT, []], ['num', ColumnType::INTEGER, []]]);
        $child = $this->makeTable($kind, 'ikc', [['label', ColumnType::TEXT, []]]);
        $tag = $this->makeTable($kind, 'ikt', [['label', ColumnType::TEXT, []]]);
        CustomRelation::create(['parent_custom_table_id' => $main->id, 'child_custom_table_id' => $child->id, 'relation_type' => RelationType::ONE_TO_MANY]);
        $links = CustomRelation::create(['parent_custom_table_id' => $main->id, 'child_custom_table_id' => $tag->id, 'relation_type' => RelationType::MANY_TO_MANY]);
        $this->main = $this->fresh($main->table_name);
        $this->child = $this->fresh($child->table_name);
        $this->tag = $this->fresh($tag->table_name);
        $this->links = CustomRelation::query()->whereKey($links->id)->firstOrFail();
    }

    /**
     * @param array<string, mixed> $value
     */
    private function add(CustomTable $table, array $value, ?int $parentId = null): int
    {
        $model = $table->getValueModel();
        if (!is_null($parentId)) {
            $model->setAttribute('parent_id', $parentId);
            $model->setAttribute('parent_type', $this->main->table_name);
        }
        $model->setValue($value)->save();
        return intval($model->id);
    }

    /** What points to a record. */
    private function attach(int $id): void
    {
        $this->add($this->child, ['label' => 'child 1'], $id);
        $this->add($this->child, ['label' => 'child 2'], $id);
        DB::table($this->links->getRelationName())->insert(['parent_id' => $id, 'child_id' => $this->add($this->tag, ['label' => 'tag'])]);
        DB::table('custom_value_authoritables')->insert(['parent_id' => $id, 'parent_type' => $this->main->table_name, 'authoritable_type' => 'custom_value_view',
            'authoritable_user_org_type' => SystemTableName::USER, 'authoritable_target_id' => 2]);
        DB::table('files')->insert(['uuid' => make_uuid(), 'local_dirname' => $this->main->table_name, 'local_filename' => "f$id.txt", 'filename' => 'f.txt',
            'parent_type' => $this->main->table_name, 'parent_id' => $id]);
        DB::table('workflow_values')->insert(['suuid' => short_uuid(), 'workflow_id' => Workflow::query()->firstOrFail()->id,
            'morph_type' => $this->main->table_name, 'morph_id' => $id, 'latest_flg' => 1]);
    }

    /** @return array<string, int> how many rows point to the record */
    private function attached(int $id): array
    {
        $type = $this->main->table_name;
        return [
            'children' => DB::table(getDBTableName($this->child))->where('parent_type', $type)->where('parent_id', $id)->count(),
            'links' => DB::table($this->links->getRelationName())->where('parent_id', $id)->count(),
            'shares' => DB::table('custom_value_authoritables')->where('parent_type', $type)->where('parent_id', $id)->count(),
            'files' => DB::table('files')->where('parent_type', $type)->where('parent_id', $id)->count(),
            'workflow' => DB::table('workflow_values')->where('morph_type', $type)->where('morph_id', $id)->count(),
        ];
    }

    private function revisions(int $id): int
    {
        return DB::table('revisions')->where('revisionable_type', $this->main->table_name)->where('revisionable_id', $id)->count();
    }

    /** @return array<int, array{0: mixed, 1: mixed}> id => code and name, through the model */
    private function records(): array
    {
        System::clearRequestSession();
        return $this->main->getValueModel()->query()->orderBy('id')->get()
            ->mapWithKeys(fn ($row) => [intval($row->id) => [$row->getValue('code'), $row->getValue('name')]])->all();
    }

    /** @return array<int, string> id => suuid */
    private function suuids(): array
    {
        return DB::table(getDBTableName($this->main))->orderBy('id')->pluck('suuid', 'id')->all();
    }

    /** @return array<string, int> label => parent, of the child rows */
    private function parents(): array
    {
        System::clearRequestSession();
        return $this->child->getValueModel()->query()->orderBy('id')->get()
            ->mapWithKeys(fn ($row) => [strval($row->getValue('label')) => intval($row->getAttribute('parent_id'))])->all();
    }

    /**
     * @param array<int, array<int, mixed>> $rows the first one has the column names
     * @return array<int, array<int, mixed>>
     */
    private function sheet(array $rows): array
    {
        array_splice($rows, 1, 0, [array_fill(0, count($rows[0]), 'title')]);
        return $rows;
    }

    /**
     * @param array<string, array<int, array<int, mixed>>> $sheets
     * @return string the message of the result
     */
    private function import(array $sheets, string $key = 'value.code'): string
    {
        System::clearRequestSession();
        $result = (new CustomTableAction(['custom_table' => $this->main, 'primary_key' => $key]))->import(array_map(fn ($rows) => $this->sheet($rows), $sheets));
        $this->assertIsArray($result, $result instanceof Response ? strval($result->getContent()) : '');
        $this->assertTrue($result['result']);
        // a message of more than one line stays until it is closed
        $this->assertSame(str_contains($result['toastr'], '<br />'), $result['toastrStay'] ?? false);
        return $result['toastr'];
    }

    /**
     * @param array<string, array<int, array<int, mixed>>> $sheets
     * @return string the error of the answer
     */
    private function importError(array $sheets): string
    {
        System::clearRequestSession();
        $result = (new CustomTableAction(['custom_table' => $this->main, 'primary_key' => 'value.code']))->import(array_map(fn ($rows) => $this->sheet($rows), $sheets));
        $this->assertInstanceOf(Response::class, $result);
        $this->assertSame(400, $result->getStatusCode());
        return strval(json_decode(strval($result->getContent()), true)['errors']['import_error_message']['message'] ?? '');
    }

    private function notUsed(int $count): string
    {
        return exmtrans('custom_value.import.message.id_of_file_not_used', ['count' => $count]);
    }

    /** The ID column is the same, empty, of no record, of another record: the record and all that points to it stay. */
    #[\PHPUnit\Framework\Attributes\DataProvider('kinds')]
    public function testARecordFoundByItsKeyKeepsItsId(string $kind): void
    {
        $this->prepare($kind);
        $a = $this->add($this->main, ['code' => 'A', 'name' => 'first', 'num' => 1]);
        $b = $this->add($this->main, ['code' => 'B', 'name' => 'other', 'num' => 2]);
        $this->attach($a);
        $this->attach($b);
        $suuid = DB::table(getDBTableName($this->main))->where('id', $a)->value('suuid');
        $attached = $this->attached($a);
        $this->assertSame(['children' => 2, 'links' => 1, 'shares' => 2, 'files' => 1, 'workflow' => 1], $attached, 'a save shares the record with the one who made it');

        $done = exmtrans('common.message.import_success');
        foreach (['same' => $a, 'the same as a text' => "$a", 'empty' => '', 'none' => null, 'of no record' => $a + 50000, 'of another record' => $b, 'not a number' => 'X-1'] as $case => $id) {
            foreach (['value.code' => 'A', 'suuid' => $suuid] as $key => $value) {
                $revisions = $this->revisions($a);
                $name = "$case, $key";
                $message = $this->import([$this->main->table_name => [['id', $key, 'value.name'], [$id, $value, $name]]], $key);

                $this->assertSame([$a => ['A', $name], $b => ['B', 'other']], $this->records(), "$kind, $name");
                $this->assertSame($attached, $this->attached($a), "$kind, $name");
                $this->assertSame($attached, $this->attached($b), "$kind, $name: the other record");
                $this->assertSame($revisions + 1, $this->revisions($a), "$kind, $name: the history goes on");
                $different = in_array($case, ['of no record', 'of another record', 'not a number'], true);
                $this->assertSame($different ? $done . '<br />' . $this->notUsed(1) : $done, $message, "$kind, $name");
            }
        }
    }

    /** The SUUID column: the same, empty, of no record, of another record. */
    #[\PHPUnit\Framework\Attributes\DataProvider('kinds')]
    public function testARecordFoundByItsKeyKeepsItsSuuid(string $kind): void
    {
        $this->prepare($kind);
        $a = $this->add($this->main, ['code' => 'A', 'name' => 'first']);
        $b = $this->add($this->main, ['code' => 'B', 'name' => 'other']);
        $suuids = $this->suuids();
        $free = strtolower(substr(md5('no record'), 0, 20));
        $done = exmtrans('common.message.import_success');

        foreach (['same' => $suuids[$a], 'empty' => '', 'of no record' => $free, 'of another record' => $suuids[$b], 'no SUUID' => 'X-1'] as $case => $suuid) {
            foreach (['no ID' => '', 'the same ID' => $a, 'another ID' => $b] as $withId => $id) {
                $message = $this->import([$this->main->table_name => [['id', 'suuid', 'value.code', 'value.name'], [$id, $suuid, 'A', "$case, $withId"]]]);
                $this->assertSame([$a => ['A', "$case, $withId"], $b => ['B', 'other']], $this->records(), "$kind, $case");
                $this->assertSame($suuids, $this->suuids(), "$kind, $case");
                // one row is counted once
                $different = $id === $b || !in_array($case, ['same', 'empty'], true);
                $this->assertSame($different ? $done . '<br />' . $this->notUsed(1) : $done, $message, "$kind, $case");
            }
        }

        // a new record takes the SUUID of the file, and a record found by its ID too
        $this->assertSame($done, $this->import([$this->main->table_name => [['id', 'suuid', 'value.code'], ['', $free, 'N']]]));
        $new = $this->suuids();
        $this->assertSame($free, end($new));
        $other = strtolower(substr(md5('another one'), 0, 20));
        $this->assertSame($done, $this->import([$this->main->table_name => [['id', 'suuid', 'value.code'], [$a, $other, 'A']]], 'id'));
        $this->assertSame($other, $this->suuids()[$a]);
    }

    /** The IDs of two records are the other way round in the file; the child sheets name the parents by the IDs of the file. */
    #[\PHPUnit\Framework\Attributes\DataProvider('kinds')]
    public function testTheOtherSheetsFollowTheRecord(string $kind): void
    {
        $this->prepare($kind);
        $a = $this->add($this->main, ['code' => 'A', 'name' => 'first']);
        $b = $this->add($this->main, ['code' => 'B', 'name' => 'second']);
        $c = $this->add($this->main, ['code' => 'C', 'name' => 'not in the file']);
        $tag = $this->add($this->tag, ['label' => 'tag']);
        $type = $this->main->table_name;
        $new = $c + 1000;

        $main = [['id', 'value.code', 'value.name'], [$b, 'A', 'a'], [$a, 'B', 'b'], [$new, 'N', 'new']];
        $children = [['id', 'parent_id', 'parent_type', 'value.label'], ['', $b, $type, 'of A'], ['', "$a", $type, 'of B'], ['', $new, $type, 'of N'], ['', $c, $type, 'of C']];
        $links = [['parent_id', 'child_id'], [$b, $tag], [$new, $tag], [$c, $tag]];

        // the child sheets before and after the sheet of their parents
        $sheets = [$this->child->table_name => $children, $this->links->getSheetName() => $links, $type => $main];
        foreach ([$sheets, array_reverse($sheets, true)] as $file) {
            DB::table(getDBTableName($this->child))->delete();
            DB::table($this->links->getRelationName())->delete();
            $message = $this->import($file);

            $this->assertSame([$a => ['A', 'a'], $b => ['B', 'b'], $c => ['C', 'not in the file'], $new => ['N', 'new']], $this->records(), $kind);
            $this->assertEquals(['of A' => $a, 'of B' => $b, 'of N' => $new, 'of C' => $c], $this->parents(), $kind);
            $this->assertEqualsCanonicalizing([$a, $new, $c], DB::table($this->links->getRelationName())->pluck('parent_id')->map(fn ($id) => intval($id))->all(), $kind);
            $this->assertStringContainsString($this->notUsed(2), $message);
        }

        // the parent named by its code is the record already, whatever ID the file gives
        DB::table(getDBTableName($this->child))->delete();
        $this->import([
            $type => $main,
            $this->child->table_name => [['id', 'parent_id', 'parent_type', 'value.label'], ['', 'A', $type, 'of A'], ['', 'B', $type, 'of B']],
            Define::SETTING_SHEET_NAME => [['table_name', 'column_name', 'target_column_name'], [$this->child->table_name, 'parent_id', 'code']],
        ]);
        $this->assertEquals(['of A' => $a, 'of B' => $b], $this->parents(), $kind);
    }

    /** A child row found by its ID that belongs to another parent: moved in a file of the same site, an error in one of another site. */
    #[\PHPUnit\Framework\Attributes\DataProvider('kinds')]
    public function testAChildRowOfAnotherParent(string $kind): void
    {
        $this->prepare($kind);
        $a = $this->add($this->main, ['code' => 'A', 'name' => 'first']);
        $b = $this->add($this->main, ['code' => 'B', 'name' => 'second']);
        $ofA = $this->add($this->child, ['label' => 'of A'], $a);
        $ofB = $this->add($this->child, ['label' => 'of B'], $b);
        $type = $this->main->table_name;
        $main = fn ($idOfA, $idOfB) => [['id', 'value.code', 'value.name'], [$idOfA, 'A', 'changed'], [$idOfB, 'B', 'changed']];
        $child = fn ($id, $parent) => [['id', 'parent_id', 'parent_type', 'value.label'], [$id, $parent, $type, 'changed']];
        $code = [['table_name', 'column_name', 'target_column_name'], [$this->child->table_name, 'parent_id', 'code']];

        $refused = [
            'another site, the ID is of the child row of B' => [$main($b, $a), $child($ofB, $b), []],
            'only the present parent has another ID' => [$main($a + 900, $b), $child($ofA, $b), []],
            'only the parent of the file has another ID' => [$main($a + 900, $b), $child($ofB, $a + 900), []],
            'the parent by its code' => [$main($a + 900, $b), $child($ofB, 'A'), [Define::SETTING_SHEET_NAME => $code]],
            'a new parent whose ID is taken' => [[['id', 'value.code', 'value.name'], [$b, 'N', 'new']], $child($ofA, $b), []],
            'a new parent with a free ID' => [[['id', 'value.code', 'value.name'], [$b + 700, 'N', 'new']], $child($ofA, $b + 700), []],
            'a new parent, and the ID is that of the present one' => [[['id', 'value.code', 'value.name'], [$a, 'N', 'new']], $child($ofA, $a), []],
        ];
        $before = [$this->records(), $this->parents()];
        foreach ($refused as $case => [$parents, $rows, $setting]) {
            $error = $this->importError([$type => $parents, $this->child->table_name => $rows] + $setting);
            $this->assertStringContainsString(exmtrans('custom_value.import.message.child_of_other_parent'), $error, "$kind, $case");
            $this->assertSame($before, [$this->records(), $this->parents()], "$kind, $case: nothing is saved");
        }

        // the same parent, in a file of another site
        $this->import([$type => $main($a + 900, $b), $this->child->table_name => [['id', 'parent_id', 'parent_type', 'value.label'], [$ofA, $a + 900, $type, 'of A, changed']]]);
        $this->assertSame(['of A, changed' => $a, 'of B' => $b], $this->parents(), $kind);
        // a file of the same site moves the row
        $this->import([$type => $main($a, $b), $this->child->table_name => [['id', 'parent_id', 'parent_type', 'value.label'], [$ofA, $b, $type, 'moved']]]);
        $this->assertSame(['moved' => $b, 'of B' => $b], $this->parents(), $kind);
        $this->import([$type => $main('', ''), $this->child->table_name => [['id', 'parent_id', 'parent_type', 'value.label'], [$ofA, 'A', $type, 'moved back']], Define::SETTING_SHEET_NAME => $code]);
        $this->assertSame(['moved back' => $a, 'of B' => $b], $this->parents(), $kind);
    }

    /** Nothing found by the key: a new record, with the ID of the file. */
    #[\PHPUnit\Framework\Attributes\DataProvider('kinds')]
    public function testANewRecordTakesTheIdOfTheFile(string $kind): void
    {
        $this->prepare($kind);
        $a = $this->add($this->main, ['code' => 'A', 'name' => 'first']);
        $message = $this->import([$this->main->table_name => [['id', 'value.code', 'value.name'], [$a + 70, 'N1', 'with an ID'], ['', 'N2', 'without']]]);
        $this->assertSame(exmtrans('common.message.import_success'), $message);
        $this->assertSame([$a => ['A', 'first'], $a + 70 => ['N1', 'with an ID'], $a + 71 => ['N2', 'without']], $this->records());
    }

    /** The import of a command, in parts of two rows: the same, and one line about it. */
    #[\PHPUnit\Framework\Attributes\DataProvider('kinds')]
    public function testTheImportOfACommand(string $kind): void
    {
        $this->prepare($kind);
        $a = $this->add($this->main, ['code' => 'A', 'name' => 'first']);
        $b = $this->add($this->main, ['code' => 'B', 'name' => 'second']);
        $c = $this->add($this->main, ['code' => 'C', 'name' => 'third']);
        $command = new class () extends Command {
            /** @var array<int, string> */
            public array $lines = [];

            /**
             * @param mixed $string
             * @param mixed $style
             * @param mixed $verbosity
             */
            public function line($string, $style = null, $verbosity = null): void
            {
                $this->lines[] = strval($string);
            }
        };

        $type = $this->main->table_name;
        System::clearRequestSession();
        $result = (new CustomTableAction(['custom_table' => $this->main, 'primary_key' => 'value.code']))->importChunk([
            $type => $this->sheet([['id', 'value.code', 'value.name'], [$b, 'A', 'a'], [$b, 'B', 'b'], [$c + 90, 'C', 'c']]),
            $this->child->table_name => $this->sheet([['id', 'parent_id', 'parent_type', 'value.label'], ['', $c + 90, $type, 'of C']]),
        ], ['take' => 2, 'command' => $command]);

        $this->assertTrue($result['result']);
        $this->assertSame([$a => ['A', 'a'], $b => ['B', 'b'], $c => ['C', 'c']], $this->records(), $kind);
        $this->assertSame(['of C' => $c], $this->parents(), $kind);
        $this->assertCount(1, array_filter($command->lines, fn ($line) => str_contains($line, $this->notUsed(2))), implode("\n", $command->lines));
    }
}
