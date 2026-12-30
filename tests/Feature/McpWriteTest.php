<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Enums\CustomOperationType;
use Exceedone\Exment\Model\AutomationFlow;
use Exceedone\Exment\Model\AutomationRun;
use Exceedone\Exment\Model\CustomOperation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Ai\AiDataFilter;
use Exceedone\Exment\Services\Ai\AiGuard;
use Exceedone\Exment\Services\Ai\AiMasking;
use Exceedone\Exment\Services\Ai\AiSent;
use Exceedone\Exment\Services\Automation\Automations;
use Exceedone\Exment\Services\Automation\Triggers;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Mcp\McpTools;
use Exceedone\Exment\Services\Mcp\McpWriting;
use Exceedone\Exment\Services\Mcp\SideEffects;
use Exceedone\Exment\Services\SavedEffects;
use Exceedone\Exment\Tests\TestDefine;

/**
 * Writing through MCP: the tables, the operations and the role groups the administrators choose,
 * for an API key; making tables is no way around them; the stop and the daily limits.
 */
class McpWriteTest extends McpWriteTestBase
{
    public function testAColumnReadOnlyForAiIsReadAndNotWritten(): void
    {
        $column = $this->column('text', [AiDataFilter::READONLY_OPTION => '1']);
        $user = $this->login();
        $row = $this->row();
        $told = array_column($this->ok($user, 'get_table', ['table' => static::TABLE])['columns'], null, 'column');
        $this->assertTrue($told['text']['read_only']);
        $this->assertArrayNotHasKey('read_only', $told['index_text']);
        $this->assertArrayHasKey('text', $this->ok($user, 'get_data', ['table' => static::TABLE, 'id' => $row->id])['value']);

        $this->assertStringContainsString(AiDataFilter::READONLY_MESSAGE, $this->refused($user, 'plan_rows', $this->rows([['text' => 'x']])));

        // "Not given to AI" goes first
        AiDataFilter::setColumnLevel($column, AiDataFilter::COLUMN_NONE);
        $column->setOption(AiDataFilter::READONLY_OPTION, '1');
        $this->assertSame(AiDataFilter::COLUMN_NONE, AiDataFilter::columnLevel($column));
    }

    // ---------------------------------------------------------------- who, where and what

    public function testOnlyTheTablesOpenToBeChanged(): void
    {
        $user = $this->login();
        $row = $this->row();
        $rows = $this->rows([['text' => 'new']]);
        $planned = $this->ok($user, 'plan_rows', $rows);

        // read only, with another table to write in: nothing in this one, the rows planned before neither
        $this->open(TestDefine::TESTDATA_TABLE_NAME_EDIT);
        $this->assertStringContainsString('Not allowed', $this->refused($user, 'plan_rows', $rows));
        $this->assertStringContainsString('Not allowed', $this->refused($user, 'add_rows', $rows + ['confirmation' => $planned['confirmation']]));
        $this->assertStringContainsString('Not allowed', $this->refused($user, 'list_choices', ['table' => static::TABLE, 'column' => 'user']));
        $this->ok($user, 'get_data', ['table' => static::TABLE, 'id' => $row->id]);

        // no table to write in: the tools that write are not there
        $this->open();
        $this->assertFalse(McpWriting::enabled());
        $this->assertTrue(McpWriting::switchedOn());
        $this->assertSame([], array_values(array_intersect(McpWriting::TOOLS, McpTools::names())));
        $this->refused($user, 'plan_rows', $rows);
    }

    public function testOnlyTheRoleGroupsOfTheSwitch(): void
    {
        $user = $this->login();
        $rows = $this->rows([['text' => 'new']]);
        $groups = Features::roleGroupIds($user);
        $this->assertNotCount(0, $groups);
        $only = function (int $group): void {
            System::features([Features::MCP_WRITE => ['enabled' => true, 'role_groups' => [$group]]] + Features::settings());
            System::clearCache();
            System::clearRequestSession();
            Features::reset();
        };

        $only($groups[0]);
        $this->ok($user, 'plan_rows', $rows);
        $only(array_sum($groups) + 1000);
        $this->refused($user, 'plan_rows', $rows);
        $this->assertFalse(McpWriting::any($user));
    }

    public function testValuesThatAreNotAdded(): void
    {
        $user = $this->login();
        foreach ([['nothing' => 'x'], ['integer' => 'many'], ['file' => 'a.txt'], ['text' => AiMasking::MASK], ['text' => null], []] as $values) {
            $this->refused($user, 'plan_rows', $this->rows([$values]));
        }
        $this->refused($user, 'plan_rows', $this->rows([['text' => 'x']]) + ['force' => true]);
    }

    public function testTheChoicesOfAColumn(): void
    {
        $user = $this->login();
        $found = $this->ok($user, 'list_choices', ['table' => static::TABLE, 'column' => 'user', 'limit' => 1]);
        $this->assertCount(1, $found['rows']);
        $this->assertArrayHasKey('label', $found['rows'][0]);
        $this->ok($user, 'plan_rows', $this->rows([['text' => 'x', 'user' => $found['rows'][0]['id']]]));

        // not a column that points to rows, none, and arguments of another type
        foreach ([['column' => 'text'], ['column' => 'nothing'], ['column' => ['user']], [], ['column' => 'user', 'q' => ['x']], ['column' => 'user', 'parent_id' => 'x']] as $wrong) {
            $this->refused($user, 'list_choices', ['table' => static::TABLE] + $wrong);
        }
        // the users closed to AI
        $this->setAiAccess(AiDataFilter::ACCESS_NONE, 'user');
        $this->refused($this->login(), 'list_choices', ['table' => static::TABLE, 'column' => 'user']);
    }

    public function testNoToolDeletes(): void
    {
        $this->features(true, true);
        foreach (McpTools::names() as $name) {
            $this->assertStringNotContainsString('delete', $name);
            $this->assertStringNotContainsString('remove', $name);
        }
    }

    public function testTheLevelGivesNoPermissionOnTheTable(): void
    {
        // user2 sees this table and may not edit it
        $view = TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL;
        $this->open($view);
        $user = $this->login();
        $this->refused($user, 'plan_rows', ['table' => $view] + $this->rows([['text' => 'x']]));
    }

    public function testMakingTablesIsNoWayAroundTheLevel(): void
    {
        $rows = ['table' => static::TABLE, 'rows' => [['values' => ['text' => 'sample']]]];

        // the tables can be made from MCP, and AI may only read (nothing is written)
        $this->features(false, true);
        $user = $this->login();
        $this->assertStringContainsString('not used on this site', $this->refused($user, 'plan_rows', $rows));
        $this->assertStringContainsString('not used on this site', $this->refused($user, 'add_rows', $rows + ['confirmation' => 'x']));

        // writing is on, in another table: not in this one, for the system administrator who makes the tables neither
        $this->features(true, true);
        $this->open(TestDefine::TESTDATA_TABLE_NAME_EDIT);
        $this->refused($this->login(), 'plan_rows', $rows);
        $this->refused($this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'plan_rows', $rows);

        // ... and in this one
        $this->open(static::TABLE);
        $this->ok($this->login(), 'plan_rows', $rows);
        $this->ok($this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'plan_rows', $rows);
    }

    public function testOffNobodyWritesNotTheAdministratorWhoMakesTablesEither(): void
    {
        $rows = ['table' => static::TABLE, 'rows' => [['values' => ['text' => 'sample']]]];
        $planned = $this->ok($this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'plan_rows', $rows);
        $this->features(false, true);
        $admin = $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->assertStringContainsString('not used on this site', $this->refused($admin, 'plan_rows', $rows));
        // a plan made before it was turned off is not written either
        $count = CustomTable::getEloquent(static::TABLE)->getValueModel()->query()->count();
        $this->assertStringContainsString('not used on this site', $this->refused($admin, 'add_rows', $rows + ['confirmation' => $planned['confirmation']]));
        $this->assertSame($count, CustomTable::getEloquent(static::TABLE)->getValueModel()->query()->count());
        // the tools are not listed; the tables can be made still (another switch)
        $names = McpTools::names();
        $this->assertSame([], array_values(array_intersect(McpWriting::TOOLS, $names)));
        $this->assertContains('plan_table', $names);
    }

    // ---------------------------------------------------------------- the scope, the stop, the limits

    public function testAKeyWithoutTheScopeWritesNothing(): void
    {
        $user = $this->login(scopes: [ApiScope::TABLE_READ, ApiScope::VALUE_READ]);
        $this->assertStringContainsString(ApiScope::VALUE_WRITE, $this->refused($user, 'plan_rows', $this->rows([['text' => 'new']])));
        $this->assertStringContainsString(ApiScope::VALUE_WRITE, $this->refused($user, 'list_choices', ['table' => static::TABLE, 'column' => 'user']));
    }

    public function testTheToolsAreListedOnlyWhereTheyCanBeUsed(): void
    {
        foreach (McpWriting::TOOLS as $tool) {
            $this->assertContains($tool, $this->listed($this->login()));
        }
        $this->features(false);
        $this->assertSame([], array_values(array_intersect(McpWriting::TOOLS, $this->listed($this->login()))));
    }

    public function testTheStopAndTheDailyLimits(): void
    {
        if (!AiSent::tableExists()) {
            $this->markTestSkipped('the table of the usage is not there');
        }
        $user = $this->login();
        $rows = $this->rows([['text' => 'new']]);
        $choices = ['table' => static::TABLE, 'column' => 'user'];

        // the names of the rows are data given to the AI
        AiGuard::saveLimits(0, 0, 1);
        AiSent::reset();
        AiSent::row(static::TABLE, 1);
        AiSent::flush(AiSent::CHANNEL_MCP, intval($user->base_user_id), 'claude.ai', 10);
        $this->assertSame(AiGuard::DAILY_LIMIT_MESSAGES['user_rows'], $this->refused($user, 'list_choices', $choices));
        AiGuard::saveLimits(0, 0, 0);
        $this->ok($user, 'list_choices', $choices);
        $plan = $this->ok($user, 'plan_rows', $rows);

        // stopped after the plan: not saved
        AiGuard::stopAll(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'test');
        $this->assertSame(AiGuard::SITE_STOPPED_MESSAGE, $this->refused($user, 'add_rows', $rows + ['confirmation' => $plan['confirmation']]));
    }

    // ---------------------------------------------------------------- unique values, hidden names, what a save sets off

    public function testAUniqueValueIsNotTwiceInOneRequest(): void
    {
        $this->column('index_text', ['unique' => 1]);
        $user = $this->login();
        $message = $this->refused($user, 'plan_rows', $this->rows([['text' => 'a', 'index_text' => 'same-1'], ['text' => 'b', 'index_text' => 'other-1'], ['text' => 'c', 'index_text' => 'same-1']]));
        $this->assertStringContainsString('rows[2].values.index_text', $message);
        $this->assertStringNotContainsString('rows[0]', $message);
        $this->ok($user, 'plan_rows', $this->rows([['text' => 'a', 'index_text' => 'same-1'], ['text' => 'b', 'index_text' => 'other-1']]));
        // no value is not the same value
        $this->ok($user, 'plan_rows', $this->rows([['text' => 'a'], ['text' => 'b']]));
        $this->ok($user, 'plan_rows', $this->rows([['text' => 'a', 'index_text' => ''], ['text' => 'b', 'index_text' => '']]));
    }

    public function testAMessageDoesNotNameWhatTheAiIsNotGiven(): void
    {
        $hidden = $this->column('index_text', [AiDataFilter::COLUMN_OPTION => 1]);
        $table = CustomTable::getEloquent(static::TABLE);
        $label = strval($hidden->column_view_name);
        $this->assertSame(AiDataFilter::HIDDEN_MESSAGE, AiDataFilter::message("Must be larger than $label.", $table));
        $this->assertSame(AiDataFilter::HIDDEN_MESSAGE, AiDataFilter::message('See index_text', $table));
        $this->assertSame('The text is too long.', AiDataFilter::message('The text is too long.', $table));
        $this->assertSame('my_index_text_2', AiDataFilter::message('my_index_text_2', $table), 'a part of another word');

        // a site with many tables
        $line = array_diff_key((array)\DB::table('custom_tables')->where('id', $table->id)->first(), ['id' => 1]);
        // in parts: SQL Server takes at most 2,100 values in one statement
        foreach (array_chunk(range(1, 1500), 50) as $part) {
            \DB::table('custom_tables')->insert(array_map(fn ($i) => ['table_name' => "many_tables_of_the_site_$i", 'table_view_name' => "Many tables of the site $i", 'suuid' => "many$i"] + $line, $part));
        }
        System::clearCache();
        System::clearRequestSession();
        $this->assertSame(AiDataFilter::HIDDEN_MESSAGE, AiDataFilter::message("Must be larger than $label.", CustomTable::getEloquent(static::TABLE)));
        \DB::table('custom_tables')->where('table_name', 'like', 'many_tables_of_the_site_%')->delete();
        System::clearCache();
        System::clearRequestSession();

        // a hidden column that is refused: not by its name, in the plan of new rows
        $this->column('index_text', ['unique' => 1, 'default' => 'twice']);
        $user = $this->login();
        $message = $this->refused($user, 'plan_rows', $this->rows([['text' => 'a'], ['text' => 'b']]));
        $this->assertStringContainsString(AiDataFilter::HIDDEN_MESSAGE, $message);
        $this->assertStringNotContainsString('index_text', $message);

        // a table closed to AI
        $this->setAiAccess(AiDataFilter::ACCESS_NONE, TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL);
        $this->assertSame(AiDataFilter::HIDDEN_MESSAGE, AiDataFilter::message('Used by "' . TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL . '".', CustomTable::getEloquent(static::TABLE)));
    }

    protected function automation(): void
    {
        System::features((array)System::features() + [Automations::FEATURE => ['enabled' => true, 'role_groups' => null]]);
        System::clearRequestSession();
        Features::reset();
        Triggers::reset();
        $flow = new AutomationFlow(['enabled' => true, 'created_user_id' => intval(TestDefine::TESTDATA_USER_LOGINID_ADMIN)]);
        $this->assertSame([], $flow->setFlow([
            'name' => 'write test', 'trigger' => ['type' => 'record_saved', 'table' => static::TABLE, 'events' => ['created']],
            'actions' => [['type' => 'update_value', 'target' => 'trigger', 'values' => ['index_text' => 'by the flow']]],
        ]));
        $flow->save();
    }

    public function testThePlanTellsTheAutomationsAndTheDataUpdates(): void
    {
        $table = CustomTable::getEloquent(static::TABLE);
        $this->assertStringNotContainsString('automation', implode(' ', SideEffects::of($table, McpWriting::CREATE)));
        $this->automation();
        $operation = new CustomOperation();
        $operation->custom_table_id = $table->id;
        $operation->operation_name = 'write test';
        $operation->operation_type = [CustomOperationType::CREATE];
        $operation->active_flg = 1;
        $operation->save();
        System::clearCache();
        System::clearRequestSession();
        /** @var CustomTable $table */
        $table = CustomTable::query()->where('table_name', static::TABLE)->firstOrFail();

        $create = implode(' ', SideEffects::of($table, McpWriting::CREATE));
        $this->assertStringContainsString('Up to 1 automation(s) may run (update_value)', $create);
        $this->assertStringContainsString('Up to 1 data update setting(s)', $create);
        $update = implode(' ', SideEffects::of($table, McpWriting::UPDATE));
        $this->assertStringNotContainsString('automation', $update);
        $this->assertStringNotContainsString('data update', $update);
    }

    public function testNothingIsSetOffByRowsTakenBack(): void
    {
        $this->automation();
        $user = $this->login();
        $level = \DB::transactionLevel();
        $levels = [];
        \Event::listen('eloquent.creating: ' . AutomationRun::class, function () use (&$levels) {
            $levels[] = \DB::transactionLevel();
        });
        $class = get_class(CustomTable::getEloquent(static::TABLE)->getValueModel());
        \Event::listen('eloquent.creating: ' . $class, function ($row) {
            if ($row->getValue('text') === 'fails') {
                throw new \RuntimeException('not saved');
            }
        });
        $count = fn () => CustomTable::getEloquent(static::TABLE)->getValueModel()->newQueryWithoutScopes()->count();
        $before = $count();

        $rows = $this->rows([['text' => 'kept?'], ['text' => 'fails']]);
        $plan = $this->ok($user, 'plan_rows', $rows);
        try {
            (new McpTools($user))->call('add_rows', $rows + ['confirmation' => $plan['confirmation']]);
        } catch (\RuntimeException $e) {
            // the controller answers it
        }
        $this->assertSame($before, $count());
        $this->assertSame([], $levels, 'no automation for a row that is not there');

        $rows = $this->rows([['text' => 'one'], ['text' => 'two']]);
        $plan = $this->ok($user, 'plan_rows', $rows);
        $this->ok($user, 'add_rows', $rows + ['confirmation' => $plan['confirmation']]);
        $this->assertSame($before + 2, $count());
        $this->assertCount(2, $levels);
        $this->assertContains($level, $levels, 'after the transaction of the rows');
        $this->assertFalse(SavedEffects::hold(fn () => null), 'nothing is held after it');
    }
}
