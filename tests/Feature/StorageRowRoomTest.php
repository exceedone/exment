<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\FilterOption;
use Exceedone\Exment\Enums\StorageMode;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\SchemaColumns;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\PhysicalSchemaManager;
use Exceedone\Exment\Services\Storage\StorageDefaults;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Services\TemplateImportExport\TemplateImporter;
use Exceedone\Exment\Services\ViewFilter\ViewFilterBase;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;

/**
 * The row of a table with typed columns only (65,535 bytes on MySQL / MariaDB): a choice, a file ... without the search
 * index is a mediumtext (12 bytes), and there is no index column that is NULL in every row. Tables with many columns fit,
 * and such columns answer as on a JSON table.
 * ISOLATED test database only; NOT transactional (creates tables, runs DDL).
 */
class StorageRowRoomTest extends FeatureTestBase
{
    use IsolatedStorageFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolatedStorageSetUp();
        if (!StorageDefaults::driverSupported()) {
            $this->markTestSkipped('MySQL / MariaDB only');
        }
        config(['queue.default' => 'sync', 'exment.storage_new_table_mode' => 'column', 'exment.storage_physical_only' => true]);
    }

    private function fresh(string $name): CustomTable
    {
        System::clearCache();
        System::clearRequestSession();
        $table = CustomTable::getEloquent($name);
        $this->assertInstanceOf(CustomTable::class, $table);
        return $table;
    }

    private function column(string $name, CustomTable $table): CustomColumn
    {
        $column = CustomColumn::getEloquent($name, $table);
        $this->assertInstanceOf(CustomColumn::class, $column);
        return $column;
    }

    /**
     * @param array<int, array{0: string, 1: string, 2?: array<string, mixed>}> $columns
     * @param string|null $made the mode it is made in, when not the one asked for
     */
    private function import(string $mode, array $columns, ?string $made = null): CustomTable
    {
        $name = 'hyb_room_' . substr(md5(uniqid('', true)), 0, 6);
        (new TemplateImporter())->setStorageMode($mode)->import(['custom_tables' => [[
            'table_name' => $name, 'table_view_name' => $name, 'description' => '', 'options' => ['search_enabled' => 1, 'all_user_editable_flg' => '1'],
            'custom_columns' => array_map(fn ($c) => ['column_name' => $c[0], 'column_view_name' => $c[0], 'column_type' => $c[1], 'options' => $c[2] ?? []], $columns),
        ]]]);
        $table = $this->fresh($name);
        $this->assertSame($made ?? $mode, TableStorage::fresh($table)->mode());
        return $table;
    }

    private const CHOICES = ['select_item' => "未着手\n作業中\n完了\nDone\ndone"];

    /** 3 texts, 5 choices and 5 numbers with the search index, 87 columns without it: did not fit (3 files were too many) */
    public function testATableOfAHundredColumnsFitsAndMoreCanBeAdded(): void
    {
        $columns = [];
        /** @var array<int, array{0: string, 1: int, 2: int}> $kinds */
        $kinds = [[ColumnType::TEXT, 3, 1], [ColumnType::SELECT, 5, 1], [ColumnType::INTEGER, 5, 1], [ColumnType::SELECT, 20, 0], [ColumnType::FILE, 3, 0], [ColumnType::TEXT, 22, 0],
            [ColumnType::INTEGER, 15, 0], [ColumnType::DATE, 12, 0], [ColumnType::DECIMAL, 10, 0], [ColumnType::YESNO, 5, 0]];
        foreach ($kinds as [$type, $count, $search]) {
            for ($i = 1; $i <= $count; $i++) {
                $columns[] = [$type . $search . '_' . $i, $type, ($search ? ['index_enabled' => '1'] : []) + ([ColumnType::SELECT => self::CHOICES][$type] ?? [])];
            }
        }
        $table = $this->import(StorageMode::PHYSICAL, $columns);
        $db = getDBTableName($table);
        $this->assertSame(StorageState::CLEANED, TableStorage::fresh($table)->state());
        // the only index columns: the ones the texts are sorted by
        $virtual = array_values(array_filter(SchemaColumns::listing($db), fn ($c) => strpos($c, PhysicalNaming::VIRTUAL_PREFIX) === 0));
        $this->assertCount(3, $virtual);
        $this->assertSameSize($virtual, SchemaColumns::generatedFromTyped($db));
        // 40 more choices, one after the other
        for ($i = 1; $i <= 40; $i++) {
            CustomColumn::create(['custom_table_id' => $table->id, 'column_name' => "more$i", 'column_view_name' => "more$i", 'column_type' => ColumnType::SELECT, 'options' => self::CHOICES]);
        }
        $table = $this->fresh($table->table_name);
        $model = $table->getValueModel();
        $model->setValue(['select1_1' => '完了', 'more40' => '作業中', 'text0_22' => 'x', 'integer0_15' => '7'])->save();
        $found = $this->fresh($table->table_name)->getValueModel()->query()->where('id', $model->id)->first();
        $this->assertInstanceOf(\Exceedone\Exment\Model\CustomValue::class, $found);
        $this->assertSame(['完了', '作業中', 'x'], [$found->getValue('select1_1'), $found->getValue('more40'), $found->getValue('text0_22')]);
    }

    /**
     * 38 columns of every type, 20 with the search index, the last ones of several values (their index columns are made
     * from the JSON): 7.3 makes such a table, and so does a table with typed columns only.
     */
    public function testColumnsOfSeveralValuesAreAddedLast(): void
    {
        $several = ['multiple_enabled' => '1', 'index_enabled' => '1'];
        $user = ['select_target_table' => $this->fresh('user')->id];
        $boolean = ['true_value' => '1', 'true_label' => 'yes', 'false_value' => '0', 'false_label' => 'no'];
        $kinds = [];
        foreach ([ColumnType::TEXT => [], ColumnType::EMAIL => [], ColumnType::SELECT => self::CHOICES, ColumnType::SELECT_VALTEXT => ['select_item_valtext' => "1,a\n2,b"], ColumnType::BOOLEAN => $boolean,
            ColumnType::AUTO_NUMBER => ['auto_number_type' => 'random25'], ColumnType::FILE => [], ColumnType::IMAGE => [], ColumnType::URL => [], ColumnType::INTEGER => [], ColumnType::DATE => [],
            ColumnType::USER => [], ColumnType::ORGANIZATION => [], ColumnType::SELECT_TABLE => $user] as $type => $options) {
            $kinds[] = [$type, $options + ['index_enabled' => '1']];
        }
        foreach ([ColumnType::TEXTAREA, ColumnType::EDITOR, ColumnType::DECIMAL, ColumnType::CURRENCY, ColumnType::TIME, ColumnType::DATETIME, ColumnType::YESNO, ColumnType::EMAIL, ColumnType::FILE,
            ColumnType::IMAGE, ColumnType::TEXT, ColumnType::INTEGER, ColumnType::DATE, ColumnType::USER, ColumnType::ORGANIZATION, ColumnType::FILE, ColumnType::IMAGE, ColumnType::EMAIL] as $type) {
            $kinds[] = [$type, []];
        }
        foreach ([ColumnType::SELECT => self::CHOICES, ColumnType::SELECT_VALTEXT => ['select_item_valtext' => "1,a\n2,b"], ColumnType::USER => [], ColumnType::SELECT_TABLE => $user, ColumnType::FILE => [],
            ColumnType::ORGANIZATION => []] as $type => $options) {
            $kinds[] = [$type, $options + $several];
        }
        $this->assertCount(38, $kinds);
        $table = $this->import(StorageMode::PHYSICAL, [['first', ColumnType::INTEGER]]);
        foreach ($kinds as $i => [$type, $options]) {
            CustomColumn::create(['custom_table_id' => $table->id, 'column_name' => "c$i", 'column_view_name' => "c$i", 'column_type' => $type, 'options' => $options]);
        }
        $table = $this->fresh($table->table_name);
        $this->assertSame(39, CustomColumn::where('custom_table_id', $table->id)->count());
        $last = $this->column('c37', $table);
        $this->assertTrue(hasColumn(getDBTableName($table), PhysicalNaming::virtualColumn($last)));
        $this->assertTrue(SchemaColumns::leadsIndex(getDBTableName($table), PhysicalNaming::virtualColumn($last)));
        $model = $table->getValueModel();
        $model->setValue(['c2' => '完了', 'c32' => ['完了', '作業中'], 'c37' => ['1', '2']])->save();
        $found = $this->fresh($table->table_name)->getValueModel()->query()->where('id', $model->id)->firstOrFail();
        $this->assertEquals([['完了', '作業中'], ['1', '2']], [$found->value['c32'], array_values($found->value['c37'])]);
    }

    /** @return array<string, array{0: int, 1: string}> */
    public static function heaviest_sets(): array
    {
        $out = [];
        foreach ([20, 10] as $files) {
            foreach (['typed columns only', 'with the copy', 'converted from JSON'] as $made) {
                $out["$files files with the search index, $made"] = [$files, $made];
            }
        }
        return $out;
    }

    /**
     * The heaviest columns 7.3 lets a table have: 20 with the search index (a file: varchar(768); several values: an index
     * column from the JSON) and 18 more. Made one by one with typed columns only, with the JSON copy, or as a JSON table that is
     * converted: every one fits, in every state, also on the way back to JSON.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('heaviest_sets')]
    public function testTheHeaviestColumnsOf73FitInEveryState(int $files, string $made): void
    {
        $kinds = array_merge(
            array_fill(0, $files, [ColumnType::FILE, ['index_enabled' => '1']]),
            array_map(fn ($type) => [$type, $type === ColumnType::SELECT ? self::CHOICES : []], [ColumnType::FILE, ColumnType::FILE, ColumnType::IMAGE, ColumnType::IMAGE, ColumnType::EMAIL, ColumnType::EMAIL,
                ColumnType::SELECT, ColumnType::SELECT, ColumnType::SELECT, ColumnType::TEXT, ColumnType::TEXTAREA, ColumnType::EDITOR, ColumnType::URL, ColumnType::INTEGER, ColumnType::DECIMAL, ColumnType::DATE, ColumnType::USER]),
            [[ColumnType::SELECT, self::CHOICES + ['multiple_enabled' => '1']]],
            array_fill(0, 20 - $files, [ColumnType::ORGANIZATION, ['multiple_enabled' => '1', 'index_enabled' => '1']]),
        );
        $this->assertCount(38, $kinds);
        config(['exment.storage_physical_only' => $made !== 'with the copy']);
        $table = $this->import($made === 'converted from JSON' ? StorageMode::JSON : StorageMode::PHYSICAL, [['first', ColumnType::INTEGER]]);
        $name = $table->table_name;
        foreach ($kinds as $i => [$type, $options]) {
            CustomColumn::create(['custom_table_id' => $table->id, 'column_name' => "c$i", 'column_view_name' => "c$i", 'column_type' => $type, 'options' => $options]);
        }
        // c<files + 6>: a choice, + 9: a text, + 10: a long text
        $values = ['c0' => 'a.txt', 'c' . ($files + 6) => '完了', 'c' . ($files + 9) => 'text', 'c37' => $files === 20 ? ['完了', 'Done'] : ['1', '2']];
        $this->fresh($name)->getValueModel()->setValue($values)->save();
        $id = intval(\DB::table(getDBTableName($this->fresh($name)))->max('id'));
        $check = function (string $state) use ($name, $id, $values, $files) {
            $table = $this->fresh($name);
            $this->assertSame($state, TableStorage::fresh($table)->state());
            $this->assertSame(39, CustomColumn::where('custom_table_id', $table->id)->count());
            $row = $table->getValueModel()->query()->where('id', $id)->firstOrFail();
            foreach ($values as $column => $value) {
                $this->assertEquals($value, is_array($value) ? array_values((array)$row->value[$column]) : $row->value[$column], "$state $column");
            }
            // it takes a save of every state
            $row->setValue('c' . ($files + 10), "saved in $state")->save();
            $this->assertSame("saved in $state", $this->fresh($name)->getValueModel()->query()->where('id', $id)->firstOrFail()->value['c' . ($files + 10)]);
        };
        $clean = fn (array $options = []) => $this->assertSame(0, \Artisan::call('exment:storage-clean', ['table' => $name, '--force' => true] + $options), \Artisan::output());
        if ($made === 'converted from JSON') {
            $check(StorageState::JSON);
            $this->toPhysicalRead($this->fresh($name));
        }
        if ($made === 'typed columns only') {
            $check(StorageState::CLEANED);
        } else {
            $check(StorageState::PHYSICAL_READ);
            $clean();
            $check(StorageState::CLEANED);
        }
        $clean(['--rehydrate' => true]);
        $check(StorageState::PHYSICAL_READ);
        $transitions = app(\Exceedone\Exment\Services\Storage\StorageTransitions::class);
        $transitions->rollback($this->fresh($name), $this->attestation(), true);
        $check(StorageState::DUALWRITE);
        $transitions->cancel($this->fresh($name));
        $cleanup = app(\Exceedone\Exment\Services\Storage\StagingCleanup::class);
        $cleanup->startConfirmed($this->fresh($name), $name);
        $cleanup->run($this->fresh($name), 500, 100);
        app(PhysicalSchemaManager::class)->deprovision($this->fresh($name));
        $check(StorageState::JSON);
        $index = array_filter(array_keys($this->generated($this->fresh($name))), fn ($c) => strpos($c, PhysicalNaming::VIRTUAL_PREFIX) === 0);
        // (the choice of several values has one without the search index)
        $this->assertCount(21, $index, 'the index columns of a JSON table');
    }

    /**
     * No room for the index column of a column of several values: refused in words before anything of the column is kept,
     * whatever makes it: the model (a plugin), the screen, a template, several values turned on later.
     */
    public function testAColumnOfSeveralValuesWithoutRoomIsRefusedWhole(): void
    {
        config(['exment.column_index_enabled_count' => 100]);
        $table = $this->import(StorageMode::PHYSICAL, [['first', ColumnType::INTEGER], ['plain', ColumnType::ORGANIZATION, ['multiple_enabled' => '1']], ['one', ColumnType::ORGANIZATION, ['index_enabled' => '1']]]);
        $options = ['multiple_enabled' => '1', 'index_enabled' => '1'];
        $words = strval(exmtrans('storage_conversion.message_row_too_large'));
        $refused = function (\Closure $do): ?string {
            try {
                $do();
                return null;
            } catch (\Exceedone\Exment\Exceptions\StorageConversionException $ex) {
                return $ex->reason();
            }
        };
        $add = fn (string $name) => $refused(fn () => CustomColumn::create(['custom_table_id' => $table->id, 'column_name' => $name, 'column_view_name' => $name, 'column_type' => ColumnType::ORGANIZATION, 'options' => $options]));
        for ($made = 0, $answer = null; $made < 60 && $answer === null; $made++) {
            $answer = $add("o$made");
        }
        $made--;
        $this->assertGreaterThanOrEqual(20, $made, 'the limit of the setting fits');
        $this->assertSame($words, $answer);
        $db = getDBTableName($table);
        $columns = SchemaColumns::listing($db);
        $kept = function () use ($table, $db, $columns, $made) {
            $this->fresh($table->table_name);
            $this->assertSame($made + 3, CustomColumn::where('custom_table_id', $table->id)->count());
            SchemaColumns::changed();
            $this->assertEqualsCanonicalizing($columns, SchemaColumns::listing($db));
        };
        $kept();

        // the screen
        $this->be(\Exceedone\Exment\Model\LoginUser::findOrFail(\Exceedone\Exment\Tests\TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
        $this->post(admin_url('column/' . $table->table_name), ['column_name' => 'screen', 'column_view_name' => 'screen', 'column_type' => ColumnType::ORGANIZATION, 'options' => $options]);
        $this->assertStringContainsString($words, implode(' ', (array)(session('toastr') ? session('toastr')->get('message') : [])));
        $kept();

        // a template that adds a column to the table
        try {
            (new TemplateImporter())->import(['custom_tables' => [['table_name' => $table->table_name, 'table_view_name' => $table->table_name, 'custom_columns' => [
                ['column_name' => 'template', 'column_view_name' => 'template', 'column_type' => ColumnType::ORGANIZATION, 'options' => $options]]]]]);
            $this->fail('the template was not refused');
        } catch (\Exceedone\Exment\Exceptions\StorageConversionException $ex) {
            $this->assertSame($words, $ex->reason());
        }
        $kept();

        // several values turned on later
        $this->assertSame($words, $refused(fn () => $this->column('one', $this->fresh($table->table_name))->setOption('multiple_enabled', '1')->save()));
        $this->assertFalse($this->column('one', $this->fresh($table->table_name))->isMultipleEnabled());
        $kept();
        // (a new column of several values has its index column without the search index too)
        $this->assertNull($refused(fn () => $this->column('plain', $this->fresh($table->table_name))->setOption('index_enabled', '1')->save()));
        $this->assertTrue(boolval($this->column('plain', $this->fresh($table->table_name))->index_enabled));
        $kept();

        // a column deleted makes room
        $this->column('o0', $this->fresh($table->table_name))->delete();
        $this->assertNull($add('after'));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function fullTables(): array
    {
        $out = [];
        foreach (['typed columns only', 'with the copy', 'JSON'] as $made) {
            foreach (['bytes', 'page', 'indexes'] as $limit) {
                // (a JSON table has no column that takes room in the page; where a searched column has an index column of the
                // JSON, 2,306 bytes, the row is full before there are 64 indexes)
                if ($limit === 'bytes' || $made === 'typed columns only' || ($limit === 'page' && $made === 'with the copy')) {
                    $out["$made, $limit"] = [$made, $limit];
                }
            }
        }
        return $out;
    }

    /**
     * A table filled up to one of the limits of the database (65,535 bytes of a row, the page of a record, 64 indexes), and then
     * one column of each kind: it is there whole, or it is refused in words and nothing of it is there. The same for the
     * search index of a column that is there.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('fullTables')]
    public function testAColumnOfAnyKindOnAFullTableIsWholeOrRefused(string $made, string $limit): void
    {
        config(['exment.column_index_enabled_count' => 100, 'exment.storage_physical_only' => $made === 'typed columns only']);
        $several = ['multiple_enabled' => '1'];
        $search = ['index_enabled' => '1'];
        $filler = ['bytes' => [ColumnType::ORGANIZATION, $several], 'page' => [ColumnType::TEXT, []], 'indexes' => [ColumnType::INTEGER, $search]][$limit];
        $table = $this->import($made === 'JSON' ? StorageMode::JSON : StorageMode::PHYSICAL, array_merge([['first', ColumnType::INTEGER], ['later', ColumnType::SELECT, self::CHOICES]],
            $limit === 'page' ? array_map(fn ($i) => ["t$i", ColumnType::TEXT], range(1, 170)) : []));
        $db = getDBTableName($table);
        $words = [strval(exmtrans('storage_conversion.message_row_too_large')), strval(exmtrans('storage_conversion.message_too_many_indexes'))];
        $live = function () use ($db): array {
            SchemaColumns::changed();
            $schema = \DB::connection()->getSchemaBuilder();
            $columns = SchemaColumns::listing($db);
            $indexes = array_column($schema->getIndexes($db), 'name');
            sort($columns);
            sort($indexes);
            return [$columns, $indexes];
        };
        $try = function (\Closure $do) use ($table): ?string {
            $this->fresh($table->table_name);
            try {
                $do();
                return null;
            } catch (\Exceedone\Exment\Exceptions\StorageConversionException $ex) {
                return $ex->reason();
            }
        };
        $add = fn (string $name, string $type, array $options) => $try(fn () => CustomColumn::create(['custom_table_id' => $table->id, 'column_name' => $name, 'column_view_name' => $name, 'column_type' => $type, 'options' => $options]));
        for ($i = 0, $answer = null; $i < 150 && $answer === null; $i++) {
            $answer = $add("fill$i", ...$filler);
        }
        $this->assertSame($words[$limit === 'indexes' ? 1 : 0], $answer, "filled with $i columns");

        $told = [];
        foreach ([ColumnType::FILE => [], ColumnType::SELECT => self::CHOICES, ColumnType::TEXT => [], ColumnType::TEXTAREA => [], ColumnType::INTEGER => [], ColumnType::DATE => [], ColumnType::USER => []] as $type => $options) {
            foreach (['' => [], ' searched' => $search, ' several' => $several, ' several searched' => $several + $search] as $how => $more) {
                if (isset($more['multiple_enabled']) && !in_array($type, [ColumnType::FILE, ColumnType::SELECT, ColumnType::USER], true)) {
                    continue;
                }
                $name = str_replace(' ', '_', "n_$type$how");
                $before = $live();
                $answer = $add($name, $type, $options + $more);
                $row = CustomColumn::where('custom_table_id', $table->id)->where('column_name', $name)->first();
                $told[] = "$type$how: " . ($answer === null ? 'added' : 'refused');
                if ($answer !== null) {
                    $this->assertContains($answer, $words, "$type$how");
                    $this->assertNull($row, "$type$how");
                    $this->assertSame($before, $live(), "$type$how");
                    continue;
                }
                $this->assertInstanceOf(CustomColumn::class, $row, "$type$how");
                $fresh = $this->fresh($table->table_name);
                $this->assertWhole($fresh, $row, $made, "$type$how");
                $row->delete();
                $this->assertSame($before, $live(), "$type$how, deleted again");
            }
        }
        // the search index of a column that is there
        $before = $live();
        $answer = $try(fn () => $this->column('later', $this->fresh($table->table_name))->setOption('index_enabled', '1')->save());
        $told[] = 'search index later: ' . ($answer === null ? 'added' : 'refused');
        $later = $this->column('later', $this->fresh($table->table_name));
        $this->assertSame($answer === null, boolval($later->index_enabled));
        if ($answer === null) {
            $this->assertWhole($this->fresh($table->table_name), $later, $made, 'later');
        } else {
            $this->assertContains($answer, $words);
            $this->assertSame($before, $live());
        }
        if (getenv('EXMENT_TEST_SHOW')) {
            fwrite(STDERR, "\nFULL $made, $limit (" . ($i - 1) . ' columns): ' . implode('; ', $told) . "\n");
        }
        // it still takes a record
        $model = $this->fresh($table->table_name)->getValueModel();
        $model->setValue(['first' => 5, 'later' => '完了'])->save();
        $this->assertSame('完了', $this->fresh($table->table_name)->getValueModel()->query()->where('id', $model->id)->firstOrFail()->getValue('later'));
    }

    /** The column has all it needs in the database: its typed column, its index column, their index */
    private function assertWhole(CustomTable $table, CustomColumn $column, string $made, string $message): void
    {
        $db = getDBTableName($table);
        SchemaColumns::changed();
        $leads = array_map(fn ($index) => $index['columns'][0] ?? '', \DB::connection()->getSchemaBuilder()->getIndexes($db));
        [$typed, $index] = [PhysicalNaming::stagingColumn($column), PhysicalNaming::virtualColumn($column)];
        if ($column->isMultipleEnabled()) {
            $this->assertContains($index, SchemaColumns::listing($db), $message);
            $this->assertContains($index, $leads, $message);
            return;
        }
        if ($made !== 'JSON') {
            $this->assertContains($typed, SchemaColumns::listing($db), $message);
        }
        if (boolval($column->index_enabled)) {
            $this->assertContains($made === 'JSON' ? $index : $typed, $leads, $message);
        }
    }

    /** A new record is saved while a typed column is not there (yet): refused in words on the screen, by the API and by an import */
    public function testASaveWithoutATypedColumnIsRefusedInWords(): void
    {
        config(['exment.api' => true]);
        $table = $this->import(StorageMode::PHYSICAL, [['a', ColumnType::INTEGER], ['b', ColumnType::INTEGER]]);
        $name = $table->table_name;
        \DB::statement('alter table ' . \DB::connection()->getQueryGrammar()->wrapTable(getDBTableName($table)) . ' drop column ' . PhysicalNaming::stagingColumn($this->column('b', $table)));
        SchemaColumns::changed();
        $this->fresh($name);
        $this->be(\Exceedone\Exment\Model\LoginUser::findOrFail(\Exceedone\Exment\Tests\TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
        $words = strval(exmtrans('storage_conversion.message_columns_missing'));
        $toastr = function () { return implode(' ', (array)(session('toastr') ? session('toastr')->get('message') : [])); };
        $this->postJson(admin_urls('webapi', 'data', $name), ['value' => ['a' => 5]])->assertStatus(422)->assertJson(['message' => $words]);
        $this->post(admin_urls('data', $name), ['value' => ['a' => 5]]);
        $this->assertStringContainsString($words, $toastr());
        $csv = "id,value.a\nID,a\n,5\n";
        $answer = $this->post(admin_urls('data', $name, 'import'), ['custom_table_file' => \Illuminate\Http\UploadedFile::fake()->createWithContent("$name.csv", $csv), 'select_primary_key' => 'id'], ['X-Requested-With' => 'XMLHttpRequest']);
        $this->assertStringContainsString($words, strval(json_encode($answer->json(), JSON_UNESCAPED_UNICODE)));
        $this->assertSame(0, \DB::table(getDBTableName($table))->count());
    }

    /** The same on a JSON table (more searched columns than the setting allows: a template, a plugin) */
    public function testAJsonTableWithoutRoomKeepsNothingOfTheColumn(): void
    {
        $table = $this->import(StorageMode::JSON, [['plain', ColumnType::ORGANIZATION]]);
        $words = strval(exmtrans('storage_conversion.message_row_too_large'));
        for ($made = 0, $answer = null; $made < 60 && $answer === null; $made++) {
            try {
                CustomColumn::create(['custom_table_id' => $table->id, 'column_name' => "o$made", 'column_view_name' => "o$made", 'column_type' => ColumnType::ORGANIZATION, 'options' => ['multiple_enabled' => '1', 'index_enabled' => '1']]);
            } catch (\Exceedone\Exment\Exceptions\StorageConversionException $ex) {
                $answer = $ex->reason();
            }
        }
        $made--;
        $this->assertGreaterThanOrEqual(20, $made);
        $this->assertSame($words, $answer);
        $this->fresh($table->table_name);
        $this->assertSame($made + 1, CustomColumn::where('custom_table_id', $table->id)->count());
        try {
            $this->column('plain', $this->fresh($table->table_name))->setOption('index_enabled', '1')->save();
            $this->fail('not refused');
        } catch (\Exceedone\Exment\Exceptions\StorageConversionException $ex) {
            $this->assertSame($words, $ex->reason());
        }
        $this->assertFalse(boolval($this->column('plain', $this->fresh($table->table_name))->index_enabled));
    }

    /** 40 searched choices of a template: the index columns of the JSON are taken away before the typed columns are made */
    public function testATemplateWithManySearchedChoicesFits(): void
    {
        $columns = [];
        for ($i = 1; $i <= 24; $i++) {
            $columns[] = ["c$i", ColumnType::SELECT, self::CHOICES + ['index_enabled' => '1']];
        }
        $table = $this->import(StorageMode::PHYSICAL, $columns);
        foreach (['c1', 'c24'] as $name) {
            $this->assertFalse(hasColumn(getDBTableName($table), PhysicalNaming::virtualColumn($this->column($name, $table))));
            $this->assertTrue(SchemaColumns::leadsIndex(getDBTableName($table), PhysicalNaming::stagingColumn($this->column($name, $table))));
        }
    }

    /** @return array<string, mixed> what the column answers: filters, the order, the groups, the unique check, the keys of an import */
    private function answers(CustomTable $table, string $column): array
    {
        $out = [];
        $index = array_flip(array_map('intval', $table->getValueModel()->query()->orderBy('id')->pluck('id')->all()));
        $rows = fn ($query): array => array_map(fn ($id) => $index[intval($id)], $query->orderBy(getDBTableName($table) . '.id')->pluck(getDBTableName($table) . '.id')->all());
        foreach ([[FilterOption::EQ, '完了'], [FilterOption::EQ, 'Done'], [FilterOption::NE, 'done'], [FilterOption::SELECT_EXISTS, ['完了', '未着手']], [FilterOption::SELECT_NOT_EXISTS, ['完了']],
            [FilterOption::NULL, null], [FilterOption::NOT_NULL, null], [FilterOption::LIKE, '作業']] as [$option, $value]) {
            $item = $this->column($column, $table)->column_item;
            $query = $table->getValueQuery();
            // @phpstan-ignore-next-line (as a view gives it: a query of records)
            ViewFilterBase::make($option, $item)->setFilter($query, $value);
            $out['filter ' . $option . json_encode($value, JSON_UNESCAPED_UNICODE)] = $rows($query);
        }
        $item = $this->column($column, $table)->column_item;
        foreach (['asc', 'desc'] as $direction) {
            // @phpstan-ignore-next-line (the key of the sort is no literal)
            $out["sort $direction"] = $rows($table->getValueQuery()->orderByRaw($item->getSortWrapTableColumn() . ' ' . $direction));
        }
        $key = $this->column($column, $table)->getQueryKeyFor(CustomColumn::QUERY_PURPOSE_GENERAL);
        $out['group'] = $table->getValueQuery()->toBase()->select("$key as g")->selectRaw('count(*) as c')->groupBy($key)->get()->map(fn ($r) => strval($r->g) . ':' . $r->c)->sort()->values()->all();
        $out['import'] = array_keys($table->getMatchedCustomValues(['完了', 'Done', 'なし'], "value.$column"));
        sort($out['import']); // which are found: the order is the one the database reads them in
        return $out;
    }

    /** A choice and an e-mail without the search index (mediumtext), and the search index turned on and off again: the answers of a JSON table */
    public function testAColumnWithoutTheSearchIndexAnswersAsOnAJsonTable(): void
    {
        $texts = ['完了', '未着手', null, 'Done', 'done', '作業中', '完了', '', '作業中', str_repeat('長', 240) . 'b', str_repeat('長', 240) . 'a', '完了'];
        /** @var array<string, array<string, mixed>> $answers */
        $answers = [];
        foreach ([StorageMode::JSON, StorageMode::PHYSICAL] as $mode) {
            $table = $this->import($mode, [['choice', ColumnType::SELECT, self::CHOICES], ['mail', ColumnType::EMAIL], ['n', ColumnType::INTEGER]]);
            foreach ($texts as $text) {
                $table->getValueModel()->setValue(['choice' => $text, 'mail' => $text, 'n' => '1'])->save();
            }
            $db = getDBTableName($table);
            foreach (['off', 'on', 'off again', 'on again'] as $step) {
                foreach (['choice', 'mail'] as $name) {
                    $column = $this->column($name, $this->fresh($table->table_name));
                    if ($step !== 'off') {
                        $column->setOption('index_enabled', strpos($step, 'on') === 0 ? '1' : '0');
                        $column->save();
                    }
                }
                $table = $this->fresh($table->table_name);
                foreach (['choice', 'mail'] as $name) {
                    $column = $this->column($name, $table);
                    if ($mode === StorageMode::PHYSICAL) {
                        $this->assertContains(PhysicalNaming::stagingColumn($column), SchemaColumns::mediumtexts($db), "$name $step: its type stays");
                        $this->assertSame(strpos($step, 'on') === 0, in_array(PhysicalNaming::virtualColumn($column), SchemaColumns::generatedFromTyped($db), true), "$name $step: the column it is sorted by");
                    }
                    $answers["$name $step"][$mode] = $this->answers($table, $name);
                }
            }
        }
        foreach ($answers as $what => $byMode) {
            $this->assertCount(2, $byMode, $what);
            [$json, $typed] = array_values($byMode);
            $this->assertSame($json, $typed, $what);
        }
    }

    /** "No duplicates" of a choice and an e-mail, and a choice of several values, without the search index: the answers of a JSON table */
    public function testTheDuplicateCheckAndSeveralValuesAnswerAsOnAJsonTable(): void
    {
        $long = str_repeat('長', 240);
        /** @var array<string, array<string, mixed>> $answers */
        $answers = [];
        foreach ([StorageMode::JSON, StorageMode::PHYSICAL] as $mode) {
            $table = $this->import($mode, [['choice', ColumnType::SELECT, self::CHOICES + ['unique' => '1']], ['mail', ColumnType::EMAIL, ['unique' => '1']], ['several', ColumnType::SELECT, self::CHOICES + ['multiple_enabled' => '1']]]);
            foreach ([['完了', 'a@example.com', ['完了', 'Done']], ['Done', $long . 'a', ['作業中']], [null, null, null], ['作業中', 'B@example.com', ['done', '作業中', '完了']]] as [$choice, $mail, $several]) {
                $table->getValueModel()->setValue(['choice' => $choice, 'mail' => $mail, 'several' => $several])->save();
            }
            $table = $this->fresh($table->table_name);
            if ($mode === StorageMode::PHYSICAL) {
                $this->assertContains(PhysicalNaming::stagingColumn($this->column('choice', $table)), SchemaColumns::mediumtexts(getDBTableName($table)));
            }
            foreach (['完了', 'Done', 'done', '未着手', '', null] as $value) {
                $answers['unique choice ' . json_encode($value)][$mode] = array_keys($table->validatorUniques(['value.choice' => $value]));
            }
            foreach (['a@example.com', 'A@example.com', 'b@example.com', $long . 'a', $long . 'b', 'a@example.com ', null] as $value) {
                $answers['unique mail ' . json_encode($value)][$mode] = array_keys($table->validatorUniques(['value.mail' => $value]));
            }
            $column = $this->column('several', $table);
            foreach ([FilterOption::SELECT_EXISTS, FilterOption::SELECT_NOT_EXISTS] as $option) {
                foreach ([['完了'], ['Done'], ['done', '作業中'], ['未着手']] as $value) {
                    $query = $table->getValueQuery();
                    // @phpstan-ignore-next-line (as a view gives it: a query of records)
                    ViewFilterBase::make($option, $column->column_item)->setFilter($query, $value);
                    $answers["several $option " . json_encode($value)][$mode] = $query->orderBy('id')->pluck('id')->map(fn ($id) => intval($id))->all();
                }
            }
        }
        $this->assertNotEmpty($answers['unique choice "Done"'][StorageMode::JSON] ?? [], 'a duplicate is found');
        $this->assertSame([], $answers['unique choice ' . json_encode('未着手')][StorageMode::JSON] ?? null);
        foreach ($answers as $what => $byMode) {
            $this->assertCount(2, $byMode, $what);
            [$json, $typed] = array_values($byMode);
            $this->assertSame($json, $typed, $what);
        }
    }

    /** A table of a release candidate (varchar, index columns): it works on, and a column added now is made in the new way */
    public function testATableMadeBeforeWorksOnWithNewColumns(): void
    {
        config(['exment.storage_unsearched_as_text' => false, 'exment.storage_no_index_column' => false]);
        $table = $this->import(StorageMode::PHYSICAL, [['choice', ColumnType::SELECT, self::CHOICES], ['searched', ColumnType::SELECT, self::CHOICES + ['index_enabled' => '1']]]);
        $db = getDBTableName($table);
        config(['exment.storage_unsearched_as_text' => true, 'exment.storage_no_index_column' => true]);
        CustomColumn::create(['custom_table_id' => $table->id, 'column_name' => 'later', 'column_view_name' => 'later', 'column_type' => ColumnType::SELECT, 'options' => self::CHOICES]);
        $table = $this->fresh($table->table_name);
        $texts = SchemaColumns::mediumtexts($db);
        $this->assertNotContains(PhysicalNaming::stagingColumn($this->column('choice', $table)), $texts);
        $this->assertContains(PhysicalNaming::stagingColumn($this->column('later', $table)), $texts);
        $this->assertTrue(hasColumn($db, PhysicalNaming::virtualColumn($this->column('searched', $table))));
        foreach (['完了', 'Done', null, '作業中', '完了'] as $text) {
            $table->getValueModel()->setValue(['choice' => $text, 'searched' => $text, 'later' => $text])->save();
        }
        $this->assertSame($this->answers($table, 'choice'), $this->answers($table, 'later'));
        // exment:update takes its needless index columns away: the same answers
        $before = ['searched' => $this->answers($table, 'searched'), 'choice' => $this->answers($table, 'choice')];
        $indexer = app(\Exceedone\Exment\Services\Storage\StorageAutoIndexer::class);
        $this->assertContains($table->table_name, $indexer->dropNeedlessIndexColumnsOnUpdate());
        $this->assertNotContains($table->table_name, $indexer->dropNeedlessIndexColumnsOnUpdate());
        $table = $this->fresh($table->table_name);
        $this->assertFalse(hasColumn($db, PhysicalNaming::virtualColumn($this->column('searched', $table))));
        $this->assertSame($before['searched'], $this->answers($table, 'searched'));
        // exment:storage-reindex --make-room: the column without the search index as a new one, the searched one stays
        $this->assertSame(0, \Artisan::call('exment:storage-reindex', ['table' => $table->table_name, '--make-room' => true]));
        $table = $this->fresh($table->table_name);
        $texts = SchemaColumns::mediumtexts($db);
        $this->assertContains(PhysicalNaming::stagingColumn($this->column('choice', $table)), $texts);
        $this->assertNotContains(PhysicalNaming::stagingColumn($this->column('searched', $table)), $texts);
        foreach ($before as $name => $answers) {
            $this->assertSame($answers, $this->answers($table, $name));
        }
    }

    /**
     * A JSON table with 20 searched choices (the most of 7.3) and 60 more, 10 files: converted, its copy taken out and
     * written back, the answers are the same all the way. The typed columns of it did not fit into the row.
     */
    public function testATableWithAllTheSearchedChoicesOf73IsConvertedAndComesBack(): void
    {
        $columns = [];
        for ($i = 1; $i <= 80; $i++) {
            $columns[] = ["c$i", ColumnType::SELECT, self::CHOICES + ($i <= 20 ? ['index_enabled' => '1'] : [])];
        }
        for ($i = 1; $i <= 10; $i++) {
            $columns[] = ["f$i", ColumnType::FILE];
        }
        $table = $this->import(StorageMode::JSON, $columns);
        foreach (['完了', 'Done', null, 'done', '作業中', '完了', '未着手'] as $text) {
            $table->getValueModel()->setValue(['c1' => $text, 'c20' => $text, 'c80' => $text])->save();
        }
        $all = fn (CustomTable $table): array => array_map(fn ($name) => $this->answers($table, $name), ['c1', 'c20', 'c80']);
        $expected = $all($table);
        $name = $table->table_name;

        $this->toPhysicalRead($table);
        $table = $this->fresh($name);
        $this->assertSame($expected, $all($table), 'with the copy');
        foreach ([[false, StorageState::CLEANED], [true, StorageState::PHYSICAL_READ], [false, StorageState::CLEANED]] as [$back, $state]) {
            $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('exment:storage-clean', ['table' => $name, '--force' => true] + ($back ? ['--rehydrate' => true] : [])), \Illuminate\Support\Facades\Artisan::output());
            $table = $this->fresh($name);
            $this->assertSame($state, TableStorage::fresh($table)->state());
            $this->assertSame($expected, $all($table), $state);
        }
    }

    /** 24 searched choices made here go back to JSON: the typed columns make room for the index columns */
    public function testATableMadeHereGoesBackToJson(): void
    {
        $columns = [];
        for ($i = 1; $i <= 24; $i++) {
            $columns[] = ["c$i", ColumnType::SELECT, self::CHOICES + ['index_enabled' => '1']];
        }
        $table = $this->import(StorageMode::PHYSICAL, $columns);
        foreach (['完了', 'Done', null, '作業中', '完了'] as $text) {
            $table->getValueModel()->setValue(['c1' => $text, 'c24' => $text])->save();
        }
        $expected = [$this->answers($table, 'c1'), $this->answers($table, 'c24')];
        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('exment:storage-clean', ['table' => $table->table_name, '--force' => true, '--rehydrate' => true]), \Illuminate\Support\Facades\Artisan::output());
        $table = $this->fresh($table->table_name);
        $this->assertSame(StorageState::PHYSICAL_READ, TableStorage::fresh($table)->state());
        $this->assertTrue(hasColumn(getDBTableName($table), PhysicalNaming::virtualColumn($this->column('c24', $table))));
        $this->assertSame($expected, [$this->answers($table, 'c1'), $this->answers($table, 'c24')]);
    }

    /** @return array<string, string> the generated columns of the table => stored or virtual */
    private function generated(CustomTable $table): array
    {
        $out = [];
        foreach (\Illuminate\Support\Facades\DB::connection()->getSchemaBuilder()->getColumns(getDBTableName($table)) as $c) {
            if (!empty($c['generation'])) {
                $out[$c['name']] = strval($c['generation']['type']);
            }
        }
        return $out;
    }

    /** The column a long text is sorted by: stored on MariaDB (a column is added to a large table at once then), virtual on MySQL */
    public function testTheSortColumnIsStoredOnMariaDb(): void
    {
        $kind = PhysicalSchemaManager::driverFamily() === 'mariadb' ? 'stored' : 'virtual';
        $table = $this->import(StorageMode::PHYSICAL, [['title', ColumnType::TEXT, ['index_enabled' => '1']], ['choice', ColumnType::SELECT, self::CHOICES]]);
        $name = PhysicalNaming::virtualColumn($this->column('title', $table));
        $this->assertSame([$name => $kind], $this->generated($table));
        foreach (['完了', 'Done', null, '作業中 😀', '完了'] as $text) {
            $table->getValueModel()->setValue(['title' => $text, 'choice' => $text])->save();
        }
        $before = $this->answers($table, 'title');
        if ($kind === 'stored') {
            // the database refuses this when it would copy the table
            $db = \Illuminate\Support\Facades\DB::connection()->getQueryGrammar()->wrapTable(getDBTableName($table));
            \Illuminate\Support\Facades\DB::statement("alter table $db add column zz_try mediumtext null, algorithm=instant");
            \Illuminate\Support\Facades\DB::statement("alter table $db drop column zz_try, algorithm=instant");
        }

        // turned off and on again, and a table of a release candidate (virtual): exment:update makes it as now
        $column = $this->column('title', $table);
        $column->setOption('index_enabled', '0');
        $column->save();
        $this->assertSame([], $this->generated($this->fresh($table->table_name)));
        config(['exment.storage_sort_column_stored' => false]);
        $column = $this->column('title', $this->fresh($table->table_name));
        $column->setOption('index_enabled', '1');
        $column->save();
        $table = $this->fresh($table->table_name);
        $this->assertSame([$name => 'virtual'], $this->generated($table));
        $this->assertSame($before, $this->answers($table, 'title'));
        config(['exment.storage_sort_column_stored' => true]);
        $indexer = app(\Exceedone\Exment\Services\Storage\StorageAutoIndexer::class);
        $this->assertNotContains($table->table_name, $indexer->makeSortColumnsOnUpdate(2), 'too large to change by itself: it works on, nobody is told');
        $this->assertSame([$name => 'virtual'], $this->generated($this->fresh($table->table_name)));
        $this->assertNotContains($table->table_name, $indexer->makeSortColumnsOnUpdate());
        $table = $this->fresh($table->table_name);
        $this->assertSame([$name => $kind], $this->generated($table));
        $this->assertTrue(SchemaColumns::leadsIndex(getDBTableName($table), $name));
        $this->assertSame($before, $this->answers($table, 'title'));
        $this->assertNotContains($table->table_name, $indexer->dropNeedlessIndexColumnsOnUpdate(), 'it is needed');
    }

    /** Three texts of a table of a release candidate: exment:storage-reindex makes their sort columns in one ALTER TABLE */
    public function testTheSortColumnsAreMadeAtOnce(): void
    {
        config(['exment.storage_sort_column_stored' => false]);
        $on = ['index_enabled' => '1'];
        $table = $this->import(StorageMode::PHYSICAL, [['a', ColumnType::TEXT, $on], ['b', ColumnType::TEXTAREA, $on], ['c', ColumnType::URL, $on]]);
        $table->getValueModel()->setValue(['a' => 'x', 'b' => 'y', 'c' => 'z'])->save();
        config(['exment.storage_sort_column_stored' => true]);
        $added = [];
        \Illuminate\Support\Facades\DB::listen(function ($query) use (&$added) {
            if (preg_match('/^alter table .*generated always/is', $query->sql) === 1) {
                $added[] = substr_count(strtolower($query->sql), ' stored');
            }
        });
        $this->assertSame(0, \Artisan::call('exment:storage-reindex', ['table' => $table->table_name]));
        $isMariaDb = PhysicalSchemaManager::driverFamily() === 'mariadb';
        $this->assertSame($isMariaDb ? [3] : [], $added);
        $this->assertSame($isMariaDb ? ['stored'] : ['virtual'], array_values(array_unique($this->generated($this->fresh($table->table_name)))));
        foreach (['a', 'b', 'c'] as $name) {
            $this->assertTrue(SchemaColumns::leadsIndex(getDBTableName($table), PhysicalNaming::virtualColumn($this->column($name, $table))), $name);
        }
    }

    /** The indexes (column, deleted_at, id) of sort columns that were dropped are in the way of the new ones: they go first */
    public function testTheSortColumnsAreMadeWhereOldIndexesAreLeft(): void
    {
        $on = ['index_enabled' => '1'];
        $table = $this->import(StorageMode::PHYSICAL, [['a', ColumnType::TEXT, $on], ['b', ColumnType::TEXTAREA, $on], ['c', ColumnType::URL, $on]]);
        $db = getDBTableName($table);
        foreach (['a', 'b', 'c'] as $name) {
            $column = PhysicalNaming::virtualColumn($this->column($name, $table));
            \DB::statement("alter table $db drop index index_$column, add index index_$column ($column, deleted_at, id)");
            \DB::statement("alter table $db drop column $column");
        }
        SchemaColumns::changed();
        $this->assertCount(3, \Exceedone\Exment\Services\Storage\IndexesOfColumns::left($db));
        app(PhysicalSchemaManager::class)->makeSortColumnsAtOnce($this->fresh($table->table_name));
        app(\Exceedone\Exment\Services\Storage\StorageAutoIndexer::class)->ensureSearchIndexes($this->fresh($table->table_name));
        $this->assertSame([], \Exceedone\Exment\Services\Storage\IndexesOfColumns::left($db));
        foreach (['a', 'b', 'c'] as $name) {
            $this->assertTrue(SchemaColumns::leadsIndex($db, PhysicalNaming::virtualColumn($this->column($name, $table))), $name);
        }
    }

    /** A table takes no more columns than a full record can hold: also on MariaDB, which would add the column and refuse the record */
    public function testEveryColumnOfAFullTableCanBeFilled(): void
    {
        $table = $this->import(StorageMode::PHYSICAL, array_map(fn ($i) => ["c$i", ColumnType::SELECT, self::CHOICES], range(1, 185)));
        $refused = null;
        for ($i = 186; $i <= 215 && $refused === null; $i++) {
            try {
                CustomColumn::create(['custom_table_id' => $table->id, 'column_name' => "c$i", 'column_view_name' => "c$i", 'column_type' => ColumnType::SELECT, 'options' => self::CHOICES]);
            } catch (\Exceedone\Exment\Exceptions\StorageConversionException $ex) {
                $refused = $ex;
            }
        }
        $this->assertNotNull($refused, 'more columns than a record can hold');
        $this->assertSame(exmtrans('storage_conversion.message_row_too_large'), $refused->reason());
        $table = $this->fresh($table->table_name);
        $names = $table->custom_columns()->pluck('column_name')->all();
        $this->assertGreaterThan(185, count($names));
        $this->assertAFullRecordIsSaved($table);
    }

    /** A record with 13 characters in every column (39 bytes, the most that stays in the page) is saved, and read back */
    private function assertAFullRecordIsSaved(CustomTable $table): void
    {
        $names = $table->custom_columns()->pluck('column_name')->all();
        $values = array_fill_keys($names, str_repeat('長', 13));
        $model = $table->getValueModel();
        $model->setValue($values)->save();
        $found = $this->fresh($table->table_name)->getValueQuery()->where('id', $model->id)->first();
        $this->assertInstanceOf(\Exceedone\Exment\Model\CustomValue::class, $found);
        $this->assertSame(str_repeat('長', 13), $found->getValue($names[count($names) - 1], \Exceedone\Exment\Enums\ValueType::PURE_VALUE));
    }

    /** The sort columns of searched texts are stored on MariaDB: they count toward a full record, when a table is made at once ... */
    public function testATemplateWithManySearchedTextsTakesAFullRecord(): void
    {
        $texts = fn (int $plain) => array_merge(array_map(fn ($i) => ["s$i", ColumnType::TEXT, ['index_enabled' => '1']], range(1, 20)), array_map(fn ($i) => ["p$i", ColumnType::TEXT], range(1, $plain)));
        $table = $this->import(StorageMode::PHYSICAL, $texts(130));
        $this->assertCount(20, $this->generated($table));
        $this->assertAFullRecordIsSaved($table);
        if (PhysicalSchemaManager::driverFamily() === 'mariadb') {
            // 185 texts alone have room, 185 with 20 sort columns have not: a JSON table, as for too many columns
            $this->assertAFullRecordIsSaved($this->import(StorageMode::PHYSICAL, $texts(165), StorageMode::JSON));
        }
    }

    /** ... and when the search index is turned on in a wide table: refused with words, the table takes full records on */
    public function testTheSearchIndexOfAWideTableIsRefusedWhenAFullRecordHasNoRoom(): void
    {
        $table = $this->import(StorageMode::PHYSICAL, array_map(fn ($i) => ["c$i", ColumnType::TEXT], range(1, 185)));
        $on = 0;
        $refused = null;
        for ($i = 1; $i <= 20 && $refused === null; $i++) {
            try {
                $column = $this->column("c$i", $this->fresh($table->table_name));
                $column->setOption('index_enabled', '1');
                $column->save();
                $on++;
            } catch (\Exceedone\Exment\Exceptions\StorageConversionException $ex) {
                $refused = $ex;
            }
        }
        if (PhysicalSchemaManager::driverFamily() === 'mariadb') {
            $this->assertNotNull($refused);
            $this->assertSame(exmtrans('storage_conversion.message_row_too_large'), $refused->reason());
        } else {
            $this->assertNull($refused, 'virtual: not in the record');
        }
        $table = $this->fresh($table->table_name);
        $this->assertSame($on, $table->custom_columns()->get()->filter(fn ($column) => boolval($column->index_enabled))->count(), 'the refused one is not saved');
        $this->assertCount($on, $this->generated($table));
        $this->assertAFullRecordIsSaved($table);
    }

    /**
     * On the way back to JSON (rehydrating) the index columns of the JSON are needed again: neither exment:storage-reindex nor
     * exment:update takes them away. Without the copy the numeric index columns go too.
     */
    public function testTheIndexColumnsOfTheJsonStayOnTheWayBack(): void
    {
        $table = $this->import(StorageMode::PHYSICAL, [['title', ColumnType::TEXT, ['index_enabled' => '1']], ['choice', ColumnType::SELECT, self::CHOICES + ['index_enabled' => '1']]]);
        $table->getValueModel()->setValue(['title' => 'a', 'choice' => '完了'])->save();
        $transitions = app(\Exceedone\Exment\Services\Storage\StorageTransitions::class);
        $transitions->startRehydrate($this->fresh($table->table_name));
        $table = $this->fresh($table->table_name);
        $this->assertSame(StorageState::REHYDRATING, TableStorage::fresh($table)->state());
        $before = $this->generated($table);
        $this->assertCount(2, $before);
        $schema = app(PhysicalSchemaManager::class);
        $this->assertFalse($schema->dropNeedlessIndexColumns($table));
        \Artisan::call('exment:storage-reindex', ['table' => $table->table_name, '--make-room' => true]);
        app(\Exceedone\Exment\Services\Storage\StorageAutoIndexer::class)->dropNeedlessIndexColumnsOnUpdate();
        $this->assertSame($before, $this->generated($this->fresh($table->table_name)));
    }

    /** A JSON table with a searched number (and its numeric index column) converted, its copy taken out: no empty index column is left */
    public function testNoIndexColumnOfTheJsonIsLeftWithoutTheCopy(): void
    {
        $table = $this->import(StorageMode::JSON, [['n', ColumnType::INTEGER, ['index_enabled' => '1']], ['title', ColumnType::TEXT, ['index_enabled' => '1']], ['choice', ColumnType::SELECT, self::CHOICES + ['index_enabled' => '1']]]);
        $name = $table->table_name;
        \Artisan::call('exment:index-numeric', ['table' => $name]);
        $numeric = \Exceedone\Exment\Services\Search\NumericIndexColumn::name($this->column('n', $table));
        $this->assertArrayHasKey($numeric, $this->generated($this->fresh($name)));
        $table->getValueModel()->setValue(['n' => '5', 'title' => 'a', 'choice' => '完了'])->save();
        $this->toPhysicalRead($this->fresh($name));
        $this->assertFalse(app(PhysicalSchemaManager::class)->dropNeedlessIndexColumns($this->fresh($name)), 'with the copy they are made from it');
        $this->assertSame(0, \Artisan::call('exment:storage-clean', ['table' => $name, '--force' => true]), \Artisan::output());
        $table = $this->fresh($name);
        $this->assertSame([PhysicalNaming::virtualColumn($this->column('title', $table)) => PhysicalSchemaManager::driverFamily() === 'mariadb' ? 'stored' : 'virtual'], $this->generated($table));
        // their indexes were (column, deleted_at, id): nothing of them is left
        $this->assertSame([], \Exceedone\Exment\Services\Storage\IndexesOfColumns::left(getDBTableName($table)));
    }
}
