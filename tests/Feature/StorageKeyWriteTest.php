<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\PhysicalTextSearch;
use Exceedone\Exment\Tests\Support\TablesOfEveryStorage;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The key of a column (CustomColumn::getQueryKey()) as the name of what a query writes: a text without the search index
 * is compared as binary on a table with typed columns only (`pcol_... COLLATE utf8mb4_bin`), which is no name of a
 * column. What works on a JSON table (7.3) gives the same rows there, and no way to write is an SQL that cannot be read.
 * ISOLATED test database only (DDL, not transactional).
 */
class StorageKeyWriteTest extends FeatureTestBase
{
    use TablesOfEveryStorage;

    private const COLUMNS = ['plain', 'other', 'searched', 'num', 'day'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTablesOfEveryStorage();
        if (DB::connection()->getDriverName() === 'sqlsrv') {
            $this->markTestSkipped('MySQL / MariaDB: SQL Server keeps the JSON copy');
        }
    }

    /**
     * The ways to write. Each gets the name of the table, the keys by the name of the column, and the model.
     *
     * @return array<string, \Closure>
     */
    private static function forms(): array
    {
        $row = fn (array $values) => ['suuid' => substr(md5(uniqid('', true)), 0, 20)] + $values;
        $at = fn (string $db) => DB::table($db)->where('id', 1);
        return [
            'update' => fn ($db, $k) => $at($db)->update([$k['plain'] => 'new']),
            'update null' => fn ($db, $k) => $at($db)->update([$k['plain'] => null]),
            'update empty' => fn ($db, $k) => $at($db)->update([$k['plain'] => '']),
            'update two' => fn ($db, $k) => $at($db)->update([$k['plain'] => 'new', $k['other'] => 'New']),
            'update searched' => fn ($db, $k) => $at($db)->update([$k['searched'] => 'new']),
            'update text and number' => fn ($db, $k) => $at($db)->update([$k['plain'] => 'new', $k['num'] => 7, $k['day'] => '2026-12-24']),
            'update number' => fn ($db, $k) => $at($db)->update([$k['num'] => 7]),
            'update date' => fn ($db, $k) => $at($db)->update([$k['day'] => '2026-12-24']),
            'update beside another column' => fn ($db, $k) => $at($db)->update([$k['plain'] => 'new', 'updated_user_id' => 1]),
            'update with the table' => fn ($db, $k) => DB::table($db)->where($db . '.id', 1)->update([$db . '.' . $k['plain'] => 'new', $db . '.' . $k['num'] => 7]),
            'update where, order, limit' => fn ($db, $k) => DB::table($db)->where($k['plain'], 'like', 'a%')->orderBy($k['plain'], 'desc')->limit(1)->update([$k['plain'] => 'new']),
            'update from another column' => fn ($db, $k) => $at($db)->update([$k['plain'] => DB::raw("'raw'")]),
            'update of a join' => fn ($db, $k) => DB::table($db)->join('custom_tables', 'custom_tables.id', '=', DB::raw('(select min(id) from custom_tables)'))
                ->where($db . '.id', 1)->update([$db . '.' . $k['plain'] => 'new']),
            'updateOrInsert a row' => fn ($db, $k) => DB::table($db)->updateOrInsert([$k['plain'] => 'abc'], [$k['other'] => 'new']),
            'updateOrInsert by id' => fn ($db, $k) => DB::table($db)->updateOrInsert(['id' => 1], [$k['plain'] => 'new']),
            'updateOrInsert no row' => fn ($db, $k) => DB::table($db)->updateOrInsert([$k['plain'] => 'none'], $row([$k['other'] => 'new'])),
            'insert' => fn ($db, $k) => DB::table($db)->insert($row([$k['plain'] => 'new', $k['searched'] => 's', $k['num'] => 7, $k['day'] => '2026-12-24'])),
            'insert rows' => fn ($db, $k) => DB::table($db)->insert([$row([$k['plain'] => 'new']), $row([$k['plain'] => null])]),
            'insertGetId' => fn ($db, $k) => DB::table($db)->insertGetId($row([$k['plain'] => 'new'])),
            'insertOrIgnore' => fn ($db, $k) => DB::table($db)->insertOrIgnore($row([$k['plain'] => 'new'])),
            'insertUsing' => fn ($db, $k) => DB::table($db)->insertUsing([$k['plain'], 'suuid'], DB::table($db)->where('id', 1)->select([$k['plain'] . ' as p', DB::raw("concat('u', id)")])),
            'insertOrIgnoreUsing' => fn ($db, $k) => DB::table($db)->insertOrIgnoreUsing([$k['plain'], 'suuid'], DB::table($db)->where('id', 1)->select([$k['plain'] . ' as p', DB::raw("concat('u', id)")])),
            'upsert' => fn ($db, $k) => DB::table($db)->upsert([$row(['id' => 1, $k['plain'] => 'new']), $row(['id' => 9, $k['plain'] => 'nine'])], ['id'], [$k['plain']]),
            'upsert by the key' => fn ($db, $k) => DB::table($db)->upsert([$row(['id' => 1, $k['plain'] => 'new'])], [$k['plain'], 'id'], [$k['plain'], $k['num'] => 7]),
            'upsert with a value' => fn ($db, $k) => DB::table($db)->upsert([$row(['id' => 1, $k['plain'] => 'x'])], ['id'], [$k['plain'] => 'new']),
            'upsert all' => fn ($db, $k) => DB::table($db)->upsert([['id' => 1, 'suuid' => str_repeat('s', 20), $k['plain'] => 'new']], ['id']),
            'increment' => fn ($db, $k) => $at($db)->increment($k['num'], 2),
            'increment and a text' => fn ($db, $k) => $at($db)->increment($k['num'], 2, [$k['plain'] => 'new']),
            'decrement and a text' => fn ($db, $k) => $at($db)->decrement($k['num'], 1, [$k['plain'] => null]),
            'incrementEach' => fn ($db, $k) => $at($db)->incrementEach([$k['num'] => 5], [$k['plain'] => 'new', $k['other'] => 'New']),
            'increment a text' => fn ($db, $k) => DB::table($db)->where('id', 4)->increment($k['plain'], 2),
            'the query of a model' => fn ($db, $k, $model) => $model->newQuery()->where($k['plain'], 'abc')->update([$k['plain'] => 'new']),
            'the query of a model, increment' => fn ($db, $k, $model) => $model->newQuery()->where('id', 1)->increment($k['num'], 1, [$k['plain'] => 'new']),
            'the query of a model, upsert' => fn ($db, $k, $model) => $model->newQuery()->toBase()->upsert([$row(['id' => 1, $k['plain'] => 'new'])], ['id'], [$k['plain']]),
        ];
    }

    /**
     * What a way to write leaves in a new table: the rows, or 'refused' and the number of the error.
     *
     * @return array{0: mixed, 1: string}
     */
    private function left(CustomTable $table, \Closure $write): array
    {
        $db = getDBTableName($table);
        DB::table($db)->truncate();
        foreach ([['abc', 'x', 'S1', 1, '2026-01-01'], ['ABC', 'y', 'S2', 2, '2026-01-02'], ['Abc', null, 's3', 3, null], ['12', 'z', null, 4, '2026-01-04']] as $texts) {
            $model = $table->getValueModel();
            $model->setValue(array_combine(self::COLUMNS, $texts))->save();
        }
        $keys = [];
        foreach (self::COLUMNS as $name) {
            $keys[$name] = $this->column($table, $name)->getQueryKey();
        }
        try {
            $write($db, $keys, $table->getValueModel());
        } catch (\Illuminate\Database\QueryException $ex) {
            return ['refused ' . ($ex->errorInfo[1] ?? ''), $ex->getMessage()];
        } catch (\Exceedone\Exment\Exceptions\StorageConversionException $ex) {
            // Exment says what to write instead (an SQL expression for a typed column)
            return ['refused by Exment', $ex->getMessage()];
        }
        System::clearRequestSession();
        return [$table->getValueModel()->query()->orderBy('id')->get()->map(function ($model) {
            return array_map(fn ($name) => ($text = strval($model->getValue($name))) === '' ? null : $text, self::COLUMNS);
        })->all(), ''];
    }

    public function testTheKeyOfAColumnIsTheNameOfWhatIsWritten(): void
    {
        $tables = [];
        foreach (array_keys(static::kinds()) as $kind) {
            $tables[$kind] = $this->makeTable($kind, 'hyb_kw_', [
                ['plain', ColumnType::TEXT, []], ['other', ColumnType::TEXT, []], ['searched', ColumnType::TEXT, ['index_enabled' => '1']],
                ['num', ColumnType::INTEGER, []], ['day', ColumnType::DATE, []],
            ]);
        }
        $this->assertStringEndsWith(PhysicalTextSearch::BINARY_SUFFIX, $this->column($this->fresh($tables['only']->table_name), 'plain')->getQueryKey());
        $wrong = [];
        $first = ['new', 'x', 'S1', '1', '2026-01-01'];
        $added = [
            'updateOrInsert no row' => [4 => ['none', 'new', null, null, null]],
            'insert' => [4 => ['new', null, 's', '7', '2026-12-24']],
            'insert rows' => [4 => ['new', null, null, null, null], 5 => [null, null, null, null, null]],
            'insertGetId' => [4 => ['new', null, null, null, null]],
            'insertOrIgnore' => [4 => ['new', null, null, null, null]],
            'insertUsing' => [4 => ['abc', null, null, null, null]],
            'insertOrIgnoreUsing' => [4 => ['abc', null, null, null, null]],
            'upsert' => [0 => $first, 4 => ['nine', null, null, null, null]],
            'upsert by the key' => [0 => ['new', 'x', 'S1', '7', '2026-01-01']],
            'upsert with a value' => [0 => $first],
            'upsert all' => [0 => $first],
            'the query of a model, upsert' => [0 => $first],
            'update searched' => [0 => ['abc', 'x', 'new', '1', '2026-01-01']],
        ];
        foreach (self::forms() as $form => $write) {
            $left = [];
            foreach ($tables as $kind => $table) {
                [$left[$kind], $message] = $this->left($this->fresh($table->table_name), $write);
                // JSON: `value->plain` is no name for an insert, as in 7.3
                if ($kind === 'only' && $left[$kind] === 'refused 1064') {
                    $wrong[] = "$form, $kind: $message";
                }
            }
            // the copy: the key is `value->plain` there, the name of what a write of the JSON writes; it is taken as on JSON.
            // A text with the search index: its key is a generated column there, which MySQL refuses and MariaDB leaves as it is
            if ($form !== 'update searched' && !in_array('refused by Exment', $left, true) && (is_array($left['json']) ? !is_array($left['copy']) || $left['only'] !== $left['json'] : $left['copy'] !== $left['json'])) {
                $wrong[] = $form . ': ' . json_encode($left);
            }
            // no JSON table to compare with
            foreach ($added[$form] ?? [] as $row => $expected) {
                if (!is_array($left['only']) || ($left['only'][$row] ?? null) !== $expected) {
                    $wrong[] = $form . ', row ' . $row . ': ' . json_encode($left['only']);
                }
            }
        }
        $this->assertSame([], $wrong);
    }
}
