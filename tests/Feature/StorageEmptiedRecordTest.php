<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomForm;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * A record whose last single-valued value is taken away, on a table whose JSON `value` keeps no copy of these columns
 * (StorageState::CLEANED): the JSON of the row is the same before and after ({} or the multi-valued columns), so the
 * save has to see the typed columns. Every way to empty a record (the form, the API, the import, the model, an old
 * revision, a file), the way back (a first value, the trash), and a save that changes nothing: the values, the
 * revisions, updated_at and the events are those of a JSON table and of a table that keeps the copy.
 *
 * ISOLATED test database only; NOT transactional (creates tables, runs DDL).
 */
class StorageEmptiedRecordTest extends ApiTestBase
{
    use IsolatedStorageFixture;

    private const MODES = ['json', 'physical', 'cleaned'];

    /** @var array<string, array<string, array{0: string, 1: array<string, mixed>}>> the tables: name => type, options */
    private const SHAPES = [
        // a table of one column
        'one' => ['text' => [ColumnType::TEXT, []]],
        'types' => [
            'text' => [ColumnType::TEXT, []],
            'int' => [ColumnType::INTEGER, []],
            'dec' => [ColumnType::DECIMAL, ['decimal_digit' => '2']],
            'day' => [ColumnType::DATE, []],
            'sel' => [ColumnType::SELECT, ['select_item' => "a\nb\nc"]],
            'usr' => [ColumnType::USER, []],
        ],
        // a yes / no column is saved as no when it is given nothing: the record is never empty
        'yesno' => ['text' => [ColumnType::TEXT, []], 'yesno' => [ColumnType::YESNO, []]],
        // a multi-valued column that keeps its value: it is in the JSON before and after
        'tags' => ['text' => [ColumnType::TEXT, []], 'tags' => [ColumnType::SELECT, ['select_item' => "a\nb\nc", 'multiple_enabled' => '1']]],
    ];

    private const VALUES = [
        'text' => 'Alpha', 'int' => '12', 'dec' => '1.50', 'day' => '2024-01-02', 'sel' => 'b', 'yesno' => '1', 'usr' => '1', 'tags' => ['a', 'b'],
    ];

    /** @var string|null the token of the API */
    private $token;

    protected function tearDown(): void
    {
        \Carbon\Carbon::setTestNow();
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolatedStorageSetUp();
        config(['queue.default' => 'sync']);
    }

    public function testATableOfOneColumn(): void
    {
        $this->assertTheSameOnEveryTable('one');
    }

    public function testEachTypeOfColumn(): void
    {
        $this->assertTheSameOnEveryTable('types');
    }

    public function testAYesNoColumn(): void
    {
        $this->assertTheSameOnEveryTable('yesno');
    }

    public function testAMultiValuedColumnThatKeepsItsValue(): void
    {
        $this->assertTheSameOnEveryTable('tags');
    }

    /** While the copy is taken out (CLEANING) or written back (REHYDRATING): a row that has no copy. */
    public function testARowWithoutTheCopyWhileTheTableIsConverted(): void
    {
        foreach ([StorageState::CLEANING, StorageState::REHYDRATING] as $state) {
            $table = $this->tableOf('cleaned', 'emc', self::SHAPES['tags']);
            $model = $table->getValueModel();
            $model->setValue(self::VALUES)->save();
            $id = (int)$model->id;
            DB::table('custom_tables')->where('id', $table->id)->update(['storage_state' => $state]);
            $this->assertSame(['tags' => ['a', 'b'], 'text' => 'Alpha'], $this->valueOf($table, $id));
            $this->row($table, $id)->setValue('text', null)->save();
            $this->assertSame(['tags' => ['a', 'b']], $this->valueOf($table, $id), $state);
        }
    }

    /**
     * A value changed to one that looks nearly the same ("01" and "1", "1.10" and "1.1", a space at the end ...), and the
     * same value given again: saved, or not, as on a JSON table.
     */
    public function testAValueThatLooksNearlyTheSame(): void
    {
        $columns = ['name' => [ColumnType::TEXT, []]];
        foreach ($this->nearlyTheSame() as $name => [$type, $options]) {
            $columns[$name] = [$type, $options];
        }
        // an empty date or time given to the model becomes the present one
        \Carbon\Carbon::setTestNow('2026-07-08 09:10:11');
        /** @var array<string, array<string, array<string, mixed>>> $results */
        $results = array_fill_keys(self::MODES, []);
        foreach (self::MODES as $mode) {
            $table = $this->tableOf($mode, 'emn', $columns);
            foreach ($this->nearlyTheSame() as $name => [, , $pairs]) {
                foreach ($pairs as [$from, $to]) {
                    $results[$mode][$name . ' ' . json_encode($from, JSON_UNESCAPED_UNICODE) . ' -> ' . json_encode($to, JSON_UNESCAPED_UNICODE)]
                        = $this->resultOf($table, ['name' => 'x', $name => $from], function (CustomTable $table, int $id) use ($name, $to): void {
                        $this->row($table, $id)->setValue($name, $to)->save();
                    });
                }
            }
        }
        if (getenv('EXMENT_TEST_FACTS')) {
            fwrite(STDERR, "\nFACT near " . json_encode($results) . "\n");
        }
        foreach (self::MODES as $mode) {
            foreach ($results['json'] as $case => $expected) {
                // only the type in the JSON changes: a typed column has none, so nothing is written
                if ($mode === 'cleaned' && in_array($case, ['sel "1" -> 1', 'sels ["1","0"] -> [1,0]'], true)) {
                    $this->assertSame(0, $results[$mode][$case]['updates'], "$mode: $case");
                    $this->assertEquals($expected['value'], $results[$mode][$case]['value'], "$mode: $case");
                    continue;
                }
                $this->assertSame($expected, $results[$mode][$case], "$mode: $case");
            }
        }
    }

    /**
     * The columns and the pairs of values: name => type, options, [from, to]s.
     *
     * @return array<string, array{0: string, 1: array<string, mixed>, 2: array<int, array{0: mixed, 1: mixed}>}>
     */
    private function nearlyTheSame(): array
    {
        $texts = [
            ['01', '1'], ['1', '01'], ['0901234567', '901234567'], ['901234567', '0901234567'], ['1.10', '1.1'], ['1.1', '1.10'],
            ['1e3', '1000'], ['1000', '1e3'], ['a ', 'a'], ['a', 'a '], [' a', 'a'], ['1 ', '1'], ['0', ''], ['0', null], ['', '0'], [null, '0'],
            ['a', 'A'], ['é', 'e'], ['ａ', 'a'], ['１', '1'], ['ア', 'ｱ'], ['1', true], ['1', 1], [1, '1'], ['1.0', '1'], ['+1', '1'], ['-0', '0'],
            ['0x1', '1'], ['null', ''], ['true', '1'], ['2026-01-02', '2026/01/02'], ['01', '01'], ['1e3', '1e3'], ['a ', 'a '], ['1', '1'], ['', ''],
        ];
        $numbers = [
            ['01', '1'], ['1', '01'], ['1', '1'], ['1', 1], ['1000', '1e3'], ['1000', '1,000'], ['0', ''], ['0', null], ['', '0'], [null, '0'], ['1', ' 1'],
            ['1', '1 '], ['1', true], ['-0', '0'], ['1', '１'], ['1.10', '1.1'], ['1.1', '1.10'], ['1', '1.0'], ['1.5', '1.5'], ['12abc', '12'], ['12abc', '12abc'],
        ];
        $days = [
            ['2026-01-02', '2026/01/02'], ['2026-01-02', '2026-1-2'], ['2026/01/02', '2026-01-02'], ['2026-01-02', '2026-01-02'], ['2026-01-02', '2026-01-02 00:00:00'],
            ['2026-01-02', '20260102'], ['2026-01-02', ''], ['2026-01-02', null], ['2026/01/02', '2026/01/02'],
        ];
        $items = "a\nA\na \n1\n01\n1.0\n0\n1000\n1e3\nａ";
        $choices = [['1', '01'], ['01', '1'], ['1.0', '1'], ['1000', '1e3'], ['a', 'A'], ['a', 'a '], ['a', 'ａ'], ['0', ''], ['0', null], ['', '0'], ['1', 1], ['1', '1']];
        $several = [
            [['1', '01'], ['01', '1']], [['1', 'a'], ['01', 'a']], [['a', '1'], ['a', '1']], [['1', '0'], [1, 0]], [['a', 'A'], ['A', 'a']], [['a'], ['a', '1']],
            [['1000'], ['1e3']], [['a'], []], [['a'], null], [['0'], []], [['a', '1'], ['a', '1', null]],
        ];
        $reference = ['select_target_table' => CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL)->id ?? null];
        return [
            'text' => [ColumnType::TEXT, [], $texts],
            'area' => [ColumnType::TEXTAREA, [], array_merge($texts, [["a\n", 'a'], ["a\r\nb", "a\nb"]])],
            'int' => [ColumnType::INTEGER, [], $numbers],
            'dec' => [ColumnType::DECIMAL, ['decimal_digit' => '2'], $numbers],
            'cur' => [ColumnType::CURRENCY, ['currency_symbol' => 'JPY1', 'decimal_digit' => '2'], $numbers],
            'day' => [ColumnType::DATE, [], $days],
            'dt' => [ColumnType::DATETIME, [], array_merge($days, [['2026-01-02 03:04:05', '2026-01-02 03:04:05'], ['2026-01-02 03:04:05', '2026-01-02T03:04:05'], ['2026-01-02 03:04:00', '2026-01-02 03:04']])],
            'time' => [ColumnType::TIME, [], [['03:04:05', '03:04:05'], ['03:04:00', '03:04'], ['03:04', '3:04'], ['03:04', '03:04'], ['03:04:05', ''], ['03:04:05', null], ['00:00:00', '']]],
            'yesno' => [ColumnType::YESNO, [], [['1', true], ['1', 1], ['1', '1'], ['0', ''], ['0', null], ['0', false], ['0', 0], ['1', '01'], ['1', '0']]],
            'sel' => [ColumnType::SELECT, ['select_item' => $items], $choices],
            'sels' => [ColumnType::SELECT, ['select_item' => $items, 'multiple_enabled' => '1'], $several],
            'ref' => [ColumnType::SELECT_TABLE, $reference, [['1', '01'], ['1', 1], [1, '1'], ['1', '1'], ['1', ['1']], ['1', ''], ['1', null], ['1', '2']]],
            'refs' => [ColumnType::SELECT_TABLE, $reference + ['multiple_enabled' => '1'], [[['1', '2'], [1, 2]], [['1', '2'], ['2', '1']], [['1', '2'], ['1', '2']], [['1'], ['01']], [['1'], '1'], [['1'], []]]],
            'usrs' => [ColumnType::USER, ['multiple_enabled' => '1'], [[['1', '2'], [1, 2]], [['1', '2'], ['1', '2']], [['1', '2'], ['2', '1']]]],
            'file' => [ColumnType::FILE, [], [['t/1e3', 't/1e3'], ['t/01', 't/1'], ['t/a', '']]],
            // longer than its typed column: kept in value_original
            'email' => [ColumnType::EMAIL, [], [[str_repeat('m', 300) . '@example.com', str_repeat('m', 300) . '@example.com'], [str_repeat('m', 300) . '1.10', str_repeat('m', 300) . '1.1'], ['a@example.com', 'A@example.com']]],
        ];
    }

    /** A record with an encrypted column: a save that changes nothing writes nothing, a nearly equal value is saved. */
    public function testAnEncryptedColumn(): void
    {
        config(['exment.data_encryption_keys' => 'k1:' . base64_encode(str_repeat('a', 32))]);
        \Exceedone\Exment\Services\Encryption\DataKeys::reset();
        /** @var array<string, array<string, array<string, mixed>>> $results */
        $results = array_fill_keys(self::MODES, []);
        foreach (self::MODES as $mode) {
            $table = $this->tableOf($mode, 'eme', ['name' => [ColumnType::TEXT, []], 'secret' => [ColumnType::TEXT, ['encrypted' => '1']]]);
            foreach ([['01', '01'], ['01', '1'], ['1.10', '1.1'], ['a ', 'a'], ['a', null]] as [$from, $to]) {
                $case = json_encode([$from, $to]);
                $result = $this->resultOf($table, ['name' => '1.10', 'secret' => $from], function (CustomTable $table, int $id) use ($to): void {
                        $this->row($table, $id)->setValue('secret', $to)->save();
                    });
                // the encrypted texts are not the same twice
                unset($result['old'], $result['new']);
                $this->assertSame($to === null ? ['name' => '1.10'] : ['name' => '1.10', 'secret' => $to], $result['value'], "$mode: $case");
                $this->assertSame($from === $to ? 0 : 1, $result['updates'], "$mode: $case");
                $results[$mode][$case] = $result;
            }
            $results[$mode]['other'] = array_diff_key($this->resultOf($table, ['name' => '1.10', 'secret' => 's'], function (CustomTable $table, int $id): void {
                        $this->row($table, $id)->setValue('name', '1.10')->save();
                    }), ['old' => 1, 'new' => 1]);
            $this->assertSame(0, $results[$mode]['other']['updates'], $mode);
        }
        \Exceedone\Exment\Services\Encryption\DataKeys::reset();
        foreach (self::MODES as $mode) {
            $this->assertSame($results['json'], $results[$mode], $mode);
        }
    }

    /** The only file of a record is deleted (the button of the form). */
    public function testTheOnlyFileOfARecordIsDeleted(): void
    {
        foreach (self::MODES as $mode) {
            $table = $this->tableOf($mode, 'emf', ['doc' => [ColumnType::FILE, []]]);
            $path = $table->table_name . '/' . make_uuid();
            $model = $table->getValueModel();
            $model->setValue('doc', $path)->save();
            $id = (int)$model->id;
            $this->assertSame(['doc' => $path], $this->valueOf($table, $id));

            $column = CustomColumn::getEloquent('doc', $table);
            $this->assertInstanceOf(CustomColumn::class, $column);
            $item = $column->column_item;
            $this->assertInstanceOf(\Exceedone\Exment\ColumnItems\CustomColumns\File::class, $item);
            $item->setCustomValue($this->row($table, $id));
            $item->deleteFile($path);
            $this->assertSame([], $this->valueOf($table, $id), "$mode: the file is deleted");
        }
    }

    /**
     * @param string $shape
     */
    private function assertTheSameOnEveryTable(string $shape): void
    {
        $columns = self::SHAPES[$shape];
        $values = array_intersect_key(self::VALUES, $columns);
        $nulls = array_fill_keys(array_keys(array_diff_key($values, ['tags' => 1])), null);
        $rest = array_intersect_key(['tags' => ['a', 'b'], 'yesno' => 0], $values);

        /** @var array<string, array<string, array<string, mixed>>> $results */
        $results = array_fill_keys(self::MODES, []);
        foreach (self::MODES as $mode) {
            $table = $this->tableOf($mode, 'em' . substr($shape, 0, 1), $columns);
            foreach ($this->ways($values, $nulls) as $way => $do) {
                $results[$mode][$way] = $this->resultOf($table, $values, $do);
            }
        }
        if (getenv('EXMENT_TEST_FACTS')) {
            fwrite(STDERR, "\nFACT $shape " . json_encode($results) . "\n");
        }

        foreach ($results['json'] as $way => $expected) {
            if (!in_array($way, ['nothing', 'given nothing', 'form, nothing changed', 'changes discarded', 'api empty text'], true)) {
                $this->assertSame($way === 'model, no saving event' ? array_diff_key($rest, ['yesno' => 1]) : $rest, $expected['value'], "$shape, $way: the JSON table is emptied");
                $this->assertGreaterThan(0, $expected['revisions'], "$shape, $way: a revision");
                $this->assertTrue($expected['touched'], "$shape, $way: updated_at");
            }
        }
        foreach (['nothing', 'given nothing', 'form, nothing changed', 'changes discarded'] as $way) {
            $this->assertSame([0, 0, 0, false], [$results['cleaned'][$way]['revisions'], $results['cleaned'][$way]['updated'], $results['cleaned'][$way]['updates'], $results['cleaned'][$way]['touched']], "$shape: a save that changes nothing writes nothing");
        }
        foreach (['physical', 'cleaned'] as $mode) {
            foreach ($results['json'] as $way => $expected) {
                $result = $results[$mode][$way];
                if ($way === 'form, nothing changed') {
                    // MySQL gives the keys of a JSON in its own order, and a JSON table is then written again with the
                    // same values (as in 7.3); a table without the copy is not
                    unset($expected['touched'], $expected['updated'], $expected['updates'], $result['touched'], $result['updated'], $result['updates']);
                }
                $this->assertSame($expected, $result, "$shape, $mode: $way");
            }
        }
    }

    /**
     * The ways a record is saved: name => function (the table, the id of the record).
     *
     * @param array<string, mixed> $values
     * @param array<string, null> $nulls the single-valued columns, empty
     * @return array<string, \Closure(CustomTable, int): void>
     */
    private function ways(array $values, array $nulls): array
    {
        $texts = array_map(fn () => '', $nulls);
        return [
            'model' => function (CustomTable $table, int $id) use ($nulls) {
                $model = $this->row($table, $id);
                $model->setValue($nulls);
                $this->assertNull($model->getValue('text'), 'read before the save');
                $model->save();
                $this->assertNull($model->getValue('text'), 'read after the save');
            },
            'model, whole value' => function (CustomTable $table, int $id) use ($nulls) {
                $model = $this->row($table, $id);
                $model->value = $nulls;
                $model->save();
            },
            'model, one by one' => function (CustomTable $table, int $id) use ($nulls) {
                foreach (array_keys($nulls) as $name) {
                    $this->row($table, $id)->setValue($name, null)->save();
                }
            },
            // the button of a data update setting, one record or many
            'model, strictly' => function (CustomTable $table, int $id) use ($nulls) {
                $this->row($table, $id)->setValueStrictly($nulls)->save();
            },
            // emptied, filled and emptied by the same instance
            'model, three times' => function (CustomTable $table, int $id) use ($nulls) {
                $model = $this->row($table, $id);
                $model->setValue($nulls)->save();
                $model->setValue('text', 'Beta')->save();
                $this->assertSame('Beta', $this->row($table, $id)->getValue('text'));
                $model->setValue($nulls)->save();
            },
            'model, no saving event' => function (CustomTable $table, int $id) use ($nulls) {
                $model = $this->row($table, $id);
                $model->value = array_diff_key((array)$model->value, $nulls);
                $model->disable_saving_event(true)->save();
                // that save keeps no revision: one more, as the others
                $this->row($table, $id)->setValue('text', 'Beta')->save();
                $this->row($table, $id)->setValue('text', null)->save();
            },
            'old revision' => function (CustomTable $table, int $id) use ($nulls, $values) {
                $this->row($table, $id)->setValue($nulls)->save();
                $empty = $this->row($table, $id)->revisionHistory()->orderByDesc('id')->first();
                $this->assertNotNull($empty);
                // a first value again, and back to the empty record
                $this->row($table, $id)->setValue($values)->save();
                $this->assertSame('Alpha', $this->row($table, $id)->getValue('text'), 'the first values of an empty record');
                $this->row($table, $id)->setRevision($empty->suuid)->restore_revision()->save();
            },
            'trash' => function (CustomTable $table, int $id) use ($nulls) {
                $this->row($table, $id)->setValue($nulls)->save();
                $this->row($table, $id)->delete();
                $trashed = $table->getValueModel()->withTrashed()->find($id);
                $this->assertInstanceOf(CustomValue::class, $trashed);
                $trashed->restore();
                $this->assertNull($this->row($table, $id)->getValue('text'), 'empty after the trash');
                $this->row($table, $id)->setValue('text', 'Beta')->save();
                $this->row($table, $id)->delete();
                $trashed = $table->getValueModel()->withTrashed()->find($id);
                $this->assertInstanceOf(CustomValue::class, $trashed);
                $trashed->restore();
                $this->assertSame('Beta', $this->row($table, $id)->getValue('text'), 'the value after the trash');
                $this->row($table, $id)->setValue($nulls)->save();
            },
            'form' => function (CustomTable $table, int $id) use ($texts) {
                $this->asAdmin();
                $this->get(admin_urls('data', $table->table_name, $id, 'edit'))->assertOk();
                System::clearRequestSession();
                $form = CustomForm::getDefault($table);
                System::clearRequestSession();
                $this->forgetControllers();
                $this->put(admin_urls('data', $table->table_name, $id), ['formid' => $form->suuid, 'value' => $texts]);
            },
            'form, nothing changed' => function (CustomTable $table, int $id) use ($values) {
                $this->asAdmin();
                $this->get(admin_urls('data', $table->table_name, $id, 'edit'))->assertOk();
                System::clearRequestSession();
                $form = CustomForm::getDefault($table);
                System::clearRequestSession();
                $this->forgetControllers();
                $this->put(admin_urls('data', $table->table_name, $id), ['formid' => $form->suuid, 'value' => $values]);
            },
            'api null' => function (CustomTable $table, int $id) use ($nulls) {
                $this->api($table, $id, $nulls);
            },
            'api empty text' => function (CustomTable $table, int $id) use ($texts) {
                $this->api($table, $id, $texts);
            },
            'import' => function (CustomTable $table, int $id) use ($nulls) {
                $names = array_keys($nulls);
                $content = implode(',', array_merge(['id'], array_map(fn ($name) => "value.$name", $names))) . "\n"
                    . implode(',', array_merge(['ID'], $names)) . "\n" . $id . str_repeat(',', count($names)) . "\n";
                $this->asAdmin();
                $this->forgetControllers();
                $this->post(admin_urls('data', $table->table_name, 'import'), [
                    'custom_table_file' => UploadedFile::fake()->createWithContent($table->table_name . '.csv', $content),
                    'select_primary_key' => 'id',
                ])->assertOk()->assertJson(['result' => true]);
            },
            'nothing' => function (CustomTable $table, int $id) {
                $this->row($table, $id)->save();
            },
            'changes discarded' => function (CustomTable $table, int $id) use ($nulls, $values) {
                $model = $this->row($table, $id);
                $model->setValue($nulls)->discardChanges();
                $this->assertSame($values['text'], $model->getValue('text'));
                $model->save();
            },
            'given nothing' => function (CustomTable $table, int $id) use ($values) {
                $model = $this->row($table, $id);
                $model->setValue('text', $values['text'])->save();
            },
        ];
    }

    /**
     * What a way leaves: the value, the revisions, whether updated_at changed, how many "updated" events and UPDATE.
     *
     * @param array<string, mixed> $values
     * @param \Closure(CustomTable, int): void $do
     * @return array<string, mixed>
     */
    private function resultOf(CustomTable $table, array $values, \Closure $do): array
    {
        $table = $this->freshTable($table->table_name);
        $model = $table->getValueModel();
        $model->setValue($values)->save();
        $id = (int)$model->id;
        $db = getDBTableName($table);
        DB::table($db)->where('id', $id)->update(['updated_at' => '2020-01-02 03:04:05']);
        $before = (int)DB::table('revisions')->max('id');

        $counts = new class () {
            public bool $on = true;
            public int $updated = 0;
            public int $updates = 0;
        };
        $model::updated(function () use ($counts) {
            $counts->updated += $counts->on ? 1 : 0;
        });
        DB::listen(function ($query) use ($counts, $db) {
            $counts->updates += $counts->on && preg_match('/^update [`"]?' . $db . '[`"]? /i', $query->sql) ? 1 : 0;
        });
        $do($table, $id);
        $counts->on = false;

        $revisions = DB::table('revisions')->where('id', '>', $before)->where('revisionable_id', $id)->where('revisionable_type', $table->table_name)->orderBy('id')->get();
        $last = $revisions->last();
        return [
            'value' => $this->valueOf($table, $id),
            'revisions' => count($revisions),
            'old' => $last === null ? null : self::sorted($last->old_value),
            'new' => $last === null ? null : self::sorted($last->new_value),
            'touched' => strncmp(strval(DB::table($db)->where('id', $id)->value('updated_at')), '2020-01-02', 10) !== 0,
            'updated' => $counts->updated,
            'updates' => $counts->updates,
        ];
    }

    /**
     * @param mixed $json
     * @return array<string, mixed>
     */
    private static function sorted($json): array
    {
        $value = is_array($json) ? $json : json_decode(strval($json), true);
        $value = is_array($value) ? $value : [];
        ksort($value);
        return $value;
    }

    /**
     * @param array<string, mixed> $value
     */
    private function api(CustomTable $table, int $id, array $value): void
    {
        $this->token = $this->token ?? $this->getAdminAccessToken([ApiScope::VALUE_READ, ApiScope::VALUE_WRITE]);
        System::clearRequestSession();
        $this->forgetControllers();
        $response = $this->withHeaders(['Authorization' => 'Bearer ' . $this->token])
            ->putJson(exment_api_urls('api', 'data', $table->table_name, $id), ['value' => $value]);
        $this->assertContains($response->getStatusCode(), [200, 201], strval($response->getContent()));
        $this->flushHeaders();
        $this->asAdmin();
    }

    /**
     * @param array<string, array{0: string, 1: array<string, mixed>}> $columns
     */
    private function tableOf(string $mode, string $prefix, array $columns): CustomTable
    {
        $name = 'hyb_' . $prefix . substr($mode, 0, 1) . '_' . substr(md5(uniqid('', true)), 0, 6);
        $defines = [];
        foreach ($columns as $column => [$type, $options]) {
            $defines[] = [$column, $type, $options];
        }
        $table = $this->newTable($name, $defines);
        if ($mode !== 'json') {
            $this->toPhysicalRead($table);
        }
        if ($mode === 'cleaned') {
            // an empty table: as after its cleanup
            DB::table('custom_tables')->where('id', $table->id)->update(['storage_state' => StorageState::CLEANED]);
        }
        $this->asAdmin();
        return $this->freshTable($name);
    }

    private function row(CustomTable $table, int $id): CustomValue
    {
        $model = $this->freshTable($table->table_name)->getValueModel()->find($id);
        $this->assertInstanceOf(CustomValue::class, $model);
        return $model;
    }

    /**
     * @return array<string, mixed>
     */
    private function valueOf(CustomTable $table, int $id): array
    {
        return self::sorted($this->row($table, $id)->value);
    }

    /**
     * The routes keep the controller of their first request, with its table.
     */
    private function forgetControllers(): void
    {
        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            $route->controller = null;
        }
    }

    private function asAdmin(): void
    {
        app('auth')->forgetGuards();
        System::clearRequestSession();
        $this->actingAs(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
    }

    private function freshTable(string $name): CustomTable
    {
        System::clearCache();
        System::clearRequestSession();
        $table = CustomTable::getEloquent($name);
        $this->assertInstanceOf(CustomTable::class, $table);
        return $table;
    }
}
