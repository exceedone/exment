<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Enums\FilterOption;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Automation\FlowRunner;
use Exceedone\Exment\Services\Automation\RunContext;
use Exceedone\Exment\Services\Automation\RunLimits;
use Exceedone\Exment\Services\Mcp\RowBuilder;
use Exceedone\Exment\Services\Mcp\ToolError;
use Exceedone\Exment\Services\ViewFilter\ViewFilterBase;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * An empty text given for a date or a number is no value: an automation, a program and MCP save
 * nothing for it, as the API does. It was the day (or the time) of the save, and 0.
 */
class EmptyTextIsNoValueTest extends ApiTestBase
{
    use DatabaseTransactions;

    protected const TABLE = TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL;
    protected const ALL_COLUMNS = TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS_FORTEST;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        RunLimits::reset();
        $this->beAdmin();
    }

    protected function tearDown(): void
    {
        RunLimits::reset();
        System::clearRequestSession();
        parent::tearDown();
    }

    protected function beAdmin(): LoginUser
    {
        System::clearRequestSession();
        $admin = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->be($admin, Define::AUTHENTICATE_KEY_WEB);
        \Exment::setGuard(Define::AUTHENTICATE_KEY_WEB);
        return $admin;
    }

    /** @param array<string, mixed> $values */
    protected function record(array $values): CustomValue
    {
        $record = CustomTable::getEloquent(static::TABLE)->getValueModel();
        $record->setValue($values + ['text' => 'empty ' . uniqid()]);
        $record->saveOrFail();
        return $this->stored(static::TABLE, intval($record->id));
    }

    protected function stored(string $table, int $id): CustomValue
    {
        System::clearRequestSession();
        $record = CustomTable::getEloquent($table)->getValueModel()->query()->withoutGlobalScopes()->find($id);
        $this->assertInstanceOf(CustomValue::class, $record);
        return $record;
    }

    /** @param array<int, string> $columns */
    protected function assertNoValue(CustomValue $record, array $columns, string $where): void
    {
        foreach ($columns as $column) {
            $value = $record->getValue($column);
            $this->assertTrue(is_nullorempty($value), "$where: $column is " . json_encode($value));
        }
    }

    /**
     * Run a flow of one action on a record; returns what the action gave.
     *
     * @param array<string, mixed> $action
     * @return array<string, mixed>
     */
    protected function flow(array $action, CustomValue $record): array
    {
        $result = FlowRunner::run([
            'name' => 'empty',
            'trigger' => ['type' => 'button', 'table' => static::TABLE],
            'actions' => [$action],
        ], 'empty', TestDefine::TESTDATA_USER_LOGINID_ADMIN, new RunContext($record, 'button'));
        $this->assertSame('success', $result['status'], strval(json_encode($result)));
        return $result['actions'][0]['gives'];
    }

    public function testAFlowThatCopiesColumnsWithoutAValueSavesNone(): void
    {
        $gives = $this->flow(['type' => 'create_record', 'table' => static::ALL_COLUMNS, 'values' => [
            'text' => 'copy', 'date' => '${value:date}', 'time' => '', 'datetime' => '${value:date}',
            'integer' => '${value:integer}', 'decimal' => '${value:decimal}', 'currency' => '${value:currency}',
        ]], $this->record([]));
        $made = $this->stored(static::ALL_COLUMNS, intval($gives['id']));
        $this->assertSame('copy', $made->getValue('text'));
        $this->assertNoValue($made, ['date', 'time', 'datetime', 'integer', 'decimal', 'currency'], 'copied');

        // a value is copied as before, 0 too
        $gives = $this->flow(['type' => 'create_record', 'table' => static::ALL_COLUMNS, 'values' => [
            'date' => '${value:date}', 'integer' => '${value:integer}',
        ]], $this->record(['date' => '2031-01-12', 'integer' => '0']));
        $made = $this->stored(static::ALL_COLUMNS, intval($gives['id']));
        $this->assertSame(['2031-01-12', '0'], [strval($made->getValue('date')), strval($made->getValue('integer'))]);
    }

    public function testAFlowEmptiesAColumn(): void
    {
        $record = $this->record(['date' => '2031-01-12', 'integer' => '5', 'index_text' => 'stays']);
        $this->flow(['type' => 'update_value', 'target' => 'trigger', 'values' => ['date' => '', 'integer' => '']], $record);
        $record = $this->stored(static::TABLE, intval($record->id));
        $this->assertNoValue($record, ['date', 'integer'], 'emptied');
        $this->assertSame('stays', $record->getValue('index_text'));
    }

    public function testADateGivenEmptyByAProgramIsNotToday(): void
    {
        $record = $this->record(['date' => '']);
        $this->assertNoValue($record, ['date'], 'saved');
        $this->assertTrue(is_nullorempty($record->getValue('date', true)), 'nor shown as today');
        $this->assertNull(array_get($record->value, 'date'), 'no empty text is kept');
    }

    public function testDatesAndTimesGivenEmptyByAProgramAreEmptied(): void
    {
        $table = CustomTable::getEloquent(static::ALL_COLUMNS);
        $given = ['date' => '2031-01-12', 'time' => '10:20:30', 'datetime' => '2031-01-12 10:20:30'];
        $record = $table->getValueModel();
        $record->setValue($given + ['text' => 'empty']);
        $record->saveOrFail();
        $id = intval($record->id);
        $this->assertSame('2031-01-12', strval($this->stored(static::ALL_COLUMNS, $id)->getValue('date')));

        // a save that does not give them keeps them
        $record = $this->stored(static::ALL_COLUMNS, $id);
        $record->setValue(['text' => 'kept']);
        $record->saveOrFail();
        $record = $this->stored(static::ALL_COLUMNS, $id);
        $this->assertSame('2031-01-12', strval($record->getValue('date')));

        $record->setValue(array_fill_keys(array_keys($given), ''));
        $record->saveOrFail();
        $record = $this->stored(static::ALL_COLUMNS, $id);
        foreach (array_keys($given) as $column) {
            $this->assertNull(array_get($record->value, $column), $column);
        }
        $this->assertSame('kept', $record->getValue('text'));
    }

    /** A row without a date is not before any date, and it is empty. */
    public function testAnEmptyDateIsNotFoundByTheFiltersOfADate(): void
    {
        $record = $this->record(['date' => '']);
        $item = CustomTable::getEloquent(static::TABLE)->custom_columns_cache->firstWhere('column_name', 'date')->column_item;
        $found = function (int $condition, ?string $value) use ($item, $record): bool {
            $query = CustomTable::getEloquent(static::TABLE)->getValueModel()->query()->withoutGlobalScopes()->where('id', $record->id);
            // @phpstan-ignore-next-line (as a view gives it: a query of records)
            ViewFilterBase::make($condition, $item)->setFilter($query, $value);
            return $query->exists();
        };
        $this->assertFalse($found(FilterOption::DAY_ON_OR_BEFORE, '2031-01-12'), 'on or before');
        $this->assertTrue($found(FilterOption::DAY_NULL, null), 'is empty');
        $this->assertFalse($found(FilterOption::DAY_NOT_NULL, null), 'is not empty');
    }

    /** What the API does with an empty text (this was so before). */
    public function testTheApiSavesNoValueForAnEmptyText(): void
    {
        $token = $this->getAdminAccessToken([ApiScope::VALUE_READ, ApiScope::VALUE_WRITE]);
        \Auth::forgetGuards();
        $post = fn (array $value) => $this->withHeaders(['Authorization' => "Bearer $token"])
            ->postJson(exment_api_urls('api', 'data', static::TABLE), ['value' => $value]);
        $response = $post(['text' => 'api', 'date' => '', 'integer' => '', 'decimal' => '']);
        $this->assertSame(201, $response->baseResponse->getStatusCode(), strval($response->baseResponse->getContent()));
        $this->assertNoValue($this->stored(static::TABLE, intval($response->json('id'))), ['date', 'integer', 'decimal'], 'API');
        $this->assertSame(400, $post(['text' => ''])->baseResponse->getStatusCode(), 'a required column is refused');
    }

    public function testMcpDoesAsTheApi(): void
    {
        $admin = $this->beAdmin();
        $table = CustomTable::getEloquent(static::TABLE);
        $plan = RowBuilder::plan($table, ['rows' => [['values' => ['text' => 'mcp', 'date' => '', 'integer' => '', 'decimal' => '']]]], $admin);
        $ids = RowBuilder::add($table, $plan, $admin);
        $this->assertNoValue($this->stored(static::TABLE, $ids[0]), ['date', 'integer', 'decimal'], 'MCP');

        $this->expectException(ToolError::class);
        RowBuilder::plan($table, ['rows' => [['values' => ['text' => '']]]], $admin);
    }
}
