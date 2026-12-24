<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Console\StorageCleanCommand;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Exceptions\StorageConversionException;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Revisionable\Revision;
use Exceedone\Exment\Services\Encryption\DataKeys;
use Exceedone\Exment\Services\Encryption\EncryptedColumns;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\PublicValueResolver;
use Exceedone\Exment\Services\Storage\StorageCellRepair;
use Exceedone\Exment\Services\Storage\StorageTransitions;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Tests\Support\TablesOfEveryStorage;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * exment:storage-clean --repair --rows: the records whose JSON was written around Exment with SQL, looked at and repaired one
 * by one, on tables with and without the JSON copy.
 *
 * ISOLATED test database only; NOT transactional (creates tables, runs DDL).
 */
class StorageRowRepairTest extends FeatureTestBase
{
    use TablesOfEveryStorage;

    /** @var string|null repairWhileWritten(): the table that is written meanwhile */
    private ?string $writesTo = null;

    /** @var int how many times it was */
    private int $written = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTablesOfEveryStorage();
    }

    /** @return array<string, array{0: string}> */
    public static function typedKinds(): array
    {
        return ['copy' => ['copy'], 'only' => ['only']];
    }

    /** A table with the records 1 to $rows, each with the qty 10. */
    private function filled(string $kind, int $rows = 3): string
    {
        $name = $this->makeTable($kind, 'hyb_rrp_', [
            ['name', ColumnType::TEXT, ['required' => '1']], ['qty', ColumnType::INTEGER, ['number_max' => 100]],
        ])->table_name;
        for ($i = 1; $i <= $rows; $i++) {
            $this->fresh($name)->getValueModel()->setValue(['name' => "row $i", 'qty' => 10])->save();
        }
        return $name;
    }

    /** As a plugin does it: the JSON only. */
    private function writeAround(string $name, int $id, string $json): void
    {
        $db = getDBTableName($this->fresh($name));
        DB::statement("update `$db` set value = json_merge_patch(coalesce(value, '{}'), ?) where id = ?", [$json, $id]);
    }

    /** @return array<int, mixed> every record as it is stored, and the history of the table */
    private function stored(string $name): array
    {
        return [DB::table(getDBTableName($this->fresh($name)))->orderBy('id')->get()->map(fn ($row) => (array)$row)->all(), Revision::query()->where('revisionable_type', $name)->count()];
    }

    /**
     * @param array<string, mixed> $options
     * @return array{0: int, 1: string}
     */
    private function repair(string $name, string $rows, array $options = []): array
    {
        $this->fresh($name);
        $code = Artisan::call('exment:storage-clean', ['table' => $name, '--repair' => true, '--rows' => $rows] + $options);
        return [$code, Artisan::output()];
    }

    /** @return mixed */
    private function shown(string $name, int $id, string $column = 'qty')
    {
        return $this->fresh($name)->getValueModel()->find($id)->getValue($column);
    }

    /** @return array{0: mixed, 1: mixed} the qty of the last entry of the history, before and after */
    private function history(string $name, int $id): array
    {
        $last = Revision::query()->where('revisionable_type', $name)->where('revisionable_id', $id)->orderByDesc('id')->first();
        $qty = fn ($json) => json_decode(strval($json), true)['qty'] ?? null;
        return [$qty($last->old_value ?? null), $qty($last->new_value ?? null)];
    }

    /** @param array<string, mixed> $with */
    private function say(string $key, array $with = []): string
    {
        return strval(exmtrans("storage_conversion.$key", $with));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('typedKinds')]
    public function testTheRefusedSaveNamesTheCommandWhichOnlyLooks(string $kind): void
    {
        $name = $this->filled($kind);
        $state = TableStorage::fresh($this->fresh($name))->state();
        $this->writeAround($name, 1, '{"qty":8}');
        try {
            $this->fresh($name)->getValueModel()->find(1)->setValue(['name' => 'by a user'])->save();
            $this->fail('the save was not refused');
        } catch (StorageConversionException $e) {
            $with = ['table' => $name, 'id' => 1, 'columns' => 'qty'];
            $this->assertSame($this->say('message_row_changed_outside', $with) . ' ' . $this->say('message_row_changed_outside_repair', $with), $e->reason());
            $this->assertStringNotContainsString('exm__', $e->reason());
        }
        $before = $this->stored($name);
        foreach ([[], ['--dry-run' => true], ['--take' => 'typed', '--dry-run' => true], ['--take' => 'json', '--dry-run' => true]] as $options) {
            foreach (['1', 'all', '1,2'] as $rows) {
                [$code, $output] = $this->repair($name, $rows, $options);
                $this->assertSame(0, $code, $output);
                $this->assertStringContainsString($this->say('repair_cell', ['id' => 1, 'column' => 'qty', 'shown' => '"10"', 'json' => '8']), $output);
                $this->assertStringContainsString($this->say('repair_found', ['count' => 1]), $output);
                $this->assertStringContainsString($this->say('repair_look'), $output);
                $this->assertSame($before, $this->stored($name));
            }
        }
        $this->assertStringContainsString($this->say('repair_none'), $this->repair($name, '2')[1]);
        $this->assertSame([1, 1], [$this->repair($name, '99', ['--take' => 'typed'])[0], $this->repair($name, 'x', ['--take' => 'typed'])[0]]);
        $this->assertSame($before, $this->stored($name));
        $this->assertSame($state, TableStorage::fresh($this->fresh($name))->state());
    }

    /** Each side for its own record; the value that goes is in the history, the storage and the other record stay as they are. */
    #[\PHPUnit\Framework\Attributes\DataProvider('typedKinds')]
    public function testEachRecordTakesItsOwnSide(string $kind): void
    {
        $name = $this->filled($kind);
        $storage = TableStorage::fresh($this->fresh($name));
        foreach ([1, 2, 3] as $id) {
            $this->writeAround($name, $id, '{"qty":8}');
        }
        $third = $this->stored($name)[0][2];

        [$code, $output] = $this->repair($name, '1', ['--take' => 'typed']);
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString($this->say('repair_done', ['count' => 1, 'refused' => 0]), $output);
        $this->assertStringContainsString($this->say('repair_kept_history'), $output);
        $this->assertEquals([10, [8, 10]], [$this->shown($name, 1), $this->history($name, 1)]);

        [$code, $output] = $this->repair($name, '2', ['--take' => 'json']);
        $this->assertSame(0, $code, $output);
        $this->assertEquals([8, [10, 8]], [$this->shown($name, 2), $this->history($name, 2)]);
        $this->assertSame('row 2', $this->shown($name, 2, 'name'));

        $this->assertSame($third, $this->stored($name)[0][2], 'not named: not touched');
        $now = TableStorage::fresh($this->fresh($name));
        $this->assertSame([$storage->state(), $storage->generation()], [$now->state(), $now->generation()]);
        foreach ([1, 2] as $id) {
            $this->fresh($name)->getValueModel()->find($id)->setValue(['name' => 'by a user'])->save();
            $this->assertSame('by a user', $this->shown($name, $id, 'name'));
        }
        $this->assertSame(0, $this->repair($name, '3', ['--take' => 'typed'])[0]);
        $this->assertStringContainsString($this->say('repair_none'), $this->repair($name, 'all')[1]);
    }

    /** A value a save would refuse: nothing of the record changes, also not the value in the JSON. The others are repaired. */
    #[\PHPUnit\Framework\Attributes\DataProvider('typedKinds')]
    public function testAValueTheChecksRefuseChangesNothing(string $kind): void
    {
        $name = $this->filled($kind, 4);
        $this->writeAround($name, 1, '{"qty":800}');
        $this->writeAround($name, 2, '{"qty":"abc"}');
        $this->writeAround($name, 3, '{"name":""}');
        $before = $this->stored($name);
        foreach ([1 => 'qty', 2 => 'qty', 3 => 'name'] as $id => $column) {
            // the look says it already
            [$code, $output] = $this->repair($name, strval($id), ['--take' => 'json', '--dry-run' => true]);
            $this->assertSame(1, $code, $output);
            $this->assertStringContainsString(explode(':why', $this->say('repair_refused', ['id' => $id, 'columns' => $column]))[0], $output);
            [$code, $output] = $this->repair($name, strval($id), ['--take' => 'json']);
            $this->assertSame(1, $code, $output);
            $this->assertStringContainsString(explode(':why', $this->say('repair_refused', ['id' => $id, 'columns' => $column]))[0], $output);
            $this->assertStringContainsString($this->say('repair_done', ['count' => 0, 'refused' => 1]), $output);
            $this->assertSame($before, $this->stored($name), "record $id");
        }
        $this->writeAround($name, 4, '{"qty":9}');
        [$code, $output] = $this->repair($name, 'all', ['--take' => 'json', '--yes' => true]);
        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString($this->say('repair_done', ['count' => 1, 'refused' => 3]), $output);
        $this->assertEquals([10, 10, 10, 9], array_map(fn (int $id) => $this->shown($name, $id), [1, 2, 3, 4]));
        // without an answer all of them are not repaired
        $this->assertSame(1, $this->repair($name, 'all', ['--take' => 'typed', '--no-interaction' => true])[0]);
        $this->assertSame(0, $this->repair($name, 'all', ['--take' => 'typed', '--yes' => true])[0]);
        $this->assertStringContainsString($this->say('repair_none'), $this->repair($name, 'all')[1]);
    }

    /** A value that is in the JSON only is not erased by the typed side, unless it is asked for by its name. */
    #[\PHPUnit\Framework\Attributes\DataProvider('typedKinds')]
    public function testAValueTheScreenDoesNotShowIsNotErased(string $kind): void
    {
        $name = $this->filled($kind, 1);
        $this->fresh($name)->getValueModel()->find(1)->setValue(['qty' => null])->save();
        $this->writeAround($name, 1, '{"qty":8}');
        $before = $this->stored($name);
        [$code, $output] = $this->repair($name, '1', ['--take' => 'typed']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString($this->say('repair_would_empty', ['columns' => 'qty 1', 'ids' => 1]), $output);
        $this->assertSame($before, $this->stored($name));
        $this->assertSame(0, $this->repair($name, '1', ['--take' => 'typed', '--empty-json-values' => true])[0]);
        $this->assertEquals([null, [8, null]], [$this->shown($name, 1), $this->history($name, 1)]);
    }

    /**
     * value_original keeps a null that is not written any more, and the JSON has a value the checks refuse: json is refused and
     * names the way with typed; that one repairs it (a null and no key are the same on the screen).
     */
    public function testANullThatIsNotWrittenAnyMoreIsNoOtherValue(): void
    {
        $name = $this->filled('copy', 1);
        DB::table(getDBTableName($this->fresh($name)))->where('id', 1)->update(['value_original' => '{"qty":null}']);
        $this->writeAround($name, 1, '{"qty":999}');
        $before = $this->stored($name);
        foreach ([['--dry-run' => true], []] as $options) {
            [$code, $output] = $this->repair($name, '1', ['--take' => 'json'] + $options);
            $this->assertSame(1, $code, $output);
            $this->assertStringContainsString($this->say('repair_use_typed', ['id' => 1, 'empty' => ' --empty-json-values']) . ' ' . $this->say('repair_use_typed_empties', ['columns' => 'qty']), $output);
            $this->assertSame($before, $this->stored($name));
        }
        foreach ([['--dry-run' => true], []] as $options) {
            [$code, $output] = $this->repair($name, '1', ['--take' => 'typed', '--empty-json-values' => true] + $options);
            $this->assertSame(0, $code, $output);
        }
        $this->assertNull($this->shown($name, 1));
        $this->assertSame(0, $this->repair($name, '1')[0]);
        $this->fresh($name)->getValueModel()->find(1)->setValue(['qty' => 20])->save();
        $this->assertEquals(20, $this->shown($name, 1));
    }

    /** One column is refused, another one is empty on the screen and has a value in the JSON: the advice that erases it names it. */
    #[\PHPUnit\Framework\Attributes\DataProvider('typedKinds')]
    public function testTheAdviceNamesTheValuesItWouldTakeAway(string $kind): void
    {
        $name = $this->makeTable($kind, 'hyb_rrj_', [['a', ColumnType::INTEGER, ['number_max' => 100]], ['b', ColumnType::TEXT, []], ['c', ColumnType::TEXT, []]])->table_name;
        foreach ([1, 2] as $id) {
            $this->fresh($name)->getValueModel()->setValue(['a' => 10, 'c' => 'c'])->save();
        }
        $this->writeAround($name, 1, '{"a":999,"b":"wanted","c":"d"}');
        $this->writeAround($name, 2, '{"a":999,"c":"d"}');
        $lost = $this->say('repair_use_typed_empties', ['columns' => 'b']);
        foreach ([['--dry-run' => true], []] as $options) {
            [$code, $output] = $this->repair($name, '1', ['--take' => 'json'] + $options);
            $this->assertSame(1, $code, $output);
            $this->assertStringContainsString($this->say('repair_use_typed', ['id' => 1, 'empty' => ' --empty-json-values']) . ' ' . $lost, $output);
            $output = $this->repair($name, '2', ['--take' => 'json'] + $options)[1];
            $this->assertStringContainsString($this->say('repair_use_typed', ['id' => 2, 'empty' => '']), $output);
            $this->assertStringNotContainsString('--empty-json-values', $output);
        }
    }

    /** Many records with a value only in the JSON: the command that is recommended names as many as fit, and says so. */
    #[\PHPUnit\Framework\Attributes\DataProvider('typedKinds')]
    public function testTheIdsOfTheAdviceFitIntoACommand(string $kind): void
    {
        $this->assertSame(range(1, 500), StorageCleanCommand::idsForACommand(range(1, 501)));
        $long = StorageCleanCommand::idsForACommand(range(PHP_INT_MAX - 499, PHP_INT_MAX));
        $this->assertSame([350, 6999], [count($long), strlen(implode(',', $long))]);

        $name = $this->filled($kind, 1);
        $this->fresh($name)->getValueModel()->find(1)->setValue(['qty' => null])->save();
        $db = getDBTableName($this->fresh($name));
        $row = array_diff_key((array)DB::table($db)->where('id', 1)->first(), ['id' => 1]);
        DB::table($db)->insert(array_map(fn (int $n) => array_merge($row, ['suuid' => sprintf('zz%018d', $n)]), range(2, 501)));
        DB::statement("update `$db` set value = json_merge_patch(coalesce(value, '{}'), ?)", ['{"qty":8}']);
        [$code, $output] = $this->repair($name, 'all', ['--take' => 'typed', '--yes' => true]);
        $this->assertSame(1, $code);
        $all = DB::table($db)->orderBy('id')->pluck('id')->all();
        $this->assertCount(501, $all);
        $this->assertStringContainsString($this->say('repair_would_empty', ['columns' => 'qty 501', 'ids' => implode(',', array_slice($all, 0, 500))]), $output);
        $this->assertStringContainsString($this->say('repair_more_ids', ['count' => 500, 'total' => 501]), $output);
        // those named, and then the rest
        $this->assertSame(0, $this->repair($name, implode(',', array_slice($all, 0, 500)), ['--take' => 'typed', '--empty-json-values' => true])[0]);
        $output = $this->repair($name, 'all', ['--take' => 'typed', '--yes' => true])[1];
        $this->assertStringContainsString($this->say('repair_would_empty', ['columns' => 'qty 1', 'ids' => $all[500]]), $output);
        $this->assertStringNotContainsString($this->say('repair_more_ids', ['count' => 1, 'total' => 1]), $output);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function kindsAndValuesWritten(): array
    {
        return ['copy, another value' => ['copy', '99'], 'copy, emptied' => ['copy', 'null'], 'only, another value' => ['only', '99'], 'only, emptied' => ['only', 'null']];
    }

    /**
     * repair() while something of the database writes $value into the typed column of the record, as a trigger would: a second
     * UPDATE in the same transaction, right after the one that writes the repaired record. (Not a trigger itself: with the
     * binary log MySQL asks a right for it that the user of a site, and of the CI, does not have.)
     *
     * @return array{0: int, 1: string}
     */
    private function repairWhileWritten(string $name, string $column, string $value): array
    {
        $table = $this->fresh($name);
        $db = getDBTableName($table);
        $pcol = PublicValueResolver::typedColumns($table)[$column]['pcol'];
        // with the copy the typed columns are written after the JSON
        $last = TableStorage::fresh($table)->state() === StorageState::PHYSICAL_READ ? PhysicalNaming::VALUE_ORIGINAL : 'value';
        $level = DB::transactionLevel();
        $this->written = 0;
        $this->writesTo = $db;
        DB::listen(function ($query) use ($db, $pcol, $value, $last, $level) {
            if ($this->writesTo !== $db || $this->written > 0 || preg_match('/^update `' . preg_quote($db, '/') . '` set .*`' . $last . '` = /i', $query->sql) !== 1) {
                return;
            }
            $this->written++;
            $this->assertGreaterThan($level, DB::transactionLevel(), 'inside of the transaction of the repair');
            // of the PDO itself: no listener hears it
            $this->assertSame(1, DB::connection()->getPdo()->exec("update `$db` set `$pcol` = $value where id = 1"));
        });
        try {
            $result = $this->repair($name, '1', ['--take' => 'typed']);
        } finally {
            $this->writesTo = null; // the listener stays with the connection: it does nothing any more
        }
        $this->assertSame(1, $this->written, 'the record was written meanwhile');
        return $result;
    }

    /** --take=typed looks once more at what the record shows: something of the database changes it meanwhile. Put back and said. */
    #[\PHPUnit\Framework\Attributes\DataProvider('kindsAndValuesWritten')]
    public function testTypedIsPutBackWhenTheShownValueWouldChange(string $kind, string $value): void
    {
        $name = $this->filled($kind, 1);
        $this->writeAround($name, 1, '{"qty":8}');
        $before = $this->stored($name);
        [$code, $output] = $this->repairWhileWritten($name, 'qty', $value);
        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString($this->say('repair_done', ['count' => 0, 'refused' => 1]), $output);
        $this->assertStringContainsString($this->say('repair_shown_changes', ['id' => 1, 'columns' => 'qty']) . ' ' . $this->say('repair_use_json', ['id' => 1]), $output);
        $this->assertSame($before, $this->stored($name));
        $this->assertEquals(10, $this->shown($name, 1));
        $this->assertSame(0, $this->repair($name, '1', ['--take' => 'typed'])[0]);
    }

    /** Neither side can repair the record: it is said once, and the other side is not named. */
    #[\PHPUnit\Framework\Attributes\DataProvider('typedKinds')]
    public function testWhenNeitherSideCanRepairItSaysSo(string $kind): void
    {
        foreach (['{"qty":999}', '{"twice":99}', '{"num":8}'] as $json) {
            $name = $this->makeTable($kind, 'hyb_rri_', [
                ['qty', ColumnType::INTEGER, ['number_max' => 100]], ['num', ColumnType::INTEGER, []], ['twice', ColumnType::INTEGER, ['calc_formula' => '${value:qty} * 2']],
                ['half', ColumnType::INTEGER, ['calc_formula' => 'floor(${value:num} / 2)']],
            ])->table_name;
            $this->fresh($name)->getValueModel()->setValue(['qty' => 10, 'num' => 4, 'twice' => 20, 'half' => 2])->save();
            $this->writeAround($name, 1, $json);
            $before = $this->stored($name);
            [$code, $output] = $this->repairWhileWritten($name, 'qty', '55');
            $this->assertSame(1, $code, $output);
            $this->assertStringContainsString($this->say('repair_shown_changes', ['id' => 1, 'columns' => 'qty']) . ' ' . $this->say('repair_neither', ['id' => 1]), $output);
            $this->assertStringNotContainsString('--take=json', $output);
            $this->assertSame($before, $this->stored($name));
        }
    }

    /** A text that recommends a side names the record: used over all of the table it would take that side for every record. */
    public function testEveryAdviceNamesTheRecord(): void
    {
        foreach (['ja', 'en', 'de', 'es', 'ko', 'vi', 'zh_CN'] as $locale) {
            $all = \Illuminate\Support\Arr::get(require dirname(__DIR__, 2) . "/resources/lang/$locale/exment.php", 'storage_conversion');
            foreach (['repair_use_typed' => '--rows=:id --take=typed:empty', 'repair_use_json' => '--rows=:id --take=json', 'repair_would_empty' => '--rows=:ids --take=json'] as $key => $words) {
                $this->assertStringContainsString($words, $all[$key], "$locale $key");
            }
            $this->assertStringContainsString('--rows=:ids --take=typed --empty-json-values', $all['repair_would_empty'], $locale);
            $this->assertStringContainsString(':id', $all['repair_neither'], $locale);
            $this->assertStringContainsString(':columns', $all['repair_use_typed_empties'], $locale);
            foreach (['repair_neither', 'repair_not_taken', 'repair_calc_left', 'repair_refused'] as $key) {
                $this->assertStringNotContainsString('--take', $all[$key], "$locale $key");
            }
            $this->assertStringNotContainsString('--take=json', $all['repair_shown_changes'], $locale);
        }
    }

    /** A table without a history: the values that go are in a file. */
    #[\PHPUnit\Framework\Attributes\DataProvider('typedKinds')]
    public function testWithoutAHistoryTheValueIsKeptInAFile(string $kind): void
    {
        $name = $this->filled($kind);
        $this->fresh($name)->setOption('revision_flg', '0')->save();
        $this->writeAround($name, 1, '{"qty":8}');
        $this->writeAround($name, 2, '{"qty":7}');
        $files = fn () => glob(storage_path("logs/storage-clean_{$name}_*_repaired.csv")) ?: [];
        try {
            [$code, $output] = $this->repair($name, '1,2', ['--take' => 'typed']);
            $this->assertSame(0, $code, $output);
            $this->assertCount(1, $files());
            $this->assertSame(0600, fileperms($files()[0]) & 0777, 'for who runs the command only');
            $this->assertStringContainsString($this->say('repair_kept_file', ['path' => $files()[0]]), $output);
            $this->assertSame("id,column,shown,json,taken\n1,qty,\"\"\"10\"\"\",8,typed\n2,qty,\"\"\"10\"\"\",7,typed\n", File::get($files()[0]));
        } finally {
            File::delete($files());
        }
    }

    /** An encrypted column: its values are not printed, and what is kept stays encrypted. */
    #[\PHPUnit\Framework\Attributes\DataProvider('typedKinds')]
    public function testAnEncryptedColumn(string $kind): void
    {
        config(['exment.data_encryption_keys' => 'k1:' . base64_encode(str_repeat('a', 32))]);
        DataKeys::reset();
        try {
            $name = $this->makeTable($kind, 'hyb_rre_', [['name', ColumnType::TEXT, []], ['secret', ColumnType::TEXT, ['encrypted' => '1']]])->table_name;
            foreach ([1, 2] as $id) {
                $this->fresh($name)->getValueModel()->setValue(['name' => 'a', 'secret' => 'first word'])->save();
                $this->writeAround($name, $id, '{"secret":"second word"}');
            }
            [$code, $typed] = $this->repair($name, '1', ['--take' => 'typed']);
            $this->assertSame(0, $code, $typed);
            [$code, $json] = $this->repair($name, '2', ['--take' => 'json']);
            $this->assertSame(0, $code, $json);
            $this->assertSame(['first word', 'second word'], [$this->shown($name, 1, 'secret'), $this->shown($name, 2, 'secret')]);
            $kept = json_encode([DB::table(getDBTableName($this->fresh($name)))->get(), DB::table('revisions')->where('revisionable_type', $name)->get(['old_value', 'new_value'])]);
            foreach (['first word', 'second word'] as $word) {
                $this->assertStringNotContainsString($word, $typed . $json . $kept);
            }
            $old = json_decode(strval(Revision::query()->where('revisionable_type', $name)->where('revisionable_id', 1)->orderByDesc('id')->first()?->old_value), true);
            $this->assertSame('second word', EncryptedColumns::decryptNamed($old, ['secret'])['secret']);
            // without a history: in the file as the history writes it
            $this->fresh($name)->setOption('revision_flg', '0')->save();
            foreach (['typed' => '"third word"', 'json' => '"third word"', 'typed ' => '12345678'] as $take => $value) {
                $this->writeAround($name, 1, '{"secret":' . $value . '}');
                [$code, $output] = $this->repair($name, '1', ['--take' => trim($take)]);
                $this->assertSame(0, $code, $output);
                $files = glob(storage_path("logs/storage-clean_{$name}_*_repaired.csv")) ?: [];
                $this->assertCount(1, $files);
                $lines = strval(File::get($files[0]));
                File::delete($files);
                $this->assertSame(2, substr_count($lines, "\n"), $lines);
                foreach (['first word', 'second word', 'third word', '12345678'] as $word) {
                    $this->assertStringNotContainsString($word, $lines . $output, $take);
                }
                $line = str_getcsv(explode("\n", $lines)[1], ',', '"', '');
                $this->assertSame(trim($value, '"'), EncryptedColumns::decryptNamed(['secret' => json_decode($line[3], true)], ['secret'])['secret'], $take);
            }
        } finally {
            config(['exment.data_encryption_keys' => '']);
            DataKeys::reset();
        }
    }

    /** An error in one record (of a plugin, of the database) or a save that is refused quietly: the others are repaired, and it is recorded. */
    #[\PHPUnit\Framework\Attributes\DataProvider('typedKinds')]
    public function testAnErrorInOneRecordDoesNotStopTheOthers(string $kind): void
    {
        $name = $this->filled($kind, 4);
        foreach ([1, 2, 3, 4] as $id) {
            $this->writeAround($name, $id, '{"qty":8}');
        }
        $before = $this->stored($name)[0];
        \Illuminate\Support\Facades\Event::listen('eloquent.updating: *', function ($event, array $data) use ($name) {
            if ($data[0] instanceof \Exceedone\Exment\Model\CustomValue && $data[0]->custom_table->table_name === $name) {
                return match (intval($data[0]->id)) {
                    2 => throw new \RuntimeException('of a plugin, with a value'),
                    3 => false,
                    default => null,
                };
            }
            return null;
        });
        [$code, $output] = $this->repair($name, '1,2,3,4', ['--take' => 'json']);
        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString($this->say('repair_failed', ['id' => 2, 'error' => 'RuntimeException']), $output);
        $this->assertStringNotContainsString('of a plugin, with a value', $output);
        $this->assertStringContainsString($this->say('repair_done', ['count' => 2, 'refused' => 2]), $output);
        $after = $this->stored($name)[0];
        $this->assertSame([$before[1], $before[2]], [$after[1], $after[2]], 'as they were, also their JSON');
        $this->assertEquals([8, 10, 10, 8], array_map(fn (int $id) => $this->shown($name, $id), [1, 2, 3, 4]));
        $audit = json_decode(strval(DB::table('custom_table_storage_transitions')->where('custom_table_id', $this->fresh($name)->id)->orderByDesc('id')->value('attestation')), true);
        $this->assertSame(['cells_repaired', 2, [1, 4]], [$audit['operation'] ?? null, $audit['rows'] ?? null, $audit['row_ids'] ?? null]);
    }

    /** A calculated column is worked out by the save: the value of the JSON is refused in words, the one shown can be kept. */
    #[\PHPUnit\Framework\Attributes\DataProvider('typedKinds')]
    public function testACalculatedColumn(string $kind): void
    {
        $name = $this->makeTable($kind, 'hyb_rrc_', [['num', ColumnType::INTEGER, []], ['twice', ColumnType::INTEGER, ['calc_formula' => '${value:num} * 2']]])->table_name;
        $this->fresh($name)->getValueModel()->setValue(['num' => 5, 'twice' => 10])->save();
        $this->assertEquals(10, $this->shown($name, 1, 'twice'));
        $this->writeAround($name, 1, '{"twice":99}');
        $before = $this->stored($name);
        foreach ([['--dry-run' => true], []] as $options) {
            [$code, $output] = $this->repair($name, '1', ['--take' => 'json'] + $options);
            $this->assertSame(1, $code, $output);
            $this->assertStringContainsString($this->say('repair_not_taken', ['id' => 1, 'columns' => 'twice']) . ' ' . $this->say('repair_use_typed', ['id' => 1, 'empty' => '']), $output);
            $this->assertSame($before, $this->stored($name));
        }
        $this->assertSame(0, $this->repair($name, '1', ['--take' => 'typed'])[0]);
        $this->assertEquals(10, $this->shown($name, 1, 'twice'));
        // the column it is made of: taken, and the calculated one follows
        $this->writeAround($name, 1, '{"num":7}');
        $this->assertSame(0, $this->repair($name, '1', ['--take' => 'json'])[0]);
        $this->assertEquals([7, 14], [$this->shown($name, 1, 'num'), $this->shown($name, 1, 'twice')]);
    }

    /** The calculated column was corrected by hand, or its formula was changed later: it changes with the value taken, and the old value is said and kept. */
    #[\PHPUnit\Framework\Attributes\DataProvider('typedKinds')]
    public function testACalculatedColumnThatChangesIsShownAndKept(string $kind): void
    {
        foreach (['1', '0'] as $history) {
            $name = $this->makeTable($kind, 'hyb_rrh_', [
                ['num', ColumnType::INTEGER, []], ['twice', ColumnType::INTEGER, ['calc_formula' => '${value:num} * 2']], ['free', ColumnType::INTEGER, ['calc_formula' => '3 * 2']],
            ])->table_name;
            $this->fresh($name)->setOption('revision_flg', $history)->save();
            foreach ([1, 2] as $id) {
                $this->fresh($name)->getValueModel()->setValue(['num' => 5, 'twice' => 11, 'free' => 1])->save();
            }
            $this->writeAround($name, 1, '{"num":7}');
            $this->writeAround($name, 2, '{"num":7,"twice":14}');
            $line = $this->say('repair_calculated', ['id' => 1, 'column' => 'twice', 'shown' => StorageCellRepair::shown('11', false), 'new' => StorageCellRepair::shown(14, false)]);
            $before = $this->stored($name);
            [$code, $output] = $this->repair($name, '1,2', ['--take' => 'json', '--dry-run' => true]);
            $this->assertSame(0, $code, $output);
            $this->assertStringContainsString($line, $output);
            $this->assertStringContainsString($this->say('repair_look_limit'), $output);
            $this->assertSame($before, $this->stored($name));

            $files = fn () => glob(storage_path("logs/storage-clean_{$name}_*_repaired.csv")) ?: [];
            try {
                // the second one: both values were written right
                [$code, $output] = $this->repair($name, '1,2', ['--take' => 'json']);
                $this->assertSame(0, $code, $output);
                $this->assertStringContainsString($line, $output);
                $this->assertStringContainsString($this->say('repair_totals'), $output);
                foreach ([1, 2] as $id) {
                    $this->assertEquals([7, 14, 1], array_map(fn (string $column) => $this->shown($name, $id, $column), ['num', 'twice', 'free']));
                }
                if ($history === '0') {
                    $this->assertCount(1, $files());
                    $this->assertSame("id,column,shown,json,taken\n1,num,\"\"\"5\"\"\",7,json\n1,twice,\"\"\"11\"\"\",14,calculated\n2,num,\"\"\"5\"\"\",7,json\n2,twice,\"\"\"11\"\"\",14,json\n", File::get($files()[0]));
                } else {
                    $this->assertSame([], $files());
                    foreach ([1, 2] as $id) {
                        $last = Revision::query()->where('revisionable_type', $name)->where('revisionable_id', $id)->orderByDesc('id')->first();
                        $this->assertEquals([11, 14], array_map(fn ($json) => json_decode(strval($json), true)['twice'] ?? null, [$last->old_value ?? null, $last->new_value ?? null]));
                    }
                }
            } finally {
                File::delete($files());
            }
            $audit = json_decode(strval(DB::table('custom_table_storage_transitions')->where('custom_table_id', $this->fresh($name)->id)->orderByDesc('id')->value('attestation')), true);
            $this->assertEqualsCanonicalizing(['num', 'twice'], $audit['columns'] ?? null);
        }
    }

    /** A formula reads a calculated column that was empty: it is worked out in the second round. */
    #[\PHPUnit\Framework\Attributes\DataProvider('typedKinds')]
    public function testACalculatedColumnThatReadsAnEmptyOne(string $kind): void
    {
        $name = $this->makeTable($kind, 'hyb_rrg_', [
            ['num', ColumnType::INTEGER, []], ['more', ColumnType::INTEGER, ['calc_formula' => '${value:twice} + ${value:num}']],
            ['twice', ColumnType::INTEGER, ['calc_formula' => '${value:num} * 2']],
        ])->table_name;
        $this->fresh($name)->getValueModel()->setValue(['num' => 5, 'more' => 3])->save();
        $this->writeAround($name, 1, '{"num":7}');
        foreach ([['--dry-run' => true], []] as $options) {
            [$code, $output] = $this->repair($name, '1', ['--take' => 'json'] + $options);
            $this->assertSame(0, $code, $output);
        }
        $this->assertEquals([7, 14, 21], array_map(fn (string $column) => $this->shown($name, 1, $column), ['num', 'twice', 'more']));
    }

    /** A formula only the screen reads (a function), and one that reads an empty value: the value is not taken, and it is said. */
    #[\PHPUnit\Framework\Attributes\DataProvider('typedKinds')]
    public function testACalculatedColumnThatCannotBeWorkedOut(string $kind): void
    {
        $name = $this->makeTable($kind, 'hyb_rrd_', [
            ['num', ColumnType::INTEGER, []], ['other', ColumnType::INTEGER, []],
            ['half', ColumnType::INTEGER, ['calc_formula' => 'floor(${value:num} / 2)']],
            ['twice', ColumnType::INTEGER, ['calc_formula' => '${value:other} * 2']],
            ['more', ColumnType::INTEGER, ['calc_formula' => '${value:twice} + 1']],
        ])->table_name;
        $this->fresh($name)->getValueModel()->setValue(['num' => 4, 'other' => 5, 'half' => 2, 'twice' => 10, 'more' => 11])->save();
        foreach (['{"num":8}' => 'half', '{"other":""}' => 'twice'] as $json => $column) {
            $this->writeAround($name, 1, $json);
            $before = $this->stored($name);
            foreach ([['--dry-run' => true], []] as $options) {
                [$code, $output] = $this->repair($name, '1', ['--take' => 'json'] + $options);
                $this->assertSame(1, $code, $output);
                $this->assertStringContainsString($this->say('repair_calc_left', ['id' => 1, 'columns' => $column]) . ' ' . $this->say('repair_use_typed', ['id' => 1, 'empty' => '']), $output);
                $this->assertSame($before, $this->stored($name));
            }
            $this->assertSame(0, $this->repair($name, '1', ['--take' => 'typed'])[0]);
        }
        // one that reads the result of another one follows too, and the others stay
        $this->writeAround($name, 1, '{"other":7}');
        $this->assertSame(0, $this->repair($name, '1', ['--take' => 'json', '--dry-run' => true])[0]);
        $this->assertSame(0, $this->repair($name, '1', ['--take' => 'json'])[0]);
        $this->assertEquals([4, 7, 2, 14, 15], array_map(fn (string $column) => $this->shown($name, 1, $column), ['num', 'other', 'half', 'twice', 'more']));
    }

    /** Written around while the JSON copy is written back: the repair, and then the way back goes on. */
    public function testWhileTheCopyIsWrittenBack(): void
    {
        $name = $this->filled('only');
        app(StorageTransitions::class)->startRehydrate($this->fresh($name), null);
        foreach ([1, 2] as $id) {
            $this->writeAround($name, $id, '{"qty":8}');
        }
        $back = fn () => Artisan::call('exment:storage-clean', ['table' => $name, '--rehydrate' => true, '--yes' => true]);
        $this->fresh($name);
        $this->assertSame(1, $back());
        $this->assertSame([0, 0], [$this->repair($name, '1', ['--take' => 'typed'])[0], $this->repair($name, '2', ['--take' => 'json'])[0]]);
        $this->assertSame(StorageState::REHYDRATING, TableStorage::fresh($this->fresh($name))->state());
        $this->assertSame(0, $back(), Artisan::output());
        $this->assertSame(StorageState::PHYSICAL_READ, TableStorage::fresh($this->fresh($name))->state());
        $this->assertEquals([10, 8, 10], array_map(fn (int $id) => $this->shown($name, $id), [1, 2, 3]));
    }

    /** Without --rows the whole table loses its copy: said before, with the way that repairs only some records. */
    public function testWithoutRowsTheWholeTableIsNamedFirst(): void
    {
        $name = $this->filled('copy');
        $this->writeAround($name, 1, '{"qty":8}');
        $before = $this->stored($name);
        $this->fresh($name);
        $this->assertSame(0, Artisan::call('exment:storage-clean', ['table' => $name, '--repair' => true, '--take' => 'typed', '--dry-run' => true]));
        $this->assertSame($before, $this->stored($name));
        Artisan::call('exment:storage-clean', ['table' => $name, '--repair' => true, '--take' => 'typed', '--yes' => true]);
        $output = Artisan::output();
        $this->assertStringContainsString($this->say('repair_whole_table'), $output);
        $this->assertLessThan(strpos($output, 'state: cleaning'), strpos($output, $this->say('repair_whole_table')));
    }
}
