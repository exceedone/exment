<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Revisionable\Revision;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\Projection;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;
use Illuminate\Support\Facades\DB;

/**
 * Decimal values stored by an earlier version in the exponent form ("5.0E-5") or with more decimal places than the
 * column has, on a table converted to its typed columns: the conversion types them as the same number (0.00005000,
 * the text kept in value_original), a later save of another column keeps them (plain text, all digits), and
 * exment:fix-decimal-notation rewrites them in plain text (the typed column and value_original from it).
 * ISOLATED test database only; NOT transactional (creates tables, runs DDL).
 */
class StorageDecimalStoredExponentTest extends ApiTestBase
{
    use IsolatedStorageFixture;

    /** stored => [column => what a save of another column keeps (and the command writes)] */
    protected const STORED = [
        '5.0E-5' => ['d2' => '0.00005', 'd4' => '0.00005', 'd5' => '0.00005', 'd8' => '0.00005', 'dn' => '0.00005'],
        '1.5E-7' => ['d2' => '0.00000015', 'd4' => '0.00000015', 'd5' => '0.00000015', 'd8' => '0.00000015', 'dn' => '0.00000015'],
        '-2.5E-6' => ['d2' => '-0.0000025', 'd4' => '-0.0000025', 'd5' => '-0.0000025', 'd8' => '-0.0000025', 'dn' => '-0.0000025'],
    ];

    /** stored => the typed column (decimal(22,8)) after the conversion */
    protected const TYPED = [
        '5.0E-5' => '0.00005000',
        '1.5E-7' => '0.00000015',
        '-2.5E-6' => '-0.00000250',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolatedStorageSetUp();
    }

    /**
     * @return array{0: CustomTable, 1: array<string, int>}
     */
    private function convertedTableWithStoredRows(): array
    {
        $table = $this->newTable('hyb_dexp_' . substr(md5((string)microtime(true)), 0, 8), [
            ['text', ColumnType::TEXT, []],
            ['d2', ColumnType::DECIMAL, ['decimal_digit' => '2']],
            ['d4', ColumnType::DECIMAL, ['decimal_digit' => '4']],
            ['d5', ColumnType::DECIMAL, ['decimal_digit' => '5']],
            ['d8', ColumnType::DECIMAL, ['decimal_digit' => '8']],
            ['dn', ColumnType::DECIMAL, []],
        ]);
        $ids = [];
        foreach (array_keys(static::STORED) as $stored) {
            $model = $table->getValueModel();
            $model->setValue(['text' => 'before'])->save();
            $value = ['text' => 'before'];
            foreach (array_keys(static::STORED[$stored]) as $column) {
                $value[$column] = (string)$stored;
            }
            DB::table(getDBTableName($table))->where('id', $model->id)->update(['value' => json_encode($value)]);
            $ids[(string)$stored] = (int)$model->id;
        }
        $this->toPhysicalRead($table);
        System::clearCache();
        $table = CustomTable::getEloquent($table->table_name);
        $this->assertInstanceOf(CustomTable::class, $table);
        return [$table, $ids];
    }

    private function reload(CustomTable $table, int $id): CustomValue
    {
        System::clearRequestSession();
        $model = CustomTable::getEloquent($table->table_name)->getValueModel()->query()->find($id);
        $this->assertInstanceOf(CustomValue::class, $model);
        return $model;
    }

    /**
     * The typed column of every decimal column holds the number; the public value is the same number.
     *
     * @param array<string, int> $ids
     */
    private function assertTypedAndPublic(CustomTable $table, array $ids, string $how): void
    {
        $failures = [];
        foreach ($ids as $stored => $id) {
            $row = (array)DB::table(getDBTableName($table))->where('id', $id)->first();
            $model = $this->reload($table, $id);
            foreach (static::STORED[$stored] as $name => $plain) {
                $column = CustomColumn::getEloquent($name, $table);
                $this->assertInstanceOf(CustomColumn::class, $column);
                $typed = $row[PhysicalNaming::stagingColumn($column)] ?? null;
                if ((string)$typed !== static::TYPED[$stored]) {
                    $failures[] = "{$how}: {$stored} / {$name}: typed " . json_encode($typed);
                }
                $public = array_get($model->value, $name);
                if (\Exceedone\Exment\Services\DecimalText::plain($public) !== $plain) {
                    $failures[] = "{$how}: {$stored} / {$name}: public " . json_encode($public);
                }
            }
        }
        $this->assertSame([], $failures, implode("\n", $failures));
    }

    public function testTheConversionTypesTheExponentFormAsTheSameNumber(): void
    {
        [$table, $ids] = $this->convertedTableWithStoredRows();
        $this->assertTypedAndPublic($table, $ids, 'converted');
    }

    public function testASaveOfAnotherColumnKeepsTheStoredDecimals(): void
    {
        [$table, $ids] = $this->convertedTableWithStoredRows();
        foreach ($ids as $id) {
            $this->reload($table, $id)->setValue('text', 'after')->save();
        }
        $failures = [];
        foreach ($ids as $stored => $id) {
            $model = $this->reload($table, $id);
            $this->assertSame('after', array_get($model->value, 'text'));
            foreach (static::STORED[$stored] as $name => $plain) {
                if (array_get($model->value, $name) !== $plain) {
                    $failures[] = "{$stored} / {$name}: " . json_encode(array_get($model->value, $name));
                }
            }
        }
        $this->assertSame([], $failures, implode("\n", $failures));
        $this->assertTypedAndPublic($table, $ids, 'saved');
    }

    public function testTheCommandRewritesTheExponentFormOnTheConvertedTable(): void
    {
        [$table, $ids] = $this->convertedTableWithStoredRows();
        $this->runFix(['table' => $table->table_name, '--dry-run' => true], 'To rewrite: 3 rows, 15 values.');
        $this->runFix(['table' => $table->table_name], 'Rewritten: 3 rows, 15 values.');

        $failures = [];
        foreach ($ids as $stored => $id) {
            $row = (array)DB::table(getDBTableName($table))->where('id', $id)->first();
            $json = Projection::decode($row['value']) ?? [];
            $original = Projection::decode($row[PhysicalNaming::VALUE_ORIGINAL] ?? null) ?? [];
            $model = $this->reload($table, $id);
            foreach (static::STORED[$stored] as $name => $plain) {
                if (array_key_exists($name, $json) && $json[$name] !== $plain) {
                    $failures[] = "{$stored} / {$name}: json " . json_encode($json[$name]);
                }
                if (array_key_exists($name, $original) && $original[$name] !== $plain) {
                    $failures[] = "{$stored} / {$name}: value_original " . json_encode($original[$name]);
                }
                if (array_get($model->value, $name) !== $plain) {
                    $failures[] = "{$stored} / {$name}: public " . json_encode(array_get($model->value, $name));
                }
            }
        }
        $this->assertSame([], $failures, implode("\n", $failures));
        $this->assertTypedAndPublic($table, $ids, 'rewritten');

        $this->runFix(['table' => $table->table_name], 'Rewritten: 0 rows, 0 values.');
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function runFix(array $arguments, string $expected): void
    {
        $command = $this->artisan('exment:fix-decimal-notation', $arguments);
        $this->assertInstanceOf(\Illuminate\Testing\PendingCommand::class, $command);
        $command->expectsOutputToContain($expected)->assertExitCode(0)->run();
    }

    /**
     * --restore-from-revisions on a converted table: the value a save cut to 0 is given back from the revision before
     * it, in the typed column too (0.00005000), and the public value is the plain text.
     */
    public function testTheCommandRestoresAValueCutToZeroOnTheConvertedTable(): void
    {
        $table = $this->newTable('hyb_drst_' . substr(md5((string)microtime(true)), 0, 8), [
            ['text', ColumnType::TEXT, []],
            ['d2', ColumnType::DECIMAL, ['decimal_digit' => '2']],
        ]);
        $model = $table->getValueModel();
        $model->setValue(['text' => 'cut'])->save();
        $model->revisionHistory()->delete();
        $id = (int)$model->id;
        $old = ['text' => 'cut'];
        foreach ([['text' => 'cut', 'd2' => '5.0E-5'], ['text' => 'cut', 'd2' => '0']] as $no => $value) {
            $revision = new Revision();
            $revision->revisionable_type = $model->getMorphClass();
            $revision->revisionable_id = $id;
            $revision->revision_no = $no + 1;
            $revision->setAttribute('key', 'value');
            $revision->setAttribute('old_value', json_encode($old));
            $revision->setAttribute('new_value', json_encode($value));
            $revision->save();
            $old = $value;
        }
        DB::table(getDBTableName($table))->where('id', $id)->update(['value' => json_encode($old)]);
        $this->toPhysicalRead($table);
        System::clearCache();
        $table = CustomTable::getEloquent($table->table_name);
        $this->assertInstanceOf(CustomTable::class, $table);
        $column = CustomColumn::getEloquent('d2', $table);
        $this->assertInstanceOf(CustomColumn::class, $column);
        $pcol = PhysicalNaming::stagingColumn($column);
        $this->assertSame('0.00000000', (string)DB::table(getDBTableName($table))->where('id', $id)->value($pcol));

        $command = $this->artisan('exment:fix-decimal-notation', ['table' => $table->table_name, '--restore-from-revisions' => true]);
        $this->assertInstanceOf(\Illuminate\Testing\PendingCommand::class, $command);
        $command->expectsOutputToContain("id {$id} d2: restore 0.00005 (revision ")
            ->expectsOutputToContain('Rewritten: 1 rows, 1 values.')
            ->assertExitCode(0)->run();

        $this->assertSame('0.00005000', (string)DB::table(getDBTableName($table))->where('id', $id)->value($pcol));
        $this->assertSame('0.00005', array_get($this->reload($table, $id)->value, 'd2'));
        $this->assertSame('cut', array_get($this->reload($table, $id)->value, 'text'));
    }

    /**
     * A table without the JSON copy (CLEANED): the exponent form is in value_original only, the typed column holds the
     * number (0.00005000). The command writes value_original (the save alone leaves it: the row compares "0.00005"
     * and "5.0E-5" as the same number), and a second run finds nothing.
     */
    public function testTheCommandRewritesValueOriginalOnATableWithoutTheJsonCopy(): void
    {
        $name = 'hyb_dcln_' . substr(md5((string)microtime(true)), 0, 8);
        $table = $this->newTable($name, [
            ['text', ColumnType::TEXT, []],
            ['d2', ColumnType::DECIMAL, ['decimal_digit' => '2']],
            ['d8', ColumnType::DECIMAL, ['decimal_digit' => '8']],
        ]);
        $this->toPhysicalRead($table);
        // test only: an empty table that reads physical put into CLEANED
        DB::table('custom_tables')->where('id', $table->id)->update(['storage_state' => StorageState::CLEANED]);
        System::clearCache();
        System::clearRequestSession();
        $this->assertTrue(TableStorage::fresh($table)->writesWithoutShadow());
        $table = CustomTable::getEloquent($name);
        $this->assertInstanceOf(CustomTable::class, $table);

        $model = $table->getValueModel();
        // a new row is cut to the places of the column (d2: 0): the row as an earlier version left it is written below
        $model->setValue(['text' => 'cleaned'])->save();
        $id = (int)$model->id;
        $db = getDBTableName($table);
        $pcols = [];
        foreach (['d2', 'd8'] as $column_name) {
            $column = CustomColumn::getEloquent($column_name, $table);
            $this->assertInstanceOf(CustomColumn::class, $column);
            $pcols[$column_name] = PhysicalNaming::stagingColumn($column);
        }
        // as an earlier version left it: the exponent form in value_original, the number in the typed column
        DB::table($db)->where('id', $id)->update([
            PhysicalNaming::VALUE_ORIGINAL => json_encode(['d2' => '5.0E-5', 'd8' => '5.0E-5']),
            $pcols['d2'] => '0.00005000',
            $pcols['d8'] => '0.00005000',
        ]);
        foreach ($pcols as $pcol) {
            $this->assertSame('0.00005000', (string)DB::table($db)->where('id', $id)->value($pcol));
        }
        $this->assertSame('5.0E-5', array_get($this->reload($table, $id)->loadedValue(), 'd2'));

        $this->runFix(['table' => $name, '--dry-run' => true], 'To rewrite: 1 rows, 2 values.');
        $this->runFix(['table' => $name], 'Rewritten: 1 rows, 2 values.');

        $original = Projection::decode(DB::table($db)->where('id', $id)->value(PhysicalNaming::VALUE_ORIGINAL)) ?? [];
        foreach (['d2', 'd8'] as $column_name) {
            $this->assertTrue(!array_key_exists($column_name, $original) || $original[$column_name] === '0.00005', (string)json_encode($original));
            $this->assertSame('0.00005000', (string)DB::table($db)->where('id', $id)->value($pcols[$column_name]));
            $this->assertSame('0.00005', array_get($this->reload($table, $id)->value, $column_name));
        }
        $this->assertSame('cleaned', array_get($this->reload($table, $id)->value, 'text'));

        $this->runFix(['table' => $name], 'Rewritten: 0 rows, 0 values.');
    }
}
