<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Auth\UserApiKeyToken;
use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Ai\AiDataFilter;
use Exceedone\Exment\Services\Ai\AiGuard;
use Exceedone\Exment\Services\Ai\AiMasking;
use Exceedone\Exment\Services\Ai\AiSent;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Mcp\McpServer;
use Exceedone\Exment\Services\Mcp\McpTools;
use Exceedone\Exment\Services\UserApiKeys;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\OpensTablesToAi;
use Exceedone\Exment\Tests\TestDefine;

/**
 * What the tests of writing through MCP share: the switch on, one table open to be changed, a login
 * user with an API key, and the calls of the tools.
 */
abstract class McpWriteTestBase extends ApiTestBase
{
    use OpensTablesToAi;
    use DatabaseTransactions;

    protected const TABLE = TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL;

    /** @var array<string, mixed> */
    protected array $kept = [];

    /** @var mixed */
    protected $keptGuard;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTablesToAi();
        $this->initAllTest();
        $this->kept = ['exment.features_locked' => config('exment.features_locked')];
        config(['exment.features_locked' => '']);
        $this->keptGuard = System::ai_guard();
        System::ai_guard([]);
        AiGuard::reset();
        AiMasking::reset();
        $this->features();
        $this->open(static::TABLE);
    }

    protected function tearDown(): void
    {
        System::ai_guard($this->keptGuard ?? []);
        AiGuard::reset();
        AiMasking::reset();
        AiSent::reset();
        config($this->kept);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
        parent::tearDown();
    }

    protected function features(bool $write = true, bool $build = false): void
    {
        System::features([
            Features::MCP => ['enabled' => true, 'role_groups' => null],
            Features::API_KEYS => ['enabled' => true, 'role_groups' => null],
            Features::MCP_WRITE => ['enabled' => $write, 'role_groups' => null],
            Features::MCP_BUILD => ['enabled' => $build, 'role_groups' => null],
        ]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
    }

    /**
     * Only these tables are open to AI to be changed; every other one is read.
     */
    protected function open(string ...$tables): void
    {
        $this->setAiAccess(AiDataFilter::ACCESS_READ);
        if (count($tables) > 0) {
            $this->setAiAccess(AiDataFilter::ACCESS_WRITE, ...$tables);
        }
    }

    /**
     * A login user with an API key of these scopes.
     *
     * @param array<int, string> $scopes
     */
    protected function login(string $id = TestDefine::TESTDATA_USER_LOGINID_USER2, array $scopes = [ApiScope::TABLE_READ, ApiScope::VALUE_READ, ApiScope::VALUE_WRITE]): LoginUser
    {
        System::clearRequestSession();
        $user = LoginUser::findOrFail($id);
        $user->withAccessToken(new UserApiKeyToken(UserApiKeys::create((int)$user->base_user_id, 'mcp write test', $scopes)[0]));
        $this->be($user);
        return $user;
    }

    /**
     * A row the login user may change (not one a workflow locks).
     */
    protected function row(): CustomValue
    {
        foreach (CustomTable::getEloquent(static::TABLE)->getValueModel()->query()->orderBy('id')->get() as $row) {
            if ($row->enableEdit(true) === true) {
                return $row;
            }
        }
        $this->fail('no row of the test data may be changed by the login user');
    }

    protected function stored(CustomValue $row): CustomValue
    {
        System::clearRequestSession();
        /** @var CustomValue $row */
        $row = $row->newQuery()->findOrFail($row->id);
        return $row;
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed> the data of the answer
     */
    protected function ok(LoginUser $user, string $tool, array $args): array
    {
        $result = (new McpTools($user))->call($tool, $args);
        $this->assertFalse($result['isError'], strval($result['content'][0]['text']));
        return $result['structuredContent']['untrusted_data'];
    }

    /**
     * @param array<string, mixed> $args
     */
    protected function refused(LoginUser $user, string $tool, array $args): string
    {
        $result = (new McpTools($user))->call($tool, $args);
        $this->assertTrue($result['isError'], $tool . ' was not refused');
        return strval($result['content'][0]['text']);
    }

    /**
     * The names of the tools a client is told of.
     *
     * @return array<int, string>
     */
    protected function listed(LoginUser $user): array
    {
        return array_column((new McpServer($user))->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])['result']['tools'], 'name');
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function column(string $name, array $options): CustomColumn
    {
        $column = CustomColumn::getEloquent($name, static::TABLE);
        foreach ($options as $key => $value) {
            $column->setOption($key, $value);
        }
        $column->save();
        System::clearCache();
        System::clearRequestSession();
        return $column;
    }

    /**
     * @param array<int, array<string, mixed>> $values
     * @return array<string, mixed>
     */
    protected function rows(array $values): array
    {
        return ['table' => static::TABLE, 'rows' => array_map(fn ($row) => ['values' => $row], $values)];
    }
}
