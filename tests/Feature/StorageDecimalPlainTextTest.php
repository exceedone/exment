<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Model\ValueBulkWriter;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;
use Illuminate\Support\Facades\DB;

/**
 * A decimal or currency value is stored and shown as plain decimal text ("0.00005"), never in the exponent form PHP
 * writes a small float in ("5.0E-5"), on a JSON table and on a table reading its typed columns; a value an earlier
 * version stored in the exponent form is shown as plain text without changing the data.
 * ISOLATED test database only; NOT transactional (creates tables, runs DDL).
 */
class StorageDecimalPlainTextTest extends FeatureTestBase
{
    use IsolatedStorageFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolatedStorageSetUp();
    }

    private function decimalTable(): CustomTable
    {
        return $this->newTable('hyb_dec_' . substr(md5((string)microtime(true)), 0, 8), [
            ['dec', ColumnType::DECIMAL, ['decimal_digit' => '8']],
            ['amount', ColumnType::DECIMAL, ['decimal_digit' => '2']],
            ['free', ColumnType::DECIMAL, []],
            ['price', ColumnType::CURRENCY, ['decimal_digit' => '8']],
        ]);
    }

    /**
     * @param array<string, mixed> $value
     */
    private function save(CustomTable $table, array $value): int
    {
        $m = $table->getValueModel();
        $m->setValue($value)->save();
        return (int)$m->id;
    }

    /**
     * The decimal columns of a stored row, by name (MySQL keeps the keys of a JSON in its own order).
     *
     * @param array<string, mixed> $stored
     * @return array<string, mixed>
     */
    private function pick(array $stored): array
    {
        $picked = array_intersect_key($stored, array_flip(['dec', 'amount', 'free', 'price']));
        ksort($picked);
        return $picked;
    }

    /** @return array<string, mixed> the stored JSON of a row */
    private function stored(CustomTable $table, int $id): array
    {
        $json = json_decode((string)DB::table(getDBTableName($table))->where('id', $id)->value('value'), true);
        $this->assertIsArray($json);
        return $json;
    }

    /**
     * @param array<string, string> $expected column => the public value and the text
     */
    private function assertShown(CustomTable $table, int $id, array $expected, string $mode): void
    {
        System::clearCache();
        $model = CustomTable::getEloquent($table->table_name)->getValueModel()->find($id);
        $this->assertNotNull($model);
        $public = $model->value;
        $this->assertIsArray($public);
        foreach ($expected as $column => $text) {
            $this->assertSame($text, $public[$column] ?? null, "$mode: the value of $column");
            $shown = $model->getValue($column, true);
            $this->assertStringNotContainsStringIgnoringCase('e-', (string)$shown, "$mode: the text of $column");
            $this->assertStringContainsString($text, (string)$shown, "$mode: the text of $column");
            $this->assertStringNotContainsStringIgnoringCase('e-', (string)json_encode($model->toArray()['value'] ?? null), "$mode: the API value");
        }
    }

    public function testDecimalsAreStoredAndShownAsPlainTextOnJsonAndPhysicalTables(): void
    {
        $table = $this->decimalTable();
        $small = $this->save($table, ['dec' => '0.00005', 'amount' => '999999999999.99', 'free' => '12.50', 'price' => '0.00000001']);
        $exp = $this->save($table, ['dec' => '5E-5', 'amount' => '-0.004', 'free' => '-0.00012', 'price' => '1.5E-6']);

        // saved as plain decimal text, the digits as they were given (cut after decimal_digit)
        $this->assertSame(['amount' => '999999999999.99', 'dec' => '0.00005', 'free' => '12.5', 'price' => '0.00000001'], $this->pick($this->stored($table, $small)));
        $this->assertSame(['amount' => '0', 'dec' => '0.00005', 'free' => '-0.00012', 'price' => '0.0000015'], $this->pick($this->stored($table, $exp)));

        // what an earlier version stored (Decimal::saving through strval): shown as plain text, the data unchanged
        $legacy = $this->save($table, ['dec' => '1']);
        DB::table(getDBTableName($table))->where('id', $legacy)->update(['value' => json_encode(['dec' => '5.0E-5', 'free' => '1.0E-8', 'price' => '-1.2E-5'])]);
        $legacyShown = ['dec' => '0.00005', 'free' => '0.00000001', 'price' => '-0.000012'];

        $this->assertShown($table, $small, ['dec' => '0.00005', 'price' => '0.00000001'], 'json');
        $this->assertShown($table, $exp, ['dec' => '0.00005', 'free' => '-0.00012'], 'json');
        $this->assertShown($table, $legacy, $legacyShown, 'json');
        $this->assertSame('5.0E-5', $this->stored($table, $legacy)['dec'], 'no data migration');

        // the same on the table reading its typed columns
        $this->toPhysicalRead($table);
        $table = CustomTable::getEloquent($table->table_name);
        $this->assertShown($table, $small, ['dec' => '0.00005', 'price' => '0.00000001'], 'physical');
        $this->assertShown($table, $exp, ['dec' => '0.00005', 'free' => '-0.00012'], 'physical');
        $this->assertShown($table, $legacy, $legacyShown, 'physical');

        // the typed column of a value in the exponent form is its number: the row an earlier version saved (projected by
        // the backfill), and a value written in that form through Exment's projection (set-based write)
        $db = getDBTableName($table);
        $decColumn = CustomColumn::getEloquent('dec', $table);
        $this->assertInstanceOf(CustomColumn::class, $decColumn);
        $pcol = PhysicalNaming::stagingColumn($decColumn);
        $this->assertEquals(0.00005, (float)DB::table($db)->where('id', $legacy)->value($pcol), 'the legacy row');
        ValueBulkWriter::setKey($db, $exp, 'dec', '5.0E-5');
        $this->assertSame('5.0E-5', $this->stored($table, $exp)['dec']);
        $this->assertEquals(0.00005, (float)DB::table($db)->where('id', $exp)->value($pcol), 'written in the exponent form');
        $this->assertShown($table, $exp, ['dec' => '0.00005'], 'physical, exponent form written');

        $new = $this->save($table, ['dec' => '0.00000001', 'free' => '7E-7']);
        $this->assertSame('0.00000001', $this->stored($table, $new)['dec']);
        $this->assertSame('0.0000007', $this->stored($table, $new)['free']);
        $this->assertShown($table, $new, ['dec' => '0.00000001', 'free' => '0.0000007'], 'physical, new');
    }
}
