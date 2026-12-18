<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Exceptions\StorageConversionException;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\CellConverter;
use Exceedone\Exment\Services\Storage\PhysicalColumnType;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\PublicValueResolver;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Old rows keep numbers, dates and yes/no in the forms older versions or import tools wrote them ("1900.00", "1900",
 * "0.50", "-0", "1.0E-8", 1900, "007", "2026-01-02 00:00:00", true ...). After the conversion (the real backfill) the
 * rows are saved again through the model, the data API and the form: no save is refused as "changed outside Exment"
 * and the values stay as they were.
 *
 * A row whose JSON was rewritten after the conversion in another form of the same value (an SQL that wrote "1900.00"
 * for the typed 1900.00000000) is saved too; a JSON that says another value is still refused (ISS00064 H-07).
 * ISOLATED test database only; NOT transactional (creates tables, runs DDL).
 */
class StorageSameValueOtherFormTest extends FeatureTestBase
{
    use IsolatedStorageFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolatedStorageSetUp();
    }

    /** @return array<int, array{0: string, 1: string, 2: array<string, mixed>}> */
    private function columns(): array
    {
        return [
            ['memo', ColumnType::TEXT, []],
            ['dn', ColumnType::DECIMAL, []],
            ['d2', ColumnType::DECIMAL, ['decimal_digit' => '2']],
            ['d8', ColumnType::DECIMAL, ['decimal_digit' => '8']],
            ['cur', ColumnType::CURRENCY, ['decimal_digit' => '2']],
            ['num', ColumnType::INTEGER, []],
            ['day', ColumnType::DATE, []],
            ['at', ColumnType::DATETIME, []],
            ['flag', ColumnType::YESNO, []],
        ];
    }

    /**
     * The JSON of the old rows, as older versions and import tools left them.
     *
     * @return array<int, array<string, mixed>>
     */
    private function oldRows(): array
    {
        return [
            ['dn' => '1900.00', 'd2' => '1900.00', 'd8' => '1900.00', 'cur' => '1900.00', 'num' => '007', 'day' => '2026-01-02 00:00:00', 'at' => '2026-01-02 10:00', 'flag' => true],
            ['dn' => '1900', 'd2' => '1900', 'd8' => '1900', 'cur' => '1900', 'num' => 7, 'day' => '2026-01-02', 'at' => '2026-01-02 10:00:00', 'flag' => 1],
            ['dn' => '0.50', 'd2' => '0.50', 'd8' => '0.50', 'cur' => '0.50', 'num' => '-0', 'day' => '2026-01-02T00:00:00', 'at' => '2026-01-02T10:00:00', 'flag' => '1'],
            ['dn' => '-0', 'd2' => '-0', 'd8' => '-0', 'cur' => '-0', 'num' => '0012', 'day' => '2026-01-02', 'at' => '2026-01-02 10:00:00', 'flag' => 0],
            ['dn' => '1.0E-8', 'd2' => '1.9E+3', 'd8' => '1.0E-8', 'cur' => '1.9E+3', 'num' => 12, 'day' => '2026-01-02', 'at' => '2026-01-02 10:00:00', 'flag' => false],
            ['dn' => 1900, 'd2' => 1900.5, 'd8' => 0.00000001, 'cur' => 1900, 'num' => '12', 'day' => '2026-01-02', 'at' => '2026-01-02 10:00:00', 'flag' => '0'],
        ];
    }

    /** Rows whose every value the form and the API accept again (the exponent forms are refused by their validation, JSON or not). */
    private function acceptedByTheValidation(int $i): bool
    {
        return $i !== 4 && $i !== 5;
    }

    /**
     * A table with the old rows: saved through Exment, then their JSON set to the old forms while the table is JSON
     * (what an older version left), and converted when $physical.
     *
     * @return array{0: CustomTable, 1: array<int, int>}
     */
    private function tableWithOldRows(bool $physical): array
    {
        $table = $this->newTable('hyb_sv' . ($physical ? 'p' : 'j') . '_' . substr(md5((string)microtime(true)), 0, 8), $this->columns());
        $db = getDBTableName($table);
        $ids = [];
        foreach ($this->oldRows() as $old) {
            $m = $table->getValueModel();
            $m->setValue(['memo' => 'm', 'dn' => '1', 'd2' => '1', 'd8' => '1', 'cur' => '1', 'num' => '1', 'day' => '2020-01-01', 'at' => '2020-01-01 00:00:00', 'flag' => '0'])->save();
            $id = (int)$m->id;
            $json = json_decode((string)DB::table($db)->where('id', $id)->value('value'), true);
            DB::table($db)->where('id', $id)->update(['value' => json_encode(array_merge($json, $old))]);
            $ids[] = $id;
        }
        if ($physical) {
            $this->toPhysicalRead($table);
        }
        System::clearRequestSession();
        return [CustomTable::getEloquent($table->table_name), $ids];
    }

    /** @return array<string, mixed> */
    private function storedJson(CustomTable $table, int $id): array
    {
        return (array)json_decode((string)DB::table(getDBTableName($table))->where('id', $id)->value('value'), true);
    }

    /** @return array<string, mixed> the public value of a row, as Exment reads it */
    private function publicValue(CustomTable $table, int $id): array
    {
        System::clearRequestSession();
        $row = CustomTable::getEloquent($table->table_name)->getValueModel($id);
        $this->assertNotNull($row);
        return (array)$row->value;
    }

    /**
     * The same value (the typed value the conversion gives) of every column but memo.
     *
     * @param array<string, mixed> $value
     * @return array<string, mixed>
     */
    private function typedValues(CustomTable $table, array $value): array
    {
        $out = [];
        foreach ($this->columns() as [$name]) {
            if ($name === 'memo') {
                continue;
            }
            $type = PhysicalColumnType::of(CustomColumn::getEloquent($name, $table));
            $this->assertNotNull($type, $name);
            $out[$name] = isset($value[$name]) ? CellConverter::convertAs($type, $value[$name])->typed() : null;
        }
        return $out;
    }

    /**
     * A request to another table in the same test: the routes keep the controller of the request before (the data
     * controllers take their table when they are made), so the request would go to the table before. A request of a
     * site always has new controllers.
     */
    private function forgetControllers(): void
    {
        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }
    }

    /** The row as stored (JSON, value_original, the typed memo) and the end of the log, for the messages. */
    private function rowState(CustomTable $table, int $id): string
    {
        $row = (array)DB::table(getDBTableName($table))->where('id', $id)->first();
        $memo = PhysicalNaming::stagingColumn(CustomColumn::getEloquent('memo', $table));
        $logs = glob(storage_path('logs/*.log')) ?: [];
        usort($logs, function ($a, $b) {
            return filemtime($b) <=> filemtime($a);
        });
        $log = isset($logs[0]) ? substr((string)file_get_contents($logs[0]), -1500) : '(no log)';
        return 'stored: value ' . ($row['value'] ?? '') . ' / value_original ' . ($row[PhysicalNaming::VALUE_ORIGINAL] ?? '')
            . ' / typed memo ' . ($row[$memo] ?? '') . "\nlog: " . $log;
    }

    public function testOldRowsConvertedByTheBackfillAreSavedThroughTheModel(): void
    {
        [$jsonTable, $jsonIds] = $this->tableWithOldRows(false);
        [$table, $ids] = $this->tableWithOldRows(true);
        foreach ($ids as $i => $id) {
            System::clearRequestSession();
            $row = CustomTable::getEloquent($table->table_name)->getValueModel($id);
            $this->assertTrue($row->storageReadsPhysical());
            $this->assertSame([], PublicValueResolver::divergentColumns($row), "row $i");
            $before = (array)$row->value;
            // the old forms read back as the same values (value_original; a decimal in the exponent form is read
            // as its plain digits, as on a JSON table)
            $this->assertSame($this->typedValues($table, $this->oldRows()[$i]), $this->typedValues($table, $before), "row $i: read as written");

            foreach ([[$jsonTable, $jsonIds[$i]], [$table, $id]] as [$t, $rowId]) {
                System::clearRequestSession();
                CustomTable::getEloquent($t->table_name)->getValueModel($rowId)->setValue('memo', "model $i")->save();
            }
            $after = $this->publicValue($table, $id);
            $this->assertSame("model $i", $after['memo']);
            $this->assertSame($this->publicValue($jsonTable, $jsonIds[$i]), $after, "row $i: the same value as the JSON table after the same save");
            $this->assertSame($this->typedValues($table, $before), $this->typedValues($table, $after), "row $i: every value the same");

            // and saved once more (the row as this save left it)
            System::clearRequestSession();
            CustomTable::getEloquent($table->table_name)->getValueModel($id)->setValue('memo', "again $i")->save();
            $this->assertSame("again $i", $this->publicValue($table, $id)['memo']);
        }
    }

    public function testOldRowsAreSavedThroughTheDataApiAsOnAJsonTable(): void
    {
        [$jsonTable, $jsonIds] = $this->tableWithOldRows(false);
        [$table, $ids] = $this->tableWithOldRows(true);
        foreach ($ids as $i => $id) {
            $statuses = [];
            $answers = [];
            foreach ([[$jsonTable, $jsonIds[$i]], [$table, $id]] as [$t, $rowId]) {
                System::clearRequestSession();
                $this->forgetControllers();
                $response = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
                    ->put(admin_url("webapi/data/{$t->table_name}/{$rowId}"), ['value' => ['memo' => "api $i"]]);
                $statuses[] = $response->getStatusCode();
                $answers[] = $response->getStatusCode() . ' ' . substr((string)$response->getContent(), 0, 600);
            }
            $at = "row $i: JSON table " . $answers[0] . "\nconverted table " . $answers[1] . "\n" . $this->rowState($table, $id);
            $this->assertSame($statuses[0], $statuses[1], "$at\nthe API answers the same on the JSON and the converted table");
            if ($i === 1) {
                $this->assertSame(200, $statuses[0], $at);
            }
            $this->assertSame($this->publicValue($jsonTable, $jsonIds[$i]), $this->publicValue($table, $id), "$at\nthe same value on both tables");
        }
    }

    public function testOldRowsAreSavedThroughTheFormAsOnAJsonTable(): void
    {
        [$jsonTable, $jsonIds] = $this->tableWithOldRows(false);
        [$table, $ids] = $this->tableWithOldRows(true);
        foreach ($ids as $i => $id) {
            if (!$this->acceptedByTheValidation($i)) {
                continue;
            }
            $saved = [];
            $answers = [];
            foreach ([[$jsonTable, $jsonIds[$i]], [$table, $id]] as [$t, $rowId]) {
                $value = $this->publicValue($t, $rowId);
                // the form sends every column back as text
                $sent = ['memo' => "form $i"];
                foreach (['dn', 'd2', 'd8', 'cur', 'num', 'day', 'at'] as $name) {
                    $sent[$name] = is_bool($value[$name]) ? (string)(int)$value[$name] : (string)$value[$name];
                }
                $sent['flag'] = (string)(int)$value['flag'];
                System::clearRequestSession();
                $this->forgetControllers();
                $response = $this->put(admin_url("data/{$t->table_name}/{$rowId}"), ['value' => $sent]);
                $answers[] = $response->getStatusCode() . ' ' . substr((string)$response->getContent(), 0, 300)
                    . ' errors: ' . json_encode(session('errors') ? session('errors')->getMessages() : null);
                $this->assertLessThan(500, $response->getStatusCode(), "row $i ({$t->table_name}): " . end($answers));
                $saved[] = $this->publicValue($t, $rowId)['memo'] === "form $i";
            }
            $at = "row $i: JSON table " . $answers[0] . "\nconverted table " . $answers[1] . "\n" . $this->rowState($table, $id);
            $this->assertSame($saved[0], $saved[1], "$at\nsaved on the converted table as on the JSON table");
            if ($i === 1) {
                $this->assertTrue($saved[0], "$at\nsaved");
            }
            $this->assertSame($this->publicValue($jsonTable, $jsonIds[$i]), $this->publicValue($table, $id), "$at\nthe same value on both tables");
        }
    }

    public function testAJsonRewrittenInAnotherFormOfTheSameValueIsSaved(): void
    {
        [$table, $ids] = $this->tableWithOldRows(true);
        $db = getDBTableName($table);
        // a row written through Exment in canonical forms: no value_original
        $m = $table->getValueModel();
        $m->setValue(['memo' => 'm', 'dn' => '1900', 'd2' => '0.5', 'd8' => '0', 'cur' => '1900', 'num' => '7', 'day' => '2026-01-02', 'at' => '2026-01-02 10:00:00', 'flag' => '1'])->save();
        $id = (int)$m->id;
        // an SQL writes the same values in other forms (the JSON only), in cells without a value_original entry
        // (yes/no is saved as the number 1, which value_original keeps: compared as it is)
        $json = $this->storedJson($table, $id);
        $other = ['dn' => '1900.00', 'd2' => '0.50', 'd8' => '-0', 'cur' => '1.9E+3', 'num' => '007', 'day' => '2026-01-02 00:00:00', 'at' => '2026-01-02 10:00'];
        $kept = (array)json_decode((string)DB::table($db)->where('id', $id)->value(PhysicalNaming::VALUE_ORIGINAL), true);
        $this->assertSame([], array_intersect_key($kept, $other), 'no value_original entry for the cells rewritten');
        DB::table($db)->where('id', $id)->update(['value' => json_encode(array_merge($json, $other))]);

        System::clearRequestSession();
        $row = CustomTable::getEloquent($table->table_name)->getValueModel($id);
        $this->assertSame([], PublicValueResolver::divergentColumns($row));
        $row->setValue('memo', 'saved')->save();
        $after = $this->publicValue($table, $id);
        $this->assertSame('saved', $after['memo']);
        $this->assertSame($this->typedValues($table, $other), $this->typedValues($table, $after), 'every value the same');
        $this->assertSame($this->typedValues($table, $json), $this->typedValues($table, $after));
    }

    /** @return array<string, array{0: string, 1: mixed}> */
    public static function anotherValue(): array
    {
        return [
            'another number' => ['dn', '1900.01'],
            'a number rounded by the conversion' => ['d8', '0.000000001'],
            'another integer' => ['num', '8'],
            'a time in a date column' => ['day', '2026-01-02 10:00:00'],
            'another time' => ['at', '2026-01-02 10:00:01'],
            'fractions of a second' => ['at', '2026-01-02 10:00:00.5'],
            'no' => ['flag', false],
            'not a number' => ['dn', 'abc'],
        ];
    }

    /**
     * @param mixed $value
     */
    #[DataProvider('anotherValue')]
    public function testAJsonThatSaysAnotherValueIsStillRefused(string $name, $value): void
    {
        [$table] = $this->tableWithOldRows(true);
        $db = getDBTableName($table);
        $m = $table->getValueModel();
        $m->setValue(['memo' => 'm', 'dn' => '1900', 'd2' => '0.5', 'd8' => '0', 'cur' => '1900', 'num' => '7', 'day' => '2026-01-02', 'at' => '2026-01-02 10:00:00', 'flag' => '1'])->save();
        $id = (int)$m->id;
        $json = $this->storedJson($table, $id);
        $json[$name] = $value;
        DB::table($db)->where('id', $id)->update(['value' => json_encode($json)]);

        System::clearRequestSession();
        $row = CustomTable::getEloquent($table->table_name)->getValueModel($id);
        $this->assertSame([$name], PublicValueResolver::divergentColumns($row));
        try {
            $row->setValue('memo', 'edited')->save();
            $this->fail('the save must be refused');
        } catch (StorageConversionException $e) {
            $this->assertStringContainsString($name, $e->getMessage());
        }
        $this->assertSame($value, $this->storedJson($table, $id)[$name], 'the change made around Exment is kept');
    }
}
