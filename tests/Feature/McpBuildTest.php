<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Controllers\McpController;
use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Mcp\McpTools;
use Exceedone\Exment\Services\UserApiKeys;
use Exceedone\Exment\Tests\OpensTablesToAi;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Making a table from MCP (ISS02962): plan_table and create_table only while the feature is on;
 * the plan first, the table only with its confirmation; a new table only; a system administrator
 * with the scope table_write; kept in the operation log. The table is made outside a
 * transaction: the test takes it away.
 */
class McpBuildTest extends FeatureTestBase
{
    use OpensTablesToAi;

    protected const TABLE = 'mcp_build_test';

    /** @var mixed the features of the site before the test (put back: no transaction) */
    protected $features;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTablesToAi();
        $this->initAllTest();
        Features::reset();
        config(['exment.features_locked' => '', 'exment.mcp_calls_per_minute' => 60]);
        $this->features = System::features();
        $this->setFeatures(true);
        foreach ([TestDefine::TESTDATA_USER_LOGINID_ADMIN, TestDefine::TESTDATA_USER_LOGINID_USER1] as $id) {
            RateLimiter::clear(McpController::limiterKey((int) $id));
        }
        $this->dropTable();
    }

    protected function tearDown(): void
    {
        // not in a transaction (the table is made): the keys of the test are taken away too
        \Exceedone\Exment\Model\UserApiKey::query()->where('name', 'mcp build test')->delete();
        $this->dropTable();
        System::features($this->features);
        System::clearRequestSession();
        Features::reset();
        parent::tearDown();
    }

    protected function dropTable(): void
    {
        foreach (CustomTable::query()->where('table_name', static::TABLE)->get() as $table) {
            \Exceedone\Exment\Model\Menu::query()->where('menu_type', 'table')->where('menu_target', $table->id)->delete();
            $table->delete();
        }
        \Exceedone\Exment\Model\Menu::query()->where('menu_name', 'mcp_build_folder')->delete();
        System::clearCache();
    }

    protected function setFeatures(bool $build): void
    {
        System::features([
            Features::MCP => ['enabled' => true, 'role_groups' => null],
            Features::API_KEYS => ['enabled' => true, 'role_groups' => null],
            Features::MCP_BUILD => ['enabled' => $build, 'role_groups' => null],
        ]);
        System::clearRequestSession();
        Features::reset();
    }

    /** @param array<int, string> $scopes */
    protected function key(string $loginId, array $scopes): string
    {
        $base = (int) LoginUser::findOrFail($loginId)->base_user_id;
        return UserApiKeys::create($base, 'mcp build test', $scopes)[1];
    }

    /**
     * @param mixed $message
     * @return \Illuminate\Testing\TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    protected function mcp(string $bearer, $message): \Illuminate\Testing\TestResponse
    {
        \Auth::forgetGuards();
        return $this->call('POST', exment_api_urls('api', 'mcp'), [], [], [], $this->transformHeadersToServerVars([
            'Authorization' => "Bearer $bearer",
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
        ]), (string) json_encode($message));
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    protected function tool(string $bearer, string $name, array $arguments = []): array
    {
        $response = $this->mcp($bearer, ['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $arguments]]);
        $response->assertOk();
        return $response->json('result');
    }

    /**
     * @param array<string, mixed> $result
     * @return mixed
     */
    protected function data(array $result)
    {
        $this->assertFalse($result['isError'], (string) ($result['content'][0]['text'] ?? ''));
        $json = json_decode(substr((string) $result['content'][0]['text'], strlen(McpTools::DATA_NOTE)), true);
        return $json['untrusted_data'];
    }

    /** @return array<string, mixed> */
    protected function request(): array
    {
        return [
            'table' => static::TABLE,
            'label' => 'Equipment loans',
            'description' => 'made by a test',
            'columns' => [
                ['name' => 'item', 'label' => 'Item', 'type' => 'text', 'required' => true],
                ['name' => 'due', 'label' => 'Due', 'type' => 'date'],
                ['name' => 'state', 'label' => 'State', 'type' => 'select', 'choices' => ['lent', 'returned']],
            ],
        ];
    }

    public function testTheToolsOnlyWhileTheFeatureIsOn(): void
    {
        $key = $this->key(TestDefine::TESTDATA_USER_LOGINID_ADMIN, [ApiScope::TABLE_READ, ApiScope::TABLE_WRITE]);
        $names = array_column($this->mcp($key, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->json('result.tools'), 'name');
        $this->assertContains('plan_table', $names);
        $this->assertContains('create_table', $names);

        $this->setFeatures(false);
        $names = array_column($this->mcp($key, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->json('result.tools'), 'name');
        $this->assertNotContains('plan_table', $names);
        $this->assertNotContains('create_table', $names);
    }

    public function testThePlanThenTheTable(): void
    {
        $key = $this->key(TestDefine::TESTDATA_USER_LOGINID_ADMIN, [ApiScope::TABLE_READ, ApiScope::TABLE_WRITE]);
        $planned = $this->data($this->tool($key, 'plan_table', $this->request()));
        $this->assertSame(static::TABLE, $planned['plan']['table']);
        $this->assertSame(['item', 'due', 'state'], array_column($planned['plan']['columns'], 'name'));
        $this->assertNull(CustomTable::getEloquent(static::TABLE), 'the plan makes nothing');

        // without the confirmation of the plan, or with another request: nothing made
        $wrong = $this->tool($key, 'create_table', $this->request() + ['confirmation' => 'made-up']);
        $this->assertTrue($wrong['isError']);
        $other = $this->request();
        $other['columns'][] = ['name' => 'extra', 'type' => 'text'];
        $this->assertTrue($this->tool($key, 'create_table', $other + ['confirmation' => $planned['confirmation']])['isError'], 'not the request of the plan');
        $this->assertNull(CustomTable::getEloquent(static::TABLE));

        $made = $this->data($this->tool($key, 'create_table', $this->request() + ['confirmation' => $planned['confirmation']]));
        $this->assertSame(static::TABLE, $made['made']['table']);
        System::clearCache();
        $table = CustomTable::getEloquent(static::TABLE);
        $this->assertInstanceOf(CustomTable::class, $table);
        $this->assertSame('Equipment loans', $table->table_view_name);
        $this->assertFalse(\Exceedone\Exment\Services\Ai\AiDataFilter::tableHidden($table), 'open to AI: its columns and rows are made next');
        $state = CustomColumn::getEloquent('state', $table);
        $this->assertInstanceOf(CustomColumn::class, $state);
        $this->assertSame('select', $state->column_type);
        $this->assertTrue(boolval(CustomColumn::getEloquent('item', $table)->getOption('required')));
        $this->assertTrue(\Schema::hasTable(getDBTableName($table)));
        $this->assertTrue(\DB::table('admin_operation_log')->where('path', 'mcp/create_table')->exists(), 'kept in the operation log');

        // a table that is there is not made again, nor changed
        $again = $this->tool($key, 'plan_table', $this->request());
        $this->assertTrue($again['isError']);
        $this->assertStringContainsString('there already', (string) $again['content'][0]['text']);
    }

    /** Make the table of the test with the tools; the key of the administrator. */
    protected function madeTable(): string
    {
        $key = $this->key(TestDefine::TESTDATA_USER_LOGINID_ADMIN, [ApiScope::TABLE_READ, ApiScope::TABLE_WRITE]);
        $planned = $this->data($this->tool($key, 'plan_table', $this->request()));
        $this->data($this->tool($key, 'create_table', $this->request() + ['confirmation' => $planned['confirmation']]));
        System::clearCache();
        return $key;
    }

    public function testColumnsAddedFromThePlan(): void
    {
        $key = $this->madeTable();
        $request = ['table' => static::TABLE, 'columns' => [
            ['name' => 'note', 'label' => 'Note', 'type' => 'textarea'],
            ['name' => 'grade', 'label' => 'Grade', 'type' => 'select_valtext', 'choices' => ['good', 'bad']],
        ]];
        $planned = $this->data($this->tool($key, 'plan_columns', $request));
        $this->assertSame(['note', 'grade'], array_column($planned['plan']['columns'], 'name'));
        $table = CustomTable::getEloquent(static::TABLE);
        $this->assertNull(CustomColumn::getEloquent('note', $table), 'the plan adds nothing');

        // the confirmation of another tool, of another request, or made up: nothing added
        $tablePlan = $this->data($this->tool($key, 'plan_table', ['table' => 'mcp_build_other'] + $this->request()));
        $this->assertTrue($this->tool($key, 'add_columns', $request + ['confirmation' => $tablePlan['confirmation']])['isError']);
        $this->assertTrue($this->tool($key, 'add_columns', $request + ['confirmation' => 'made-up'])['isError']);
        $other = $request;
        $other['columns'][0]['type'] = 'text';
        $this->assertTrue($this->tool($key, 'add_columns', $other + ['confirmation' => $planned['confirmation']])['isError']);
        System::clearCache();
        $this->assertNull(CustomColumn::getEloquent('note', CustomTable::getEloquent(static::TABLE)));

        $added = $this->data($this->tool($key, 'add_columns', $request + ['confirmation' => $planned['confirmation']]));
        $this->assertSame(['note', 'grade'], $added['added']['columns']);
        System::clearCache();
        $table = CustomTable::getEloquent(static::TABLE);
        $note = CustomColumn::getEloquent('note', $table);
        $this->assertInstanceOf(CustomColumn::class, $note);
        $this->assertSame('textarea', $note->column_type);
        $grade = CustomColumn::getEloquent('grade', $table);
        $this->assertSame("1,good\n2,bad", $grade->getOption('select_item_valtext'));
        // in the default form and the default view
        $form = \Exceedone\Exment\Model\CustomForm::getDefault($table);
        $formTargets = \DB::table('custom_form_columns')->whereIn('custom_form_block_id', $form->custom_form_blocks()->pluck('id'))->where('form_column_type', \Exceedone\Exment\Enums\FormColumnType::COLUMN)->pluck('form_column_target_id')->map(fn ($v) => intval($v))->all();
        $this->assertContains(intval($note->id), $formTargets);
        $view = \Exceedone\Exment\Model\CustomView::getDefault($table, false);
        $this->assertContains(intval($grade->id), \DB::table('custom_view_columns')->where('custom_view_id', $view->id)->pluck('view_column_target_id')->map(fn ($v) => intval($v))->all());
        // the earlier columns are as they were
        $this->assertSame('text', CustomColumn::getEloquent('item', $table)->column_type);
        $this->assertTrue(\DB::table('admin_operation_log')->where('path', 'mcp/add_columns')->exists(), 'kept in the operation log');

        // the same confirmation again: the columns are there, refused
        $again = $this->tool($key, 'add_columns', $request + ['confirmation' => $planned['confirmation']]);
        $this->assertTrue($again['isError']);
        $this->assertStringContainsString('already', (string) $again['content'][0]['text']);
    }

    /**
     * The columns of a table made here are in its view of all the data (each of them, not the
     * ones with a search index only), a column added later comes before the dates the view ends
     * with, and a record is found by the words of its text columns.
     */
    public function testTheColumnsAreInTheViewAndFoundByWords(): void
    {
        $key = $this->key(TestDefine::TESTDATA_USER_LOGINID_ADMIN, [ApiScope::TABLE_READ, ApiScope::TABLE_WRITE, ApiScope::VALUE_READ, ApiScope::VALUE_WRITE]);
        $request = $this->request();
        $request['columns'][] = ['name' => 'amount', 'label' => 'Amount', 'type' => 'integer'];
        $planned = $this->data($this->tool($key, 'plan_table', $request));
        $this->assertSame([true, true, true, false], array_column($planned['plan']['columns'], 'indexed'));
        $this->data($this->tool($key, 'create_table', $request + ['confirmation' => $planned['confirmation']]));
        System::clearCache();
        $table = CustomTable::getEloquent(static::TABLE);
        $item = CustomColumn::getEloquent('item', $table);
        $this->assertTrue(boolval($item->getOption('index_enabled')));
        $this->assertTrue(boolval($item->getOption('freeword_search')));
        $this->assertFalse(boolval(CustomColumn::getEloquent('amount', $table)->getOption('index_enabled')), 'a number: as the column page makes it');

        // the view of all the data: the id, each column in its order, the dates
        $names = fn () => \Exceedone\Exment\Model\CustomView::getAllData($table)->custom_view_columns()->orderBy('order')->orderBy('id')->get()->map(fn ($c) => strval($c->view_column_type) === strval(\Exceedone\Exment\Enums\ConditionType::COLUMN) ? strval(CustomColumn::getEloquent($c->view_column_target_id)->column_name) : strval(array_get(\Exceedone\Exment\Enums\SystemColumn::getOption(['id' => $c->view_column_target_id]), 'name')))->all();
        $this->assertSame(['id', 'item', 'due', 'state', 'amount', 'created_at', 'updated_at'], $names());
        $this->assertSame(intval(\Exceedone\Exment\Model\CustomView::getAllData($table)->id), intval(\Exceedone\Exment\Model\CustomView::getDefault($table, false)->id));

        $more = ['table' => static::TABLE, 'columns' => [['name' => 'memo', 'type' => 'text'], ['name' => 'count', 'type' => 'decimal']]];
        $plannedMore = $this->data($this->tool($key, 'plan_columns', $more));
        $this->data($this->tool($key, 'add_columns', $more + ['confirmation' => $plannedMore['confirmation']]));
        System::clearCache();
        $table = CustomTable::getEloquent(static::TABLE);
        $this->assertSame(['id', 'item', 'due', 'state', 'amount', 'memo', 'count', 'created_at', 'updated_at'], $names());
        $this->assertTrue(boolval(CustomColumn::getEloquent('memo', $table)->getOption('freeword_search')));

        // found by the words of a text column, as the search box of the list finds it
        $value = $table->getValueModel();
        $value->setValue(['item' => 'projector lamp', 'memo' => 'shelf seven', 'amount' => 3]);
        $value->save();
        foreach (['projector', 'shelf'] as $q) {
            $found = $this->data($this->tool($key, 'search_data', ['table' => static::TABLE, 'q' => $q]));
            $this->assertSame(1, $found['count'], $q);
            $this->assertSame(intval($value->id), intval($found['rows'][0]['id']));
        }
        $this->assertSame(0, $this->data($this->tool($key, 'search_data', ['table' => static::TABLE, 'q' => 'nothing-like-it']))['count']);
    }

    public function testColumnsAreNotAddedToTheTablesOfTheSystem(): void
    {
        $key = $this->key(TestDefine::TESTDATA_USER_LOGINID_ADMIN, [ApiScope::TABLE_READ, ApiScope::TABLE_WRITE]);
        $denied = $this->tool($key, 'plan_columns', ['table' => 'user', 'columns' => [['name' => 'mcp_x', 'type' => 'text']]]);
        $this->assertTrue($denied['isError']);
        $this->assertStringContainsString('the tables of the system', (string) $denied['content'][0]['text']);
        $this->assertTrue($this->tool($key, 'plan_columns', ['table' => 'no_such_table', 'columns' => [['name' => 'x', 'type' => 'text']]])['isError']);
        $this->assertNull(CustomColumn::getEloquent('mcp_x', CustomTable::getEloquent('user')));
    }

    public function testAViewMadeFromThePlan(): void
    {
        $key = $this->madeTable();
        $request = [
            'table' => static::TABLE,
            'name' => 'Lent from December',
            'columns' => ['item', 'due', 'state'],
            'filters' => [
                ['column' => 'state', 'condition' => 'in', 'value' => ['lent']],
                ['column' => 'due', 'condition' => 'on_or_after', 'value' => '2026-12-01'],
            ],
            'sorts' => [['column' => 'due', 'direction' => 'desc']],
        ];
        // a condition the type has not, a value that is not a date, a column the table has not
        $wrong = $request;
        $wrong['filters'][0] = ['column' => 'item', 'condition' => 'gt', 'value' => '1'];
        $this->assertStringContainsString('one of', (string) $this->tool($key, 'plan_view', $wrong)['content'][0]['text']);
        $wrong = $request;
        $wrong['filters'][1]['value'] = 'next week';
        $this->assertTrue($this->tool($key, 'plan_view', $wrong)['isError']);
        $this->assertTrue($this->tool($key, 'plan_view', ['columns' => ['nothing']] + $request)['isError']);

        $planned = $this->data($this->tool($key, 'plan_view', $request));
        $this->assertSame('Lent from December', $planned['plan']['name']);
        $table = CustomTable::getEloquent(static::TABLE);
        $this->assertFalse(\Exceedone\Exment\Model\CustomView::query()->where('custom_table_id', $table->id)->where('view_view_name', 'Lent from December')->exists(), 'the plan makes nothing');
        // the confirmation of another tool, or of another request: nothing made
        $columnsPlan = $this->data($this->tool($key, 'plan_columns', ['table' => static::TABLE, 'columns' => [['name' => 'note', 'type' => 'text']]]));
        $this->assertTrue($this->tool($key, 'create_view', $request + ['confirmation' => $columnsPlan['confirmation']])['isError']);
        $this->assertTrue($this->tool($key, 'create_view', ['sorts' => []] + $request + ['confirmation' => $planned['confirmation']])['isError']);

        // two rows: only the one lent from December is in the view
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        foreach ([['A', '2026-12-10', 'lent'], ['B', '2026-12-11', 'returned'], ['C', '2026-11-01', 'lent']] as [$item, $due, $state]) {
            $row = $table->getValueModel();
            $row->setValue(['item' => $item, 'due' => $due, 'state' => $state]);
            $row->save();
        }

        $made = $this->data($this->tool($key, 'create_view', $request + ['confirmation' => $planned['confirmation']]));
        $this->assertSame('Lent from December', $made['made']['view']);
        $view = \Exceedone\Exment\Model\CustomView::query()->where('custom_table_id', $table->id)->where('view_view_name', 'Lent from December')->first();
        $this->assertNotNull($view);
        $this->assertStringEndsWith('?view=' . $view->suuid, $made['made']['url']);
        $this->assertSame(\Exceedone\Exment\Enums\ViewType::SYSTEM, intval($view->view_type));
        $this->assertSame(3, $view->custom_view_columns()->count());
        $this->assertSame(-1, intval($view->custom_view_sorts()->first()->sort));
        System::clearCache();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $rows = $view->filterSortModel(CustomTable::getEloquent(static::TABLE)->getValueModel()->query())->get();
        $this->assertSame(['A'], $rows->map(fn ($r) => $r->getValue('item'))->all());
        $this->assertTrue(\DB::table('admin_operation_log')->where('path', 'mcp/create_view')->exists(), 'kept in the operation log');

        // the same name again: refused, the view is not changed
        $again = $this->tool($key, 'plan_view', $request);
        $this->assertStringContainsString('already', (string) $again['content'][0]['text']);
        // not for the tables of the system
        $this->assertTrue($this->tool($key, 'plan_view', ['table' => 'user', 'name' => 'x', 'columns' => ['user_name']])['isError']);
    }

    /**
     * A view sorts by a column with a search index only (as the view page offers): a sort by
     * another column was kept and not applied, the rows came in the order they were made.
     */
    public function testAViewSortsByAnIndexedColumnOnly(): void
    {
        $key = $this->madeTable();
        // a number: made without a search index
        $columns = ['table' => static::TABLE, 'columns' => [['name' => 'amount', 'label' => 'Amount', 'type' => 'integer']]];
        $planned = $this->data($this->tool($key, 'plan_columns', $columns));
        $this->data($this->tool($key, 'add_columns', $columns + ['confirmation' => $planned['confirmation']]));
        System::clearCache();
        $table = CustomTable::getEloquent(static::TABLE);
        $this->assertFalse(boolval(CustomColumn::getEloquent('amount', $table)->index_enabled));

        $described = [];
        foreach ((array) $this->data($this->tool($key, 'get_table', ['table' => static::TABLE]))['columns'] as $column) {
            $described[$column['column']] = $column;
        }
        $this->assertFalse($described['amount']['sortable']);
        $this->assertTrue($described['due']['sortable']);

        $byAmount = ['table' => static::TABLE, 'name' => 'By amount', 'columns' => ['item', 'amount'], 'sorts' => [['column' => 'amount', 'direction' => 'desc']]];
        $refused = $this->tool($key, 'plan_view', $byAmount);
        $this->assertTrue($refused['isError']);
        $this->assertStringContainsString('search index', (string) $refused['content'][0]['text']);

        // by a column with one: the rows in that order
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        foreach ([['A', '2026-12-10'], ['B', '2026-12-12'], ['C', '2026-12-11']] as [$item, $due]) {
            $row = $table->getValueModel();
            $row->setValue(['item' => $item, 'due' => $due, 'state' => 'lent']);
            $row->save();
        }
        $byDue = ['table' => static::TABLE, 'name' => 'By due', 'columns' => ['item', 'due'], 'sorts' => [['column' => 'due', 'direction' => 'desc']]];
        $planned = $this->data($this->tool($key, 'plan_view', $byDue));
        $this->data($this->tool($key, 'create_view', $byDue + ['confirmation' => $planned['confirmation']]));
        System::clearCache();
        $view = \Exceedone\Exment\Model\CustomView::query()->where('custom_table_id', $table->id)->where('view_view_name', 'By due')->firstOrFail();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $rows = $view->filterSortModel(CustomTable::getEloquent(static::TABLE)->getValueModel()->query())->get();
        $this->assertSame(['B', 'C', 'A'], $rows->map(fn ($r) => $r->getValue('item'))->all());
    }

    public function testTheTableIsPutInTheMenu(): void
    {
        $key = $this->madeTable();
        $table = CustomTable::getEloquent(static::TABLE);
        $menus = fn () => \Exceedone\Exment\Model\Menu::query()->where('menu_type', 'table')->where('menu_target', $table->id);
        // a folder that is not there: refused, naming the folders
        $denied = $this->tool($key, 'plan_menu', ['table' => static::TABLE, 'folder' => 'mcp_build_folder']);
        $this->assertStringContainsString('folder', (string) $denied['content'][0]['text']);

        $folder = new \Exceedone\Exment\Model\Menu();
        $folder->parent_id = 0;
        $folder->order = 99;
        $folder->title = 'MCP folder';
        $folder->icon = 'fa-folder';
        $folder->uri = '#';
        $folder->menu_type = 'parent_node';
        $folder->menu_name = 'mcp_build_folder';
        $folder->save();

        $request = ['table' => static::TABLE, 'folder' => 'mcp_build_folder'];
        $planned = $this->data($this->tool($key, 'plan_menu', $request));
        $this->assertSame(['table' => static::TABLE, 'label' => 'Equipment loans', 'folder' => 'mcp_build_folder'], $planned['plan']);
        $this->assertFalse($menus()->exists(), 'the plan adds nothing');
        // the confirmation of another request (the top) or a made-up one: nothing added
        $this->assertTrue($this->tool($key, 'add_menu', ['table' => static::TABLE, 'confirmation' => $planned['confirmation']])['isError']);
        $this->assertTrue($this->tool($key, 'add_menu', $request + ['confirmation' => 'made-up'])['isError']);
        $this->assertFalse($menus()->exists());

        $this->data($this->tool($key, 'add_menu', $request + ['confirmation' => $planned['confirmation']]));
        $menu = $menus()->first();
        $this->assertNotNull($menu);
        $this->assertSame(intval($folder->id), intval($menu->parent_id));
        $this->assertSame('Equipment loans', $menu->title);
        $this->assertSame(static::TABLE, $menu->uri);
        $this->assertTrue(\DB::table('admin_operation_log')->where('path', 'mcp/add_menu')->exists(), 'kept in the operation log');

        // in the menu already: refused, nothing moved
        $again = $this->tool($key, 'plan_menu', ['table' => static::TABLE]);
        $this->assertStringContainsString('already', (string) $again['content'][0]['text']);
        $this->assertSame(1, $menus()->count());
        // not for the tables of the system
        $this->assertTrue($this->tool($key, 'plan_menu', ['table' => 'user'])['isError']);
    }

    public function testWhatMcpMadeIsTakenBackInFeatureManagement(): void
    {
        $key = $this->madeTable();
        $menu = $this->data($this->tool($key, 'plan_menu', ['table' => static::TABLE]));
        $this->data($this->tool($key, 'add_menu', ['table' => static::TABLE, 'confirmation' => $menu['confirmation']]));
        $columns = ['table' => static::TABLE, 'columns' => [['name' => 'note', 'type' => 'text'], ['name' => 'kept', 'type' => 'text']]];
        $planned = $this->data($this->tool($key, 'plan_columns', $columns));
        $this->data($this->tool($key, 'add_columns', $columns + ['confirmation' => $planned['confirmation']]));
        System::clearCache();
        $table = CustomTable::getEloquent(static::TABLE);
        $row = $table->getValueModel();
        $row->setValue(['item' => 'x', 'kept' => 'a value']);
        $row->save();

        // the row of the feature has the button; the tools have no such thing (the pages of the
        // administrators: their guard again, after the calls of MCP)
        \Auth::forgetGuards();
        \Auth::shouldUse('admin');
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
        $this->get(admin_url('feature'))->assertOk()->assertSee('data-feature-mcp-undo', false);
        $this->assertNotContains('undo', array_map(fn ($n) => explode('_', $n)[0], McpTools::names()));

        // 1. the columns: the empty one goes, the one with a value stays
        $this->post(admin_url('feature/mcp/undo'))->assertRedirect(admin_url('feature'));
        System::clearCache();
        $table = CustomTable::getEloquent(static::TABLE);
        $this->assertNull(CustomColumn::getEloquent('note', $table));
        $this->assertInstanceOf(CustomColumn::class, CustomColumn::getEloquent('kept', $table));
        // 2. the menu item
        $menus = fn () => \Exceedone\Exment\Model\Menu::query()->where('menu_type', 'table')->where('menu_name', static::TABLE);
        $this->assertTrue($menus()->exists());
        $this->post(admin_url('feature/mcp/undo'))->assertRedirect(admin_url('feature'));
        $this->assertFalse($menus()->exists());
        // a view made by MCP (outside of the order above: the last now) goes, the other views stay
        \Auth::forgetGuards();
        $view = ['table' => static::TABLE, 'name' => 'Made by MCP', 'columns' => ['item']];
        $viewPlan = $this->data($this->tool($key, 'plan_view', $view));
        $this->data($this->tool($key, 'create_view', $view + ['confirmation' => $viewPlan['confirmation']]));
        \Auth::forgetGuards();
        \Auth::shouldUse('admin');
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
        $views = fn () => \Exceedone\Exment\Model\CustomView::query()->where('custom_table_id', CustomTable::getEloquent(static::TABLE)->id);
        $before = $views()->count();
        $this->post(admin_url('feature/mcp/undo'))->assertRedirect(admin_url('feature'));
        $this->assertFalse($views()->where('view_view_name', 'Made by MCP')->exists());
        $this->assertSame($before - 1, $views()->count(), 'only the view MCP made');
        // 3. the table: it has a row, so it stays
        $this->post(admin_url('feature/mcp/undo'))->assertRedirect(admin_url('feature'));
        System::clearCache();
        $this->assertInstanceOf(CustomTable::class, CustomTable::getEloquent(static::TABLE));
        $this->assertTrue(\DB::table('admin_operation_log')->where('path', 'mcp/undo')->exists(), 'kept in the operation log');
        // nothing more: no button, and the address answers 404
        $this->get(admin_url('feature'))->assertOk()->assertDontSee('data-feature-mcp-undo', false);
        $this->post(admin_url('feature/mcp/undo'))->assertNotFound();
    }

    public function testOnlyASystemAdministratorWithTheScope(): void
    {
        $noScope = $this->key(TestDefine::TESTDATA_USER_LOGINID_ADMIN, [ApiScope::TABLE_READ]);
        $denied = $this->tool($noScope, 'plan_table', $this->request());
        $this->assertTrue($denied['isError']);
        $this->assertStringContainsString('"' . ApiScope::TABLE_WRITE . '"', (string) $denied['content'][0]['text']);

        $user = $this->key(TestDefine::TESTDATA_USER_LOGINID_USER1, [ApiScope::TABLE_READ, ApiScope::TABLE_WRITE]);
        $denied = $this->tool($user, 'plan_table', $this->request());
        $this->assertTrue($denied['isError']);
        $this->assertStringContainsString('system administrator', (string) $denied['content'][0]['text']);

        $this->assertTrue($this->tool($user, 'create_table', $this->request() + ['confirmation' => 'x'])['isError']);
        $this->assertTrue($this->tool($user, 'plan_columns', ['table' => TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL, 'columns' => [['name' => 'mcp_x', 'type' => 'text']]])['isError']);
        $this->assertNull(CustomTable::getEloquent(static::TABLE));
    }
}
