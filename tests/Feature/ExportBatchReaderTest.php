<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\DataImportExport\Actions\Export\CustomTableAction;
use Exceedone\Exment\Services\DataImportExport\Formats\FormatBase;
use Exceedone\Exment\Services\DataImportExport\Formats\PhpSpreadSheet;
use Exceedone\Exment\Services\DataImportExport\Formats\SpOut;
use Exceedone\Exment\Services\DataImportExport\Providers\Export\DefaultTableProvider;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use ExmentAdminCore\Admin\Grid;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * The export of all the rows of a table reads them in batches by their ids (no OFFSET) and writes
 * the CSV a batch at a time (ExportBatchReader, "exment.export_batch_size"). The file is the same
 * as the one of the previous way (the size 0: pages of 100 with OFFSET, one sheet in memory),
 * byte for byte.
 */
class ExportBatchReaderTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /** a small batch, so the rows of the test tables are several batches */
    protected const BATCH = 7;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        System::clearRequestSession();
        config(['exment.export_append_csv_bom' => false, 'exment.export_library' => null, 'exment.export_batch_size' => 1000]);
    }

    protected function tearDown(): void
    {
        config(['exment.export_append_csv_bom' => false, 'exment.export_library' => null, 'exment.export_batch_size' => 1000]);
        System::clearCache();
        parent::tearDown();
    }

    protected function table(string $name = TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL): CustomTable
    {
        $table = CustomTable::getEloquent($name);
        $this->assertInstanceOf(CustomTable::class, $table);
        return $table;
    }

    /**
     * Rows whose text the CSV writer changes or quotes (numbers, a formula, quotes, line breaks).
     */
    protected function addRows(CustomTable $table): void
    {
        $texts = [
            '日本語のテキスト', 'a,b', 'say "hi"', "line1\nline2", "line1\r\nline2", '=1+1', '50%', '0012', '1.50',
            '12345678901234567.125', '1e5', '-0', ' 12 ', 'TRUE', '0', '100', '-7', '3.0', "tab\there", 'last',
        ];
        foreach ($texts as $text) {
            $row = $table->getValueModel();
            $row->setValue('text', $text);
            $row->save();
        }
        System::clearRequestSession();
    }

    /**
     * The files of the export of all the rows of the table, as the command exment:export makes
     * its grid (not paginated).
     *
     * @param array<string, mixed> $options the options of the action (add_setting, add_relation)
     * @param \Closure|null $queries what the list adds to the query of the grid (a sort)
     * @return array<string, string> the bytes of each file by its name
     */
    protected function files(CustomTable $table, int $batchSize, array $options = [], ?\Closure $queries = null): array
    {
        config(['exment.export_batch_size' => $batchSize]);
        System::clearRequestSession();

        $classname = getModelName($table);
        $grid = new Grid(new $classname());
        /** @var \ExmentAdminCore\Admin\Grid\Model $model */
        $model = $grid->model();
        $model->usePaginate(false);
        if (!is_null($queries)) {
            $queries($model);
        }

        $action = new CustomTableAction(array_merge([
            'custom_table' => $table,
            'grid' => $grid,
            'add_setting' => false,
            'add_relation' => false,
        ], $options));

        $format = new PhpSpreadSheet\Csv();
        $format->filebasename('export_batch_test')->background();
        $format->datalist($action->datalistLazy());
        $result = [];
        foreach ($format->createFile() as $file) {
            $result[strval($file['name'])] = strval(file_get_contents($file['path']));
        }
        return $result;
    }

    /**
     * The bytes of the CSV of the table (no child tables, no settings).
     */
    protected function csv(CustomTable $table, int $batchSize, ?\Closure $queries = null): string
    {
        $files = $this->files($table, $batchSize, [], $queries);
        $this->assertCount(1, $files);
        return strval(reset($files));
    }

    /**
     * The ids of the data rows of a CSV of a table (after its two header rows).
     *
     * @return array<int, int>
     */
    protected function idsOf(string $csv): array
    {
        $handle = fopen('php://memory', 'w+b');
        if ($handle === false) {
            $this->fail('No stream to read the CSV.');
        }
        fwrite($handle, $csv);
        rewind($handle);
        $ids = [];
        $line = 0;
        while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $line++;
            if ($line > 2) {
                $ids[] = intval($row[0] ?? 0);
            }
        }
        fclose($handle);
        return $ids;
    }

    /**
     * The ids of the rows of the table that are not deleted, read by a plain query.
     *
     * @param 'asc'|'desc' $direction
     * @return array<int, int>
     */
    protected function plainIds(CustomTable $table, string $direction = 'asc'): array
    {
        $ids = [];
        foreach (DB::table(getDBTableName($table))->whereNull('deleted_at')->orderBy('id', $direction)->pluck('id') as $id) {
            $ids[] = intval($id);
        }
        return $ids;
    }

    /**
     * The SQL of the queries on the table, from now on.
     *
     * @return \ArrayObject<int, string>
     */
    protected function listen(CustomTable $table): \ArrayObject
    {
        $db = getDBTableName($table);
        /** @var \ArrayObject<int, string> $sqls */
        $sqls = new \ArrayObject();
        DB::listen(function ($query) use ($sqls, $db) {
            if (str_contains($query->sql, $db)) {
                $sqls->append($query->sql);
            }
        });
        return $sqls;
    }

    /**
     * How many of the queries read a batch of rows by their ids ("id in (1, 2, ...)").
     *
     * @param \ArrayObject<int, string> $sqls
     */
    protected function batchQueries(\ArrayObject $sqls): int
    {
        $count = 0;
        foreach ($sqls as $sql) {
            if (preg_match('/id\W{0,2} in \(\d/', $sql) === 1) {
                $count++;
            }
        }
        return $count;
    }

    public function testTheFileIsTheSameAsBefore(): void
    {
        $table = $this->table();
        $this->addRows($table);

        $before = $this->csv($table, 0);
        $sqls = $this->listen($table);
        $after = $this->csv($table, static::BATCH);

        $this->assertSame($before, $after);

        // every row once, in the order of the id (a grid nobody sorted reads by id)
        $ids = $this->idsOf($after);
        $expected = $this->plainIds($table);
        $this->assertGreaterThan(static::BATCH * 3, count($expected), 'The rows are several batches.');
        $this->assertSame($expected, $ids);

        // one query for the ids, one for each batch of rows, and no OFFSET
        $batches = intval(ceil(count($expected) / static::BATCH));
        $this->assertSame($batches, $this->batchQueries($sqls));
        $this->assertLessThanOrEqual($batches + 3, $sqls->count());
        foreach ($sqls as $sql) {
            $this->assertStringNotContainsStringIgnoringCase('offset', $sql);
        }
    }

    public function testNewestFirstIsTheSameAsBefore(): void
    {
        $table = $this->table();
        $this->addRows($table);
        $db = getDBTableName($table);
        // the list nobody sorted: by id, newest first (ListOrder)
        $newest = function ($model) use ($db) {
            $model->orderBy($db . '.id', 'desc');
        };

        $before = $this->csv($table, 0, $newest);
        $after = $this->csv($table, static::BATCH, $newest);

        $this->assertSame($before, $after);
        $this->assertSame($this->plainIds($table, 'desc'), $this->idsOf($after));
    }

    public function testASortedListKeepsItsOrderAndEveryRowOnce(): void
    {
        $table = $this->table();
        $this->addRows($table);
        $db = getDBTableName($table);
        // a column with the same value in many rows: the rows with the same value come by id,
        // in the direction of the sort, as on the pages of the list
        $sorted = function ($model) {
            $model->orderBy('value->odd_even', 'desc');
        };

        $ids = $this->idsOf($this->csv($table, static::BATCH, $sorted));

        $expected = [];
        foreach (DB::table($db)->whereNull('deleted_at')->orderBy('value->odd_even', 'desc')->orderBy('id', 'desc')->pluck('id') as $id) {
            $expected[] = intval($id);
        }
        $this->assertSame($expected, $ids);
        $this->assertCount(count(array_unique($ids)), $ids, 'No row twice.');
        $plain = $this->plainIds($table);
        $sortedIds = $ids;
        sort($sortedIds);
        $this->assertSame($plain, $sortedIds, 'No row missing.');
    }

    public function testEveryBatchKeepsThePermissionOfTheUser(): void
    {
        $table = $this->table(TestDefine::TESTDATA_TABLE_NAME_EDIT);
        $all = count($this->plainIds($table));

        // a user who sees some of the rows of the table, not all
        $visible = [];
        foreach ([TestDefine::TESTDATA_USER_LOGINID_USER2, TestDefine::TESTDATA_USER_LOGINID_USER1, TestDefine::TESTDATA_USER_LOGINID_DEV_USERB, TestDefine::TESTDATA_USER_LOGINID_DEV1_USERC] as $loginId) {
            $this->be(LoginUser::findOrFail($loginId));
            System::clearRequestSession();
            $visible = [];
            foreach ($table->getValueModel()->query()->orderBy('id')->pluck('id') as $id) {
                $visible[] = intval($id);
            }
            if (count($visible) > 0 && count($visible) < $all) {
                break;
            }
        }
        $this->assertGreaterThan(0, count($visible), 'A user of the test data sees some rows.');
        $this->assertLessThan($all, count($visible), 'A user of the test data does not see every row.');

        // batches smaller than the rows the user sees
        $ids = $this->idsOf($this->csv($table, 3));

        $this->assertSame($visible, $ids);
    }

    public function testADeletedRowIsLeftOut(): void
    {
        $table = $this->table();
        $row = $table->getValueModel()->query()->orderBy('id')->firstOrFail();
        $id = intval($row->id);
        $row->delete();
        System::clearRequestSession();

        $before = $this->csv($table, 0);
        $after = $this->csv($table, static::BATCH);

        $this->assertSame($before, $after);
        $ids = $this->idsOf($after);
        $this->assertNotContains($id, $ids);
        $this->assertSame($this->plainIds($table), $ids);
    }

    public function testTheSelectedRowsAreTheSameAsBefore(): void
    {
        $table = $this->table();
        $all = $this->plainIds($table);
        // every third row, more than one batch of them
        $selected = [];
        foreach ($all as $index => $id) {
            if ($index % 3 === 0) {
                $selected[] = $id;
            }
        }
        $this->assertGreaterThan(static::BATCH, count($selected));
        // the selected rows of the list: the grid is given their ids (Exporter::withScope)
        $only = function ($model) use ($selected) {
            $model->whereIn('id', $selected);
        };

        $before = $this->csv($table, 0, $only);
        $after = $this->csv($table, static::BATCH, $only);

        $this->assertSame($before, $after);
        $this->assertSame($selected, $this->idsOf($after));
    }

    public function testTheRowsAreGivenAsTheyAreRead(): void
    {
        $table = $this->table();
        $total = count($this->plainIds($table));
        $this->assertGreaterThan(static::BATCH * 3, $total);
        config(['exment.export_batch_size' => static::BATCH]);

        $classname = getModelName($table);
        $grid = new Grid(new $classname());
        /** @var \ExmentAdminCore\Admin\Grid\Model $model */
        $model = $grid->model();
        $model->usePaginate(false);
        $provider = new DefaultTableProvider(['custom_table' => $table, 'grid' => $grid]);

        $sqls = $this->listen($table);
        $rows = 0;
        $batchesAtFirstRow = null;
        foreach ($provider->rows() as $row) {
            $rows++;
            // two header rows, then the first row of data
            if ($rows === 3) {
                $batchesAtFirstRow = $this->batchQueries($sqls);
            }
        }

        // the first row is given when the first batch is read, not after all of them
        $this->assertSame(1, $batchesAtFirstRow);
        $this->assertSame(intval(ceil($total / static::BATCH)), $this->batchQueries($sqls));
        $this->assertSame($total + 2, $rows);
        $this->assertSame($total, $provider->getCount());
    }

    public function testTheChildTablesAndTheSettingsAreTheSameAsBefore(): void
    {
        $options = ['add_setting' => true, 'add_relation' => true];
        foreach ([TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE, TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE_MANY_TO_MANY] as $name) {
            $table = $this->table($name);
            $this->assertGreaterThan(3, count($this->plainIds($table)));

            $before = $this->files($table, 0, $options);
            $after = $this->files($table, 3, $options);

            $this->assertGreaterThan(1, count($before), $name . ': the table, its child table and its settings.');
            $this->assertSame(array_keys($before), array_keys($after), $name);
            foreach ($before as $file => $bytes) {
                $this->assertSame($bytes, $after[$file], $name . ': ' . $file);
            }
        }
    }

    /**
     * Rows as a provider gives them: a header, then values the writer changes; the last column
     * is empty in every row of data (as "deleted_at").
     *
     * @return array<int, array<int, mixed>>
     */
    protected function sample(): array
    {
        $rows = [['id', 'name', 'note', 'last']];
        $values = [
            ['a,b', 'say "hi"'], ['日本語', "line1\nline2"], ['=1+1', '50%'], ['0012', '1.50'], ['12345678901234567.125', 1.5],
            [0, '0'], [true, false], ['', null], ["cr\r\nlf", ' 12 '], ['1e5', '-0'], [100, -7], ['3.0', 12345678901234567],
            ['last row', 'x'],
        ];
        foreach ($values as $index => $value) {
            $rows[] = [$index + 1, $value[0], $value[1], null];
        }
        return $rows;
    }

    /**
     * @param array<int, array<int, mixed>> $rows
     * @return \Generator<int, array<int, mixed>, mixed, void>
     */
    protected function oneAtATime(array $rows): \Generator
    {
        foreach ($rows as $row) {
            yield $row;
        }
    }

    /**
     * The bytes a format writes for the rows (an array, or rows given one at a time).
     *
     * @param iterable<int, array<int, mixed>> $outputs
     */
    protected function write(FormatBase $format, iterable $outputs): string
    {
        $format->filebasename('export_batch_format_test')->background();
        $format->datalist([['name' => 'sheet1', 'outputs' => $outputs]]);
        $files = $format->createFile();
        return strval(file_get_contents($files[0]['path']));
    }

    public function testTheCsvWrittenBatchByBatchIsTheSameFile(): void
    {
        $rows = $this->sample();
        foreach ([false, true] as $bom) {
            config(['exment.export_append_csv_bom' => $bom, 'exment.export_batch_size' => 1000]);
            $expected = $this->write(new PhpSpreadSheet\Csv(), $rows);
            $this->assertSame($bom, str_starts_with($expected, "\xEF\xBB\xBF"));

            // one batch
            $this->assertSame($expected, $this->write(new PhpSpreadSheet\Csv(), $this->oneAtATime($rows)));
            // batches of 4 rows, of 1 row
            foreach ([4, 1] as $size) {
                config(['exment.export_batch_size' => $size]);
                $this->assertSame($expected, $this->write(new PhpSpreadSheet\Csv(), $this->oneAtATime($rows)), 'batches of ' . $size);
            }
            // the previous way
            config(['exment.export_batch_size' => 0]);
            $this->assertSame($expected, $this->write(new PhpSpreadSheet\Csv(), $this->oneAtATime($rows)));

            // openspout (EXMENT_EXPORT_LIBRARY=SP_OUT)
            config(['exment.export_batch_size' => 4]);
            $this->assertSame($this->write(new SpOut\Csv(), $rows), $this->write(new SpOut\Csv(), $this->oneAtATime($rows)));
        }
    }

    public function testTheXlsxOfRowsGivenOneAtATimeHasTheSameCells(): void
    {
        $rows = $this->sample();
        config(['exment.export_batch_size' => 4]);
        $cells = function (iterable $outputs): array {
            $format = new PhpSpreadSheet\Xlsx();
            $format->filebasename('export_batch_format_test')->background();
            $format->datalist([['name' => 'sheet1', 'outputs' => $outputs]]);
            $files = $format->createFile();
            return IOFactory::load($files[0]['path'])->getActiveSheet()->toArray();
        };

        $this->assertSame($cells($rows), $cells($this->oneAtATime($rows)));
    }
}
