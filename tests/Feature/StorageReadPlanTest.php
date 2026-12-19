<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Encryption\DataKeys;
use Exceedone\Exment\Services\Encryption\EncryptedValue;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\PublicValueResolver;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;
use Illuminate\Support\Facades\DB;

/**
 * ISS00064 (2026-12-18): a full CSV export of a converted table (500,000 rows, 20 columns) took 18-19% longer than the
 * same table in JSON, nearly all of it PHP: every row worked out again what is the same for every row of the table
 * (the storage metadata, the typed columns, the encrypted columns). PublicValueResolver::plan() keeps them per table.
 *
 * Here: a table in JSON and the same table converted to typed columns give the same values, for every column type
 * (encrypted, multi-valued, relations, calc, NULL and empty, decimals, values only value_original can give back), and
 * the plan of a table is worked out once for the rows read, however many there are.
 * ISOLATED test database only; NOT transactional (creates tables, runs DDL).
 */
class StorageReadPlanTest extends FeatureTestBase
{
    use IsolatedStorageFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolatedStorageSetUp();
        config(['exment.data_encryption_keys' => 'k1:' . base64_encode(str_repeat('a', 32))]);
        DataKeys::reset();
    }

    protected function tearDown(): void
    {
        config(['exment.data_encryption_keys' => '']);
        DataKeys::reset();
        parent::tearDown();
    }

    /**
     * @return array<int, array{0: string, 1: string, 2: array<string, mixed>}>
     */
    private function readPlanColumnDefs(int $parentId): array
    {
        return [
            ['txt', ColumnType::TEXT, []],
            ['area', ColumnType::TEXTAREA, []],
            ['mail', ColumnType::EMAIL, []],
            ['num', ColumnType::INTEGER, []],
            ['dec', ColumnType::DECIMAL, ['decimal_digit' => '2']],
            ['cur', ColumnType::CURRENCY, ['decimal_digit' => '0']],
            ['calc', ColumnType::DECIMAL, ['decimal_digit' => '2', 'calc_formula' => '${value:num} * 2']],
            ['day', ColumnType::DATE, []],
            ['at', ColumnType::DATETIME, []],
            ['tm', ColumnType::TIME, []],
            ['flag', ColumnType::YESNO, []],
            ['sel', ColumnType::SELECT, ['select_item' => "a\nb\nc"]],
            ['selm', ColumnType::SELECT, ['select_item' => "a\nb\nc", 'multiple_enabled' => '1']],
            ['vt', ColumnType::SELECT_VALTEXT, ['select_item_valtext' => "1,One\n2,Two"]],
            ['ref', ColumnType::SELECT_TABLE, ['select_target_table' => $parentId]],
            ['refm', ColumnType::SELECT_TABLE, ['select_target_table' => $parentId, 'multiple_enabled' => '1']],
            ['usr', ColumnType::USER, []],
            ['secret', ColumnType::TEXT, ['encrypted' => '1']],
        ];
    }

    /** @return array<int, string> */
    private function readPlanColumnNames(): array
    {
        return array_map(function ($c) {
            return $c[0];
        }, $this->readPlanColumnDefs(0));
    }

    /**
     * The same rows in a table: saved through Exment, then a few changed in the database the way only a bypass can
     * (an integer as a number, a decimal not in its canonical form: the values value_original keeps).
     *
     * @param array<int, int> $parentIds
     * @return array<int, int> the ids, in the order written
     */
    private function seedReadPlanRows(CustomTable $table, array $parentIds): array
    {
        $userId = (int)\Exment::getUserId();
        $rows = [
            [
                'txt' => 'Yamada "Taro" <b>', 'area' => "line1\nline2", 'mail' => 'a@example.com', 'num' => '42',
                'dec' => '1234567.89', 'cur' => '1000', 'day' => '2026-12-18', 'at' => '2026-12-18 09:30:15', 'tm' => '09:30:00',
                'flag' => '1', 'sel' => 'b', 'selm' => ['a', 'c'], 'vt' => '2', 'ref' => $parentIds[0],
                'refm' => [$parentIds[0], $parentIds[1]], 'usr' => $userId, 'secret' => 'Suzuki Hanako',
            ],
            ['txt' => 'only text'],
            [
                'txt' => '', 'area' => '', 'mail' => '', 'num' => '0', 'dec' => '0.5', 'cur' => '-3', 'flag' => '0',
                'selm' => [], 'refm' => [], 'secret' => '',
            ],
            ['num' => '-7', 'dec' => '-0.05', 'sel' => 'a', 'selm' => ['b'], 'ref' => $parentIds[1], 'secret' => 'x'],
            [],
        ];
        $ids = [];
        foreach ($rows as $value) {
            $m = $table->getValueModel();
            $m->setValue($value)->save();
            $ids[] = (int)$m->id;
        }
        // values only a bypass path can store; read back as they are
        $db = getDBTableName($table);
        $raw = json_decode((string)DB::table($db)->where('id', $ids[3])->value('value'), true);
        $raw['num'] = 5;
        $raw['dec'] = '0010.50';
        $raw['legacy_key'] = 'kept';
        DB::table($db)->where('id', $ids[3])->update(['value' => json_encode($raw)]);
        return $ids;
    }

    /**
     * A JSON table and the same table converted, with the same rows.
     *
     * @return array{0: CustomTable, 1: CustomTable, 2: array<int, int>, 3: array<int, int>}
     */
    private function buildReadPlanTables(): array
    {
        $suffix = substr(md5((string)microtime(true)), 0, 8);
        $parent = $this->newTable("hyb_rpp_$suffix", [['label', ColumnType::TEXT, []]]);
        $parentIds = [];
        foreach (['P one', 'P two'] as $label) {
            $m = $parent->getValueModel();
            $m->setValue(['label' => $label])->save();
            $parentIds[] = (int)$m->id;
        }
        $json = $this->newTable("hyb_rpj_$suffix", $this->readPlanColumnDefs((int)$parent->id));
        $physical = $this->newTable("hyb_rpx_$suffix", $this->readPlanColumnDefs((int)$parent->id));
        $jsonIds = $this->seedReadPlanRows($json, $parentIds);
        $physicalIds = $this->seedReadPlanRows($physical, $parentIds);
        $this->toPhysicalRead($physical);
        System::clearCache();
        return [CustomTable::getEloquent($json->table_name), CustomTable::getEloquent($physical->table_name), $jsonIds, $physicalIds];
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private function comparable($value)
    {
        if ($value instanceof CustomValue) {
            return ['custom_value', (int)$value->id];
        }
        if ($value instanceof \Illuminate\Support\Collection) {
            return $value->map(function ($v) {
                return $this->comparable($v);
            })->values()->all();
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }
        if (is_object($value)) {
            return get_class($value);
        }
        return $value;
    }

    /**
     * The rows of a table, in the order of their ids.
     *
     * @return array<int, CustomValue>
     */
    private function readPlanRows(CustomTable $table, ?int $limit = null): array
    {
        $query = $table->getValueModel()->query()->orderBy('id');
        if ($limit !== null) {
            $query->limit($limit);
        }
        $rows = [];
        foreach ($query->get() as $row) {
            $this->assertInstanceOf(CustomValue::class, $row);
            $rows[] = $row;
        }
        return $rows;
    }

    public function testAConvertedTableReadsTheSameValuesAsAJsonTable(): void
    {
        [$json, $physical, $jsonIds, $physicalIds] = $this->buildReadPlanTables();
        $jsonRows = $this->readPlanRows($json);
        $physicalRows = $this->readPlanRows($physical);
        $this->assertCount(count($jsonIds), $jsonRows);
        $this->assertCount(count($physicalIds), $physicalRows);

        // the rows of the converted table are read from their typed columns
        $first = $physicalRows[0];
        $this->assertTrue($first->storageReadsPhysical());
        $this->assertFalse($jsonRows[0]->storageReadsPhysical());
        $this->assertArrayHasKey(PhysicalNaming::VALUE_ORIGINAL, $first->getAttributes());
        // the encrypted column is encrypted in the typed column too, and read plain
        $secretColumn = PhysicalNaming::stagingColumn(CustomColumn::getEloquent('secret', $physical));
        $this->assertStringStartsWith(EncryptedValue::PREFIX, (string)$first->getAttributes()[$secretColumn]);
        // the row changed by a bypass keeps its values in value_original
        $this->assertNotNull($physicalRows[3]->getAttributes()[PhysicalNaming::VALUE_ORIGINAL]);

        foreach ($jsonRows as $i => $jsonRow) {
            $physicalRow = $physicalRows[$i];
            $this->assertSame($jsonRow->value, $physicalRow->value, "row $i: the whole value, its keys in the same order");
            foreach ($this->readPlanColumnNames() as $name) {
                $this->assertSame($this->comparable($jsonRow->getValue($name)), $this->comparable($physicalRow->getValue($name)), "row $i, $name");
                $this->assertSame($jsonRow->getValue($name, true), $physicalRow->getValue($name, true), "row $i, $name (the text shown)");
            }
            $this->assertSame([], PublicValueResolver::divergentColumns($physicalRow), "row $i");
            // the JSON shadow of a row written through Exment says the same as its typed columns, for every type
            // (what a later shortcut "read the shadow" would rely on; a type that differs fails here by name)
            $shadow = \Exceedone\Exment\Services\Encryption\EncryptedColumns::decryptValues(
                (array)json_decode((string)$physicalRow->getRawOriginal('value'), true),
                $physical
            );
            foreach ($this->readPlanColumnNames() as $name) {
                $this->assertSame($shadow[$name] ?? null, $physicalRow->value[$name] ?? null, "row $i, $name: the JSON shadow and the typed column");
            }
            // a row with no value at all reads null (in JSON as well), its shadow decodes to []
            $this->assertSame($shadow, $physicalRow->value ?? [], "row $i: the JSON shadow and the value read");
        }

        // the values themselves (not only the same in both)
        $row0 = $physicalRows[0]->value;
        $this->assertSame('Suzuki Hanako', $row0['secret']);
        $this->assertSame(['a', 'c'], $row0['selm']);
        $this->assertSame('42', $row0['num']);
        // calc: a save outside the form does not compute it here; what matters is the same in both (above)
        $row3 = $physicalRows[3]->value;
        $this->assertSame(5, $row3['num']);
        $this->assertSame('0010.50', $row3['dec']);
        $this->assertSame('kept', $row3['legacy_key']);
        $this->assertArrayNotHasKey('day', $physicalRows[1]->value);
    }

    public function testThePlanOfATableIsWorkedOutOnceForAllItsRows(): void
    {
        [, $physical] = $this->buildReadPlanTables();
        // more rows
        for ($i = 0; $i < 20; $i++) {
            $physical->getValueModel()->setValue(['txt' => "row $i", 'num' => (string)$i, 'dec' => "$i.25", 'selm' => ['a'], 'secret' => "s$i"])->save();
        }
        $names = ['txt', 'num', 'dec', 'calc', 'day', 'sel', 'selm', 'flag', 'secret'];

        $counts = [];
        foreach ([3, 25] as $limit) {
            System::clearCache();
            $table = CustomTable::getEloquent($physical->table_name);
            $rows = $this->readPlanRows($table, $limit);
            $this->assertCount($limit, $rows);
            $plans = PublicValueResolver::planBuilds();
            $typed = PublicValueResolver::typedColumnsBuilds();
            foreach ($rows as $row) {
                $this->assertTrue($row->storageReadsPhysical());
                foreach ($names as $name) {
                    $row->getValue($name);
                }
                // a row with no value reads null, as in JSON
                $this->assertTrue(is_array($row->value) || $row->value === null);
            }
            $counts[$limit] = [PublicValueResolver::planBuilds() - $plans, PublicValueResolver::typedColumnsBuilds() - $typed];
        }
        $this->assertLessThanOrEqual(1, $counts[25][0], 'the plan: once for the table, not once per row');
        $this->assertLessThanOrEqual(1, $counts[25][1], 'the typed columns: once for the table, not once per row');
        $this->assertSame($counts[3], $counts[25], '3 rows or 25 rows: the same');

        // a changed list of columns (a column added) gets a new plan, and its rows read it
        $before = PublicValueResolver::planBuilds();
        CustomColumn::create([
            'custom_table_id' => $physical->id,
            'column_name' => 'added',
            'column_view_name' => 'added',
            'column_type' => ColumnType::TEXT,
            'options' => [],
        ]);
        System::clearCache();
        $table = CustomTable::getEloquent($physical->table_name);
        $row = $this->readPlanRows($table, 1)[0];
        $this->assertSame('Suzuki Hanako', $row->getValue('secret'));
        $this->assertSame(1, PublicValueResolver::planBuilds() - $before);
    }

    /** A typed column changed under the JSON is what is read: the rows go through the typed columns. */
    public function testTheTypedColumnIsWhatIsRead(): void
    {
        [, $physical, , $ids] = $this->buildReadPlanTables();
        $numColumn = PhysicalNaming::stagingColumn(CustomColumn::getEloquent('num', $physical));
        DB::table(getDBTableName($physical))->where('id', $ids[0])->update([$numColumn => 43]);
        System::clearCache();
        $table = CustomTable::getEloquent($physical->table_name);
        $row = $table->getValueModel()->query()->findOrFail($ids[0]);
        $this->assertInstanceOf(CustomValue::class, $row);
        $this->assertSame('43', $row->value['num']);
        $this->assertSame('Suzuki Hanako', $row->value['secret']);
    }
}
