<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Controllers\McpController;
use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\MemberDirectory;
use Exceedone\Exment\Services\Mcp\McpTools;
use Exceedone\Exment\Services\UserApiKeys;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\RateLimiter;

/**
 * A key limited to some tables keeps to them through MCP, as through the API (UserApiKeys::allowsRoute): every tool
 * registered is checked by its tables (McpTools::KEY_TABLES; a new tool not listed there makes this test fail). The
 * tools of the members (users, organizations, role groups) only for a key that has the users and the organizations,
 * as the API refuses their routes to a key limited to other tables.
 */
class McpKeyTablesTest extends ApiTestBase
{
    use DatabaseTransactions;

    /** the table the key is limited to */
    protected const OTHER = 'custom_value_access_all';
    /** a table outside the key */
    protected const OUTSIDE = TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL;

    protected function setUp(): void
    {
        parent::setUp();
        config(['exment.features_locked' => '', 'exment.mcp_max_rows' => 50, 'exment.mcp_calls_per_minute' => 1000]);
        $settings = Features::settings();
        foreach ([Features::MCP, Features::API_KEYS, MemberDirectory::FEATURE] as $feature) {
            $settings[$feature] = ['enabled' => true, 'role_groups' => null, 'menu' => true];
        }
        System::features($settings);
        System::clearRequestSession();
        Features::reset();
        RateLimiter::clear(McpController::limiterKey((int)TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function tearDown(): void
    {
        Features::reset();
        parent::tearDown();
    }

    /**
     * @param array<int, string>|null $tables
     */
    protected function key(?array $tables): string
    {
        $scopes = [ApiScope::ME, ApiScope::TABLE_READ, ApiScope::VIEW_READ, ApiScope::VALUE_READ, ApiScope::WORKFLOW_READ, ApiScope::USER_ORG_READ, ApiScope::ROLE_GROUP_READ];
        return UserApiKeys::create((int)LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN)->base_user_id, 'key tables test', $scopes, $tables)[1];
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed> the result of tools/call
     */
    protected function tool(string $token, string $name, array $arguments = []): array
    {
        \Auth::forgetGuards();
        System::clearRequestSession();
        $response = $this->call('POST', admin_urls('api', 'mcp'), [], [], [], $this->transformHeadersToServerVars([
            'Authorization' => "Bearer $token",
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
        ]), (string)json_encode(['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $arguments ?: new \stdClass()]]));
        $response->assertOk();
        $result = $response->json('result');
        $this->assertIsArray($result, "$name: " . (string)$response->getContent());
        return $result;
    }

    /**
     * @param array<string, mixed> $result
     */
    protected function text(array $result): string
    {
        return (string)($result['content'][0]['text'] ?? '');
    }

    /**
     * Every tool registered, with a key of the administrator limited to OTHER: nothing outside it.
     */
    public function testEveryToolKeepsToTheTablesOfAKey(): void
    {
        $limited = $this->key([static::OTHER]);
        $names = McpTools::names();
        $this->assertSame(array_keys(McpTools::KEY_TABLES), $names, 'every tool registered, and only those, say how they keep to the tables of a key');
        foreach ($names as $name) {
            switch (McpTools::KEY_TABLES[$name]) {
                case 'filtered':
                    $result = $this->tool($limited, $name);
                    $this->assertFalse($result['isError'], $this->text($result));
                    $this->assertStringNotContainsString('"' . static::OUTSIDE . '"', $this->text($result), $name);
                    $this->assertStringContainsString('"' . static::OTHER . '"', $this->text($result), $name);
                    break;
                case 'table':
                    $result = $this->tool($limited, $name, ['table' => static::OUTSIDE, 'id' => 1]);
                    $this->assertTrue($result['isError'], "$name: " . $this->text($result));
                    $this->assertStringContainsString('No such table', $this->text($result), $name);
                    break;
                case 'members':
                    $result = $this->tool($limited, $name, ['organization_id' => intval(TestDefine::TESTDATA_ORGANIZATION_DEV), 'user_id' => 1, 'role_group_id' => intval(TestDefine::TESTDATA_ROLEGROUP_GENERAL)]);
                    $this->assertTrue($result['isError'], "$name: " . $this->text($result));
                    $this->assertStringContainsString('limited to some tables', $this->text($result), $name);
                    break;
                default:
                    $this->fail('unknown kind of ' . $name);
            }
        }
    }

    /**
     * The members with a key that has the users and the organizations, and with a key without tables: as before.
     */
    public function testTheMembersWithAKeyOfTheirTables(): void
    {
        foreach (['users and organizations' => [static::OTHER, 'user', 'organization'], 'no tables' => null] as $label => $tables) {
            $result = $this->tool($this->key($tables), 'list_role_groups', ['limit' => 50]);
            $this->assertFalse($result['isError'], "$label: " . $this->text($result));
            $this->assertStringContainsString('role_group_name', $this->text($result), $label);
        }
    }

    /**
     * The API refuses the routes of the members to the same key limited to other tables (the MCP now does the same).
     */
    public function testTheApiRefusesTheSameKey(): void
    {
        $limited = $this->key([static::OTHER]);
        \Auth::forgetGuards();
        $refused = $this->withHeaders(['Authorization' => "Bearer $limited"])->get(admin_urls('api', 'role_group'));
        $this->assertNotSame(200, $refused->getStatusCode(), (string)$refused->getContent());
        $this->flushHeaders();
        \Auth::forgetGuards();
        $open = $this->withHeaders(['Authorization' => 'Bearer ' . $this->key(null)])->get(admin_urls('api', 'role_group'));
        $this->assertSame(200, $open->getStatusCode(), (string)$open->getContent());
    }
}
