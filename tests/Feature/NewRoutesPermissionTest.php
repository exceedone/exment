<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The routes that are new in 8.0 (and the routes of 7.3 that are gone), called as an ordinary person (user2: the
 * permissions of some tables) and as a person with one part of the system permissions (user1: the data
 * administrator): every new one is refused (403), every one that is gone is not there (404, 405), except the routes named in OPEN with the reason.
 * The list comes from the comparison of `php artisan route:list` of 7.3 and 8.0 (internal).
 */
class NewRoutesPermissionTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /**
     * A route added later is not found by this test by itself: add it here by hand (with the comparison of the routes).
     *
     * @var array<int, array{0: string, 1: string, 2: string}> method, uri below the admin prefix, new / new* / gone
     */
    protected const ROUTES = [
        ['GET', 'ai_agent_runs', 'new'],
        ['GET', 'ai_agent_runs/{id}', 'new'],
        ['GET', 'ai_agents', 'new'],
        ['POST', 'ai_agents', 'new'],
        ['GET', 'ai_agents/create', 'new'],
        ['DELETE', 'ai_agents/{id}', 'new'],
        ['GET', 'ai_agents/{id}', 'new'],
        ['PATCH', 'ai_agents/{id}', 'new'],
        ['PUT', 'ai_agents/{id}', 'new'],
        ['GET', 'ai_agents/{id}/edit', 'new'],
        ['POST', 'ai_agents/{id}/resume', 'new'],
        ['POST', 'ai_agents/{id}/stop', 'new'],
        ['GET', 'ai_guard', 'new'],
        ['POST', 'ai_guard', 'new'],
        ['GET', 'ai_usage', 'new'],
        ['GET', 'ai_usage/export.csv', 'new'],
        ['GET', 'ai_usage/records', 'new'],
        ['GET', 'ai_usage/records.csv', 'new'],
        ['POST', 'api_rate_raises/fixed', 'new'],
        ['POST', 'appearance/settings', 'new'],
        ['GET', 'asset_board', 'new'],
        ['POST', 'auth-2factor/enroll', 'new'],
        ['POST', 'auth-2factor/later', 'new'],
        ['POST', 'auth-2factor/resend', 'new'],
        ['POST', 'auth/setting/2factor-devices/clear', 'new'],
        ['GET', 'automations', 'new'],
        ['POST', 'automations', 'new'],
        ['GET', 'automations/create', 'new'],
        ['POST', 'automations/destinations', 'new'],
        ['POST', 'automations/destinations/delete', 'new'],
        ['POST', 'automations/{id}/delete', 'new'],
        ['GET', 'automations/{id}/edit', 'new'],
        ['GET', 'automations/{id}/runs', 'new'],
        ['POST', 'automations/{id}/test', 'new'],
        ['POST', 'automations/{id}/toggle', 'new'],
        ['GET', 'byo_ai_chat', 'new'],
        ['POST', 'byo_ai_chat', 'new'],
        ['GET', 'byo_ai_chat/{requestId}', 'new'],
        ['POST', 'data/{tableKey}/byo_ai_ocr', 'new'],
        ['GET', 'data/{tableKey}/byo_ai_ocr/{requestId}', 'new'],
        ['POST', 'data/{tableKey}/{id}/ai_runs/{runId}/undo', 'new'],
        ['POST', 'data/{tableKey}/{id}/automation/{flowId}', 'new'],
        ['GET', 'expense_board', 'new'],
        ['POST', 'feature/mcp/undo', 'new'],
        ['POST', 'feature/pack/{key}/undo', 'new'],
        ['POST', 'feature/pack/{key}/update', 'new'],
        ['GET', 'general_board', 'new'],
        ['GET', 'hr_board', 'new'],
        ['POST', 'loginuser/{id}/2factor-devices/clear', 'new'],
        ['POST', 'meili_setting/file-text-backfill', 'new'],
        ['POST', 'meili_setting/reindex', 'new'],
        ['POST', 'meili_setting/test', 'new'],
        ['QUERY', 'plugins/{pluginPath}', 'new'],
        ['GET', 'sales_board', 'new'],
        ['GET', 'site_spec', 'new'],
        ['POST', 'site_spec/download', 'new'],
        ['POST', 'storage_conversion/{id}/auto_index', 'new'],
        ['POST', 'storage_conversion/{id}/await_confirmation', 'new'],
        ['POST', 'storage_conversion/{id}/backfill', 'new'],
        ['POST', 'storage_conversion/{id}/cancel', 'new'],
        ['POST', 'storage_conversion/{id}/cancel_initialize', 'new'],
        ['POST', 'storage_conversion/{id}/cleanup', 'new'],
        ['POST', 'storage_conversion/{id}/cutover', 'new'],
        ['POST', 'storage_conversion/{id}/deprovision', 'new'],
        ['POST', 'storage_conversion/{id}/dualwrite', 'new'],
        ['POST', 'storage_conversion/{id}/initialize', 'new'],
        ['POST', 'storage_conversion/{id}/provision', 'new'],
        ['POST', 'storage_conversion/{id}/requeue', 'new'],
        ['POST', 'storage_conversion/{id}/retry', 'new'],
        ['POST', 'storage_conversion/{id}/rollback', 'new'],
        ['POST', 'storage_conversion/{id}/verify', 'new'],
        ['GET', 'storage_usage', 'new'],
        ['POST', 'storage_usage/clean', 'new'],
        ['GET', 'tuning/advice', 'new'],
        ['POST', '_handle_action_', 'new*'],
        ['POST', '_handle_form_', 'new*'],
        ['GET', '_handle_renderable_', 'new*'],
        ['GET', '_handle_selectable_', 'new*'],
        ['GET', 'auth/permissions', 'new*'],
        ['POST', 'auth/permissions', 'new*'],
        ['GET', 'auth/permissions/create', 'new*'],
        ['DELETE', 'auth/permissions/{permission}', 'new*'],
        ['GET', 'auth/permissions/{permission}', 'new*'],
        ['PATCH', 'auth/permissions/{permission}', 'new*'],
        ['PUT', 'auth/permissions/{permission}', 'new*'],
        ['GET', 'auth/permissions/{permission}/edit', 'new*'],
        ['GET', 'auth/roles', 'new*'],
        ['POST', 'auth/roles', 'new*'],
        ['GET', 'auth/roles/create', 'new*'],
        ['DELETE', 'auth/roles/{role}', 'new*'],
        ['GET', 'auth/roles/{role}', 'new*'],
        ['PATCH', 'auth/roles/{role}', 'new*'],
        ['PUT', 'auth/roles/{role}', 'new*'],
        ['GET', 'auth/roles/{role}/edit', 'new*'],
        ['GET', 'auth/users', 'new*'],
        ['POST', 'auth/users', 'new*'],
        ['GET', 'auth/users/create', 'new*'],
        ['DELETE', 'auth/users/{user}', 'new*'],
        ['GET', 'auth/users/{user}', 'new*'],
        ['PATCH', 'auth/users/{user}', 'new*'],
        ['PUT', 'auth/users/{user}', 'new*'],
        ['GET', 'auth/users/{user}/edit', 'new*'],
        ['GET', 'access_reviews/{id}/export', 'new'],
        ['POST', 'ai_agents/resume_all', 'new'],
        ['POST', 'ai_agents/stop_all', 'new'],
        ['GET', 'ai_masking', 'new'],
        ['POST', 'ai_masking', 'new'],
        ['POST', 'api_rate_raises/fixed/{type}/{id}/delete', 'new'],
        ['GET', 'contracts', 'new'],
        ['POST', 'data/{tableKey}/{id}/ai_runs/{runId}/cancel', 'new'],
        ['GET', 'storage_conversion', 'new'],
        ['GET', 'storage_conversion/{id}', 'new'],
        ['POST', 'storage_conversion/{id}/reconcile', 'new'],
        ['GET', 'storage_conversion/{id}/unfit_rows', 'new'],
        ['POST', 'template/plugins', 'new'],
        ['DELETE', 'oauth/authorize', 'gone'],
        ['GET', 'oauth/authorize', 'gone'],
        ['POST', 'oauth/authorize', 'gone'],
        ['GET', 'oauth/clients', 'gone'],
        ['POST', 'oauth/clients', 'gone'],
        ['DELETE', 'oauth/clients/{client_id}', 'gone'],
        ['PUT', 'oauth/clients/{client_id}', 'gone'],
        ['GET', 'oauth/personal-access-tokens', 'gone'],
        ['POST', 'oauth/personal-access-tokens', 'gone'],
        ['DELETE', 'oauth/personal-access-tokens/{token_id}', 'gone'],
        ['GET', 'oauth/scopes', 'gone'],
        ['POST', 'oauth/token', 'gone'],
        ['POST', 'oauth/token/refresh', 'gone'],
        ['GET', 'oauth/tokens', 'gone'],
        ['DELETE', 'oauth/tokens/{token_id}', 'gone'],
    ];

    /**
     * The routes that every user passes by the rule of the endpoint (Auth\Permission): their own pages check the person
     * or the row themselves (tested elsewhere). A prefix of the uri => the reason.
     */
    protected const OPEN = [
        'auth-2factor/*' => 'every user: the two-factor login of oneself',
        'auth/setting/*' => 'every user: the remembered devices of oneself',
        'byo_ai_chat*' => 'every user: the chatbot; the feature decides',
        'contracts' => 'every user: the page of a pack reads only the rows the user may read',
        'sales_board' => 'the same',
        'asset_board' => 'the same',
        'hr_board' => 'the same',
        'expense_board' => 'the same',
        'general_board' => 'the same',
        'data/{tableKey}/*' => 'the permission of the table, and of the row in the page (AiAgentPermissionsTest, ByoAiOcrTest, AutomationTriggersTest)',
        'plugins/{pluginPath}' => 'the permission of the plugin; this method answers 404',
        'oauth/token' => 'the token of OAuth: the API, not a page (its own tests); only this one: oauth/tokens and oauth/token/refresh are gone',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        // every feature on: a feature that is off answers 404, which would hide a page that lets the person in
        config(['exment.features_locked' => '']);
        $values = [];
        foreach (array_keys(Features::definitions()) as $key) {
            $values[$key] = ['enabled' => true, 'role_groups' => null];
        }
        Features::save($values);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
    }

    /** The reason of OPEN for the uri: a key ending in "*" is a beginning, any other key the whole uri. */
    protected static function open(string $uri): ?string
    {
        foreach (static::OPEN as $key => $reason) {
            if (str_ends_with($key, '*') ? str_starts_with($uri, substr($key, 0, -1)) : $uri === $key) {
                return $reason;
            }
        }
        return null;
    }

    protected static function url(string $uri): string
    {
        $uri = strtr($uri, ['{id}' => '1', '{type}' => 'user', '{key}' => 'sales', '{requestId}' => 'x', '{runId}' => '1', '{client_id}' => '1', '{token_id}' => '1', '{pluginPath}' => 'x']);
        return strpos($uri, 'oauth/') === 0 ? url($uri) : admin_url($uri);
    }

    /**
     * @return array<string, int> "METHOD uri" => the status, for the routes that are not open
     */
    protected function statuses(string $loginId): array
    {
        $this->be(LoginUser::findOrFail($loginId));
        System::clearRequestSession();
        $statuses = [];
        foreach (static::ROUTES as [$method, $uri, $change]) {
            if (static::open($uri) !== null) {
                continue;
            }
            // as ajax: the page that refuses a person ends the request otherwise (and the test with it)
            $response = $this->call($method, static::url($uri), ['_token' => csrf_token()], [], [], $this->transformHeadersToServerVars(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json']));
            $statuses["$method $uri ($change)"] = $response->getStatusCode();
        }
        return $statuses;
    }

    public function testAnOrdinaryPersonIsRefused(): void
    {
        $this->assertRefused($this->statuses(TestDefine::TESTDATA_USER_LOGINID_USER2));
    }

    public function testAPersonWithAPartOfTheSystemPermissionsIsRefused(): void
    {
        $this->assertRefused($this->statuses(TestDefine::TESTDATA_USER_LOGINID_USER1));
    }

    /**
     * @param array<string, int> $statuses
     */
    protected function assertRefused(array $statuses): void
    {
        $this->assertGreaterThan(100, count($statuses), 'the routes are called');
        // a new route: refused by the permission (403), before any page could answer "not found"; a route of 7.3 that
        // is gone: not there
        $passed = [];
        foreach ($statuses as $route => $status) {
            $gone = substr($route, -6) === '(gone)';
            if ($gone ? !in_array($status, [404, 405], true) : $status !== 403) {
                $passed[$route] = $status;
            }
        }
        $this->assertSame([], $passed, 'routes not refused');
    }
}
