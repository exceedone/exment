<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Controllers\McpController;
use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Enums\RelationType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Mcp\McpTools;
use Exceedone\Exment\Services\Mcp\TableBuilder;
use Exceedone\Exment\Services\SchemaUpdates;
use Exceedone\Exment\Services\Storage\PublicValueResolver;
use Exceedone\Exment\Services\Storage\ShadowlessQuery;
use Exceedone\Exment\Services\UserApiKeys;
use Exceedone\Exment\Tests\OpensTablesToAi;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The tools of MCP that relate tables, point a column to a table and add rows (an app built with
 * sample data), and the structured content of the answers. The tables and relations are made
 * outside a transaction: the test takes them away (and the pivot tables).
 */
class McpBuildRelationsRowsTest extends FeatureTestBase
{
    use OpensTablesToAi;
    protected const SITE = 'mcp_rr_site';
    protected const CHECK = 'mcp_rr_check';
    protected const TAG = 'mcp_rr_tag';

    /** @var mixed the features of the site before the test (put back: no transaction) */
    protected $features;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTablesToAi();
        $this->initAllTest();
        Features::reset();
        config(['exment.features_locked' => '', 'exment.mcp_calls_per_minute' => 120]);
        $this->features = System::features();
        $this->setFeatures(true);
        foreach ([TestDefine::TESTDATA_USER_LOGINID_ADMIN, TestDefine::TESTDATA_USER_LOGINID_USER1, TestDefine::TESTDATA_USER_LOGINID_USER2] as $id) {
            RateLimiter::clear(McpController::limiterKey((int) $id));
        }
        $this->dropTables();
    }

    protected function tearDown(): void
    {
        \Exceedone\Exment\Model\UserApiKey::query()->where('name', 'mcp relations rows test')->delete();
        $this->dropTables();
        System::features($this->features);
        System::clearRequestSession();
        Features::reset();
        parent::tearDown();
    }

    protected function dropTables(): void
    {
        $tables = CustomTable::query()->whereIn('table_name', [static::SITE, static::CHECK, static::TAG])->get();
        $ids = $tables->pluck('id')->all();
        if (count($ids) > 0) {
            foreach (CustomRelation::query()->whereIn('parent_custom_table_id', $ids)->orWhereIn('child_custom_table_id', $ids)->get() as $relation) {
                $pivot = $relation->getRelationName();
                $relation->delete();
                \Schema::dropIfExists($pivot);
            }
        }
        // the children first (a column that points to a table)
        foreach ([static::CHECK, static::TAG, static::SITE] as $name) {
            foreach (CustomTable::query()->where('table_name', $name)->get() as $table) {
                $table->delete();
            }
        }
        System::clearCache();
    }

    protected function setFeatures(bool $build): void
    {
        System::features([
            Features::MCP => ['enabled' => true, 'role_groups' => null],
            Features::API_KEYS => ['enabled' => true, 'role_groups' => null],
            Features::MCP_BUILD => ['enabled' => $build, 'role_groups' => null],
            // the rows are of this switch, whoever makes the tables
            Features::MCP_WRITE => ['enabled' => $build, 'role_groups' => null],
        ]);
        System::clearRequestSession();
        Features::reset();
    }

    /** @param array<int, string> $scopes */
    protected function key(string $loginId, array $scopes): string
    {
        $base = (int) LoginUser::findOrFail($loginId)->base_user_id;
        return UserApiKeys::create($base, 'mcp relations rows test', $scopes)[1];
    }

    protected function adminKey(): string
    {
        return $this->key(TestDefine::TESTDATA_USER_LOGINID_ADMIN, [ApiScope::TABLE_READ, ApiScope::TABLE_WRITE, ApiScope::VALUE_READ, ApiScope::VALUE_WRITE]);
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    protected function tool(string $bearer, string $name, array $arguments = []): array
    {
        \Auth::forgetGuards();
        $response = $this->call('POST', exment_api_urls('api', 'mcp'), [], [], [], $this->transformHeadersToServerVars([
            'Authorization' => "Bearer $bearer",
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
        ]), (string) json_encode(['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $arguments]]));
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

    /** @param array<string, mixed> $result */
    protected function error(array $result): string
    {
        $this->assertTrue($result['isError']);
        $this->assertArrayNotHasKey('structuredContent', $result, 'errors are text only');
        return (string) $result['content'][0]['text'];
    }

    /**
     * Plan, then do, with the confirmation of the plan.
     *
     * @param array<string, mixed> $request
     * @return mixed
     */
    protected function planned(string $key, string $plan, string $do, array $request)
    {
        $planned = $this->data($this->tool($key, $plan, $request));
        $done = $this->data($this->tool($key, $do, $request + ['confirmation' => $planned['confirmation']]));
        System::clearCache();
        return $done;
    }

    /**
     * The tables of an inspection app: sites, the checks of a site (a column that points to the
     * sites too), tags.
     */
    protected function makeTables(string $key): void
    {
        $this->planned($key, 'plan_table', 'create_table', ['table' => static::SITE, 'label' => 'Sites', 'columns' => [
            ['name' => 'site_name', 'label' => 'Name', 'type' => 'text', 'required' => true],
            ['name' => 'city', 'label' => 'City', 'type' => 'text'],
        ]]);
        $this->planned($key, 'plan_table', 'create_table', ['table' => static::CHECK, 'label' => 'Checks', 'columns' => [
            ['name' => 'result', 'label' => 'Result', 'type' => 'select', 'choices' => ['ok', 'ng'], 'required' => true],
            ['name' => 'checked_site', 'label' => 'Site', 'type' => 'select_table', 'target' => static::SITE],
        ]]);
        $this->planned($key, 'plan_table', 'create_table', ['table' => static::TAG, 'label' => 'Tags', 'columns' => [
            ['name' => 'tag', 'label' => 'Tag', 'type' => 'text'],
        ]]);
    }

    public function testTheAnswerIsStructuredContentToo(): void
    {
        $key = $this->adminKey();
        $result = $this->tool($key, 'plan_table', ['table' => static::SITE, 'label' => 'Sites', 'columns' => [['name' => 'site_name', 'type' => 'text']]]);
        $this->assertSame(['untrusted_data' => $this->data($result)], $result['structuredContent']);
        $this->assertStringStartsWith(McpTools::DATA_NOTE, (string) $result['content'][0]['text'], 'the text stays, for the clients before');
        $this->error($this->tool($key, 'get_table', ['table' => 'no_such_table']));
    }

    /** The block of a child in the default form of a parent. */
    protected function block(CustomTable $parent, CustomTable $child, int $type): ?\Exceedone\Exment\Model\CustomFormBlock
    {
        $form = \Exceedone\Exment\Model\CustomForm::getDefault($parent);
        return \Exceedone\Exment\Model\CustomFormBlock::query()->where('custom_form_id', $form->id)->where('form_block_type', $type)->where('form_block_target_table_id', $child->id)->first();
    }

    public function testSearchIndexesWithinTheLimitOfTheTable(): void
    {
        config(['exment.column_index_enabled_count' => 2]);
        $key = $this->adminKey();
        $request = ['table' => static::TAG, 'label' => 'Tags', 'columns' => [
            ['name' => 'kind', 'type' => 'select', 'choices' => ['a', 'b']],
            ['name' => 'note', 'type' => 'text'],
            ['name' => 'since', 'type' => 'date'],
            ['name' => 'owner', 'type' => 'user'],
        ]];
        $planned = $this->data($this->tool($key, 'plan_table', $request));
        // the first column found by words, then the columns the views filter by
        $this->assertSame([true, true, false, false], array_column($planned['plan']['columns'], 'indexed'));
        $this->assertNull($planned['plan']['columns'][0]['why']);
        $this->assertNull($planned['plan']['columns'][1]['why']);
        $this->assertStringContainsString('without one', (string) $planned['plan']['columns'][3]['why']);
        $this->data($this->tool($key, 'create_table', $request + ['confirmation' => $planned['confirmation']]));
        System::clearCache();
        $tag = CustomTable::getEloquent(static::TAG);
        $this->assertTrue(boolval(CustomColumn::getEloquent('kind', $tag)->getOption('index_enabled')));
        $this->assertTrue(boolval(CustomColumn::getEloquent('note', $tag)->getOption('freeword_search')));
        $this->assertFalse(boolval(CustomColumn::getEloquent('kind', $tag)->getOption('freeword_search')), 'found by words: the text columns only');
        $this->assertFalse(boolval(CustomColumn::getEloquent('since', $tag)->getOption('index_enabled')));
        $this->assertFalse(boolval(CustomColumn::getEloquent('owner', $tag)->getOption('index_enabled')));
        // the table has 2: a new column is made without one
        $more = $this->data($this->tool($key, 'plan_columns', ['table' => static::TAG, 'columns' => [['name' => 'due', 'type' => 'date']]]));
        $this->assertFalse($more['plan']['columns'][0]['indexed']);
    }

    /** The search index of a column: its index column made from the JSON, or the index of its typed column on a table without the copy */
    private function assertHasSearchIndex(CustomColumn $column): void
    {
        $table = CustomTable::getEloquent($column->custom_table_id);
        $this->assertInstanceOf(CustomTable::class, $table);
        if (\Exceedone\Exment\Services\Storage\ShadowlessQuery::appliesTo($table)) {
            $this->assertTrue(\Exceedone\Exment\Services\SchemaColumns::leadsIndex(getDBTableName($table), \Exceedone\Exment\Services\Storage\PhysicalNaming::stagingColumn($column)), $column->column_name);
            return;
        }
        $this->assertTrue(\Schema::hasColumn(getDBTableName($table), $column->getIndexColumnName()), $column->column_name);
    }

    public function testAColumnThatPointsToATable(): void
    {
        $key = $this->adminKey();
        $this->makeTables($key);
        $site = CustomTable::getEloquent(static::SITE);
        $column = CustomColumn::getEloquent('checked_site', CustomTable::getEloquent(static::CHECK));
        $this->assertInstanceOf(CustomColumn::class, $column);
        $this->assertSame('select_table', $column->column_type);
        $this->assertSame(intval($site->id), intval($column->getOption('select_target_table')));
        // a column of a select type has a search index (its virtual column), and a text column
        // too, to be found by words
        $this->assertTrue(boolval($column->getOption('index_enabled')));
        $this->assertHasSearchIndex($column);
        $city = CustomColumn::getEloquent('city', $site);
        $this->assertTrue(boolval($city->getOption('index_enabled')));
        $this->assertTrue(boolval($city->getOption('freeword_search')));
        $this->assertHasSearchIndex($city);
        // get_table says the table it points to
        $columns = array_column($this->data($this->tool($key, 'get_table', ['table' => static::CHECK]))['columns'], null, 'column');
        $this->assertSame(static::SITE, $columns['checked_site']['target_table']);

        // added to a table that is there
        $request = ['table' => static::TAG, 'columns' => [['name' => 'tag_site', 'type' => 'select_table', 'target' => static::SITE]]];
        $planned = $this->data($this->tool($key, 'plan_columns', $request));
        $this->assertSame(static::SITE, $planned['plan']['columns'][0]['target']);
        $this->data($this->tool($key, 'add_columns', $request + ['confirmation' => $planned['confirmation']]));
        System::clearCache();
        $this->assertSame(intval($site->id), intval(CustomColumn::getEloquent('tag_site', CustomTable::getEloquent(static::TAG))->getOption('select_target_table')));

        // no target, a table that is not there, a table of the system: refused
        $bad = fn ($target) => ['table' => static::TAG, 'columns' => [['name' => 'other_site', 'type' => 'select_table'] + (isset($target) ? ['target' => $target] : [])]];
        $this->assertStringContainsString('target', $this->error($this->tool($key, 'plan_columns', $bad(null))));
        $this->assertStringContainsString('no table', $this->error($this->tool($key, 'plan_columns', $bad('no_such_table'))));
        $this->assertStringContainsString('table of the system', $this->error($this->tool($key, 'plan_columns', $bad('user'))));
    }

    public function testRelationsFromThePlan(): void
    {
        $key = $this->adminKey();
        $this->makeTables($key);
        $site = CustomTable::getEloquent(static::SITE);
        $check = CustomTable::getEloquent(static::CHECK);
        $tag = CustomTable::getEloquent(static::TAG);
        $request = ['parent' => static::SITE, 'child' => static::CHECK, 'type' => 'one_to_many'];

        $planned = $this->data($this->tool($key, 'plan_relation', $request));
        $this->assertSame($request, $planned['plan']);
        $this->assertFalse(CustomRelation::query()->where('child_custom_table_id', $check->id)->exists(), 'the plan makes nothing');
        // a made-up confirmation, or the one of another request: nothing made
        $this->error($this->tool($key, 'add_relation', $request + ['confirmation' => 'made-up']));
        $this->error($this->tool($key, 'add_relation', ['type' => 'many_to_many'] + $request + ['confirmation' => $planned['confirmation']]));
        $this->assertFalse(CustomRelation::query()->where('child_custom_table_id', $check->id)->exists());

        $made = $this->data($this->tool($key, 'add_relation', $request + ['confirmation' => $planned['confirmation']]));
        $this->assertSame(static::SITE, $made['made']['parent']);
        $relation = CustomRelation::query()->where('parent_custom_table_id', $site->id)->where('child_custom_table_id', $check->id)->first();
        $this->assertNotNull($relation);
        $this->assertSame(RelationType::ONE_TO_MANY, intval($relation->relation_type));
        $this->assertTrue(\DB::table('admin_operation_log')->where('path', 'mcp/add_relation')->exists(), 'kept in the operation log');
        // the rows of the child are entered on the page of the parent: its block in the default form, with the columns of the child
        $block = $this->block($site, $check, \Exceedone\Exment\Enums\FormBlockType::ONE_TO_MANY);
        $this->assertNotNull($block);
        $this->assertTrue(boolval($block->available));
        $this->assertSame($check->custom_columns()->count(), $block->custom_form_columns()->count());

        // many_to_many: its pivot table is made
        $this->planned($key, 'plan_relation', 'add_relation', ['parent' => static::SITE, 'child' => static::TAG, 'type' => 'many_to_many']);
        $many = CustomRelation::query()->where('parent_custom_table_id', $site->id)->where('child_custom_table_id', $tag->id)->first();
        $this->assertNotNull($many);
        $this->assertSame(RelationType::MANY_TO_MANY, intval($many->relation_type));
        $this->assertTrue(\Schema::hasTable((string) $many->getRelationName()));
        $this->assertNotNull($this->block($site, $tag, \Exceedone\Exment\Enums\FormBlockType::MANY_TO_MANY), 'the select of the tags on the form of the site');

        // refused: the same table, a table of the system, a relation there already (either
        // direction), a second parent of one_to_many, a table not there
        $this->assertStringContainsString('two different', $this->error($this->tool($key, 'plan_relation', ['parent' => static::SITE, 'child' => static::SITE, 'type' => 'many_to_many'])));
        $this->assertStringContainsString('tables of the system', $this->error($this->tool($key, 'plan_relation', ['parent' => 'user', 'child' => static::TAG, 'type' => 'many_to_many'])));
        $this->assertStringContainsString('already', $this->error($this->tool($key, 'plan_relation', $request)));
        $this->assertStringContainsString('already', $this->error($this->tool($key, 'plan_relation', ['parent' => static::CHECK, 'child' => static::SITE, 'type' => 'many_to_many'])));
        $this->assertStringContainsString('one parent', $this->error($this->tool($key, 'plan_relation', ['parent' => static::TAG, 'child' => static::CHECK, 'type' => 'one_to_many'])));
        $this->error($this->tool($key, 'plan_relation', ['parent' => 'no_such_table', 'child' => static::TAG, 'type' => 'many_to_many']));
        $this->error($this->tool($key, 'plan_relation', ['parent' => static::TAG, 'child' => static::CHECK, 'type' => 'one_to_one']));

        // only a system administrator with table_write
        $user = $this->key(TestDefine::TESTDATA_USER_LOGINID_USER1, [ApiScope::TABLE_READ, ApiScope::TABLE_WRITE]);
        $this->error($this->tool($user, 'plan_relation', ['parent' => static::TAG, 'child' => static::CHECK, 'type' => 'many_to_many']));
        $noScope = $this->key(TestDefine::TESTDATA_USER_LOGINID_ADMIN, [ApiScope::TABLE_READ]);
        $this->assertStringContainsString(ApiScope::TABLE_WRITE, $this->error($this->tool($noScope, 'plan_relation', ['parent' => static::TAG, 'child' => static::CHECK, 'type' => 'many_to_many'])));
    }

    public function testUndoRemovesAnEmptyRelationAndKeepsOneWithData(): void
    {
        $key = $this->adminKey();
        $this->makeTables($key);
        $site = CustomTable::getEloquent(static::SITE);
        $check = CustomTable::getEloquent(static::CHECK);
        $tag = CustomTable::getEloquent(static::TAG);
        $this->planned($key, 'plan_relation', 'add_relation', ['parent' => static::SITE, 'child' => static::CHECK, 'type' => 'one_to_many']);
        $this->planned($key, 'plan_relation', 'add_relation', ['parent' => static::SITE, 'child' => static::TAG, 'type' => 'many_to_many']);
        $pivot = (string) CustomRelation::getRelationNamebyTables($site, $tag);
        $this->assertTrue(\Schema::hasTable($pivot));
        // a check of a site: the one_to_many relation holds data
        $sites = $this->planned($key, 'plan_rows', 'add_rows', ['table' => static::SITE, 'rows' => [['values' => ['site_name' => 'Plant A']]]]);
        $this->planned($key, 'plan_rows', 'add_rows', ['table' => static::CHECK, 'rows' => [['values' => ['result' => 'ok'], 'parent_id' => $sites['added']['ids'][0]]]]);

        // 1. the many_to_many relation: empty, removed with its pivot table
        $undone = SchemaUpdates::undoLast(TableBuilder::OWNER);
        $this->assertSame([static::SITE . '>' . static::TAG], $undone['removed']);
        System::clearCache();
        $this->assertFalse(CustomRelation::query()->where('parent_custom_table_id', $site->id)->where('child_custom_table_id', $tag->id)->exists());
        $this->assertFalse(\Schema::hasTable($pivot));
        $this->assertNull($this->block($site, $tag, \Exceedone\Exment\Enums\FormBlockType::MANY_TO_MANY), 'its block went with it');
        // 2. the one_to_many relation: a child row has a parent, kept
        $undone = SchemaUpdates::undoLast(TableBuilder::OWNER);
        $this->assertSame([], $undone['removed']);
        $this->assertSame([static::SITE . '>' . static::CHECK], $undone['kept']);
        $this->assertTrue(CustomRelation::query()->where('parent_custom_table_id', $site->id)->where('child_custom_table_id', $check->id)->exists());
    }

    /**
     * The stored value of a column in each row, in the order of the ids: the JSON, or on a table without the JSON
     * copy of the single-valued columns (physical only) its typed columns and value_original (publicOfStored).
     *
     * @return array<int, mixed>
     */
    protected function storedColumn(CustomTable $table, string $column): array
    {
        // read again: the model of the table may have been loaded before the table was made physical only
        $fresh = CustomTable::query()->find($table->id);
        $this->assertInstanceOf(CustomTable::class, $fresh);
        $shadowless = ShadowlessQuery::appliesTo($fresh);
        return \DB::table(getDBTableName($fresh))->orderBy('id')->get()->map(function ($row) use ($fresh, $column, $shadowless) {
            $value = $shadowless ? PublicValueResolver::publicOfStored($fresh, (array) $row) : json_decode((string) $row->value, true);
            return is_array($value) ? ($value[$column] ?? null) : null;
        })->all();
    }

    public function testRowsFromThePlan(): void
    {
        $key = $this->adminKey();
        $this->makeTables($key);
        $request = ['table' => static::SITE, 'rows' => [
            ['values' => ['site_name' => 'Plant A', 'city' => 'Osaka']],
            ['values' => ['site_name' => 'Plant B']],
        ]];
        $planned = $this->data($this->tool($key, 'plan_rows', $request));
        $this->assertSame('Plant B', $planned['plan']['rows'][1]['values']['site_name']);
        $site = CustomTable::getEloquent(static::SITE);
        $this->assertSame(0, \DB::table(getDBTableName($site))->count(), 'the plan adds nothing');
        $this->error($this->tool($key, 'add_rows', $request + ['confirmation' => 'made-up']));
        $this->assertSame(0, \DB::table(getDBTableName($site))->count());

        $added = $this->data($this->tool($key, 'add_rows', $request + ['confirmation' => $planned['confirmation']]));
        $this->assertCount(2, $added['added']['ids']);
        $this->assertStringEndsWith('data/' . static::SITE, $added['added']['url']);
        $this->assertSame(['Plant A', 'Plant B'], $this->storedColumn($site, 'site_name'));
        // the log keeps the table and how many, not the values
        $log = \DB::table('admin_operation_log')->where('path', 'mcp/add_rows')->orderByDesc('id')->pluck('input')->implode("\n");
        $this->assertStringContainsString('"count":2', $log);
        $this->assertStringNotContainsString('Plant A', $log);

        // a required column missing in the second row: nothing added, the row named
        $error = $this->error($this->tool($key, 'plan_rows', ['table' => static::SITE, 'rows' => [['values' => ['site_name' => 'C']], ['values' => ['city' => 'Kobe']]]]));
        $this->assertStringContainsString('rows[1].values.site_name', $error);
        $this->assertStringNotContainsString('rows[0]', $error);
        // a column the table has not, a file, more than 20 rows, none
        $this->assertStringContainsString('no column', $this->error($this->tool($key, 'plan_rows', ['table' => static::SITE, 'rows' => [['values' => ['site_name' => 'C', 'nothing' => 1]]]])));
        $this->assertStringContainsString('1 to 20', $this->error($this->tool($key, 'plan_rows', ['table' => static::SITE, 'rows' => array_fill(0, 21, ['values' => ['site_name' => 'x']])])));
        $this->error($this->tool($key, 'plan_rows', ['table' => static::SITE, 'rows' => []]));
        $this->assertSame(2, \DB::table(getDBTableName($site))->count());
        // not to the tables of the system
        $this->assertStringContainsString('Not allowed', $this->error($this->tool($key, 'plan_rows', ['table' => 'user', 'rows' => [['values' => ['user_name' => 'x']]]])));
    }

    public function testRowsOfAChildWithTheirParent(): void
    {
        $key = $this->adminKey();
        $this->makeTables($key);
        $sites = $this->planned($key, 'plan_rows', 'add_rows', ['table' => static::SITE, 'rows' => [['values' => ['site_name' => 'Plant A']]]]);
        $siteId = $sites['added']['ids'][0];
        // no relation yet: a parent_id is refused
        $this->assertStringContainsString('no parent', $this->error($this->tool($key, 'plan_rows', ['table' => static::CHECK, 'rows' => [['values' => ['result' => 'ok'], 'parent_id' => $siteId]]])));

        $this->planned($key, 'plan_relation', 'add_relation', ['parent' => static::SITE, 'child' => static::CHECK, 'type' => 'one_to_many']);
        $this->assertStringContainsString('no row', $this->error($this->tool($key, 'plan_rows', ['table' => static::CHECK, 'rows' => [['values' => ['result' => 'ok'], 'parent_id' => 999999]]])));
        $added = $this->planned($key, 'plan_rows', 'add_rows', ['table' => static::CHECK, 'rows' => [
            ['values' => ['result' => 'ok', 'checked_site' => $siteId], 'parent_id' => $siteId],
            ['values' => ['result' => 'ng']],
        ]]);
        $rows = \DB::table(getDBTableName(CustomTable::getEloquent(static::CHECK)))->whereIn('id', $added['added']['ids'])->orderBy('id')->get();
        $this->assertSame($siteId, intval($rows[0]->parent_id));
        $this->assertSame(static::SITE, $rows[0]->parent_type);
        $this->assertNull($rows[1]->parent_id);
    }

    public function testRowsNeedTheScopeTheFeatureAndThePermission(): void
    {
        $this->makeTables($this->adminKey());
        $request = ['table' => static::SITE, 'rows' => [['values' => ['site_name' => 'x']]]];
        // without value_write
        $noScope = $this->key(TestDefine::TESTDATA_USER_LOGINID_ADMIN, [ApiScope::TABLE_READ, ApiScope::TABLE_WRITE, ApiScope::VALUE_READ]);
        $this->assertStringContainsString(ApiScope::VALUE_WRITE, $this->error($this->tool($noScope, 'plan_rows', $request)));
        // a user without permission on the table (user2: in the user group, no permission on a new table)
        $user = $this->key(TestDefine::TESTDATA_USER_LOGINID_USER2, [ApiScope::VALUE_READ, ApiScope::VALUE_WRITE]);
        $this->error($this->tool($user, 'plan_rows', $request));
        $this->error($this->tool($user, 'add_rows', $request + ['confirmation' => 'x']));
        // the features off: not listed, and refused
        $key = $this->adminKey();
        $this->setFeatures(false);
        foreach (['plan_rows', 'add_rows'] as $name) {
            \Auth::forgetGuards();
            $response = $this->call('POST', exment_api_urls('api', 'mcp'), [], [], [], $this->transformHeadersToServerVars([
                'Authorization' => "Bearer $key",
                'Content-Type' => 'application/json',
                'Accept' => 'application/json, text/event-stream',
            ]), (string) json_encode(['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $request + ['confirmation' => 'x']]]));
            $this->assertNull($response->json('result'), $name);
            $this->assertSame(-32602, $response->json('error.code'), 'not a tool while the feature is off');
        }
        $this->assertSame(0, \DB::table(getDBTableName(CustomTable::getEloquent(static::SITE)))->count());
    }

    public function testTheToolsAreListedWhileTheFeatureIsOn(): void
    {
        $tools = fn () => array_column(McpTools::definitions(), 'name');
        foreach (['plan_relation', 'add_relation', 'plan_rows', 'add_rows'] as $name) {
            $this->assertContains($name, $tools());
        }
        $this->setFeatures(false);
        foreach (['plan_relation', 'add_relation', 'plan_rows', 'add_rows'] as $name) {
            $this->assertNotContains($name, $tools());
        }
    }
}
