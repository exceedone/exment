<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Model\ColumnQueryKey;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Model\ValueBulkWriter;
use Exceedone\Exment\Services\Dashboard\ColumnOptions;
use Exceedone\Exment\Services\Encryption\ColumnConverter;
use Exceedone\Exment\Services\Encryption\DataKeyCheck;
use Exceedone\Exment\Services\Encryption\DataKeys;
use Exceedone\Exment\Services\Encryption\EncryptedColumns;
use Exceedone\Exment\Services\Encryption\EncryptedValue;
use Exceedone\Exment\Services\Storage\PhysicalColumnLifecycle;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\ShadowFreeRows;
use Exceedone\Exment\Services\Storage\ShadowlessQuery;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Services\Storage\ValueKey;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;
use Exceedone\Exment\Tests\TestDefine;
use Exceedone\Exment\Validator\EncryptedMaskRule;
use Illuminate\Support\Facades\DB;

/**
 * The readers of a table whose JSON `value` keeps no copy of the single-valued columns (StorageState::CLEANED) give
 * the same answers as on a table that reads physical with the copy (PHYSICAL_READ): the SQL keys of a column (the JSON
 * path of ValueKey and ColumnQueryKey::json, getQueryKey, getQueryKeyFor of every purpose, the index column of a read,
 * ColumnQueryKey::index*), the partial selects that read `value` (ShadowlessQuery::valueSelectColumns), the value a row
 * was loaded with (CustomValue::loadedValue), the rows read without the model (ShadowFreeRows::storedValue), whether a
 * column holds values (PhysicalColumnLifecycle::holdsValues) and the set-based write of one key read back by its key.
 * On the table with the copy every key is the one of before (the JSON path, the index column).
 *
 * No code enters CLEANED yet: the test puts the table there itself (toCleaned()), right after it reads physical,
 * before it has rows (as StorageShadowFreeWriteTest).
 * ISOLATED test database only; NOT transactional (creates tables, runs DDL).
 */
class StorageShadowlessReadersTest extends ApiTestBase
{
    use IsolatedStorageFixture;

    /** @var array<string, array{0: string, 1: array<string, mixed>}> name => type, options (single-valued) */
    private const SINGLE = [
        'text' => [ColumnType::TEXT, []],
        'code' => [ColumnType::TEXT, ['index_enabled' => '1']],
        'int' => [ColumnType::INTEGER, []],
        'num' => [ColumnType::INTEGER, ['index_enabled' => '1']],
        'day' => [ColumnType::DATE, []],
        'sel' => [ColumnType::SELECT, ['select_item' => "a\nb\nc"]],
        'usr' => [ColumnType::USER, []],
        'empty' => [ColumnType::TEXT, []],
    ];

    /** @var array<string, array{0: string, 1: array<string, mixed>}> the multi-valued column: stays in the JSON */
    private const MULTI = [
        'tags' => [ColumnType::SELECT, ['select_item' => "a\nb\nc", 'multiple_enabled' => '1']],
    ];

    /** @var array<int, array<string, mixed>> the rows of both tables ('empty' is never given a value) */
    private const ROWS = [
        ['text' => 'Alpha', 'code' => 'C-1', 'int' => 3, 'num' => 30, 'day' => '2024-01-02', 'sel' => 'a', 'usr' => 1, 'tags' => ['a', 'b']],
        ['text' => 'Beta', 'code' => 'C-2', 'int' => 1, 'num' => 10, 'day' => '2024-03-04', 'sel' => 'b', 'usr' => 2, 'tags' => ['b']],
        ['text' => 'alpha', 'code' => 'c-1', 'int' => 2, 'num' => 20, 'sel' => 'b', 'tags' => ['c']],
        ['code' => 'C-3', 'int' => 5],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolatedStorageSetUp();
        config(['queue.default' => 'sync']);
    }

    /**
     * Every key of a single-valued column finds, sorts and counts the same rows on both tables; on the table without
     * the copy every key is its typed column, on the other the key of before.
     */
    public function testTheKeysOfAColumnFindTheSameRows(): void
    {
        $tables = $this->filledTables('hyb_srk_');
        foreach ($tables as $mode => $table) {
            foreach (array_keys(self::SINGLE) as $name) {
                $column = $this->column($table, $name);
                $pcol = PhysicalNaming::stagingColumn($column);
                $keys = [
                    'ValueKey' => ValueKey::of($table, $name),
                    'ValueKey by name' => ValueKey::of($table->table_name, $name),
                    'ColumnQueryKey::json' => ColumnQueryKey::json($column, $table)->expression(),
                    'getQueryKey' => $column->getQueryKey(),
                    'getQueryKeyWithoutAlter' => $column->getQueryKeyWithoutAlter(),
                    'indexIfPresent' => ColumnQueryKey::indexIfPresent($column, getDBTableName($table))->expression(),
                ];
                if ($column->index_enabled) {
                    $keys['getIndexQueryKey'] = $column->getIndexQueryKey(false);
                    $keys['ColumnQueryKey::indexWithoutDdl'] = ColumnQueryKey::indexWithoutDdl($column)->expression();
                    $keys['ColumnQueryKey::index'] = ColumnQueryKey::index($column)->expression();
                }
                foreach ($keys as $label => $key) {
                    if ($mode === 'cleaned') {
                        $this->assertTrue(str_starts_with($key, $pcol), "$label of $name: the typed column ($key)");
                    } elseif (in_array($name, ['int', 'num', 'day', 'usr'], true)) {
                        // a text column of a table that reads physical may be on its typed column too (PhysicalTextSearch,
                        // exment.storage_text_on_pcol): only the other types are sure to keep the key of before here
                        $this->assertStringNotContainsString(PhysicalNaming::STAGING_PREFIX, $key, "$label of $name: the key of before");
                    }
                }
            }
        }

        $physical = $tables['physical'];
        $cleaned = $tables['cleaned'];
        $cases = [
            ['text', 'Alpha'], ['text', 'alpha'], ['text', 'Gamma'],
            ['code', 'C-1'], ['code', 'C-3'],
            ['int', 2], ['int', '5'], ['num', 30],
            ['day', '2024-03-04'],
            ['sel', 'b'], ['usr', 1], ['usr', '2'],
        ];
        foreach ($cases as [$name, $search]) {
            $this->assertSame(
                $this->rowsWhere($physical, fn ($t) => ValueKey::of($t, $name), $search),
                $this->rowsWhere($cleaned, fn ($t) => ValueKey::of($t, $name), $search),
                "ValueKey $name = $search"
            );
            foreach ([CustomColumn::QUERY_PURPOSE_GENERAL, CustomColumn::QUERY_PURPOSE_LOOKUP, CustomColumn::QUERY_PURPOSE_UNIQUE] as $purpose) {
                $this->assertSame(
                    $this->rowsWhere($physical, fn ($t) => $this->column($t, $name)->getQueryKeyFor($purpose), $search),
                    $this->rowsWhere($cleaned, fn ($t) => $this->column($t, $name)->getQueryKeyFor($purpose), $search),
                    "getQueryKeyFor($purpose) $name = $search"
                );
            }
        }

        foreach (array_keys(self::SINGLE) as $name) {
            // empty / not empty
            $this->assertSame(
                $this->idsOf($physical, $physical->getValueModel()->query()->whereNull($this->column($physical, $name)->getQueryKeyFor(CustomColumn::QUERY_PURPOSE_NULL_CHECK))),
                $this->idsOf($cleaned, $cleaned->getValueModel()->query()->whereNull($this->column($cleaned, $name)->getQueryKeyFor(CustomColumn::QUERY_PURPOSE_NULL_CHECK))),
                "$name is empty"
            );
            // the order of a sort (the id after it, for the rows of the same value)
            $this->assertSame(
                $this->sorted($physical, $name),
                $this->sorted($cleaned, $name),
                "sorted by $name"
            );
        }
        $this->assertCount(count(self::ROWS), $this->idsOf($cleaned, $cleaned->getValueModel()->query()->whereNull($this->column($cleaned, 'empty')->getQueryKey())));
        $this->assertSame([1], $this->rowsWhere($cleaned, fn ($t) => ValueKey::of($t, 'text'), 'Alpha'), 'the text compares as the JSON path (binary)');
        $this->assertSame([], $this->rowsWhere($cleaned, fn ($t) => ValueKey::of($t, 'text'), 'Gamma'));

        // the index column of a read (the API query-column, the calendar, the mail logs, ...): the indexed columns
        foreach ([['code', 'C-2'], ['num', 10]] as [$name, $search]) {
            $this->assertSame(
                $this->rowsWhere($physical, fn ($t) => ColumnQueryKey::index($this->column($t, $name))->expression(), $search),
                $this->rowsWhere($cleaned, fn ($t) => ColumnQueryKey::index($this->column($t, $name))->expression(), $search),
                "ColumnQueryKey::index $name = $search"
            );
            $this->assertSame([2], $this->rowsWhere($cleaned, fn ($t) => $this->column($t, $name)->getIndexQueryKey(), $search), "getIndexQueryKey $name");
        }

        // a sum of a number
        $this->assertEquals(11, $physical->getValueModel()->query()->sum($this->column($physical, 'int')->getQueryKeyFor(CustomColumn::QUERY_PURPOSE_CAST)));
        $this->assertEquals(11, $cleaned->getValueModel()->query()->sum($this->column($cleaned, 'int')->getQueryKeyFor(CustomColumn::QUERY_PURPOSE_CAST)));
        // the user column as a list of users (whereInArrayString, the "contains" purpose)
        foreach ([1, 2] as $user) {
            $this->assertSame($this->containsUser($physical, $user), $this->containsUser($cleaned, $user), "user $user");
            $this->assertSame([$user], $this->containsUser($cleaned, $user), "user $user");
        }
        // the multi-valued column stays in the JSON on both
        $this->assertStringStartsWith('value->', ValueKey::of($cleaned, 'tags'));
        $this->assertSame(
            $this->idsOf($physical, $physical->getValueModel()->query()->whereJsonContains(ValueKey::of($physical, 'tags'), 'b')),
            $this->idsOf($cleaned, $cleaned->getValueModel()->query()->whereJsonContains(ValueKey::of($cleaned, 'tags'), 'b'))
        );
    }

    /**
     * A select of `value` with the columns valueSelectColumns() adds reads the whole value; the value a row was loaded
     * with (loadedValue) and a row read without the model (ShadowFreeRows) are the same on both tables.
     */
    public function testPartialSelectsAndTheValueAsLoadedAreTheSame(): void
    {
        $tables = $this->filledTables('hyb_srp_');
        $this->assertSame([], ShadowlessQuery::valueSelectColumns($tables['physical']), 'nothing added on a table with the copy');
        $this->assertContains(PhysicalNaming::VALUE_ORIGINAL, ShadowlessQuery::valueSelectColumns($tables['cleaned']));

        /** @var array{physical: array<int, array<mixed>>, cleaned: array<int, array<mixed>>} $values */
        $values = ['physical' => [], 'cleaned' => []];
        /** @var array{physical: array<int, array<mixed>>, cleaned: array<int, array<mixed>>} $loaded */
        $loaded = ['physical' => [], 'cleaned' => []];
        /** @var array{physical: array<int, array<mixed>>, cleaned: array<int, array<mixed>>} $stored */
        $stored = ['physical' => [], 'cleaned' => []];
        foreach ($tables as $mode => $table) {
            $table = $this->freshTable($table->table_name);
            $select = array_merge(['id', 'value'], ShadowlessQuery::valueSelectColumns($table));
            foreach ($table->getValueModel()->query()->select($select)->orderBy('id')->get() as $model) {
                /** @var CustomValue $model */
                $value = $model->value;
                $value = is_array($value) ? $value : [];
                ksort($value);
                $values[$mode][] = $value;

                // the value in memory changed: loadedValue() is the value as saved
                $model->setValue('text', 'Changed in memory');
                $was = $model->loadedValue() ?? [];
                ksort($was);
                $loaded[$mode][] = $was;
                $this->assertNotSame('Changed in memory', $was['text'] ?? null, "$mode: the value as loaded");
            }
            $db = getDBTableName($table);
            foreach (DB::table($db)->orderBy('id')->get(array_merge(['id'], ShadowFreeRows::valueColumns($table, $db))) as $row) {
                $value = ShadowFreeRows::storedValue($table, $row) ?? [];
                ksort($value);
                $stored[$mode][] = $value;
            }
        }
        $this->assertCount(count(self::ROWS), $values['cleaned']);
        // the same values (a number may be held as 3 in one JSON and "3" in the other: compared as text)
        $this->assertSame($this->plain($values['physical']), $this->plain($values['cleaned']), 'the value of a partial select');
        $this->assertSame($this->plain($loaded['physical']), $this->plain($loaded['cleaned']), 'the value as loaded');
        $this->assertSame($this->plain($stored['physical']), $this->plain($stored['cleaned']), 'the rows read without the model');
        $this->assertSame('Alpha', $values['cleaned'][0]['text'] ?? null);
        $this->assertSame('Alpha', $stored['cleaned'][0]['text'] ?? null);

        // without the columns added, the table without the copy does not read a value from the JSON alone
        $cleaned = $this->freshTable($tables['cleaned']->table_name);
        $raw = json_decode((string)DB::table(getDBTableName($cleaned))->orderBy('id')->value('value'), true);
        $this->assertArrayNotHasKey('text', is_array($raw) ? $raw : [], 'no JSON copy');
    }

    /**
     * Whether a column holds values (a change of its type is refused then): the typed column of a table without the
     * copy is looked at; a column without a value holds none on both.
     */
    public function testHoldsValuesLooksAtTheTypedColumn(): void
    {
        $tables = $this->filledTables('hyb_srh_');
        $lifecycle = app(PhysicalColumnLifecycle::class);
        foreach ($tables as $mode => $table) {
            $table = $this->freshTable($table->table_name);
            $this->assertTrue($lifecycle->holdsValues($table, 'text'), "$mode: text holds values");
            $this->assertTrue($lifecycle->holdsValues($table, 'day'), "$mode: day holds values");
            $this->assertTrue($lifecycle->holdsValues($table, 'tags'), "$mode: tags holds values");
            $this->assertFalse($lifecycle->holdsValues($table, 'empty'), "$mode: empty holds none");
        }
    }

    /**
     * One key written set-based (ValueBulkWriter::setKey, as the progress of a safety check send) is found by its key
     * and read back by the model the same on both tables.
     */
    public function testASetBasedWriteIsReadByItsKey(): void
    {
        $tables = $this->filledTables('hyb_srs_');
        /** @var array{physical: array<int, array<int, int>>, cleaned: array<int, array<int, int>>} $found */
        $found = ['physical' => [], 'cleaned' => []];
        foreach ($tables as $mode => $table) {
            $table = $this->freshTable($table->table_name);
            $first = $table->getValueModel()->query()->orderBy('id')->value('id');
            ValueBulkWriter::setKey(getDBTableName($table), $first, 'int', 42);
            ValueBulkWriter::setKey(getDBTableName($table), $first, 'text', 'Set');
            $table = $this->freshTable($table->table_name);
            $found[$mode] = [
                $this->rowsWhere($table, fn ($t) => ValueKey::of($t, 'int'), 42),
                $this->rowsWhere($table, fn ($t) => ValueKey::of($t, 'text'), 'Set'),
            ];
            $model = $table->getValueModel()->find($first);
            $this->assertInstanceOf(CustomValue::class, $model);
            $this->assertEquals(42, $model->getValue('int'), "$mode: the value written");
            $this->assertSame('Set', $model->getValue('text'), "$mode: the value written");
        }
        $this->assertSame([[1], [1]], $found['physical']);
        $this->assertSame($found['physical'], $found['cleaned']);
        $raw = json_decode((string)DB::table(getDBTableName($tables['cleaned']))->orderBy('id')->value('value'), true);
        $this->assertArrayNotHasKey('int', is_array($raw) ? $raw : [], 'no JSON copy after the write');
    }

    /**
     * The keys used as names on a table without the copy: getQueryKey / getQueryKeyWithoutAlter / ColumnQueryKey::index
     * and indexWithoutDdl give the plain name of the typed column, which is also the attribute of a loaded row (the
     * safety check list shows the row by it, the calendar of the API reads its dates back by it) - but getQueryKey of a
     * text without the search index, which compares as `value->column` (and is no name of an attribute, as that is not;
     * StorageLetterCaseTest); the options and
     * bounds of a dashboard filter (ColumnOptions) are the same on both tables.
     */
    public function testTheKeysUsedAsNamesAndTheDashboardOptions(): void
    {
        $tables = $this->filledTables('hyb_srn_');
        $cleaned = $this->freshTable($tables['cleaned']->table_name);
        $physical = $this->freshTable($tables['physical']->table_name);
        $first = $cleaned->getValueModel()->query()->orderBy('id')->first();
        $this->assertInstanceOf(CustomValue::class, $first);
        foreach (['text' => 'Alpha', 'code' => 'C-1', 'int' => '3', 'num' => '30', 'day' => '2024-01-02', 'sel' => 'a', 'usr' => '1'] as $name => $expected) {
            $column = $this->column($cleaned, $name);
            $pcol = PhysicalNaming::stagingColumn($column);
            foreach ([
                'getQueryKey' => $column->getQueryKey(),
                'getQueryKeyWithoutAlter' => $column->getQueryKeyWithoutAlter(),
                'ColumnQueryKey::indexWithoutDdl' => ColumnQueryKey::indexWithoutDdl($column)->expression(),
            ] as $label => $key) {
                if (!$column->index_enabled && str_starts_with($label, 'getQueryKey')
                    && \Exceedone\Exment\Services\Storage\PhysicalTextSearch::isTextType(\Exceedone\Exment\Services\Storage\PhysicalColumnType::of($column))) {
                    $this->assertSame(\Exceedone\Exment\Services\Storage\PhysicalTextSearch::binary($pcol), $key, "$label of $name");
                    continue;
                }
                $this->assertSame($pcol, $key, "$label of $name: the plain name of the typed column");
                $this->assertSame($expected, substr(strval($first->{$key}), 0, strlen($expected)), "$label of $name: the attribute of the row");
            }
            if ($name === 'day') {
                // the calendar of the API: the query column and the attribute read back
                $key = ColumnQueryKey::index($column)->expression();
                $this->assertSame($pcol, $key);
                $this->assertSame('2024-01-02', substr(strval($first->{$key}), 0, 10));
            }
        }

        // (texts that differ in their letter case only: StorageLetterCaseTest)
        foreach (['int', 'num', 'day'] as $name) {
            $this->assertEquals(
                ColumnOptions::bounds($physical, $this->column($physical, $name)),
                ColumnOptions::bounds($cleaned, $this->column($cleaned, $name)),
                "the bounds of $name"
            );
        }
        foreach (['sel', 'int', 'usr'] as $name) {
            $this->assertEquals(
                ColumnOptions::distinct($physical, $this->column($physical, $name)),
                ColumnOptions::distinct($cleaned, $this->column($cleaned, $name)),
                "the options of $name"
            );
        }
        $this->assertNotEmpty(ColumnOptions::distinct($cleaned, $this->column($cleaned, 'sel'))['options']);
    }

    /**
     * An encrypted column of a table without the copy: the encrypted value is in its typed column, and the masked
     * value the form shows is accepted as "not changed" (EncryptedMaskRule); the ids of the keys used by the stored
     * values are found there (DataKeyCheck::usedIds), the row read without the model is encrypted as on the other
     * table (ShadowFreeRows).
     */
    public function testAnEncryptedColumnIsReadFromTheTypedColumn(): void
    {
        config(['exment.data_encryption_keys' => 'k1:' . base64_encode(str_repeat('a', 32))]);
        DataKeys::reset();
        try {
            $columns = [['secret', ColumnType::TEXT, ['encrypted' => '1']], ['plain', ColumnType::TEXT, []]];
            // the table without the copy first, alone: the ids of the keys are found in it, not in the other table
            $cleaned = $this->cleanedTable('hyb_sre_c', $columns);
            /** @var CustomValue $model */
            $model = $cleaned->getValueModel();
            $model->setValue(['secret' => 'Yamada Taro', 'plain' => 'x'])->save();
            $cleanedId = (int)$model->id;
            // the revisions hold the encrypted value too: without them, only the typed column has it
            DB::table('revisions')->where('revisionable_type', ColumnConverter::morphClass($cleaned))->delete();
            $this->assertSame(['k1'], DataKeyCheck::usedIds(), 'the id of the key in the typed column');

            $physical = $this->physicalTable('hyb_sre_p', $columns);
            /** @var CustomValue $model */
            $model = $physical->getValueModel();
            $model->setValue(['secret' => 'Yamada Taro', 'plain' => 'x'])->save();
            $physicalId = (int)$model->id;

            $physical = $this->freshTable($physical->table_name);
            $cleaned = $this->freshTable($cleaned->table_name);
            $rawPhysical = json_decode((string)DB::table(getDBTableName($physical))->where('id', $physicalId)->value('value'), true);
            $this->assertIsArray($rawPhysical);
            $this->assertStringStartsWith(EncryptedValue::PREFIX, strval($rawPhysical['secret'] ?? ''), 'encrypted in the JSON of the table with the copy');
            $rawCleaned = json_decode((string)DB::table(getDBTableName($cleaned))->where('id', $cleanedId)->value('value'), true);
            $this->assertArrayNotHasKey('secret', is_array($rawCleaned) ? $rawCleaned : [], 'no JSON copy');

            $db = getDBTableName($cleaned);
            $row = DB::table($db)->where('id', $cleanedId)->first(ShadowFreeRows::valueColumns($cleaned, $db));
            $this->assertNotNull($row);
            $stored = ShadowFreeRows::storedValue($cleaned, $row) ?? [];
            $this->assertStringStartsWith(EncryptedValue::PREFIX, strval($stored['secret'] ?? ''), 'encrypted as the JSON copy holds it');

            $mask = EncryptedColumns::currentMask($this->column($physical, 'secret'), $rawPhysical['secret']);
            $this->assertNotSame('', $mask);
            $this->assertTrue((new EncryptedMaskRule($this->column($physical, 'secret'), $physicalId))->passes('secret', $mask));
            $this->assertTrue((new EncryptedMaskRule($this->column($cleaned, 'secret'), $cleanedId))->passes('secret', $mask), 'the mask of the typed column');
            $this->assertFalse((new EncryptedMaskRule($this->column($cleaned, 'secret'), $cleanedId))->passes('secret', EncryptedValue::MASK . 'zzzz'));
            $read = $this->freshTable($cleaned->table_name)->getValueModel($cleanedId);
            $this->assertInstanceOf(CustomValue::class, $read);
            $this->assertSame('Yamada Taro', $read->getValue('secret'));
        } finally {
            config(['exment.data_encryption_keys' => '']);
            DataKeys::reset();
        }
    }

    // ------------------------------------------------------------------ helpers

    /**
     * Two tables with the same columns and the same rows (ROWS, saved through the model): one that reads physical
     * (keeps the copy), one without the copy.
     *
     * @return array{physical: CustomTable, cleaned: CustomTable}
     */
    private function filledTables(string $prefix): array
    {
        $tables = ['physical' => $this->physicalTable($prefix . 'p'), 'cleaned' => $this->cleanedTable($prefix . 'c')];
        foreach ($tables as $mode => $table) {
            foreach (self::ROWS as $row) {
                /** @var CustomValue $model */
                $model = $table->getValueModel();
                $model->setValue($row)->save();
            }
            $tables[$mode] = $this->freshTable($table->table_name);
        }
        $raw = json_decode((string)DB::table(getDBTableName($tables['cleaned']))->orderBy('id')->value('value'), true);
        $this->assertIsArray($raw);
        $this->assertArrayNotHasKey('text', $raw, 'the table without the copy has no JSON copy');
        $this->assertArrayHasKey('tags', $raw, 'the multi-valued column is in the JSON');
        return $tables;
    }

    /**
     * @param array<int, array{0: string, 1: string, 2: array<string, mixed>}>|null $columns default SINGLE and MULTI
     */
    private function physicalTable(string $prefix, ?array $columns = null): CustomTable
    {
        $name = $prefix . substr(md5((string)microtime(true)), 0, 6);
        if ($columns === null) {
            $columns = [];
            foreach (array_merge(self::SINGLE, self::MULTI) as $column => [$type, $options]) {
                $columns[] = [$column, $type, $options];
            }
        }
        $table = $this->newTable($name, $columns);
        $this->toPhysicalRead($table);
        $this->asAdmin();
        return $this->freshTable($name);
    }

    /**
     * @param array<int, array{0: string, 1: string, 2: array<string, mixed>}>|null $columns default SINGLE and MULTI
     */
    private function cleanedTable(string $prefix, ?array $columns = null): CustomTable
    {
        $table = $this->physicalTable($prefix, $columns);
        $this->assertSame(0, DB::table(getDBTableName($table))->count(), 'an empty table');
        DB::table('custom_tables')->where('id', $table->id)->update(['storage_state' => StorageState::CLEANED]);
        $table = $this->freshTable($table->table_name);
        $storage = TableStorage::fresh($table);
        $this->assertTrue($storage->writesWithoutShadow());
        $this->assertTrue($storage->readsPhysical());
        $this->assertFalse($storage->hasCompleteShadow());
        $this->assertTrue(ShadowlessQuery::appliesTo($table));
        return $table;
    }

    private function column(CustomTable $table, string $name): CustomColumn
    {
        $column = CustomColumn::getEloquent($name, $table);
        $this->assertInstanceOf(CustomColumn::class, $column);
        return $column;
    }

    /**
     * The positions (1-based, in the order of ROWS) of the rows whose key equals $search.
     *
     * @param \Closure(CustomTable): string $key
     * @param mixed $search
     * @return array<int, int>
     */
    private function rowsWhere(CustomTable $table, \Closure $key, $search): array
    {
        return $this->idsOf($table, $table->getValueModel()->query()->where($key($table), $search));
    }

    /**
     * The positions of the rows of the query (1-based, in the order of ROWS), in the order of the query.
     *
     * @param \Illuminate\Database\Eloquent\Builder<\Illuminate\Database\Eloquent\Model>|mixed $query
     * @return array<int, int>
     */
    private function idsOf(CustomTable $table, $query): array
    {
        $first = intval($table->getValueModel()->query()->min('id'));
        $out = [];
        foreach ($query->pluck('id') as $id) {
            $out[] = intval($id) - $first + 1;
        }
        return $out;
    }

    /**
     * @return array<int, int> the positions of the rows whose user column has $user (whereInArrayString)
     */
    private function containsUser(CustomTable $table, int $user): array
    {
        /** @var mixed $query the query of the values (whereInArrayString of the Exment query builder) */
        $query = $table->getValueModel()->query();
        $query->whereInArrayString($this->column($table, 'usr')->getQueryKeyFor(CustomColumn::QUERY_PURPOSE_CONTAINS), strval($user));
        return $this->idsOf($table, $query);
    }

    /**
     * @return array<int, int> the positions of the rows sorted by the column (then by id)
     */
    private function sorted(CustomTable $table, string $name): array
    {
        $key = $this->column($table, $name)->getQueryKeyFor(CustomColumn::QUERY_PURPOSE_SORT);
        return $this->idsOf($table, $table->getValueModel()->query()->orderBy($key)->orderBy('id'));
    }

    /**
     * Every scalar as text, recursively (the values compared, not the JSON type they are held with).
     *
     * @param array<mixed> $values
     * @return array<mixed>
     */
    private function plain(array $values): array
    {
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $values[$key] = $this->plain($value);
            } elseif (is_scalar($value)) {
                $values[$key] = strval($value);
            }
        }
        return $values;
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
