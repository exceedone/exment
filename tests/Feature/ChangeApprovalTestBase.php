<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Controllers\McpController;
use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\ChangeApprovalRule;
use Exceedone\Exment\Model\ChangeSet;
use Exceedone\Exment\Model\ChangeSetItem;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\Notify;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Model\Workflow;
use Exceedone\Exment\Model\WorkflowValue;
use Exceedone\Exment\Services\ChangeApproval\ChangeApproval;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Mcp\NotifyBuilder;
use Exceedone\Exment\Services\UserApiKeys;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\RateLimiter;

/**
 * What the tests of the approval of the changes (ISS03149) share: the features, the keys, the
 * calls of MCP, and the tables they make (outside a transaction: taken away after each test, with
 * the change sets and the rules of the test, and the features of the site put back).
 */
abstract class ChangeApprovalTestBase extends FeatureTestBase
{
    protected const TABLE = 'chg_appr_main';
    protected const OTHER = 'chg_appr_other';
    protected const KEY_NAME = 'change approval test';

    /** @var mixed the features of the site before the test */
    protected $features;

    /** The change sets there before the test (the others are taken away). */
    protected int $lastSet = 0;

    /** @var array<int, array<string, mixed>> the rules before the test */
    protected array $rules = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        Features::reset();
        ChangeSet::forgetTableExists();
        config(['exment.features_locked' => '', 'exment.mcp_calls_per_minute' => 200]);
        $this->features = System::features();
        $this->lastSet = intval(ChangeSet::query()->max('id'));
        $this->rules = ChangeApprovalRule::query()->get()->map(fn ($r) => $r->getAttributes())->all();
        foreach ([TestDefine::TESTDATA_USER_LOGINID_ADMIN, TestDefine::TESTDATA_USER_LOGINID_USER1] as $id) {
            RateLimiter::clear(McpController::limiterKey((int) $id));
        }
        $this->dropAll();
        $this->setFeatures(true);
    }

    protected function tearDown(): void
    {
        \Exceedone\Exment\Model\UserApiKey::query()->where('name', static::KEY_NAME)->delete();
        $this->dropAll();
        $ids = ChangeSet::query()->where('id', '>', $this->lastSet)->pluck('id');
        ChangeSetItem::query()->whereIn('change_set_id', $ids)->delete();
        ChangeSet::query()->whereIn('id', $ids)->delete();
        ChangeApprovalRule::query()->delete();
        foreach ($this->rules as $rule) {
            \DB::table('change_approval_rules')->insert($rule);
        }
        System::features($this->features);
        System::clearRequestSession();
        Features::reset();
        parent::tearDown();
    }

    protected function dropAll(): void
    {
        foreach (Workflow::withTrashed()->where('workflow_view_name', 'like', 'Chg %')->get() as $workflow) {
            WorkflowValue::query()->where('workflow_id', $workflow->id)->delete();
            $workflow->forceDelete();
        }
        foreach (Notify::query()->where('notify_view_name', 'like', 'Chg %')->get() as $notify) {
            $notify->delete();
        }
        getModelName(SystemTableName::MAIL_TEMPLATE)::query()->where('value->mail_key_name', 'like', NotifyBuilder::MAIL_KEY_PREFIX . '%')->forceDelete();
        foreach (CustomTable::query()->whereIn('table_name', ['chg_appr_new', static::TABLE, static::OTHER])->get() as $table) {
            \Exceedone\Exment\Model\Menu::query()->where('menu_type', 'table')->where('menu_target', $table->id)->delete();
            $table->delete();
        }
        System::clearCache();
    }

    protected function setFeatures(bool $approval): void
    {
        System::features([
            Features::MCP => ['enabled' => true, 'role_groups' => null],
            Features::API_KEYS => ['enabled' => true, 'role_groups' => null],
            Features::MCP_BUILD => ['enabled' => true, 'role_groups' => null],
            ChangeApproval::FEATURE => ['enabled' => $approval, 'role_groups' => null],
        ]);
        System::clearRequestSession();
        Features::reset();
    }

    /** @param array<int, string> $scopes */
    protected function key(string $loginId, array $scopes = [ApiScope::TABLE_READ, ApiScope::TABLE_WRITE]): string
    {
        $base = (int) LoginUser::findOrFail($loginId)->base_user_id;
        return UserApiKeys::create($base, static::KEY_NAME, $scopes)[1];
    }

    protected function adminKey(): string
    {
        return $this->key(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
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
        $this->assertIsArray($response->json('result'), (string) $response->getContent());
        return $response->json('result');
    }

    /** @return array<int, string> */
    protected function toolNames(string $bearer): array
    {
        \Auth::forgetGuards();
        $response = $this->call('POST', exment_api_urls('api', 'mcp'), [], [], [], $this->transformHeadersToServerVars([
            'Authorization' => "Bearer $bearer",
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
        ]), (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']));
        return array_column((array) $response->json('result.tools'), 'name');
    }

    /**
     * @param array<string, mixed> $result
     * @return mixed
     */
    protected function data(array $result)
    {
        $this->assertFalse($result['isError'], (string) ($result['content'][0]['text'] ?? ''));
        return $result['structuredContent']['untrusted_data'];
    }

    /** @param array<string, mixed> $result */
    protected function error(array $result): string
    {
        $this->assertTrue($result['isError']);
        return (string) $result['content'][0]['text'];
    }

    /**
     * The plan, then the change with its confirmation.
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

    /** @return array<string, mixed> */
    protected function tableRequest(string $name = self::TABLE): array
    {
        return ['table' => $name, 'label' => 'Chg ' . $name, 'columns' => [
            ['name' => 'title', 'type' => 'text', 'required' => true],
            ['name' => 'approver', 'type' => 'user'],
            ['name' => 'state', 'type' => 'select', 'choices' => ['open', 'closed']],
        ]];
    }

    /**
     * A table made at once (the approval off for it, then as it was): the tables the other tools
     * change.
     */
    protected function makeTable(string $name = self::TABLE): CustomTable
    {
        $on = ChangeApproval::enabled();
        $this->setFeatures(false);
        $this->planned($this->adminKey(), 'plan_table', 'create_table', $this->tableRequest($name));
        $this->setFeatures($on);
        System::clearCache();
        $table = CustomTable::getEloquent($name);
        $this->assertInstanceOf(CustomTable::class, $table);
        return $table;
    }

    protected function userCode(string $loginId): string
    {
        return strval(LoginUser::findOrFail($loginId)->base_user->getValue('user_code'));
    }

    /**
     * A request for each of the 7 tools that change the settings (the table there already but for
     * create_table), with the plan tool of each.
     *
     * @return array<string, array{0: string, 1: array<string, mixed>}>
     */
    protected function requests(): array
    {
        return [
            'create_table' => ['plan_table', $this->tableRequest('chg_appr_new')],
            'add_columns' => ['plan_columns', ['table' => static::TABLE, 'columns' => [['name' => 'memo', 'type' => 'textarea']]]],
            'create_view' => ['plan_view', ['table' => static::TABLE, 'name' => 'Chg open', 'columns' => ['title', 'state']]],
            'add_menu' => ['plan_menu', ['table' => static::TABLE]],
            'add_relation' => ['plan_relation', ['parent' => static::TABLE, 'child' => static::OTHER, 'type' => 'one_to_many']],
            'add_workflow' => ['plan_workflow', ['table' => static::TABLE, 'name' => 'Chg flow', 'steps' => [
                ['name' => 'Submitted', 'created_user' => true],
                ['name' => 'Done'],
            ]]],
            'add_notify' => ['plan_notify', ['table' => static::TABLE, 'name' => 'Chg saved', 'trigger' => 'create', 'targets' => ['created_user' => true], 'channels' => ['navbar']]],
        ];
    }

    /**
     * Whether what a tool makes is there.
     */
    protected function made(string $tool): bool
    {
        System::clearCache();
        $table = CustomTable::getEloquent(static::TABLE);
        switch ($tool) {
            case 'create_table':
                return CustomTable::query()->where('table_name', 'chg_appr_new')->exists();
            case 'add_columns':
                return $table->custom_columns()->where('column_name', 'memo')->exists();
            case 'create_view':
                return $table->custom_views()->where('view_view_name', 'Chg open')->exists();
            case 'add_menu':
                return \Exceedone\Exment\Model\Menu::query()->where('menu_type', 'table')->where('menu_target', $table->id)->exists();
            case 'add_relation':
                return \Exceedone\Exment\Model\CustomRelation::query()->where('parent_custom_table_id', $table->id)->exists();
            case 'add_workflow':
                return Workflow::query()->where('workflow_view_name', 'Chg flow')->exists();
            case 'add_notify':
                return Notify::query()->where('notify_view_name', 'Chg saved')->exists();
        }
        return false;
    }
}
