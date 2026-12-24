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
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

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
            // the check of the sheet of the parents comes first
            $message = in_array($case, ['a new parent whose ID is taken', 'a new parent, and the ID is that of the present one'], true) ? 'id_taken' : 'child_id_of_another';
            $this->assertStringContainsString(exmtrans("custom_value.import.message.$message"), $error, "$kind, $case");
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

    /** @var \Throwable|null what a record named "refuse" is refused with */
    private static $refuse = null;

    /** A file with several sheets, the child sheet first: the rows saved before are counted over the sheets, each row with its sheet. */
    #[\PHPUnit\Framework\Attributes\DataProvider('kinds')]
    public function testTheRowsThatAreNotSaved(string $kind): void
    {
        $this->prepare($kind);
        $a = $this->add($this->main, ['code' => 'A', 'name' => 'first']);
        $b = $this->add($this->main, ['code' => 'B', 'name' => 'second']);
        foreach ([[$this->main, 'name'], [$this->child, 'label']] as [$table, $column]) {
            getModelName($table)::saving(function ($model) use ($column) {
                if (self::$refuse !== null && $model->getValue($column) === 'refuse') {
                    throw self::$refuse;
                }
            });
        }
        $type = $this->main->table_name;
        $child = $this->child->table_name;
        [$head, $rowOfA, $rowOfB] = [['id', 'parent_id', 'parent_type', 'value.label'], ['', $b, $type, 'of A'], ['', $a, $type, 'of B']];
        $main = [['id', 'value.code', 'value.name'], [$b, 'A', 'changed'], [$a, 'B', 'refuse']];
        try {
            self::$refuse = new \Exceedone\Exment\Exceptions\StorageConversionException('write refused: a test');
            $error = $this->importError([$child => [$head, $rowOfA, ['', $a, $type, 'refuse'], $rowOfB], $type => $main]);
            $this->assertStringContainsString(strval(exmtrans('command.import.not_all', '3', '2', "$child:4, $type:4")), $error, $kind);
            // A was saved, B was not
            $this->assertStringEndsWith("\r\n" . $this->notUsed(1), $error, $kind);
            $this->assertSame([$a => ['A', 'changed'], $b => ['B', 'second']], $this->records(), $kind);
            $this->assertSame(['of A' => $a, 'of B' => $b], $this->parents(), $kind);

            // another error stops the import: the 2 child rows saved before and the row of A are counted
            self::$refuse = new \RuntimeException('an error of a test');
            $this->assertSame("$type:" . exmtrans('command.import.stopped', '4', '3'), $this->importError([$child => [$head, $rowOfA, $rowOfB], $type => $main]), $kind);
        } finally {
            self::$refuse = null;
        }
    }

    /** The files of the screen, an xlsx file and a zip of csv files, of another site: the child rows a parent has stay with it. */
    #[\PHPUnit\Framework\Attributes\DataProvider('kinds')]
    public function testTheFilesOfTheScreen(string $kind): void
    {
        $this->prepare($kind);
        $type = $this->main->table_name;
        $head = [['id', 'suuid', 'value.code', 'value.name'], ['id', 'suuid', 'parent_id', 'parent_type', 'value.label']];
        $a = $this->add($this->main, ['code' => 'A', 'name' => 'first']);
        $b = $this->add($this->main, ['code' => 'B', 'name' => 'second']);
        $ofA = $this->add($this->child, ['label' => 'present of A'], $a);
        $ofB = $this->add($this->child, ['label' => 'present of B'], $b);
        $suuids = $this->suuids();
        $other = fn (string $text) => strtolower(substr(md5($text), 0, 20));

        foreach (['xlsx', 'zip'] as $format) {
            $main = [$head[0], [$b + 900, $other('b'), 'B', "$format b"], [$b, $other('a'), 'A', "$format a"]];
            $before = [$this->records(), $this->parents()];

            // with the IDs of the child rows of the other site: each of them is of another parent here
            $answer = $this->post(admin_urls('data', $type, 'import'), ['select_primary_key' => 'value.code', 'custom_table_file' => $this->file($format, [
                $type => $main,
                $this->child->table_name => [$head[1], [$ofA, $other('1'), $b + 900, $type, 'file'], [$ofB, $other('2'), $b, $type, 'file']],
            ])]);
            $answer->assertStatus(400);
            $error = strval($answer->json('errors.import_error_message.message'));
            $this->assertSame(2, substr_count($error, strval(exmtrans('custom_value.import.message.child_id_of_another'))), "$kind, $format: $error");
            System::clearRequestSession();
            $this->assertSame($before, [$this->records(), $this->parents()], "$kind, $format: nothing is saved");

            // without them
            $answer = $this->post(admin_urls('data', $type, 'import'), ['select_primary_key' => 'value.code', 'custom_table_file' => $this->file($format, [
                $type => $main,
                $this->child->table_name => [$head[1], ['', '', $b + 900, $type, "$format of B"], ['', '', $b, $type, "$format of A"]],
            ])]);
            $answer->assertOk()->assertJson(['result' => true, 'toastrStay' => true]);
            $this->assertStringContainsString($this->notUsed(2), strval($answer->json('toastr')));
            $this->assertSame([$a => ['A', "$format a"], $b => ['B', "$format b"]], $this->records(), "$kind, $format");
            $this->assertSame($suuids, $this->suuids(), "$kind, $format");
            $this->assertEquals(array_merge($before[1], ["$format of B" => $b, "$format of A" => $a]), $this->parents(), "$kind, $format: the present child rows stay");
        }
    }

    /** The same file of another site twice: the child rows of the first time are found again. Another child of the same parent is not taken for one. */
    #[\PHPUnit\Framework\Attributes\DataProvider('kinds')]
    public function testTheSameFileOfAnotherSiteTwice(string $kind): void
    {
        $this->prepare($kind);
        $type = $this->main->table_name;
        $child = $this->child->table_name;
        $suuid = fn (string $text) => strtolower(substr(md5($text), 0, 20));
        $childSuuids = fn () => DB::table(getDBTableName($this->child))->orderBy('id')->pluck('suuid', 'id')->all();
        $a = $this->add($this->main, ['code' => 'A', 'name' => 'first']);
        $present = $this->add($this->child, ['label' => 'present'], $a);
        $row = ['id', 'suuid', 'parent_id', 'parent_type', 'value.label'];
        $post = fn (string $format, array $sheets) => $this->post(admin_urls('data', $type, 'import'), ['select_primary_key' => 'value.code', 'custom_table_file' => $this->file($format, $sheets)]);

        foreach (['xlsx' => 100, 'zip' => 200] as $format => $free) {
            $sheets = [
                $type => [['id', 'suuid', 'value.code', 'value.name'], [$a + 900, $suuid('a'), 'A', $format], [$a + $free, $suuid("n$format"), "N$format", 'new']],
                $child => [$row, [$present + $free, $suuid("1$format"), $a + 900, $type, "$format of A"], [$present + $free + 1, $suuid("2$format"), $a + $free, $type, "$format of N"]],
            ];
            $post($format, $sheets)->assertOk();
            $parents = $this->parents();
            $this->assertSame([$a, $a + $free], [$parents["$format of A"], $parents["$format of N"]], "$kind, $format");
            // a new child row has the SUUID of the file: that is how it is known the second time
            $suuids = $childSuuids();
            $this->assertSame($suuid("1$format"), $suuids[$present + $free], "$kind, $format");

            $post($format, $sheets)->assertOk();
            $this->assertSame([$parents, $suuids], [$this->parents(), $childSuuids()], "$kind, $format: the second time");

            // the ID is that of another child row of the same parent
            $answer = $post($format, [$type => $sheets[$type], $child => [$row, [$present, $suuid('other'), $a + 900, $type, 'over it']]]);
            $answer->assertStatus(400);
            $this->assertStringContainsString(strval(exmtrans('custom_value.import.message.child_id_of_another')), strval($answer->json('errors.import_error_message.message')));
            $this->assertSame([$parents, $suuids], [$this->parents(), $childSuuids()], "$kind, $format: nothing is saved");
        }
        // without a SUUID in the file only the parent tells
        $post('xlsx', [$type => [['id', 'value.code'], [$a + 900, 'A']], $child => [$row, [$present, '', $a + 900, $type, 'changed']]])->assertOk();
        $this->assertSame($a, $this->parents()['changed']);
    }

    /**
     * Two sites filled with the same master in the same order: the parents have the same IDs, the child rows are others. The
     * SUUID of the child row tells, or that of its parent; what this site exported is imported as before.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('kinds')]
    public function testAChildRowOfAnotherSiteWithTheSameParentIds(string $kind): void
    {
        $this->prepare($kind);
        $type = $this->main->table_name;
        $sheet = $this->child->table_name;
        $db = getDBTableName($this->child);
        $a = $this->add($this->main, ['code' => 'A', 'name' => 'first']);
        $b = $this->add($this->main, ['code' => 'B', 'name' => 'second']);
        $ofA = $this->add($this->child, ['label' => 'of A'], $a);
        $ofB = $this->add($this->child, ['label' => 'of B'], $b);
        $tag = $this->add($this->tag, ['label' => 'tag']);
        $own = $this->suuids();
        $ownChild = DB::table($db)->orderBy('id')->pluck('suuid', 'id')->all();
        $all = fn () => [$this->records(), $this->suuids(), DB::table($db)->orderBy('id')->get()->map(fn ($row) => (array)$row)->all(), $this->parents()];

        $main = fn (string $suuidOfA, string $suuidOfB) => [['id', 'suuid', 'value.code', 'value.name'], [$a, $suuidOfA, 'A', 'changed'], [$b, $suuidOfB, 'B', 'changed']];
        $row = ['id', 'suuid', 'parent_id', 'parent_type', 'value.label'];
        $child = fn ($id, string $suuid, int $parent, string $label = 'over it') => [$row, [$id, $suuid, $parent, $type, $label]];
        $without = fn (int $id, int $parent, string $label = 'over it') => [['id', 'parent_id', 'parent_type', 'value.label'], [$id, $parent, $type, $label]];
        $other = str_repeat('f', 20);
        $theirs = $main(str_repeat('a', 20), str_repeat('b', 20));
        $post = fn (string $format, array $sheets, string $key = 'value.code') => $this->post(admin_urls('data', $type, 'import'),
            ['select_primary_key' => $key, 'custom_table_file' => $this->file($format, $sheets)]);
        $message = strval(exmtrans('custom_value.import.message.child_id_of_another'));

        $refused = [
            'the same parent' => [$theirs, $child($ofA, $other, $a)],
            'another parent' => [$theirs, $child($ofB, $other, $a)],
            'only the child row has another SUUID' => [$main($own[$a], $own[$b]), $child($ofA, $other, $a)],
            'the SUUID of the child row is empty' => [$theirs, $child($ofA, '', $a)],
            'it is empty, another parent' => [$theirs, $child($ofB, '', $a)],
            'no column for the SUUID of the child row' => [$theirs, $without($ofA, $a)],
            'no sheet of the parents' => [null, $child($ofA, $other, $a)],
        ];
        $before = $all();
        foreach ($refused as $case => [$parents, $rows]) {
            $orders = is_null($parents) ? [[$sheet => $rows]] : [[$type => $parents, $sheet => $rows], [$sheet => $rows, $type => $parents]];
            foreach (['xlsx', 'zip'] as $format) {
                foreach ($orders as $order => $sheets) {
                    $answer = $post($format, $sheets);
                    $answer->assertStatus(400);
                    $error = strval($answer->json('errors.import_error_message.message'));
                    $this->assertSame(sprintf(strval(exmtrans('custom_value.import.import_error_format')), 1, $message), $error, "$kind, $case, $format, $order");
                    $this->assertSame($before, $all(), "$kind, $case, $format, $order: nothing is saved");
                }
            }
        }
        // the records of the parents are found by their ID: the child rows are another site's all the same
        foreach ([$other, ''] as $suuid) {
            $post('xlsx', [$type => $theirs, $sheet => $child($ofA, $suuid, $a)], 'id')->assertStatus(400);
            $this->assertSame($before, $all(), $kind);
        }

        // the export of this site, also in a copy of it: the row is changed and moved
        foreach (['xlsx', 'zip'] as $format) {
            foreach (['value.code', 'id'] as $key) {
                $post($format, [$sheet => $child($ofA, $ownChild[$ofA], $b, 'moved'), $type => $main($own[$a], $own[$b])], $key)->assertOk();
                $this->assertSame(['moved' => $b, 'of B' => $b], $this->parents(), "$kind, $format, $key");
                $post($format, [$type => $main($own[$a], $own[$b]), $sheet => $child($ofA, '', $a, 'of A')], $key)->assertOk();
                $this->assertSame(['of A' => $a, 'of B' => $b], $this->parents(), "$kind, $format, $key");
            }
        }
        // no SUUID at all: nothing tells
        $post('xlsx', [$type => [['id', 'value.code'], [$a, 'A']], $sheet => $without($ofA, $a, 'changed')])->assertOk();
        $this->assertSame(['changed' => $a, 'of B' => $b], $this->parents(), $kind);
        // new child rows of another site, and relations: the message is only of the parents, and nothing of ours is another now
        $answer = $post('xlsx', [$type => $theirs, $sheet => $child('', $other, $a, 'new'), $this->links->getSheetName() => [['parent_id', 'child_id'], [$b, $tag]]]);
        $answer->assertOk();
        $this->assertStringContainsString($this->notUsed(2), strval($answer->json('toastr')), $kind);
        $this->assertSame(['changed' => $a, 'of B' => $b, 'new' => $a], $this->parents(), $kind);
        $this->assertSame(1, DB::table($this->links->getRelationName())->where('parent_id', $b)->where('child_id', $tag)->count(), $kind);
        $this->assertSame([$own, $ownChild], [$this->suuids(), DB::table($db)->whereIn('id', [$ofA, $ofB])->orderBy('id')->pluck('suuid', 'id')->all()], $kind);

        // a command, which finds the records by their ID
        $before = $all();
        foreach ([[$sheet => $child($ofA, $other, $a)], [$sheet => $child($ofA, $other, $a), $type => $theirs]] as $sheets) {
            System::clearRequestSession();
            $result = (new CustomTableAction(['custom_table' => $this->main, 'primary_key' => 'id']))->importChunk(array_map(fn ($rows) => $this->sheet($rows), $sheets));
            $this->assertFalse($result['result'], $kind);
            $this->assertSame($before, $all(), "$kind: nothing is saved");
        }
    }

    /**
     * @param array<string, array<int, array<int, mixed>>> $sheets
     */
    private function file(string $format, array $sheets): UploadedFile
    {
        System::clearRequestSession();
        $path = strval(tempnam(sys_get_temp_dir(), 'exm'));
        if ($format === 'zip') {
            $zip = new \ZipArchive();
            $zip->open($path, \ZipArchive::OVERWRITE);
            foreach ($sheets as $name => $rows) {
                $lines = array_map(fn ($row) => '"' . implode('","', $row) . '"', $this->sheet($rows));
                $zip->addFromString("$name.csv", "\xEF\xBB\xBF" . implode("\r\n", $lines) . "\r\n");
            }
            $zip->close();
        } else {
            $book = new Spreadsheet();
            $book->removeSheetByIndex(0);
            foreach ($sheets as $name => $rows) {
                $book->createSheet()->setTitle($name)->fromArray($this->sheet($rows));
            }
            (new Xlsx($book))->save($path);
        }
        $content = strval(file_get_contents($path));
        @unlink($path);
        return UploadedFile::fake()->createWithContent($this->main->table_name . ".$format", $content);
    }

    /** A new record whose ID is another record's, in the trash or in a row before: nothing is saved, and no child row goes to that record. */
    #[\PHPUnit\Framework\Attributes\DataProvider('kinds')]
    public function testANewRecordWithATakenId(string $kind): void
    {
        $this->prepare($kind);
        $a = $this->add($this->main, ['code' => 'A', 'name' => 'first']);
        $trash = $this->add($this->main, ['code' => 'T', 'name' => 'trash']);
        DB::table(getDBTableName($this->main))->where('id', $trash)->update(['deleted_at' => now()]);
        $type = $this->main->table_name;
        $child = $this->child->table_name;
        $row = ['id', 'parent_id', 'parent_type', 'value.label'];

        foreach (['of a record' => $a, 'in the trash' => $trash, 'of the row before' => $a + 70] as $case => $id) {
            foreach (['value.code', 'id'] as $key) {
                if ($key === 'id' && $id === $a) {
                    continue; // the record itself
                }
                $sheets = [
                    $child => [$row, ['', $id, $type, 'of the new one']],
                    $type => [['id', 'value.code', 'value.name'], [$a + 70, 'N1', 'new'], [$id, 'N2', 'new']],
                ];
                $taken = sprintf(exmtrans('custom_value.import.import_error_format'), 2, exmtrans('custom_value.import.message.' . ($id === $trash ? 'id_taken_in_trash' : 'id_taken')));
                foreach (['xlsx' => $sheets, 'zip' => $sheets, 'xlsx ' => array_reverse($sheets, true), 'zip ' => array_reverse($sheets, true)] as $format => $file) {
                    $answer = $this->post(admin_urls('data', $type, 'import'), ['select_primary_key' => $key, 'custom_table_file' => $this->file(trim($format), $file)]);
                    $answer->assertStatus(400);
                    $this->assertSame($taken, $answer->json('errors.import_error_message.message'), "$kind, $case, $key, $format");
                    $this->assertSame([$a => ['A', 'first']], $this->records(), "$kind, $case, $key");
                    $this->assertSame([], $this->parents(), "$kind, $case, $key: no child row of another record");
                }
            }
        }
        // a child row of an ID in the trash
        $gone = $this->add($this->child, ['label' => 'gone'], $a);
        DB::table(getDBTableName($this->child))->where('id', $gone)->update(['deleted_at' => now()]);
        $error = $this->importError([$type => [['id', 'value.code', 'value.name'], ['', 'A', 'changed']], $child => [$row, [$gone, $a, $type, 'new']]]);
        $this->assertStringContainsString(exmtrans('custom_value.import.message.id_taken_in_trash'), $error);
        $this->assertSame([$a => ['A', 'first']], $this->records());

        // the IDs are looked up together; free ones are taken as they are, and records found by their ID are updated
        $queries = 0;
        DB::listen(function ($query) use (&$queries) {
            $queries += preg_match('/^select .deleted_at., .id. from .' . getDBTableName($this->main) . '. where .id. in /', $query->sql);
        });
        $rows = array_map(fn ($i) => [$a + 100 + $i, "F$i", 'free'], range(1, 40));
        $this->import([$type => array_merge([['id', 'value.code', 'value.name'], [$a, 'A', 'updated']], $rows)], 'id');
        $this->assertSame(1, $queries);
        $records = $this->records();
        $this->assertSame(['A', 'updated'], $records[$a]);
        $this->assertSame(['F40', 'free'], $records[$a + 140]);
        $this->assertCount(41, $records);
    }

    /** The sheets are saved in the order of the file, except when child rows wait for a new parent. */
    #[\PHPUnit\Framework\Attributes\DataProvider('kinds')]
    public function testTheOrderOfTheSheets(string $kind): void
    {
        $this->prepare($kind);
        $a = $this->add($this->main, ['code' => 'A', 'name' => 'first']);
        $type = $this->main->table_name;
        $tables = [getDBTableName($this->child) => 'child', getDBTableName($this->main) => 'main'];
        $order = [];
        DB::listen(function ($query) use (&$order, $tables) {
            if (preg_match('/^(insert into|update) .([a-z_0-9]+)/', $query->sql, $match) && isset($tables[$match[2]])) {
                $order[$tables[$match[2]]] = true;
            }
        });
        foreach (['A' => [$a, ['child', 'main']], 'free' => [$a + 30, ['main', 'child']]] as $code => [$id, $expected]) {
            $order = [];
            $this->import([$this->child->table_name => [['id', 'parent_id', 'parent_type', 'value.label'], ['', $id, $type, $code]], $type => [['id', 'value.code', 'value.name'], [$id, $code, 'changed']]]);
            $this->assertSame($expected, array_keys($order), "$kind, $code");
        }
    }

    /** New parents that are not saved: their child rows are not saved either, and are named. */
    #[\PHPUnit\Framework\Attributes\DataProvider('kinds')]
    public function testTheChildRowsOfAParentThatIsNotSaved(string $kind): void
    {
        $this->prepare($kind);
        $a = $this->add($this->main, ['code' => 'A', 'name' => 'first']);
        getModelName($this->main)::saving(function ($model) {
            if (self::$refuse !== null && $model->getValue('name') === 'refuse') {
                throw self::$refuse;
            }
        });
        $type = $this->main->table_name;
        $child = $this->child->table_name;
        $sheets = [
            $child => [['id', 'parent_id', 'parent_type', 'value.label'], ['', $a + 59, $type, 'of N1'], ['', $a + 60, $type, 'of N2'], ['', $a + 61, $type, 'of N3']],
            $this->links->getSheetName() => [['parent_id', 'child_id'], [$a + 59, 1], [$a + 60, 1]],
            $type => [['id', 'value.code', 'value.name'], [$a + 59, 'N1', 'refuse'], [$a + 60, 'N2', 'saved'], [$a + 61, 'N3', 'refuse']],
        ];
        try {
            self::$refuse = new \Exceedone\Exment\Exceptions\StorageConversionException('write refused: a test');
            $links = $this->links->getSheetName();
            foreach (["$type:3, $type:5, $child:3, $child:5, $links:1" => $sheets, "$type:3, $type:5, $links:1, $child:3, $child:5" => array_reverse($sheets, true)] as $lines => $file) {
                DB::table($this->links->getRelationName())->delete();
                DB::table(getDBTableName($this->child))->delete();
                DB::table(getDBTableName($this->main))->where('id', '>', $a)->delete();
                $error = $this->importError($file);
                $this->assertStringContainsString(strval(exmtrans('command.import.not_all', '3', '5', $lines)), $error, $kind);
                $this->assertStringContainsString(strval(exmtrans('custom_value.import.message.parent_not_saved')), $error);
                $this->assertSame([$a => ['A', 'first'], $a + 60 => ['N2', 'saved']], $this->records(), $kind);
                $this->assertSame(['of N2' => $a + 60], $this->parents(), $kind);
                $this->assertSame([$a + 60], DB::table($this->links->getRelationName())->pluck('parent_id')->map(fn ($id) => intval($id))->all(), $kind);
            }
        } finally {
            self::$refuse = null;
        }
    }

    /** A child table with two parent tables (a template can make one): the record of the other table with the same ID is not the one refused. */
    #[\PHPUnit\Framework\Attributes\DataProvider('kinds')]
    public function testAChildRowOfAnotherParentTableWithTheIdOfAParentThatIsNotSaved(string $kind): void
    {
        $this->prepare($kind);
        $other = $this->makeTable($kind, 'iko', [['code', ColumnType::TEXT, []]]);
        // the relation of the other table is the first one: the check of an import takes its name in parent_type
        $relation = CustomRelation::query()->where('parent_custom_table_id', $this->main->id)->where('relation_type', RelationType::ONE_TO_MANY)->firstOrFail();
        $relation->delete();
        foreach ([$other, $this->main] as $parent) {
            CustomRelation::create(['parent_custom_table_id' => $parent->id, 'child_custom_table_id' => $this->child->id, 'relation_type' => RelationType::ONE_TO_MANY]);
        }
        $this->main = $this->fresh($this->main->table_name);
        $this->child = $this->fresh($this->child->table_name);
        $record = $this->add($this->fresh($other->table_name), ['code' => 'other']);
        getModelName($this->main)::saving(function () {
            if (self::$refuse !== null) {
                throw self::$refuse;
            }
        });
        try {
            self::$refuse = new \Exceedone\Exment\Exceptions\StorageConversionException('write refused: a test');
            $error = $this->importError([
                $this->main->table_name => [['id', 'value.code'], [$record, 'N']],
                $this->child->table_name => [['id', 'parent_id', 'parent_type', 'value.label'], ['', $record, $other->table_name, 'of the other table']],
            ]);
        } finally {
            self::$refuse = null;
        }
        $this->assertStringContainsString(strval(exmtrans('command.import.not_all', '1', '1', $this->main->table_name . ':3')), $error, $kind);
        $this->assertStringNotContainsString(strval(exmtrans('custom_value.import.message.parent_not_saved')), $error, $kind);
        $this->assertSame(['of the other table' => $record], $this->parents(), $kind);
    }

    /** A child row without an ID and with a SUUID that is here already: a new one, not a second record with the same SUUID. */
    #[\PHPUnit\Framework\Attributes\DataProvider('kinds')]
    public function testANewRecordGetsANewSuuidWhenTheSuuidIsTaken(string $kind): void
    {
        $this->prepare($kind);
        $a = $this->add($this->main, ['code' => 'A', 'name' => 'first']);
        $type = $this->main->table_name;
        $suuid = strtolower(substr(md5('a child row'), 0, 20));
        $sheets = [$type => [['id', 'value.code'], ['', 'A']], $this->child->table_name => [['id', 'suuid', 'parent_id', 'parent_type', 'value.label'], ['', $suuid, $a, $type, 'one'], ['', $suuid, $a, $type, 'two']]];
        $this->import($sheets);
        $this->import($sheets);
        $suuids = DB::table(getDBTableName($this->child))->orderBy('id')->pluck('suuid')->all();
        $this->assertCount(4, array_unique($suuids), $kind);
        $this->assertSame($suuid, $suuids[0], $kind);
        $this->assertMatchesRegularExpression('/^[a-z0-9]{20}$/', strval($suuids[3]));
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
