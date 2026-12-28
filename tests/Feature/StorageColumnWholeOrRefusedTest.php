<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\StorageMode;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\SchemaColumns;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\StorageDefaults;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Services\TemplateImportExport\TemplateImporter;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;

/**
 * A column that does not fit into its table (65,535 bytes of a row, the page of a record, 64 indexes on MySQL / MariaDB) is
 * refused in words before anything of it is kept; a column that fits has all it needs.
 * ISOLATED test database only; NOT transactional (creates tables, runs DDL).
 */
class StorageColumnWholeOrRefusedTest extends FeatureTestBase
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
        $name = 'hyb_whole_' . substr(md5(uniqid('', true)), 0, 6);
        (new TemplateImporter())->setStorageMode($mode)->import(['custom_tables' => [[
            'table_name' => $name, 'table_view_name' => $name, 'description' => '', 'options' => ['search_enabled' => 1, 'all_user_editable_flg' => '1'],
            'custom_columns' => array_map(fn ($c) => ['column_name' => $c[0], 'column_view_name' => $c[0], 'column_type' => $c[1], 'options' => $c[2] ?? []], $columns),
        ]]]);
        $table = $this->fresh($name);
        $this->assertSame($made ?? $mode, TableStorage::fresh($table)->mode());
        return $table;
    }

    private const CHOICES = ['select_item' => "未着手\n作業中\n完了\nDone\ndone"];

    /**
     * No room for the index column of a column of several values: refused in words before anything of the column is kept,
     * whatever makes it: the model (a plugin), the screen, a template, several values turned on later.
     */
    public function testAColumnOfSeveralValuesWithoutRoomIsRefusedWhole(): void
    {
        config(['exment.column_index_enabled_count' => 100]);
        $table = $this->import(StorageMode::PHYSICAL, [['first', ColumnType::INTEGER], ['plain', ColumnType::ORGANIZATION, ['multiple_enabled' => '1']], ['one', ColumnType::ORGANIZATION]]);
        $options = ['multiple_enabled' => '1', 'index_enabled' => '1'];
        $words = strval(exmtrans('storage_conversion.message_row_too_large_or_json'));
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

        // no screen offers the storage mode (the conversion is off): a new JSON table is not named
        $this->assertStringContainsString('JSON', $words);
        $before = app(\Exceedone\Exment\Services\Storage\ConversionAvailability::class);
        $this->app->instance(\Exceedone\Exment\Services\Storage\ConversionAvailability::class, new \Exceedone\Exment\Services\Storage\UnavailableConversion());
        $this->assertSame(strval(exmtrans('storage_conversion.message_row_too_large')), $add('off'));
        $this->assertStringNotContainsString('JSON', strval(exmtrans('storage_conversion.message_row_too_large')));
        $this->app->instance(\Exceedone\Exment\Services\Storage\ConversionAvailability::class, $before);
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
                // (a JSON table has no column that takes room in the page)
                if ($made !== 'JSON' || $limit !== 'page') {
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
        if ($limit === 'page' && \Exceedone\Exment\Services\Storage\PhysicalSchemaManager::driverFamily() === 'mariadb') {
            $this->markTestSkipped('MariaDB takes up to 374 columns here, and refuses the record that is too large');
        }
        config(['exment.column_index_enabled_count' => 100, 'exment.storage_physical_only' => $made === 'typed columns only']);
        $several = ['multiple_enabled' => '1'];
        $search = ['index_enabled' => '1'];
        $filler = ['bytes' => [ColumnType::ORGANIZATION, $several], 'page' => [ColumnType::TEXT, []], 'indexes' => [ColumnType::INTEGER, $search]][$limit];
        $table = $this->import($made === 'JSON' ? StorageMode::JSON : StorageMode::PHYSICAL, array_merge([['first', ColumnType::INTEGER], ['later', ColumnType::SELECT, self::CHOICES]],
            $limit === 'page' ? array_map(fn ($i) => ["t$i", ColumnType::TEXT], range(1, 170)) : []));
        $db = getDBTableName($table);
        if ($limit === 'indexes') {
            // the row is full before there are 64 (a searched column has an index column of 2,306 bytes): some made by hand
            for ($i = count(\DB::connection()->getSchemaBuilder()->getIndexes($db)); $i < 54; $i++) {
                \DB::statement('create index hand_' . $i . ' on ' . \DB::connection()->getQueryGrammar()->wrapTable($db) . ' (id, created_at)');
            }
        }
        $words = [strval(exmtrans('storage_conversion.message_row_too_large' . ($made === 'JSON' ? '' : '_or_json'))), strval(exmtrans('storage_conversion.message_too_many_indexes'))];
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
        // the search index of a column that is there, and its name in the same save: refused together
        $before = $live();
        $row = fn (): array => (array)\DB::table('custom_columns')->where('custom_table_id', $table->id)->where('column_name', 'later')->first();
        $rowBefore = $row();
        $answer = $try(function () use ($table) {
            $later = $this->column('later', $this->fresh($table->table_name));
            $later->column_view_name = 'renamed';
            $later->setOption('index_enabled', '1')->save();
        });
        $told[] = 'search index later: ' . ($answer === null ? 'added' : 'refused');
        $later = $this->column('later', $this->fresh($table->table_name));
        $this->assertSame($answer === null, boolval($later->index_enabled));
        if ($answer === null) {
            $this->assertSame('renamed', $later->column_view_name);
            $this->assertWhole($this->fresh($table->table_name), $later, $made, 'later');
        } else {
            $this->assertSame($rowBefore, $row(), 'the whole column is as it was, its name too');
            $this->assertContains($answer, $words);
            $this->assertSame($before, $live());
        }
        // an empty number becomes a text: its typed column is dropped first, and no text fits into the page any more
        if ($limit === 'page') {
            $before = $live();
            $answer = $try(function () use ($table) {
                $first = $this->column('first', $this->fresh($table->table_name));
                $first->column_type = ColumnType::TEXT;
                $first->save();
            });
            $this->assertSame($words[0], $answer);
            $this->assertSame(ColumnType::INTEGER, $this->column('first', $this->fresh($table->table_name))->column_type);
            $this->assertSame($before, $live(), 'the typed column of the number is there again');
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
}
