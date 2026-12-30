<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\ChangeSet;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\ChangeApproval\ChangeApproval;
use Exceedone\Exment\Services\Mcp\McpTools;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The approval of the changes (ISS03149), stage 1, on the side of MCP: while the feature is off
 * MCP makes the changes at once as before; while it is on, each of the 7 tools that change the
 * settings makes a draft (a change set) and nothing else; the AI reads its drafts
 * (get_change_set, list_change_sets) and cannot approve them.
 */
class ChangeApprovalMcpTest extends ChangeApprovalTestBase
{
    public function testWhileTheFeatureIsOffMcpIsAsBefore(): void
    {
        $this->setFeatures(false);
        $key = $this->adminKey();
        $names = $this->toolNames($key);
        $this->assertContains('create_table', $names);
        $this->assertNotContains('get_change_set', $names);
        $this->assertNotContains('list_change_sets', $names);
        // an unknown tool, as before
        \Auth::forgetGuards();
        $response = $this->call('POST', exment_api_urls('api', 'mcp'), [], [], [], $this->transformHeadersToServerVars([
            'Authorization' => "Bearer $key",
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
        ]), (string) json_encode(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'get_change_set', 'arguments' => ['change_set' => 1]]]));
        $this->assertNotNull($response->json('error'));

        $this->makeTable();
        $this->makeTable(static::OTHER);
        $before = ChangeSet::query()->count();
        foreach ($this->requests() as $tool => [$plan, $request]) {
            $done = $this->planned($key, $plan, $tool, $request);
            $this->assertArrayNotHasKey('pending', $done, $tool);
            $this->assertTrue($this->made($tool), "$tool: made at once");
        }
        $this->assertSame($before, ChangeSet::query()->count(), 'no change set while the feature is off');
        // the descriptions are as before
        $definitions = collect(McpTools::definitions())->keyBy('name');
        $this->assertStringNotContainsString(McpTools::APPROVAL_NOTE, strval($definitions['create_table']['description']));
    }

    public function testEachToolMakesADraftAndNothingElse(): void
    {
        $key = $this->adminKey();
        $this->makeTable();
        $this->makeTable(static::OTHER);
        $names = $this->toolNames($key);
        $this->assertContains('get_change_set', $names);
        $this->assertContains('list_change_sets', $names);
        $this->assertNotContains('approve_change_set', $names, 'an AI never approves');
        $definitions = collect(McpTools::definitions())->keyBy('name');
        $this->assertStringContainsString(McpTools::APPROVAL_NOTE, strval($definitions['add_columns']['description']));

        foreach ($this->requests() as $tool => [$plan, $request]) {
            $done = $this->planned($key, $plan, $tool, $request);
            $this->assertArrayHasKey('pending', $done, $tool);
            $this->assertSame(ChangeSet::DRAFT, $done['pending']['status']);
            $this->assertStringContainsString('change_sets/' . $done['pending']['change_set'], $done['pending']['url']);
            $this->assertFalse($this->made($tool), "$tool: nothing made before the approval");

            /** @var ChangeSet $set */
            $set = ChangeSet::query()->findOrFail($done['pending']['change_set']);
            $this->assertSame('mcp', $set->source);
            $this->assertSame($tool, $set->source_detail);
            $this->assertTrue($set->is_ai);
            $this->assertSame(intval(\Exceedone\Exment\Model\LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN)->base_user_id), $set->author_user_id);
            $this->assertNotEmpty($set->base_fingerprint);
            $this->assertNotEmpty($set->rule_ids);
            $this->assertNotNull($set->expires_at);
            $this->assertGreaterThan(0, $set->items()->count());
            $this->assertSame($tool, $set->replayData()['tool']);
            $this->assertArrayNotHasKey('confirmation', $set->replayData()['args']);
            $this->assertStringNotContainsString('"tool"', strval($set->getRawOriginal('replay')), 'the request is kept encrypted');
            $this->assertTrue(\DB::table('admin_operation_log')->where('path', 'change_set/propose')->where('input', json_encode(['change_set' => $set->id]))->exists());
        }
        // a new table: a column item for each of its columns
        $table = ChangeSet::query()->where('id', '>', $this->lastSet)->where('source_detail', 'create_table')->firstOrFail();
        $this->assertSame(['table', 'column', 'column', 'column'], $table->items()->orderBy('seq')->pluck('kind')->all());
    }

    public function testTheAiReadsItsDraftsOnly(): void
    {
        $key = $this->adminKey();
        $done = $this->planned($key, 'plan_table', 'create_table', $this->tableRequest('chg_appr_new'));
        $id = $done['pending']['change_set'];

        $read = $this->data($this->tool($key, 'get_change_set', ['change_set' => $id]));
        $this->assertSame(ChangeSet::DRAFT, $read['status']);
        $this->assertSame('create_table', $read['tool']);
        $this->assertSame('chg_appr_new', $read['items'][0]['target']);
        $list = $this->data($this->tool($key, 'list_change_sets', []));
        $this->assertContains($id, array_column($list['change_sets'], 'change_set'));
        $this->assertSame([], $this->data($this->tool($key, 'list_change_sets', ['status' => ChangeSet::APPLIED]))['change_sets']);

        // the next tool on the table still waiting: said so
        $this->assertStringContainsString('waits for the approval', $this->error($this->tool($key, 'plan_view', ['table' => 'chg_appr_new', 'name' => 'Chg x', 'columns' => ['title']])));

        // another user does not see it (as one that is not there), nor without the scope
        $other = $this->key(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->assertStringContainsString('No such change set', $this->error($this->tool($other, 'get_change_set', ['change_set' => $id])));
        $noScope = $this->key(TestDefine::TESTDATA_USER_LOGINID_ADMIN, [\Exceedone\Exment\Enums\ApiScope::VALUE_READ]);
        $this->assertStringContainsString('scope', $this->error($this->tool($noScope, 'get_change_set', ['change_set' => $id])));
    }

    public function testATableLetThroughMakesAtOnce(): void
    {
        $key = $this->adminKey();
        $table = $this->makeTable();
        ChangeApproval::setTableRequired($table, false);
        $this->assertFalse(ChangeApproval::tableRequired($table));
        $done = $this->planned($key, 'plan_columns', 'add_columns', ['table' => static::TABLE, 'columns' => [['name' => 'memo', 'type' => 'textarea']]]);
        $this->assertArrayNotHasKey('pending', $done);
        $this->assertTrue($this->made('add_columns'));

        // back as all the tables: waits again
        ChangeApproval::setTableRequired($table, true);
        $this->assertTrue(ChangeApproval::tableRequired($table));
        $this->assertSame(0, \Exceedone\Exment\Model\ChangeApprovalRule::query()->where('scope', 'table')->count(), 'the same as all the tables: no rule of its own');
        $done = $this->planned($key, 'plan_columns', 'add_columns', ['table' => static::TABLE, 'columns' => [['name' => 'memo2', 'type' => 'text']]]);
        $this->assertArrayHasKey('pending', $done);

        // the rule of all the tables off: nothing waits
        ChangeApproval::aiRule()->update(['active' => false]);
        $done = $this->planned($key, 'plan_columns', 'add_columns', ['table' => static::TABLE, 'columns' => [['name' => 'memo3', 'type' => 'text']]]);
        $this->assertArrayNotHasKey('pending', $done);
        \Exceedone\Exment\Model\System::clearCache();
        $this->assertTrue(CustomTable::getEloquent(static::TABLE)->custom_columns()->where('column_name', 'memo3')->exists());
    }
}
