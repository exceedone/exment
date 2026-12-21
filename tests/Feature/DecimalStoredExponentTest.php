<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Revisionable\Revision;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\Projection;
use Exceedone\Exment\Services\Storage\ShadowlessRead;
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
            $this->writeStored($table, (int)$model->id, $value);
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
        $raw = $this->storedValue($table, $id);
        $this->assertSame('5.0E-5', $raw['d2']);

        $this->runFix(['table' => $table->table_name], 'Rewritten: 4 rows, 24 values.');
        $failures = [];
        foreach ($ids as $stored => $rowId) {
            $raw = $this->storedValue($table, $rowId);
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

    /**
     * --restore-from-revisions: a 0 that a save cut from "5.0E-5" (the revision before it holds the value) is given
     * back; a 0 a user set from 0.5 is kept; a row whose history does not show the change to 0 is told "cannot
     * restore"; a 0 of a row without any revision is only counted ("0 without history"), listed with --show.
     */
    public function testTheCommandRestoresAValueCutToZeroFromTheRevisions(): void
    {
        $table = $this->makeTable();
        $cut = $this->rowWithHistory($table, 'cut', [
            ['text' => 'cut', 'd2' => '5.0E-5', 'd5' => '1.5E-7'],
            ['text' => 'cut', 'd2' => '0', 'd5' => '0'],
        ]);
        $user = $this->rowWithHistory($table, 'user', [
            ['text' => 'user', 'd2' => '0.5'],
            ['text' => 'user', 'd2' => '0'],
        ]);
        $none = $this->rowWithHistory($table, 'none', [], ['text' => 'none', 'd2' => '0']);
        // the history has the row but not the change to 0 (cleaned up after it)
        $pruned = $this->rowWithHistory($table, 'pruned', [
            ['text' => 'pruned', 'd2' => '0.00005'],
        ], ['text' => 'pruned', 'd2' => '0']);
        $revisionsBefore = Revision::query()->count();
        $updatedBefore = DB::table(getDBTableName($table))->where('id', $cut)->value('updated_at');
        $name = $table->table_name;

        $this->runFixExpecting(['table' => $name, '--restore-from-revisions' => true, '--dry-run' => true], [
            "{$name} id {$cut} d2: restore 0.00005 (revision ",
            "{$name} id {$cut} d5: restore 0.00000015 (revision ",
            "{$name} id {$user} d2: kept 0 (set from \"0.5\" in revision ",
            "{$name} id {$pruned} d2: cannot restore (no revision shows the change to 0)",
            'To rewrite: 1 rows, 2 values.',
            // one expectation for the line: a line is matched to the first expectation it contains
            'Restore from revisions: 2 restored, 1 kept (set to 0 from a value the places do not cut to 0), 1 cannot restore (the history does not show the value before 0), 1 0 without history (cannot tell).',
        ]);
        $this->runFixExpecting(['table' => $name, '--restore-from-revisions' => true, '--dry-run' => true, '--show' => '5'], [
            "{$name} id {$none} d2: 0 without history (cannot tell)",
        ]);
        $this->assertSame('0', $this->rawValue($table, $cut, 'd2'));

        $this->runFixExpecting(['table' => $name, '--restore-from-revisions' => true], [
            'Rewritten: 1 rows, 2 values.',
            'Restore from revisions: 2 restored, 1 kept',
        ]);
        $this->assertSame('0.00005', $this->rawValue($table, $cut, 'd2'));
        $this->assertSame('0.00000015', $this->rawValue($table, $cut, 'd5'));
        $this->assertSame('cut', $this->rawValue($table, $cut, 'text'));
        $this->assertSame('0', $this->rawValue($table, $user, 'd2'));
        $this->assertSame('0', $this->rawValue($table, $none, 'd2'));
        $this->assertSame('0', $this->rawValue($table, $pruned, 'd2'));
        // a quiet save: no revision, updated_at kept
        $this->assertSame($revisionsBefore, Revision::query()->count());
        $this->assertEquals($updatedBefore, DB::table(getDBTableName($table))->where('id', $cut)->value('updated_at'));

        // run again: nothing left to give back
        $this->runFixExpecting(['table' => $name, '--restore-from-revisions' => true], [
            'Rewritten: 0 rows, 0 values.',
            'Restore from revisions: 0 restored, 1 kept',
        ]);
    }

    /**
     * A row whose history holds the values given (each a revision of the whole value, in order) and whose stored value
     * is the last of them (or $current); no history at all when $history is empty.
     *
     * @param array<int, array<string, string>> $history
     * @param array<string, string>|null $current
     */
    private function rowWithHistory(CustomTable $table, string $text, array $history, ?array $current = null): int
    {
        $model = $table->getValueModel();
        $model->setValue(['text' => $text])->save();
        $model->revisionHistory()->delete();
        $old = ['text' => $text];
        $no = 0;
        foreach ($history as $value) {
            $revision = new Revision();
            $revision->revisionable_type = $model->getMorphClass();
            $revision->revisionable_id = $model->id;
            $revision->revision_no = ++$no;
            $revision->setAttribute('key', 'value');
            $revision->setAttribute('old_value', json_encode($old));
            $revision->setAttribute('new_value', json_encode($value));
            $revision->save();
            $old = $value;
        }
        $this->writeStored($table, (int)$model->id, $current ?? $old);
        return (int)$model->id;
    }

    /**
     * @return mixed
     */
    private function rawValue(CustomTable $table, int $id, string $column)
    {
        return $this->storedValue($table, $id)[$column] ?? null;
    }

    /**
     * @param array<string, mixed> $arguments
     * @param array<int, string> $expected
     */
    private function runFixExpecting(array $arguments, array $expected): void
    {
        $command = $this->artisan('exment:fix-decimal-notation', $arguments);
        $this->assertInstanceOf(\Illuminate\Testing\PendingCommand::class, $command);
        foreach ($expected as $text) {
            $command->expectsOutputToContain($text);
        }
        $command->assertExitCode(0)->run();
    }

    /**
     * Write the value of a row as an earlier version stored it: the JSON of a JSON table; on a table that keeps no
     * JSON copy of the single-valued columns (physical only), their typed columns and value_original, as the
     * conversion writes them (Projection), the JSON left as it is.
     *
     * @param array<mixed> $value column name => value
     */
    private function writeStored(CustomTable $table, int $id, array $value): void
    {
        $table = CustomTable::getEloquent($table->table_name);
        $this->assertInstanceOf(CustomTable::class, $table);
        if (!ShadowlessRead::appliesTo($table)) {
            DB::table(getDBTableName($table))->where('id', $id)->update(['value' => json_encode($value)]);
            return;
        }
        $update = [];
        $original = [];
        foreach ($value as $name => $v) {
            $name = (string)$name;
            $column = CustomColumn::getEloquent($name, $table);
            $this->assertInstanceOf(CustomColumn::class, $column);
            $projection = Projection::ofColumn($column, [$name => $v]);
            $update = array_merge($update, $projection->typed());
            $original = array_merge($original, $projection->original());
        }
        $update[PhysicalNaming::VALUE_ORIGINAL] = count($original) > 0 ? json_encode($original) : null;
        DB::table(getDBTableName($table))->where('id', $id)->update($update);
    }

    /**
     * The value of a row as it is stored (CustomValue::loadedValue: the JSON; on a table without the JSON copy,
     * completed from the typed columns and value_original).
     *
     * @return array<string, mixed>
     */
    private function storedValue(CustomTable $table, int $id): array
    {
        return $this->reload($table, $id)->loadedValue() ?? [];
    }
}
