<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\MailKeyName;
use Exceedone\Exment\Enums\StorageMode;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\ValueKey;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * ValueKey, the one place for the SQL key of a column's value: today every purpose returns
 * exactly the key the callers wrote before (`value-><column>`, the index column, or the routing
 * of PhysicalQueryRouting for the query purposes), for a JSON table, a system table and a table
 * reading physical.
 */
class ValueKeyTest extends UnitTestBase
{
    use DatabaseTransactions;

    private const QUERY_PURPOSES = [
        CustomColumn::QUERY_PURPOSE_GENERAL,
        CustomColumn::QUERY_PURPOSE_SORT,
        CustomColumn::QUERY_PURPOSE_CAST,
        CustomColumn::QUERY_PURPOSE_NULL_CHECK,
        CustomColumn::QUERY_PURPOSE_LOOKUP,
        CustomColumn::QUERY_PURPOSE_CONTAINS,
        CustomColumn::QUERY_PURPOSE_UNIQUE,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        System::clearRequestSession();
    }

    protected function table(): CustomTable
    {
        return CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS_FORTEST);
    }

    /**
     * A column of an in-memory table in the given storage, with the index-column DDL counted
     * instead of run.
     */
    protected function columnOf(CustomTable $table, string $name, string $type, bool $indexed = false, bool $multiple = false): CustomColumn
    {
        $column = new class () extends CustomColumn {
            public int $alterCount = 0;
            public ?CustomTable $fakeTable = null;

            // @phpstan-ignore-next-line
            public function alterColumn($forceDropIndex = false)
            {
                $this->alterCount++;
            }

            public function getCustomTableCacheAttribute(): ?CustomTable
            {
                return $this->fakeTable;
            }
        };
        $column->fakeTable = $table;
        $column->custom_table_id = $table->id;
        $column->column_name = $name;
        $column->column_type = $type;
        $column->suuid = 'vk' . substr(md5($name), 0, 18);
        $column->options = array_filter([
            'index_enabled' => $indexed ? '1' : null,
            'multiple_enabled' => $multiple ? '1' : null,
        ]);
        return $column;
    }

    protected function physicalReadTable(): CustomTable
    {
        $table = new CustomTable();
        $table->id = $this->table()->id;
        $table->table_name = 'valuekey_physical';
        $table->setAttribute('storage_mode', StorageMode::PHYSICAL);
        $table->setAttribute('storage_state', StorageState::PHYSICAL_READ);
        $table->setAttribute('storage_generation', 1);
        return $table;
    }

    public function testJsonTableReturnsTheOldKeys(): void
    {
        $table = $this->table();
        foreach (['text', 'textarea', 'integer', 'date', 'select', 'user'] as $name) {
            $column = CustomColumn::getEloquent($name, $table);
            $this->assertInstanceOf(CustomColumn::class, $column, $name);

            // the JSON path, as `where('value-><name>')` and ColumnQueryKey::json wrote it
            $this->assertSame('value->' . $name, ValueKey::of($table, $name), $name);
            $this->assertSame('value->' . $name, ValueKey::of($table, $column), $name);
            $this->assertSame('value->' . $name, ValueKey::of($table->table_name, $name), $name);
            $this->assertSame('value->' . $name, ValueKey::of(null, $column), $name);
            $this->assertSame(CustomColumn::jsonValuePath($name), ValueKey::of($table, $name, ValueKey::VALUE), $name);
            $this->assertSame('created_user.value->' . $name, ValueKey::of(null, $column, ValueKey::VALUE, 'created_user'), $name);

            // getQueryKey(): index column when index_enabled, else the JSON path
            $this->assertSame($column->getQueryKey(), ValueKey::of($table, $name, ValueKey::INDEX_OR_VALUE), $name);
            $this->assertSame('t.' . $column->getQueryKey(), ValueKey::of($table, $column, ValueKey::INDEX_OR_VALUE, 't'), $name);

            // getQueryKeyFor($purpose)
            foreach (self::QUERY_PURPOSES as $purpose) {
                $this->assertSame($column->getQueryKeyFor($purpose), ValueKey::of($table, $name, $purpose), "$name $purpose");
                $this->assertSame('t.' . $column->getQueryKeyFor($purpose), ValueKey::of($table, $column, $purpose, 't'), "$name $purpose");
            }
        }
    }

    public function testIndexedColumnKeepsItsIndexColumn(): void
    {
        $table = $this->table();
        $indexed = CustomColumn::getEloquent('text', $table);
        $this->assertInstanceOf(CustomColumn::class, $indexed);
        $this->assertTrue((bool)$indexed->index_enabled);
        $this->assertSame($indexed->getIndexColumnName(false), ValueKey::of($table, $indexed, ValueKey::INDEX_OR_VALUE));
        $this->assertSame('value->' . $indexed->column_name, ValueKey::of($table, $indexed), 'VALUE is the JSON path whatever the index setting');
    }

    public function testValueRunsNoDdl(): void
    {
        $column = $this->columnOf($this->table(), 'vk_missing_index', ColumnType::TEXT, true);
        $this->assertSame('value->vk_missing_index', ValueKey::of($this->table(), $column));
        $this->assertSame(0, $column->alterCount);

        // INDEX_OR_VALUE runs the DDL where getQueryKey() did
        $this->assertSame($column->getIndexColumnName(false), ValueKey::of($this->table(), $column, ValueKey::INDEX_OR_VALUE));
        $this->assertSame(1, $column->alterCount);
    }

    public function testUnknownColumnNameGivesTheJsonPath(): void
    {
        // as BoardQuery::column() did for a name that is not a column of the table
        $this->assertSame('value->no_such_column', ValueKey::of($this->table(), 'no_such_column', ValueKey::INDEX_OR_VALUE));
        $this->assertSame('value->no_such_column', ValueKey::of($this->table(), 'no_such_column', CustomColumn::QUERY_PURPOSE_GENERAL));
        $this->assertSame('value->no_such_column', ValueKey::of($this->table(), 'no_such_column'));
    }

    public function testUnknownPurposeFails(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ValueKey::of($this->table(), 'text', 'no_such_purpose');
    }

    public function testSystemTables(): void
    {
        $this->assertSame('value->mail_key_name', ValueKey::of(SystemTableName::MAIL_TEMPLATE, 'mail_key_name'));
        $this->assertSame('value->user_code', ValueKey::of(SystemTableName::USER, 'user_code'));
        $this->assertSame('value->email', ValueKey::of(SystemTableName::USER, 'email'));
        $this->assertSame('value->organization_code', ValueKey::of(SystemTableName::ORGANIZATION, 'organization_code'));
        $this->assertSame('value->send_result', ValueKey::of(SystemTableName::MAIL_SEND_LOG, 'send_result'));

        $userCode = CustomColumn::getEloquent('user_code', SystemTableName::USER);
        $this->assertInstanceOf(CustomColumn::class, $userCode);
        $this->assertSame($userCode->getQueryKey(), ValueKey::of(SystemTableName::USER, 'user_code', ValueKey::INDEX_OR_VALUE));
        $this->assertSame($userCode->getQueryKeyFor(CustomColumn::QUERY_PURPOSE_LOOKUP), ValueKey::of(SystemTableName::USER, 'user_code', CustomColumn::QUERY_PURPOSE_LOOKUP));

        // the same rows as the old literal key
        $model = getModelName(SystemTableName::MAIL_TEMPLATE);
        $old = $model::where('value->mail_key_name', MailKeyName::PASSWORD_NOTIFY)->pluck('id')->all();
        $this->assertNotEmpty($old);
        $this->assertSame($old, $model::where(ValueKey::of(SystemTableName::MAIL_TEMPLATE, 'mail_key_name'), MailKeyName::PASSWORD_NOTIFY)->pluck('id')->all());

        $user = getModelName(SystemTableName::USER);
        $old = $user::where('value->user_code', 'admin')->pluck('id')->all();
        $this->assertNotEmpty($old);
        $this->assertSame($old, $user::where(ValueKey::of(SystemTableName::USER, 'user_code'), 'admin')->pluck('id')->all());
    }

    public function testPhysicalReadTableKeepsTodaysRouting(): void
    {
        $table = $this->physicalReadTable();

        // a number: the query purposes routed by PhysicalQueryRouting go to the typed column
        $integer = $this->columnOf($table, 'vk_integer', ColumnType::INTEGER);
        $pcol = PhysicalNaming::stagingColumn($integer);
        foreach (self::QUERY_PURPOSES as $purpose) {
            $this->assertSame($integer->getQueryKeyFor($purpose), ValueKey::of($table, $integer, $purpose), $purpose);
        }
        $this->assertSame($pcol, ValueKey::of($table, $integer, CustomColumn::QUERY_PURPOSE_CAST));
        $this->assertSame($pcol, ValueKey::of($table, $integer, CustomColumn::QUERY_PURPOSE_GENERAL));
        $this->assertSame('value->vk_integer', ValueKey::of($table, $integer, CustomColumn::QUERY_PURPOSE_NULL_CHECK), 'NULL_CHECK reads the JSON shadow today');

        // VALUE and INDEX_OR_VALUE do not change today: the JSON shadow (no pcol yet)
        $this->assertSame('value->vk_integer', ValueKey::of($table, $integer));
        $this->assertSame($integer->getQueryKey(), ValueKey::of($table, $integer, ValueKey::INDEX_OR_VALUE));
        $this->assertSame('value->vk_integer', ValueKey::of($table, $integer, ValueKey::INDEX_OR_VALUE));

        // a text: string types are not routed (D-6 is open)
        $text = $this->columnOf($table, 'vk_text', ColumnType::TEXT);
        foreach (self::QUERY_PURPOSES as $purpose) {
            $this->assertSame('value->vk_text', ValueKey::of($table, $text, $purpose), $purpose);
        }

        // a multi-valued select-table column stays JSON (its single-valued form is routed)
        $single = $this->columnOf($table, 'vk_single', ColumnType::SELECT_TABLE);
        $this->assertSame(PhysicalNaming::stagingColumn($single), ValueKey::of($table, $single, CustomColumn::QUERY_PURPOSE_GENERAL));
        $multi = $this->columnOf($table, 'vk_multi', ColumnType::SELECT_TABLE, false, true);
        $this->assertTrue($multi->isMultipleEnabled());
        $this->assertSame('value->vk_multi', ValueKey::of($table, $multi, CustomColumn::QUERY_PURPOSE_GENERAL));
        $this->assertSame($multi->getQueryKeyFor(CustomColumn::QUERY_PURPOSE_GENERAL), ValueKey::of($table, $multi, CustomColumn::QUERY_PURPOSE_GENERAL));
        $this->assertSame(0, $integer->alterCount + $text->alterCount + $single->alterCount + $multi->alterCount);
    }
}
