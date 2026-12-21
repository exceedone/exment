<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;

/**
 * Decimal values stored by an earlier version in the exponent form ("5.0E-5", "1.5E-7") or with more decimal places
 * than the column has now: a later save of the row (one that changes another column, by the model or the API) keeps
 * them, in plain text with all their digits. They were cut to the places of the column: 0.00000015 of a 5-place
 * column became 0. exment:fix-decimal-notation rewrites them in plain text.
 * A table made for the test (DDL ends a transaction on MySQL): NOT transactional; the table is removed at the end.
 */
class DecimalStoredExponentTest extends ApiTestBase
{
    /** @var string|null */
    private $tableName;

    /** stored => [column => what a save of another column keeps] */
    protected const STORED = [
        '5.0E-5' => ['d2' => '0.00005', 'd4' => '0.00005', 'd5' => '0.00005', 'd8' => '0.00005', 'dn' => '0.00005', 'cur' => '0.00005'],
        '1.5E-7' => ['d2' => '0.00000015', 'd4' => '0.00000015', 'd5' => '0.00000015', 'd8' => '0.00000015', 'dn' => '0.00000015', 'cur' => '0.00000015'],
        '-2.5E-6' => ['d2' => '-0.0000025', 'd4' => '-0.0000025', 'd5' => '-0.0000025', 'd8' => '-0.0000025', 'dn' => '-0.0000025', 'cur' => '-0.0000025'],
        '1.0E+20' => ['d2' => '100000000000000000000', 'd4' => '100000000000000000000', 'd5' => '100000000000000000000', 'd8' => '100000000000000000000', 'dn' => '100000000000000000000', 'cur' => '100000000000000000000'],
        '0.123456789' => ['d2' => '0.123456789', 'd4' => '0.123456789', 'd5' => '0.123456789', 'd8' => '0.123456789', 'dn' => '0.123456789', 'cur' => '0.123456789'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        System::clearRequestSession();
    }

    protected function tearDown(): void
    {
        if (isset($this->tableName)) {
            $table = CustomTable::where('table_name', $this->tableName)->first();
            if (isset($table)) {
                $table->delete();
            }
        }
        System::clearCache();
        System::clearRequestSession();
        parent::tearDown();
    }

    private function makeTable(): CustomTable
    {
        $this->tableName = 'decexp_' . substr(md5(uniqid('', true)), 0, 8);
        $table = CustomTable::create([
            'table_name' => $this->tableName,
            'table_view_name' => $this->tableName,
        ]);
        System::clearRequestSession();
        /** @var class-string<\Illuminate\Database\Eloquent\Model> $class */
        $class = ltrim(getModelName($table, true), '\\');
        \Illuminate\Database\Eloquent\Relations\Relation::morphMap([$this->tableName => $class]);
        $columns = [
            ['text', ColumnType::TEXT, []],
            ['d2', ColumnType::DECIMAL, ['decimal_digit' => '2']],
            ['d4', ColumnType::DECIMAL, ['decimal_digit' => '4']],
            ['d5', ColumnType::DECIMAL, ['decimal_digit' => '5']],
            ['d8', ColumnType::DECIMAL, ['decimal_digit' => '8']],
            ['dn', ColumnType::DECIMAL, []],
            ['cur', ColumnType::CURRENCY, ['decimal_digit' => '5']],
        ];
        foreach ($columns as [$name, $type, $options]) {
            CustomColumn::create([
                'custom_table_id' => $table->id,
                'column_name' => $name,
                'column_view_name' => $name,
                'column_type' => $type,
                'options' => $options,
            ]);
        }
        System::clearCache();
        System::clearRequestSession();
        $table = CustomTable::getEloquent($this->tableName);
        $this->assertInstanceOf(CustomTable::class, $table);
        return $table;
    }

    /**
     * One row per stored value: every decimal column holds it as an earlier version stored it (written in the database).
     *
     * @return array<string, int> stored => id
     */
    private function storedRows(CustomTable $table): array
    {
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
        return $ids;
    }

    private function reload(CustomTable $table, int $id): CustomValue
    {
        System::clearRequestSession();
        $model = CustomTable::getEloquent($table->table_name)->getValueModel()->query()->withTrashed()->find($id);
        $this->assertInstanceOf(CustomValue::class, $model);
        return $model;
    }

    /**
     * @param array<string, int> $ids
     */
    private function assertKept(CustomTable $table, array $ids, string $how): void
    {
        $failures = [];
        foreach ($ids as $stored => $id) {
            $model = $this->reload($table, $id);
            foreach (static::STORED[$stored] as $column => $expected) {
                $actual = array_get($model->value, $column);
                if ($actual !== $expected) {
                    $failures[] = "{$how}: {$stored} / {$column}: expected {$expected}, got " . json_encode($actual);
                }
            }
        }
        $this->assertSame([], $failures, implode("\n", $failures));
    }

    public function testASaveOfAnotherColumnKeepsTheStoredDecimals(): void
    {
        $table = $this->makeTable();
        $ids = $this->storedRows($table);
        foreach ($ids as $id) {
            $model = $this->reload($table, $id);
            $model->setValue('text', 'after')->save();
        }
        $this->assertKept($table, $ids, 'model');
    }

    public function testAnApiUpdateOfAnotherColumnKeepsTheStoredDecimals(): void
    {
        $table = $this->makeTable();
        $ids = $this->storedRows($table);
        // 1.0E+20 is more than the validation of the column allows (14 digits): the API refuses any update of the row
        unset($ids['1.0E+20']);
        $token =$this->getAdminAccessToken([ApiScope::VALUE_READ, ApiScope::VALUE_WRITE]);
        foreach ($ids as $stored => $id) {
            System::clearRequestSession();
            $response = $this->withHeaders(['Authorization' => "Bearer $token"])
                ->putJson(admin_urls('api', 'data', $table->table_name, $id), ['value' => ['text' => 'after']]);
            $this->assertLessThan(300, $response->getStatusCode(), "{$stored}: " . $response->getContent());
        }
        $this->assertKept($table, $ids, 'api');
    }

    /** The same number given again (the edit form sends the value it shows, in plain text): kept as stored. */
    public function testTheSameNumberGivenAgainIsKept(): void
    {
        $table = $this->makeTable();
        $ids = $this->storedRows($table);
        foreach ($ids as $stored => $id) {
            $model = $this->reload($table, $id);
            $model->setValue(static::STORED[$stored])->setValue('text', 'after')->save();
        }
        $this->assertKept($table, $ids, 'same number');
    }

    /** A value that is changed is cut to the places of the column, as before. */
    public function testAChangedValueIsStillCutToThePlacesOfTheColumn(): void
    {
        $table = $this->makeTable();
        $ids = $this->storedRows($table);
        $model = $this->reload($table, $ids['5.0E-5']);
        $model->setValue(['d2' => '0.123', 'd5' => '0.0000015', 'd8' => '1.5E-7'])->save();
        $model = $this->reload($table, $ids['5.0E-5']);
        $this->assertSame('0.12', array_get($model->value, 'd2'));
        $this->assertSame('0', array_get($model->value, 'd5'));
        $this->assertSame('0.00000015', array_get($model->value, 'd8'));
        // not given again: kept
        $this->assertSame('0.00005', array_get($model->value, 'd4'));
    }

    /** A new row: cut to the places of the column, as before. */
    public function testANewRowIsCutToThePlacesOfTheColumn(): void
    {
        $table = $this->makeTable();
        $model = $table->getValueModel();
        $model->setValue(['d2' => '5.0E-5', 'd5' => '1.5E-7', 'd8' => '1.5E-7', 'dn' => '1.5E-7'])->save();
        $model = $this->reload($table, (int)$model->id);
        $this->assertSame('0', array_get($model->value, 'd2'));
        $this->assertSame('0', array_get($model->value, 'd5'));
        $this->assertSame('0.00000015', array_get($model->value, 'd8'));
        $this->assertSame('0.00000015', array_get($model->value, 'dn'));
    }

    public function testTheCommandRewritesTheExponentFormOnly(): void
    {
        $table = $this->makeTable();
        $ids = $this->storedRows($table);
        $id = $ids['5.0E-5'];
        $before = DB::table(getDBTableName($table))->where('id', $id)->value('updated_at');

        // 4 rows in the exponent form (6 columns each), the plain row is not counted
        $this->runFix(['table' => $table->table_name, '--dry-run' => true], 'To rewrite: 4 rows, 24 values.');
        $raw = json_decode((string)DB::table(getDBTableName($table))->where('id', $id)->value('value'), true);
        $this->assertSame('5.0E-5', $raw['d2']);

        $this->runFix(['table' => $table->table_name], 'Rewritten: 4 rows, 24 values.');
        $failures = [];
        foreach ($ids as $stored => $rowId) {
            $raw = json_decode((string)DB::table(getDBTableName($table))->where('id', $rowId)->value('value'), true);
            foreach (static::STORED[$stored] as $column => $expected) {
                if (($raw[$column] ?? null) !== $expected) {
                    $failures[] = "{$stored} / {$column}: expected {$expected}, got " . json_encode($raw[$column] ?? null);
                }
            }
            $this->assertSame('before', $raw['text']);
        }
        $this->assertSame([], $failures, implode("\n", $failures));
        $this->assertEquals($before, DB::table(getDBTableName($table))->where('id', $id)->value('updated_at'));

        // run again: nothing left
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
}
