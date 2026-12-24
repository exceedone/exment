<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\RelationType;
use Exceedone\Exment\Exceptions\StorageConversionException;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\DataImportExport\Actions\Import\CustomTableAction;
use Exceedone\Exment\Services\DataImportExport\Actions\Import\FileColumnAction;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * What an import says of the rows that are not saved: the line in the file (the first record is line 3, after the two
 * headings), of every row, also when the file is imported in parts.
 */
class ImportRowNumbersTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /** @var array<int, int> the records that are refused */
    private static $refuse = [];

    /** @var bool whether the write of a relation fails */
    private static $stops = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        self::$refuse = [];
    }

    protected function tearDown(): void
    {
        self::$refuse = [];
        parent::tearDown();
    }

    private function command(): Command
    {
        return new class () extends Command {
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
    }

    private function message(int $line, string $text): string
    {
        return sprintf(strval(exmtrans('custom_value.import.import_error_format')), $line, $text);
    }

    /** exment:file-import in parts of three rows: the second row of the first two parts is refused, in one file or two sheets. */
    public function testTheFilesOfRecords(): void
    {
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS_FORTEST);
        $this->assertInstanceOf(CustomTable::class, $table);
        $ids = $table->getValueModel()->query()->orderBy('id')->limit(8)->pluck('id')->map(fn ($id) => intval($id))->all();
        $this->assertCount(8, $ids);
        getModelName($table)::saving(function ($model) {
            if (in_array(intval($model->id), self::$refuse, true)) {
                throw new StorageConversionException('write refused: a test ' . $model->id);
            }
        });
        self::$refuse = [$ids[1], $ids[4]];
        $head = [['id', 'column_name', 'file_name', 'display_file_name'], ['ID', 'Column', 'File', 'Name']];
        $sheet = fn (array $ids) => array_merge($head, array_map(fn (int $id) => [$id, 'file', 'testdata.txt', "of_$id.txt"], $ids));
        $lines = [4 => $ids[1], 7 => $ids[4]];

        foreach (['one' => [$sheet($ids)], 'two' => ['a' => $sheet($ids), 'b' => $sheet($ids)]] as $case => $datalist) {
            System::clearRequestSession();
            $command = $this->command();
            $result = (new FileColumnAction(['custom_table' => $table, 'fileDirFullPath' => exment_package_path('tests/tmpfile/Feature/file_import/import_csv/files')]))
                ->importChunk($datalist, ['take' => 3, 'command' => $command]);
            $said = implode("\n", $command->lines);
            $sheets = count($datalist);
            $this->assertFalse($result['result']);
            $this->assertSame(6 * $sheets, $result['data_import_cnt'], $said);
            $of = $sheets === 1 ? '4, 7' : 'a:4, a:7, b:4, b:7';
            $this->assertStringContainsString(strval(exmtrans('command.import.not_all', strval(6 * $sheets), strval(2 * $sheets), $of)), $said, $case);
            foreach ($lines as $line => $id) {
                $this->assertSame($sheets, substr_count($said, $this->message($line, "write refused: a test $id")), $said);
            }
        }
    }

    /** @return array<string, array{0: array<int, string|null>, 1: int}> the IDs of the rows (null: a record that is there), the row that is wrong */
    public static function wrongIds(): array
    {
        return [
            'no ID after a record' => [[null, ''], 2],
            'no ID in the first row' => [['', null], 1],
            'an ID that is not there after a record' => [[null, '99999999'], 2],
        ];
    }

    /**
     * A row without an ID, or with one that is not there, is an error that names the row, and nothing of the file is saved.
     * Its file does not go to the record of the row before.
     *
     * @param array<int, string|null> $rows
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('wrongIds')]
    public function testAFileWithoutARecord(array $rows, int $wrong): void
    {
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS_FORTEST);
        $this->assertInstanceOf(CustomTable::class, $table);
        $id = intval($table->getValueModel()->query()->orderBy('id')->value('id'));
        $before = [DB::table('files')->count(), DB::table(getDBTableName($table))->where('id', $id)->value('value')];
        $command = $this->command();
        $sheet = [['id', 'column_name', 'file_name', 'display_file_name'], ['ID', 'Column', 'File', 'Name']];
        foreach ($rows as $n => $of) {
            $sheet[] = [$of ?? $id, 'file', 'testdata.txt', "$n.txt"];
        }
        $result = (new FileColumnAction(['custom_table' => $table, 'fileDirFullPath' => exment_package_path('tests/tmpfile/Feature/file_import/import_csv/files')]))
            ->importChunk([$sheet], ['command' => $command]);
        $said = implode("\n", $command->lines);
        $this->assertFalse($result['result'], $said);
        // the check before the import counts the rows of data
        $this->assertStringContainsString($this->message($wrong, strval(exmtrans('common.message.notfound_or_deny'))), $said);
        $this->assertSame(1, substr_count($said, strval(exmtrans('common.message.notfound_or_deny'))), $said);
        $this->assertSame($before, [DB::table('files')->count(), DB::table(getDBTableName($table))->where('id', $id)->value('value')], 'nothing is saved');
    }

    /** An error that stops the sheet of an n:n relation: the line it stopped at, in the second part of the file too. */
    public function testTheSheetOfARelation(): void
    {
        $relation = CustomRelation::query()->where('relation_type', RelationType::MANY_TO_MANY)
            ->whereHas('parent_custom_table', fn ($query) => $query->where('table_name', TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE_MANY_TO_MANY))->first();
        $this->assertInstanceOf(CustomRelation::class, $relation);
        $table = CustomTable::getEloquent($relation->parent_custom_table_id);
        $name = $relation->getSheetName();
        $rows = [[900001, 1], [900001, 2], [900001, 3], [900001, 4], [900001, 5]];
        // the write of the last row fails, whatever the database makes of a wrong value
        DB::beforeExecuting(function ($query, $bindings) {
            if (self::$stops && str_starts_with($query, 'insert') && in_array(900001, $bindings, true) && in_array(5, $bindings, true)) {
                throw new \RuntimeException('an error of a test');
            }
        });
        self::$stops = true;
        $command = $this->command();
        try {
            DB::transaction(fn () => (new CustomTableAction(['custom_table' => $table]))->importChunk([
                $name => array_merge([['parent_id', 'child_id', 'delete'], ['Parent', 'Child', 'Delete']], array_map(fn (array $row) => [$row[0], $row[1], ''], $rows)),
            ], ['take' => 3, 'command' => $command]));
            $this->fail('no error');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('an error of a test', $e->getMessage());
        } finally {
            self::$stops = false;
        }
        $this->assertContains(strval(exmtrans('command.import.stopped', '7', '4')), $command->lines, implode("\n", $command->lines));
    }
}
