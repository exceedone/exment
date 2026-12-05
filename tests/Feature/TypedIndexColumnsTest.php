<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;

/**
 * ISS00064 (C, a trial for 7.4): with exment.typed_index_columns, the index column of a number or
 * a date is made with its type (MySQL / MariaDB), and no CAST is put on it in a sort or a filter.
 *
 * No transactions: ALTER TABLE ends a transaction on MySQL. The indexes made are removed in
 * tearDown().
 */
class TypedIndexColumnsTest extends FeatureTestBase
{
    protected const TABLE = 'all_columns_table_fortest';

    /** @var array<int, array{0: CustomColumn, 1: bool}> the columns changed, with their index before */
    protected array $made = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (!in_array(\DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('MySQL and MariaDB only');
        }
        config(['exment.typed_index_columns' => true]);
    }

    protected function tearDown(): void
    {
        // back as they were (an index of before made again as text)
        config(['exment.typed_index_columns' => false, 'exment.typed_index_columns_stored' => false, 'exment.typed_index_columns_json_value' => false]);
        \Exceedone\Exment\Database\Schema\Grammars\MySqlGrammar::$mariaDbForTests = null;
        \Exceedone\Exment\Database\Schema\Grammars\MySqlGrammar::$serverVersionForTests = null;
        foreach ($this->made as [$column, $before]) {
            $column->setOption('index_enabled', false);
            $column->save();
            if ($before) {
                $column->setOption('index_enabled', true);
                $column->save();
            }
        }
        parent::tearDown();
    }

    protected function dataType(CustomColumn $column): string
    {
        $row = \DB::selectOne('select DATA_TYPE as t from information_schema.COLUMNS where TABLE_SCHEMA = database() and TABLE_NAME = ? and COLUMN_NAME = ?', [getDBTableName($column->custom_table_cache), $column->getIndexColumnName(false)]);
        return strtolower(strval($row->t ?? ''));
    }

    protected function indexOn(string $name): CustomColumn
    {
        $table = CustomTable::getEloquent(static::TABLE);
        $this->assertNotNull($table);
        $column = CustomColumn::getEloquent($name, $table);
        $this->assertNotNull($column);
        $before = boolval($column->index_enabled);
        if ($before) {
            // made again with the setting of the test
            $column->setOption('index_enabled', false);
            $column->save();
        }
        $column->setOption('index_enabled', true);
        $column->save();
        $this->made[] = [$column, $before];
        return $column;
    }

    public function testANumberAndADecimalAreIndexedWithTheirTypes(): void
    {
        $integer = $this->indexOn('integer');
        $decimal = $this->indexOn('decimal');
        $this->assertSame('bigint', $this->dataType($integer));
        $this->assertSame('decimal', $this->dataType($decimal));

        // the values read through the typed column are the values of the JSON
        $db = getDBTableName($integer->custom_table_cache);
        $col = $integer->getIndexColumnName(false);
        $rows = \DB::table($db)->whereNotNull("value->integer")->limit(20)->get(['value', $col]);
        foreach ($rows as $row) {
            $json = json_decode(strval($row->value), true);
            $raw = $json['integer'] ?? null;
            if ($raw === null || $raw === '') {
                $this->assertNull($row->{$col});
                continue;
            }
            $this->assertSame(intval($raw), intval($row->{$col}));
        }

        // a sort or a filter reads the column as it is, without CAST (an index can be read)
        $item = $integer->column_item;
        $method = new \ReflectionMethod($item, 'getCastColumn');
        $method->setAccessible(true);
        $this->assertStringNotContainsString('CAST(', strval($method->invoke($item)));
    }

    public function testAStoredTypedColumnIsKeptWithTheRowsAndLeftOutOfABackup(): void
    {
        config(['exment.typed_index_columns_stored' => true]);
        $integer = $this->indexOn('integer');
        $this->assertSame('bigint', $this->dataType($integer));
        $db = getDBTableName($integer->custom_table_cache);
        $col = $integer->getIndexColumnName(false);
        $row = \DB::selectOne('select EXTRA as e from information_schema.COLUMNS where TABLE_SCHEMA = database() and TABLE_NAME = ? and COLUMN_NAME = ?', [$db, $col]);
        $this->assertMatchesRegularExpression('/(STORED|PERSISTENT) GENERATED/i', strval($row->e ?? ''));

        // a generated column all the same: not written by an INSERT, so a backup leaves it out
        $definition = collect(\Schema::getColumnDefinitions($db))->firstWhere('column_name', $col);
        $this->assertNotNull($definition);
        $this->assertTrue($definition['virtual']);

        // the same values as the JSON, and a sort reads the column without CAST
        $rows = \DB::table($db)->whereNotNull("value->integer")->limit(20)->get(['value', $col]);
        foreach ($rows as $r) {
            $raw = json_decode(strval($r->value), true)['integer'] ?? null;
            if ($raw === null || $raw === '') {
                $this->assertNull($r->{$col});
                continue;
            }
            $this->assertSame(intval($raw), intval($r->{$col}));
        }
        $method = new \ReflectionMethod($integer->column_item, 'getCastColumn');
        $method->setAccessible(true);
        $this->assertStringNotContainsString('CAST(', strval($method->invoke($integer->column_item)));
    }

    public function testWithTheCheckOfTheFormTheSameValuesAndNoErrorForAWrongForm(): void
    {
        // the way of MariaDB and an older MySQL, and of a site that turns JSON_VALUE off
        config(['exment.typed_index_columns_json_value' => false]);
        $this->assertFalse(\Exceedone\Exment\Database\Schema\Grammars\MySqlGrammar::useJsonValue());
        $integer = $this->indexOn('integer');
        $row = \DB::selectOne('select GENERATION_EXPRESSION as g from information_schema.COLUMNS where TABLE_SCHEMA = database() and TABLE_NAME = ? and COLUMN_NAME = ?', [getDBTableName($integer->custom_table_cache), $integer->getIndexColumnName(false)]);
        $this->assertStringNotContainsStringIgnoringCase('json_value', strval($row->g ?? ''));
        $this->testAValueOfTheWrongFormIsSavedWithNoIndexValue();
    }

    public function testWithJsonValueTheSameValuesAndNoErrorForAWrongForm(): void
    {
        config(['exment.typed_index_columns_json_value' => true]);
        if (!\Exceedone\Exment\Database\Schema\Grammars\MySqlGrammar::useJsonValue()) {
            $this->markTestSkipped('JSON_VALUE ... RETURNING: MySQL 8.0.21 or later');
        }
        $integer = $this->indexOn('integer');
        $row = \DB::selectOne('select GENERATION_EXPRESSION as g from information_schema.COLUMNS where TABLE_SCHEMA = database() and TABLE_NAME = ? and COLUMN_NAME = ?', [getDBTableName($integer->custom_table_cache), $integer->getIndexColumnName(false)]);
        $this->assertStringContainsStringIgnoringCase('json_value', strval($row->g ?? ''));
        // the same cases as with the check of the form: the same values, and no error
        $this->testAValueOfTheWrongFormIsSavedWithNoIndexValue();
    }

    public function testOnMariaDbTheIndexStaysTextAndTheFormSaysSo(): void
    {
        // MariaDB keeps the text index whatever the setting (ISS00064, 2026-12-05): its summaries
        // were slower with the typed columns than with the text index
        \Exceedone\Exment\Database\Schema\Grammars\MySqlGrammar::$mariaDbForTests = true;
        $this->assertFalse(\Exceedone\Exment\Database\Schema\Grammars\MySqlGrammar::typedIndexColumnsOn());
        $integer = $this->indexOn('integer');
        $this->assertSame('varchar', $this->dataType($integer));
        $this->assertNull(\Exceedone\Exment\Database\Schema\Grammars\MySqlGrammar::typedIndexColumn($integer));

        // the form of the column: the note under the search index
        $this->be(\Exceedone\Exment\Model\LoginUser::findOrFail(\Exceedone\Exment\Tests\TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $html = strval($this->get(admin_urls('column', $integer->custom_table_cache->table_name, $integer->id, 'edit'))->assertOk()->getContent());
        $this->assertStringContainsString(e(exmtrans('custom_column.help.typed_index_unavailable')), $html);

        // and not on MySQL
        \Exceedone\Exment\Database\Schema\Grammars\MySqlGrammar::$mariaDbForTests = false;
        $html = strval($this->get(admin_urls('column', $integer->custom_table_cache->table_name, $integer->id, 'edit'))->assertOk()->getContent());
        $this->assertStringNotContainsString(e(exmtrans('custom_column.help.typed_index_unavailable')), $html);
    }

    public function testOnAMySqlBefore8021TheIndexStaysTextAndTheFormSaysSo(): void
    {
        // a MySQL older than 8.0.21 (no JSON_VALUE ... RETURNING) as MariaDB: the text index (ISS00064, 2026-12-05)
        \Exceedone\Exment\Database\Schema\Grammars\MySqlGrammar::$serverVersionForTests = '8.0.20';
        $this->assertFalse(\Exceedone\Exment\Database\Schema\Grammars\MySqlGrammar::typedIndexColumnsAvailable());
        $this->assertFalse(\Exceedone\Exment\Database\Schema\Grammars\MySqlGrammar::useJsonValue());
        $integer = $this->indexOn('integer');
        $this->assertSame('varchar', $this->dataType($integer));
        $this->be(\Exceedone\Exment\Model\LoginUser::findOrFail(\Exceedone\Exment\Tests\TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $html = strval($this->get(admin_urls('column', $integer->custom_table_cache->table_name, $integer->id, 'edit'))->assertOk()->getContent());
        $this->assertStringContainsString(e(exmtrans('custom_column.help.typed_index_unavailable')), $html);
        // 8.0.21 is enough
        \Exceedone\Exment\Database\Schema\Grammars\MySqlGrammar::$serverVersionForTests = '8.0.21-log';
        $this->assertTrue(\Exceedone\Exment\Database\Schema\Grammars\MySqlGrammar::typedIndexColumnsAvailable());
    }

    public function testTurnedOffTheIndexStaysText(): void
    {
        config(['exment.typed_index_columns' => false]);
        $integer = $this->indexOn('integer');
        $this->assertSame('varchar', $this->dataType($integer));
        $item = $integer->column_item;
        $method = new \ReflectionMethod($item, 'getCastColumn');
        $method->setAccessible(true);
        $this->assertStringContainsString('CAST(', strval($method->invoke($item)));
    }

    public function testAValueOfTheWrongFormIsSavedWithNoIndexValue(): void
    {
        // MySQL's strict mode: a cast that fails is an error of the INSERT / UPDATE; a value of the
        // wrong form must not stop the save (its index value is NULL)
        $integer = $this->indexOn('integer');
        $date = $this->indexOn('date');
        $this->assertSame('date', $this->dataType($date));
        $db = getDBTableName($integer->custom_table_cache);
        $intCol = $integer->getIndexColumnName(false);
        $dateCol = $date->getIndexColumnName(false);
        $table = CustomTable::getEloquent(static::TABLE);

        $cases = [
            ['abc', '2026-02-30', null, null],
            ['12abc', '2026-13-40', null, null],
            ['99999999999999999999999', 'abc', null, null],
            ['', '', null, null],
            ['42', '2026-12-05', 42, '2026-12-05'],
            ['-7', '2024-02-29', -7, '2024-02-29'],
        ];
        $ids = [];
        try {
            foreach ($cases as $i => [$int, $day]) {
                $id = \DB::table($db)->insertGetId(['suuid' => 'typedtest' . $i, 'value' => json_encode(['integer' => $int, 'date' => $day])]);
                $ids[] = $id;
                $row = \DB::table($db)->where('id', $id)->first([$intCol, $dateCol]);
                $this->assertSame($cases[$i][2], is_null($row->{$intCol}) ? null : intval($row->{$intCol}), "integer {$int}");
                $this->assertSame($cases[$i][3], $row->{$dateCol}, "date {$day}");
            }
            // a JSON null and a key that is not there
            $id = \DB::table($db)->insertGetId(['suuid' => 'typedtestnull', 'value' => '{"integer": null}']);
            $ids[] = $id;
            $row = \DB::table($db)->where('id', $id)->first([$intCol, $dateCol]);
            $this->assertNull($row->{$intCol});
            $this->assertNull($row->{$dateCol});
            // an update to a wrong value too
            \DB::table($db)->where('id', $ids[4])->update(['value' => json_encode(['integer' => 'x', 'date' => '2026-04-31'])]);
            $row = \DB::table($db)->where('id', $ids[4])->first([$intCol, $dateCol]);
            $this->assertNull($row->{$intCol});
            $this->assertNull($row->{$dateCol});
        } finally {
            \DB::table($db)->whereIn('id', $ids)->delete();
        }
        $this->assertNotNull($table);
    }
}
