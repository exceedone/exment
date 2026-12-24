<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\StorageMode;
use Exceedone\Exment\Exceptions\StorageConversionException;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\ConversionAvailability;
use Exceedone\Exment\Services\Storage\EnabledConversion;
use Exceedone\Exment\Services\Storage\NewTableFallback;
use Exceedone\Exment\Services\Storage\NewTableStorage;
use Exceedone\Exment\Services\Storage\PhysicalColumnType;
use Exceedone\Exment\Services\Storage\PhysicalSchemaManager;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Services\TemplateImportExport\TemplateImporter;
use Exceedone\Exment\Tests\Support\IsolatedConversionExecutionProvider;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;

/**
 * The row size limit of MySQL / MariaDB (65,535 bytes) and the new tables with many columns with the search index.
 * Each such column has a generated (VIRTUAL) index column of nvarchar(768); whether those count toward the limit
 * decides whether a table can have its typed columns. The estimate (PhysicalSchemaManager::checkLimits) asks the
 * database (generatedColumnsCountTowardRowSize); these tests measure it on real tables and check that a new table is
 * created as JSON only where the database would refuse its typed columns, and that the administrator sees why.
 * What was measured is printed as "FACT ..." lines (run-storage-tests.sh shows them).
 *
 * ISOLATED test database only (DDL, not transactional): run by tests/Support/run-storage-tests.sh.
 */
class StorageRowSizeLimitTest extends ApiTestBase
{
    /** The types the columns of the wide tables take in turn (numbers, dates, ids of the typed columns, and text). */
    private const TYPES = [
        ColumnType::INTEGER, ColumnType::DATE, ColumnType::DECIMAL, ColumnType::DATETIME, ColumnType::TEXT,
        ColumnType::SELECT, ColumnType::EMAIL, ColumnType::TIME, ColumnType::YESNO, ColumnType::CURRENCY,
    ];

    /** @var array<int, string> tables of raw DDL to drop */
    private array $raw = [];

    protected function setUp(): void
    {
        parent::setUp();
        $c = config('database.connections.' . config('database.default'));
        $legacy = (int)$c['port'] === 3408 && $c['database'] === 'hyb_p1_test';
        if (!($legacy || IsolatedConversionExecutionProvider::guardsPass($this->app)) || !app()->environment('testing')) {
            $this->markTestSkipped('isolated database only');
        }
        if (PhysicalSchemaManager::driverFamily() === 'sqlsrv') {
            $this->markTestSkipped('the row size limit of MySQL / MariaDB');
        }
        $this->app->instance(ConversionAvailability::class, new EnabledConversion());
        config(['queue.default' => 'sync', 'exment.storage_new_table_mode' => 'column', 'exment.column_index_enabled_count' => 200]);
        $this->actingAs(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
        System::clearRequestSession();
    }

    protected function tearDown(): void
    {
        foreach ($this->raw as $table) {
            try {
                DB::statement("DROP TABLE IF EXISTS `$table`");
            } catch (\Throwable $ex) {
                // left in the test database
            }
        }
        parent::tearDown();
    }

    private static function fact(string $text): void
    {
        fwrite(STDERR, "\nFACT " . PhysicalSchemaManager::driverFamily() . ' ' . strval(DB::selectOne('select version() as v')->v ?? '') . ": $text\n");
    }

    /**
     * Create a real table (not temporary) of these column definitions: null when created (and dropped), else the
     * error code of the database.
     *
     * @param array<int, string> $columns
     */
    private function tryCreate(array $columns): ?string
    {
        $name = 'exm_rs_' . substr(md5(uniqid('', true)), 0, 10);
        try {
            DB::statement("CREATE TABLE `$name` (`id` int NOT NULL PRIMARY KEY, `value` json NULL, " . implode(', ', $columns) . ') ENGINE=InnoDB');
        } catch (\Illuminate\Database\QueryException $ex) {
            return PhysicalSchemaManager::dbErrorCode($ex);
        }
        $this->raw[] = $name;
        return null;
    }

    /** @return array<int, string> */
    private static function virtualColumns(int $count, string $charset): array
    {
        $out = [];
        for ($i = 1; $i <= $count; $i++) {
            $out[] = "`g$i` varchar(768) CHARACTER SET $charset GENERATED ALWAYS AS (json_unquote(json_extract(`value`, '$.\"g$i\"'))) VIRTUAL";
        }
        return $out;
    }

    /**
     * Whether VIRTUAL generated columns count toward the 65,535 bytes, measured on a real table, and the answer of the
     * probe the estimate uses (a temporary table) is the same.
     */
    public function testWhetherGeneratedColumnsCountIsWhatTheDatabaseDoes(): void
    {
        // stored columns over the limit: refused everywhere (the limit is there)
        $stored = [];
        for ($i = 1; $i <= 22; $i++) {
            $stored[] = "`s$i` varchar(768) CHARACTER SET utf8mb4 NULL";
        }
        $this->assertSame('mysql:1118', $this->tryCreate($stored), 'stored columns of 67,628 bytes are refused');

        // the same bytes in virtual columns (utf8mb4: the probe), and in the columns Exment makes (nvarchar(768): utf8mb3)
        $virtual = $this->tryCreate(self::virtualColumns(22, 'utf8mb4'));
        $exment = $this->tryCreate(array_map(function ($i) {
            return "`column_g$i` nvarchar(768) GENERATED ALWAYS AS (json_unquote(json_extract(`value`, '$.\"g$i\"'))) VIRTUAL";
        }, range(1, 30)));
        self::fact('22 virtual varchar(768) utf8mb4 (67,628 bytes): ' . ($virtual ?? 'created'));
        self::fact('30 virtual nvarchar(768) as Exment makes them (69,180 bytes in utf8mb3): ' . ($exment ?? 'created'));

        $counts = !is_null($virtual);
        if ($counts) {
            $this->assertSame('mysql:1118', $virtual, 'refused for the row size, not for another reason');
        }
        $this->assertSame($counts, !is_null($exment), 'the columns Exment makes are counted as the probe columns are');

        $probe = PhysicalSchemaManager::probeGeneratedColumnsRowSize();
        self::fact('the probe of the estimate (temporary table): ' . var_export($probe, true));
        $this->assertSame($counts, $probe, 'the probe answers what a real table does');
        PhysicalSchemaManager::forgetGeneratedColumnsAnswer();
        $this->assertSame($counts, PhysicalSchemaManager::generatedColumnsCountTowardRowSize());
        self::fact('virtual generated columns count toward the row size limit: ' . ($counts ? 'yes' : 'no'));
    }

    /**
     * New tables with 25, 40 and 60 columns with the search index: made with typed columns, or made JSON only when
     * the database refuses the typed columns (checked by adding them in one ALTER, which the database does wholly or
     * not at all), and then the table screen and the page of its storage say why.
     */
    public function testNewTablesWithManySearchableColumns(): void
    {
        foreach ([25, 40, 60] as $count) {
            $columns = [];
            for ($i = 1; $i <= $count; $i++) {
                $type = self::TYPES[($i - 1) % count(self::TYPES)];
                $options = ['index_enabled' => '1'];
                if ($type === ColumnType::SELECT) {
                    $options['select_item'] = "a\nb";
                }
                if ($type === ColumnType::CURRENCY) {
                    $options['currency_symbol'] = 'JPY1';
                }
                $columns[] = ['column_name' => "c$i", 'column_view_name' => "c$i", 'column_type' => $type, 'options' => $options];
            }
            $outcome = [];
            foreach ([StorageMode::JSON, StorageMode::PHYSICAL] as $mode) {
                $name = 'hyb_rs' . $count . '_' . $mode[0] . '_' . substr(md5(uniqid('', true)), 0, 6);
                NewTableStorage::takeNotes();
                try {
                    (new TemplateImporter())->setStorageMode($mode)->import(['custom_tables' => [[
                        'table_name' => $name, 'table_view_name' => $name, 'description' => '',
                        'options' => ['search_enabled' => 1], 'custom_columns' => $columns,
                    ]]]);
                    $error = null;
                } catch (\Throwable $ex) {
                    $error = get_class($ex) . ': ' . mb_substr($ex->getMessage(), 0, 200);
                }
                System::clearCache();
                System::clearRequestSession();
                $table = CustomTable::getEloquent($name);
                $outcome[$mode] = ['name' => $name, 'table' => $table, 'error' => $error];
            }
            $json = $outcome[StorageMode::JSON];
            $physical = $outcome[StorageMode::PHYSICAL];
            $jsonOk = $json['table'] instanceof CustomTable && is_null($json['error'])
                && count($json['table']->custom_columns_cache) === $count;
            self::fact("$count searchable columns, JSON table: " . ($jsonOk ? 'created' : 'not created (' . ($json['error'] ?? 'missing') . ')'));

            $table = $physical['table'];
            if (!($table instanceof CustomTable) || !is_null($physical['error']) || count($table->custom_columns_cache) !== $count) {
                // the JSON table could not be made either: the generated index columns alone are over the limit
                $this->assertFalse($jsonOk, "$count: the JSON table was made, the one asked with typed columns not: " . ($physical['error'] ?? 'missing'));
                self::fact("$count searchable columns, asked with typed columns: not created either");
                continue;
            }
            $mode = TableStorage::fresh($table)->mode();
            $plan = app(PhysicalSchemaManager::class)->plan($table);
            self::fact("$count searchable columns, asked with typed columns: $mode (row bytes " . json_encode(array_intersect_key($plan->limits(),
                array_flip(['row_bytes_after', 'row_bytes_generated', 'row_bytes_checked', 'row_bytes_counts_generated']))) . ')');
            if ($mode === StorageMode::PHYSICAL) {
                $this->assertNull(NewTableFallback::note($table), "$count: no note");
                continue;
            }

            // made JSON: only where the database refuses the typed columns
            $refused = $this->addTypedColumnsInOneAlter($table);
            self::fact("$count searchable columns, the typed columns added in one ALTER: " . ($refused ?? 'accepted'));
            $this->assertNotNull($refused, "$count: made JSON though the database takes the typed columns");
            $this->assertSame('mysql:1118', $refused, "$count: refused for the row size");

            // the administrator sees why, on the table screen and on the page of its storage
            $note = NewTableFallback::note($table);
            $this->assertNotNull($note, "$count: the note");
            $this->assertStringContainsString(strval(exmtrans('custom_table.storage_mode_fallback_reasons.row_size_exceeded')), $note);
            $this->get(admin_urls('table', $table->id, 'edit'))->assertOk()->assertSee($note);
            $this->get(admin_url('storage_conversion/' . $table->id))->assertOk()->assertSee($note);
        }
    }

    /**
     * Columns added to a table without the JSON copy until the database refuses one: the screen says why and what to do,
     * in the language of the reader, nothing of the column is kept, and what it says helps (the search index of another
     * column turned off, or a column deleted, makes room).
     */
    public function testAColumnAddedLaterThatDoesNotFitIsRefusedWithWhatToDo(): void
    {
        config(['exment.storage_physical_only' => true, 'queue.default' => 'sync']);
        $name = 'hyb_rsadd_' . substr(md5(uniqid('', true)), 0, 6);
        CustomTable::create(['table_name' => $name, 'table_view_name' => $name, 'options' => []]);
        $fresh = function () use ($name): CustomTable {
            System::clearCache();
            System::clearRequestSession();
            $table = CustomTable::getEloquent($name);
            $this->assertInstanceOf(CustomTable::class, $table);
            return $table;
        };
        $fresh()->createTable();
        $this->assertNull(NewTableStorage::apply($fresh(), StorageMode::PHYSICAL, 1));
        $add = function (string $column) use ($fresh): ?string {
            try {
                CustomColumn::create(['custom_table_id' => $fresh()->id, 'column_name' => $column, 'column_view_name' => $column,
                    'column_type' => ColumnType::FILE, 'options' => ['index_enabled' => '1']]);
                return null;
            } catch (StorageConversionException $ex) {
                $this->assertSame('mysql:1118', $ex->details()['db_error'] ?? null);
                return $ex->reason();
            }
        };
        // long texts with the search index: each has the column it is sorted by (2,306 bytes)
        foreach (['t0', 't1'] as $text) {
            CustomColumn::create(['custom_table_id' => $fresh()->id, 'column_name' => $text, 'column_view_name' => $text, 'column_type' => ColumnType::TEXT, 'options' => ['index_enabled' => '1']]);
        }
        $refused = null;
        for ($made = 0; $made < 40 && is_null($refused); $made++) {
            $refused = $add("f$made");
        }
        $made--;
        self::fact("file columns with the search index a table without the JSON copy takes: $made");
        $this->assertNotNull($refused, 'the limit is reached');
        $this->assertSame(exmtrans('storage_conversion.message_row_too_large_or_json'), $refused);
        $this->assertStringNotContainsString('mysql', $refused);

        // nothing of the refused column is kept
        $table = $fresh();
        $this->assertSame($made + 2, CustomColumn::where('custom_table_id', $table->id)->count());
        // the search index of the long texts turned off makes room (one frees 2,306 bytes, a file column takes 3,074)
        foreach (['t0', 't1'] as $column) {
            /** @var CustomColumn $other */
            $other = CustomColumn::getEloquent($column, $fresh());
            $other->setOption('index_enabled', '0');
            $other->save();
        }
        $this->assertNull($add('after_index_off'));
        // and so does a column deleted
        for ($more = 0, $full = null; $more < 10 && is_null($full); $more++) {
            $full = $add("again$more");
        }
        $this->assertNotNull($full, 'full again');
        CustomColumn::where('custom_table_id', $table->id)->where('column_name', 'f5')->firstOrFail()->delete();
        $this->assertNull($add('after_delete'));
    }

    /**
     * A table made JSON in place of typed columns (22 file columns: typed columns of varchar(768), over the limit on
     * every database) shows why on the table screen and on the page of its storage, in the language of the reader,
     * as long as it stays so; a table made with typed columns shows nothing.
     */
    public function testTheScreensSayWhyATableWasMadeJson(): void
    {
        $name = 'hyb_rsn_' . substr(md5(uniqid('', true)), 0, 6);
        $columns = [];
        for ($i = 1; $i <= 22; $i++) {
            $columns[] = ['column_name' => "f$i", 'column_view_name' => "f$i", 'column_type' => ColumnType::FILE, 'options' => []];
        }
        (new TemplateImporter())->setStorageMode(StorageMode::PHYSICAL)->import(['custom_tables' => [[
            'table_name' => $name, 'table_view_name' => $name, 'description' => '', 'options' => [], 'custom_columns' => $columns,
        ]]]);
        System::clearCache();
        System::clearRequestSession();
        $table = CustomTable::getEloquent($name);
        $this->assertInstanceOf(CustomTable::class, $table);
        $this->assertSame(StorageMode::JSON, TableStorage::fresh($table)->mode());
        $this->assertSame(['row_size_exceeded'], NewTableFallback::reasons($table));
        $note = NewTableFallback::note($table);
        $this->assertNotNull($note);
        $this->assertStringContainsString(strval(exmtrans('custom_table.storage_mode_fallback_kept')), $note);
        $this->get(admin_urls('table', $table->id, 'edit'))->assertOk()->assertSee($note);
        $this->get(admin_url('storage_conversion/' . $table->id))->assertOk()->assertSee($note);

        $small = 'hyb_rss_' . substr(md5(uniqid('', true)), 0, 6);
        (new TemplateImporter())->setStorageMode(StorageMode::PHYSICAL)->import(['custom_tables' => [[
            'table_name' => $small, 'table_view_name' => $small, 'description' => '', 'options' => [],
            'custom_columns' => [['column_name' => 'n', 'column_view_name' => 'n', 'column_type' => ColumnType::INTEGER, 'options' => ['index_enabled' => '1']]],
        ]]]);
        System::clearCache();
        $smallTable = CustomTable::getEloquent($small);
        $this->assertInstanceOf(CustomTable::class, $smallTable);
        $this->assertSame(StorageMode::PHYSICAL, TableStorage::fresh($smallTable)->mode());
        $this->assertNull(NewTableFallback::note($smallTable));
        $this->get(admin_url('storage_conversion/' . $smallTable->id))->assertOk()->assertDontSee('exm-storage-fallback', false);
    }

    /** The column definition of each physical type, as PhysicalColumnType::addTo() makes it on MySQL / MariaDB. */
    private const DEFINITIONS = [
        PhysicalColumnType::MEDIUMTEXT => 'mediumtext NULL',
        PhysicalColumnType::VARCHAR255 => 'varchar(255) NULL',
        PhysicalColumnType::VARCHAR768 => 'varchar(768) NULL',
        PhysicalColumnType::BIGINT => 'bigint NULL',
        PhysicalColumnType::DECIMAL => 'decimal(22,8) NULL',
        PhysicalColumnType::DATE => 'date NULL',
        PhysicalColumnType::TIME => 'time NULL',
        PhysicalColumnType::DATETIME => 'datetime NULL',
        PhysicalColumnType::TINYINT => 'tinyint NULL',
        PhysicalColumnType::UINT => 'int unsigned NULL',
    ];

    /**
     * Add the typed columns the plan would add, and value_original, in ONE ALTER (Laravel adds one column per
     * statement): null when the database takes them (they are dropped again), else its error code. MySQL and MariaDB
     * do an ALTER wholly or not at all.
     */
    private function addTypedColumnsInOneAlter(CustomTable $table): ?string
    {
        $plan = app(PhysicalSchemaManager::class)->plan($table);
        $add = [];
        foreach ($plan->toAdd() as $entry) {
            $add[strval($entry['staging_column'])] = self::DEFINITIONS[strval($entry['physical_type'])];
        }
        $this->assertNotEmpty($add);
        $add[PhysicalNaming::VALUE_ORIGINAL] = 'json NULL';
        $db = DB::connection()->getTablePrefix() . getDBTableName($table);
        $parts = [];
        foreach ($add as $name => $definition) {
            $parts[] = "ADD COLUMN `$name` $definition";
        }
        try {
            DB::statement("ALTER TABLE `$db` " . implode(', ', $parts));
        } catch (\Illuminate\Database\QueryException $ex) {
            return PhysicalSchemaManager::dbErrorCode($ex);
        }
        DB::statement("ALTER TABLE `$db` " . implode(', ', array_map(function ($name) {
            return "DROP COLUMN `$name`";
        }, array_keys($add))));
        return null;
    }
}
