<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Ai\AiDataFilter;
use Exceedone\Exment\Services\Ai\AiTableAccess;
use Exceedone\Exment\Services\Ai\AiTablesGivenBefore;
use Exceedone\Exment\Services\AiAgent\AiAgentRunner;
use Exceedone\Exment\Services\AiFeatures\ByoAiOcr;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Mcp\McpTools;
use Exceedone\Exment\Services\UserApiKeys;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\OpensTablesToAi;
use Exceedone\Exment\Tests\TestDefine;

/**
 * What of a table an AI is given (AiDataFilter::TABLE_OPTION): nothing until a system administrator
 * opens it, the names of its rows only, or its rows; and the screen where it is chosen.
 */
class AiTableAccessTest extends ApiTestBase
{
    use OpensTablesToAi;
    use DatabaseTransactions;

    protected const TABLE = TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS_FORTEST;
    protected const TARGET = TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL;

    protected ?string $key = null;

    /** @var mixed the features as they were: the tests after this one need them */
    protected $features;

    protected function setUp(): void
    {
        parent::setUp();
        $this->features = System::features();
        config(['exment.features_locked' => '', 'exment.mcp_max_rows' => 50, 'exment.mcp_calls_per_minute' => 600]);
        $this->setAiAccess(AiDataFilter::ACCESS_NONE);
        $this->setFeatures([
            Features::MCP => ['enabled' => true, 'role_groups' => null],
            Features::API_KEYS => ['enabled' => true, 'role_groups' => null],
        ]);
    }

    protected function tearDown(): void
    {
        $this->setFeatures($this->features);
        parent::tearDown();
    }

    /**
     * @param mixed $settings
     */
    protected function setFeatures($settings): void
    {
        System::features($settings);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
    }

    protected function login(string $id = TestDefine::TESTDATA_USER_LOGINID_ADMIN): LoginUser
    {
        $user = LoginUser::findOrFail($id);
        $this->be($user);
        System::clearRequestSession();
        return $user;
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    protected function tool(string $name, array $arguments = []): array
    {
        $key = $this->key ??= UserApiKeys::create((int)$this->login()->base_user_id, 'ai table access', UserApiKeys::readOnlyScopes())[1];
        \Auth::forgetGuards();
        $response = $this->call('POST', exment_api_urls('api', 'mcp'), [], [], [], $this->transformHeadersToServerVars([
            'Authorization' => "Bearer $key", 'Content-Type' => 'application/json', 'Accept' => 'application/json, text/event-stream',
        ]), (string)json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $arguments]]));
        $result = $response->assertOk()->json('result');
        $json = json_decode(substr((string)$result['content'][0]['text'], strlen(McpTools::DATA_NOTE)), true);
        return ['error' => $result['isError'], 'text' => $result['content'][0]['text'], 'data' => $json['untrusted_data'] ?? null];
    }

    /**
     * A table as it is saved.
     *
     * @param mixed $id
     */
    protected function saved($id): CustomTable
    {
        return CustomTable::query()->where('id', $id)->firstOrFail();
    }

    /**
     * A row of the table that points to a row of another table made by people, with the column.
     *
     * @return array{0: CustomValue, 1: CustomColumn, 2: CustomTable}
     */
    protected function rowWithReference(): array
    {
        $this->login();
        $table = CustomTable::getEloquent(static::TABLE);
        foreach ($table->custom_columns_cache as $column) {
            $target = $column->column_type === ColumnType::SELECT_TABLE && !boolval($column->getOption('multiple_enabled')) ? $column->select_target_table : null;
            if (!$target instanceof CustomTable || !AiDataFilter::tableChoosable($target)) {
                continue;
            }
            $row = $table->getValueQuery()->get()->first(fn ($value) => !is_nullorempty($value->value[$column->column_name] ?? null));
            if ($row instanceof CustomValue) {
                return [$row, $column, $target];
            }
        }
        $this->fail('no row of the test data points to another table');
    }

    public function testATableIsClosedUntilItIsOpened(): void
    {
        $this->assertSame(AiDataFilter::ACCESS_NONE, AiDataFilter::tableAccess(new CustomTable(['table_name' => 'new'])), 'a new table is closed');
        $this->assertSame([], $this->tool('list_tables')['data']);
        $missing = $this->tool('get_table', ['table' => 'not_a_table'])['text'];
        foreach ([AiDataFilter::ACCESS_NONE, AiDataFilter::ACCESS_NAME, 'something else', '1'] as $level) {
            $this->setAiAccess($level, static::TARGET);
            $this->assertSame($missing, $this->tool('get_table', ['table' => static::TARGET])['text'], $level);
            $this->assertTrue($this->tool('search_data', ['table' => static::TARGET])['error'], $level);
        }
        $this->setAiAccess(AiDataFilter::ACCESS_READ, static::TARGET);
        $this->assertSame([static::TARGET], array_column($this->tool('list_tables')['data'], 'table'));
        $this->assertFalse($this->tool('search_data', ['table' => static::TARGET])['error']);

        // AI-OCR reads a document into a new row, and is given no row: not of this setting (ByoAiSecurityTest)
        // the other tables of the system are never opened
        $this->setAiAccess(AiDataFilter::ACCESS_READ, SystemTableName::MAIL_TEMPLATE);
        $this->assertTrue(AiDataFilter::tableHidden(CustomTable::getEloquent(SystemTableName::MAIL_TEMPLATE)));
    }

    public function testTheNamesOfTheRowsPointedTo(): void
    {
        [$row, $column, $target] = $this->rowWithReference();
        $name = strval($column->column_name);
        $id = intval($row->value[$name]);
        $args = ['table' => static::TABLE, 'id' => $row->id];
        $this->setAiAccess(AiDataFilter::ACCESS_READ, static::TABLE);

        // closed: neither the id nor the name
        $given = $this->tool('get_data', $args)['data'];
        $this->assertArrayNotHasKey($name, $given['value']);
        $this->assertArrayNotHasKey($name, $given['references']);
        $this->login();
        $this->assertStringNotContainsString('"' . $name . '"', AiAgentRunner::data($row));

        // the names only: the row pointed to is named, its table is not read
        $this->setAiAccess(AiDataFilter::ACCESS_NAME, strval($target->table_name));
        $given = $this->tool('get_data', $args)['data'];
        $this->assertSame($id, intval($given['value'][$name]));
        $this->login();
        $label = AiDataFilter::label($target->getValueModel($id));
        $this->assertNotSame('', $label);
        $this->assertSame([['id' => $id, 'label' => $label]], $given['references'][$name]);
        $this->assertTrue($this->tool('get_data', ['table' => $target->table_name, 'id' => $id])['error']);
        $listed = $this->tool('search_data', ['table' => static::TABLE, 'limit' => 50])['data'];
        $this->assertArrayHasKey('references', $listed['rows'][0]);
        $columns = array_column($this->tool('get_table', ['table' => static::TABLE])['data']['columns'], null, 'column');
        $this->assertArrayNotHasKey('target_table', $columns[$name], 'a table that is not read is not named');

        // a key that is only for some tables: not the names of the others
        $admin = $this->login();
        $this->assertSame([], AiDataFilter::references($row, fn (CustomTable $table) => $table->table_name === static::TABLE));
        $this->assertArrayHasKey($name, AiDataFilter::references($row));

        // the column taken out: not its name either
        $column->setOption(AiDataFilter::COLUMN_OPTION, '1');
        $column->save();
        System::clearCache();
        System::clearRequestSession();
        $this->assertArrayNotHasKey($name, AiDataFilter::references(CustomTable::getEloquent(static::TABLE)->getValueModel($row->id)));
        $this->assertTrue($admin->isAdministrator());
    }

    public function testARowTheUserMayNotSeeIsNotNamed(): void
    {
        $this->setAiAccess(AiDataFilter::ACCESS_READ);
        [$row, $column, $target] = $this->rowWithReference();
        $this->assertArrayHasKey(strval($column->column_name), AiDataFilter::references($row));
        // a table the user has no permission for
        \DB::table(getDBTableName($target))->where('id', $row->value[$column->column_name])->update(['deleted_at' => now()]);
        System::clearRequestSession();
        $this->assertArrayNotHasKey(strval($column->column_name), AiDataFilter::references($row));
    }

    public function testALabelMadeOfAFormatDoesNotTellTheRowPointedTo(): void
    {
        config(['exment.expart_mode' => true]);
        [$row, $column, $target] = $this->rowWithReference();
        $table = $this->saved(CustomTable::getEloquent(static::TABLE)->id);
        $table->setOption('table_label_format', 'to ${value:' . $column->column_name . '}');
        $table->save();
        $label = function () use ($row): string {
            $this->login();
            return AiDataFilter::label(CustomTable::getEloquent(static::TABLE)->getValueModel($row->id));
        };
        $this->setAiAccess(AiDataFilter::ACCESS_READ, static::TABLE);
        $this->assertSame('#' . $row->id, $label());
        $this->setAiAccess(AiDataFilter::ACCESS_NAME, strval($target->table_name));
        $this->assertStringStartsWith('to ', $label());
        // of the row above it: not told what of it the label has
        $table->setOption('table_label_format', 'of ${parent:text}');
        $table->save();
        $this->assertSame('#' . $row->id, $label());
    }

    public function testTheScreenOpensTablesAndTakesOutColumns(): void
    {
        $this->login();
        $table = CustomTable::getEloquent(static::TABLE);
        $other = CustomTable::getEloquent(static::TARGET);
        // one setting for every AI: at the top of the tab "AI", on a page of its own
        $this->get(admin_url('feature'))->assertOk()->assertSee(exmtrans('ai_tables.nothing'))->assertSee(admin_url('ai_tables'), false);
        $this->get(admin_url('ai_tables'))->assertOk()->assertSee('exm-ai-tables-state', false)->assertSee($table->table_name);
        $columns = $this->get(admin_url('ai_tables/columns/' . $table->id))->assertOk()->json('columns');
        $this->assertCount($table->custom_columns_cache->count(), $columns);
        $this->assertSame(['write'], array_values(array_unique(array_column($columns, 'level'))));

        $taken = $columns[0];
        $this->reading([$table->id => ['level' => 'read', 'columns' => [$taken['id'] => 'none', $columns[1]['id'] => 'read', $columns[2]['id'] => 'write']], $other->id => ['level' => 'name', 'columns' => []]])
            ->assertSessionHas('toastr');
        $this->get(admin_url('feature'))->assertOk()->assertDontSee(exmtrans('ai_tables.nothing'));
        $this->assertSame(AiDataFilter::ACCESS_READ, AiDataFilter::tableAccess($this->saved($table->id)));
        $this->assertSame(AiDataFilter::ACCESS_NAME, AiDataFilter::tableAccess($this->saved($other->id)));
        $this->assertSame([$taken['name']], AiDataFilter::excludedNames(CustomTable::getEloquent($table->id)));

        $this->assertSame(['none', 'read', 'write'], array_slice(array_column($this->get(admin_url('ai_tables/columns/' . $table->id))->json('columns'), 'level'), 0, 3));

        // the ones not sent stay as they are; closed again
        $this->reading([$table->id => ['level' => 'none', 'columns' => []]]);
        $this->get(admin_url('feature'))->assertOk()->assertSee(exmtrans('ai_tables.nothing'));
        $this->assertSame(AiDataFilter::ACCESS_NONE, AiDataFilter::chosenAccess($this->saved($table->id)));
        $this->reading([$table->id => ['level' => '', 'columns' => []]]);
        $this->assertNull(AiDataFilter::chosenAccess($this->saved($table->id)), 'not chosen again');
        $this->assertSame(AiDataFilter::ACCESS_NONE, AiDataFilter::tableAccess($this->saved($table->id)));
        $this->assertSame(AiDataFilter::ACCESS_NAME, AiDataFilter::tableAccess($this->saved($other->id)));
        $this->assertSame([$taken['name']], AiDataFilter::excludedNames(CustomTable::getEloquent($table->id)));

        // what cannot be read changes nothing
        foreach (['nonsense', json_encode([$other->id => ['level' => 'all']]), json_encode([$table->id => ['level' => 'read'], $other->id => 'read']), json_encode([$table->id => ['level' => 'read', 'columns' => [$taken['id'] => true]]])] as $sent) {
            $this->post(admin_url('ai_tables'), ['tables' => $sent])->assertRedirect(admin_url('ai_tables'));
            $this->assertSame(AiDataFilter::ACCESS_NONE, AiDataFilter::tableAccess($this->saved($table->id)));
            $this->assertSame(AiDataFilter::ACCESS_NAME, AiDataFilter::tableAccess($this->saved($other->id)));
        }
        // a table of the system is neither shown nor opened
        $mail = CustomTable::getEloquent(SystemTableName::MAIL_TEMPLATE);
        $this->assertNotContains(intval($mail->id), array_column(AiTableAccess::tables(), 'id'));
        $this->get(admin_url('ai_tables/columns/' . $mail->id))->assertNotFound();
        $this->reading([$mail->id => ['level' => 'read', 'columns' => []]]);
        $this->assertNull($this->saved($mail->id)->getOption(AiDataFilter::TABLE_OPTION) ?: null);
    }

    /**
     * @param array<int, mixed> $rows
     * @return \Illuminate\Testing\TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    protected function reading(array $rows)
    {
        return $this->post(admin_url('ai_tables'), ['tables' => json_encode($rows)])->assertRedirect(admin_url('ai_tables'));
    }

    public function testTheLevelsOfATableAndOfAColumn(): void
    {
        $this->login();
        $table = CustomTable::getEloquent(static::TABLE);
        $column = $table->custom_columns_cache->firstWhere('column_name', 'text');
        $this->assertInstanceOf(CustomColumn::class, $column);
        // a table can be read and changed, one of the system is read at most
        $rows = array_column(AiTableAccess::tables(), 'writable', 'name');
        $this->assertTrue($rows[static::TABLE]);
        $this->assertFalse($rows['user']);
        $user = CustomTable::getEloquent('user');
        $this->reading([$user->id => ['level' => 'write', 'columns' => []]]);
        $this->assertFalse(AiDataFilter::tableWritable($this->saved($user->id)));

        foreach (['none' => [false, false], 'name' => [false, false], 'read' => [true, false], 'write' => [true, true]] as $level => [$read, $write]) {
            foreach (['none' => [false, false], 'read' => [true, false], 'write' => [true, true]] as $columnLevel => [$columnRead, $columnWrite]) {
                $this->reading([$table->id => ['level' => $level, 'columns' => [$column->id => $columnLevel]]]);
                $saved = $this->saved($table->id);
                $savedColumn = $this->savedColumn($column->id);
                $now = "$level / $columnLevel";
                $this->assertSame([!$read, $write], [AiDataFilter::tableHidden($saved), AiDataFilter::tableWritable($saved)], $now);
                $this->assertSame([!$columnRead, $columnWrite], [AiDataFilter::columnExcluded($savedColumn), AiDataFilter::columnWritable($savedColumn)], $now);
                // AI-OCR puts data in, for a table at any level: only the level of the column counts
                $this->assertSame($columnWrite, in_array('text', array_map(fn ($c) => $c->column_name, ByoAiOcr::columns($saved)), true), $now);
            }
        }
    }

    public function testTheTablesATablePointsToAreSuggested(): void
    {
        [, , $target] = $this->rowWithReference();
        $tables = array_column(AiTableAccess::tables(), null, 'name');
        $this->assertContains(intval($target->id), $tables[static::TABLE]['links']);
        $this->assertContains(intval(CustomTable::getEloquent(SystemTableName::USER)->id), $tables[static::TABLE]['links']);
    }

    /**
     * A user who may change the settings of the tables, and is not a system administrator.
     */
    protected function loginAsManager(): LoginUser
    {
        $manager = $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        \Exceedone\Exment\Model\RoleGroupPermission::query()->where('role_group_permission_type', \Exceedone\Exment\Enums\RoleType::SYSTEM)->get()
            ->each(function ($permission) {
                $permission->permissions = array_values(array_unique(array_merge((array)$permission->permissions, [Permission::CUSTOM_TABLE])));
                $permission->save();
            });
        \Exceedone\Exment\Model\RoleGroupUserOrganization::query()->insert(['role_group_id' => \Exceedone\Exment\Model\RoleGroupPermission::query()
            ->where('role_group_permission_type', \Exceedone\Exment\Enums\RoleType::SYSTEM)->value('role_group_id'), 'role_group_user_org_type' => 'user', 'role_group_target_id' => $manager->base_user_id]);
        System::clearCache();
        $manager = $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->assertTrue($manager->hasPermission(Permission::CUSTOM_TABLE));
        $this->assertFalse($manager->isAdministrator());
        return $manager;
    }

    /**
     * Who manages a table may take a column from AI, or have it read only; giving it back is for a
     * system administrator, whatever is posted.
     */
    public function testWhoManagesATableOnlyNarrowsWhatAiDoesWithAColumn(): void
    {
        $table = CustomTable::getEloquent(static::TABLE);
        // no index: a change of one would end the transaction of the test
        $column = $table->custom_columns_cache->first(fn ($c) => $c->column_type === ColumnType::TEXTAREA && !boolval($c->index_enabled));
        $url = admin_urls('column', $table->table_name, $column->id);
        $level = fn () => AiDataFilter::columnLevel($this->savedColumn($column->id));
        $send = function (string $excluded, string $readonly, string $placeholder) use ($url, $column) {
            $options = array_merge((array)$this->savedColumn($column->id)->options, ['ai_excluded' => $excluded, 'ai_readonly' => $readonly, 'placeholder' => $placeholder]);
            $this->put($url, ['column_view_name' => $column->column_view_name, 'column_type' => $column->column_type, 'options' => $options]);
            $this->assertSame($placeholder, $this->savedColumn($column->id)->getOption('placeholder'), 'the form is saved');
            System::clearCache();
            System::clearRequestSession();
        };
        $this->loginAsManager();
        $this->assertSame('write', $level());
        $this->get($url . '/edit')->assertOk()->assertSee(exmtrans('custom_column.options.ai_excluded'))->assertDontSee(exmtrans('custom_column.ai_table_open'), false);
        $send('0', '1', 'a');
        $this->assertSame('read', $level(), 'narrower: read only');
        $send('0', '0', 'b');
        $this->assertSame('read', $level(), 'not wider');
        $send('1', '0', 'c');
        $this->assertSame('none', $level(), 'narrower: not given');
        $send('0', '1', 'd');
        $this->assertSame('none', $level(), 'read only is wider than not given');
        // saved without the form
        $direct = $this->savedColumn($column->id);
        AiDataFilter::setColumnLevel($direct, 'write');
        $direct->save();
        $this->assertSame('none', $level());

        $this->login();
        $send('0', '0', 'e');
        $this->assertSame('write', $level(), 'a system administrator gives it back');
    }

    /** @param mixed $id */
    protected function savedColumn($id): CustomColumn
    {
        return CustomColumn::query()->where('id', $id)->firstOrFail();
    }

    /** Who manages a table is told that AI reads it, and who gives a column back to AI. */
    public function testTheColumnPageSaysThatAiReadsTheTable(): void
    {
        $this->setAiAccess(AiDataFilter::ACCESS_READ, static::TABLE);
        $column = CustomTable::getEloquent(static::TABLE)->custom_columns_cache->first(fn ($c) => $c->column_type === ColumnType::TEXT);
        $column = $this->savedColumn($column->id);
        AiDataFilter::setColumnLevel($column, 'none');
        $column->save();
        $this->loginAsManager();
        $this->get(admin_urls('column', static::TABLE, $column->id, 'edit'))->assertOk()
            ->assertSee(exmtrans('custom_column.ai_table_open'), false)->assertSee(exmtrans('custom_column.ai_admin_only'));
    }

    /** @param mixed $id */
    protected function assertSavedLevel(string $level, $id): void
    {
        $this->assertSame($level, AiDataFilter::tableAccess($this->saved($id)));
    }

    public function testOnlyASystemAdministratorOpensATable(): void
    {
        $table = CustomTable::getEloquent(static::TABLE);
        // may change the settings of the tables, not a system administrator
        $manager = $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->assertFalse($manager->isAdministrator());
        $ajax = ['X-Requested-With' => 'XMLHttpRequest'];
        foreach ([$this->get(admin_url('ai_tables'), $ajax), $this->get(admin_url('ai_tables/columns/' . $table->id), $ajax), $this->post(admin_url('ai_tables'), ['tables' => json_encode([$table->id => ['level' => 'read']])], $ajax)] as $response) {
            $this->assertNotSame(200, $response->getStatusCode());
        }
        $this->assertSavedLevel(AiDataFilter::ACCESS_NONE, $table->id);

        $this->loginAsManager();
        // saved without the form, an existing table and a new one
        $direct = $this->saved($table->id);
        $direct->setOption(AiDataFilter::TABLE_OPTION, AiDataFilter::ACCESS_WRITE);
        $direct->save();
        $this->assertSavedLevel(AiDataFilter::ACCESS_NONE, $table->id);
        $new = new CustomTable(['table_name' => 'ai_level_new', 'table_view_name' => 'New']);
        $new->setOption(AiDataFilter::TABLE_OPTION, AiDataFilter::ACCESS_WRITE);
        AiDataFilter::keepTableLevel($new);
        $this->assertSame(AiDataFilter::ACCESS_NONE, AiDataFilter::tableAccess($new));

        $page = $this->get(admin_urls('table', $table->id, 'edit'))->assertOk();
        $page->assertSee(exmtrans('custom_table.ai_access'))->assertDontSee('name="options[ai_access]"', false);
        $send = fn (string $color) => $this->put(admin_urls('table', $table->id), ['table_view_name' => $table->table_view_name, 'options' => ['color' => $color, 'ai_access' => 'read']]);
        $send('#112233');
        $this->assertSame('#112233', $this->saved($table->id)->getOption('color'), 'the form is saved');
        $this->assertSavedLevel(AiDataFilter::ACCESS_NONE, $table->id);

        // what is chosen is kept when another person saves the form
        $this->setAiAccess(AiDataFilter::ACCESS_NAME, static::TABLE);
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $send('#445566');
        $this->assertSame('#445566', $this->saved($table->id)->getOption('color'));
        $this->assertSavedLevel(AiDataFilter::ACCESS_NAME, $table->id);

        $this->login();
        $this->get(admin_urls('table', $table->id, 'edit'))->assertOk()->assertSee('name="options[ai_access]"', false);
        $send('#778899');
        $this->assertSavedLevel(AiDataFilter::ACCESS_READ, $table->id);
    }

    /** The setting before this one, "Hidden from AI": a table hidden stays closed, whatever opens by itself. */
    public function testATableHiddenBeforeStaysClosed(): void
    {
        $ids = [];
        foreach ([static::TABLE => ['ai_hidden' => '1', 'color' => '#112233'], static::TARGET => ['ai_hidden' => '0'], TestDefine::TESTDATA_TABLE_NAME_EDIT => ['ai_hidden' => '1', 'ai_access' => 'read']] as $name => $options) {
            $ids[$name] = CustomTable::getEloquent($name)->id;
            \DB::table('custom_tables')->where('id', $ids[$name])->update(['options' => json_encode($options)]);
        }
        $migration = require dirname(__DIR__, 2) . '/database/migrations/2027_04_06_000002_ai_hidden_to_ai_access.php';
        // twice: a second run changes nothing
        $migration->up();
        $migration->up();
        $options = fn (string $name) => json_decode(strval(\DB::table('custom_tables')->where('id', $ids[$name])->value('options')), true);
        $this->assertEquals(['color' => '#112233', 'ai_access' => 'none'], $options(static::TABLE));
        $this->assertSame([], $options(static::TARGET));
        $this->assertSame(['ai_access' => 'read'], $options(TestDefine::TESTDATA_TABLE_NAME_EDIT), 'what was chosen since is kept');
        $this->assertSame(AiDataFilter::ACCESS_NONE, AiDataFilter::chosenAccess($this->saved($ids[static::TABLE])));
    }

    public function testTheTablesGivenBeforeStayOpenWhereAnAiIsUsed(): void
    {
        $id = CustomTable::getEloquent(static::TARGET)->id;
        \DB::table('custom_tables')->where('id', $id)->update(['options' => json_encode(['ai_hidden' => '1'])]);
        $this->setAiAccess(AiDataFilter::ACCESS_NAME, SystemTableName::USER);
        $this->assertSame(AiDataFilter::ACCESS_NONE, AiDataFilter::chosenAccess($this->saved($id)), 'before the migration too');

        // no feature that gives rows to an AI: nothing is opened
        $this->setFeatures([Features::MCP => ['enabled' => false], Features::AI_AGENT => ['enabled' => false]]);
        $this->assertSame(0, AiTablesGivenBefore::keep());
        $this->assertSame(AiDataFilter::ACCESS_NONE, AiDataFilter::tableAccess(CustomTable::getEloquent(static::TABLE)));

        $this->setFeatures([Features::MCP => ['enabled' => true, 'role_groups' => null], Features::API_KEYS => ['enabled' => true, 'role_groups' => null]]);
        // a table a feature opens by itself keeps the level of the feature; its name only: it was read before
        $byFeature = [TestDefine::TESTDATA_TABLE_NAME_EDIT => AiDataFilter::ACCESS_WRITE, TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL => AiDataFilter::ACCESS_NAME];
        AiDataFilter::openByDefault('test', fn (CustomTable $table) => $byFeature[strval($table->table_name)] ?? null);
        try {
            $this->assertGreaterThan(0, AiTablesGivenBefore::keep());
            $this->assertSame(AiDataFilter::ACCESS_WRITE, AiDataFilter::tableAccess(CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT)));
            $this->assertNull($this->saved(CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT)->id)->getOption(AiDataFilter::TABLE_OPTION));
            $this->assertSame(AiDataFilter::ACCESS_READ, AiDataFilter::tableAccess(CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL)));
            $this->assertSame(0, AiTablesGivenBefore::keep(), 'run again: nothing more');
        } finally {
            AiDataFilter::openByDefault('test', fn (CustomTable $table) => null);
        }
        $this->assertSame(AiDataFilter::ACCESS_READ, AiDataFilter::tableAccess(CustomTable::getEloquent(static::TABLE)), 'read, not written');
        $this->assertSame(AiDataFilter::ACCESS_NAME, AiDataFilter::tableAccess(CustomTable::getEloquent(SystemTableName::USER)), 'chosen already');
        $this->assertNull($this->saved(CustomTable::getEloquent(SystemTableName::MAIL_TEMPLATE)->id)->getOption(AiDataFilter::TABLE_OPTION), 'not a table of the system');
        $this->assertSame(AiDataFilter::ACCESS_NONE, AiDataFilter::tableAccess($this->saved($id)), 'hidden before');
        $this->assertSame(AiDataFilter::ACCESS_NONE, AiDataFilter::tableAccess(new CustomTable(['table_name' => 'new'])), 'a table made later is closed');
    }

    /** The words of a search are not looked for in the names of a table that is closed. */
    public function testTheNamesOfAClosedTableAreNotSearched(): void
    {
        [, $column, $target] = $this->rowWithReference();
        \DB::table('custom_columns')->where('id', $column->id)->update(['options' => json_encode(['index_enabled' => '1', 'freeword_search' => '1'] + (array)$column->options)]);
        $searched = function () use ($column): bool {
            System::clearCache();
            System::clearRequestSession();
            return AiDataFilter::searchColumns($this->saved(CustomTable::getEloquent(static::TABLE)->id))->contains('id', $column->id);
        };
        $this->setAiAccess(AiDataFilter::ACCESS_READ, static::TABLE);
        $this->assertFalse($searched());
        $this->setAiAccess(AiDataFilter::ACCESS_NAME, strval($target->table_name));
        $this->assertTrue($searched());
    }

    /** The name of a user is not given when the column of the name is not. */
    public function testTheNameOfAUserWithItsColumnNotGiven(): void
    {
        $this->setAiAccess(AiDataFilter::ACCESS_NAME, SystemTableName::USER);
        $id = $this->login()->base_user_id;
        $this->assertNotEmpty(AiDataFilter::userName($id));
        $column = $this->savedColumn(CustomColumn::getEloquent('user_name', SystemTableName::USER)->id);
        AiDataFilter::setColumnLevel($column, AiDataFilter::COLUMN_NONE);
        $column->save();
        System::clearCache();
        System::clearRequestSession();
        $this->assertNull(AiDataFilter::userName($id));
    }

    public function testATemplateDoesNotOpenATable(): void
    {
        $this->login();
        $this->setAiAccess(AiDataFilter::ACCESS_READ);
        $exported = CustomTable::getEloquent(static::TARGET)->getTemplateExportItems();
        $this->assertArrayNotHasKey('ai_access', (array)($exported['options'] ?? []));

        // the table of the database is made outside the transaction of the test: taken away at the end
        $this->setAiAccess(AiDataFilter::ACCESS_NONE);
        $name = 'ai_access_' . strtolower(\Str::random(8));
        app(\Exceedone\Exment\Services\TemplateImportExport\TemplateImporter::class)->import(['custom_tables' => [[
            'table_name' => $name, 'table_view_name' => 'From a template', 'options' => ['search_enabled' => '1', 'ai_access' => 'read'], 'custom_columns' => [],
        ]]], false, true);
        $table = CustomTable::query()->where('table_name', $name)->first();
        $this->assertInstanceOf(CustomTable::class, $table);
        [$searched, $access] = [strval($table->getOption('search_enabled')), $table->getOption(AiDataFilter::TABLE_OPTION)];
        $table->delete();
        $this->assertSame('1', $searched, 'the other options are imported');
        $this->assertNull($access);
    }
}
