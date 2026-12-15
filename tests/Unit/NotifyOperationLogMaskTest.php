<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Middleware\LogOperation;
use Exceedone\Exment\Model\OperationLog;
use Exceedone\Exment\Services\LogManagement\LogPrivacy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The notification settings post the address of an incoming webhook (Slack, Teams, JSON
 * webhook) as action_settings[n][webhook_url]. The row the operation log stores holds
 * "***" instead of the address, like the other settings. Driven through
 * LogOperation::handle() so the stored row is what is asserted.
 */
class NotifyOperationLogMaskTest extends TestCase
{
    private const URL = 'https://hooks.example.com/services/T000/B000/real-webhook-address';

    protected function setUp(): void
    {
        parent::setUp();
        DB::beginTransaction();
        // the masks are about the values the logs keep: "keep the input in the logs" on (ISS02839)
        LogPrivacy::$storeInput = true;
    }

    protected function tearDown(): void
    {
        LogPrivacy::$storeInput = null;
        DB::rollBack();
        parent::tearDown();
    }

    /**
     * @param array<mixed> $input
     * @return array<mixed> the input of the row written for this request
     */
    private function logged(string $uri, array $input): array
    {
        $path = ltrim(admin_base_path($uri), '/');
        $request = Request::create('http://localhost/' . $path, 'POST', $input);

        $maxId = OperationLog::max('id') ?? 0;
        (new LogOperation())->handle($request, function () {
            return 'next';
        });

        // only the logged copy is masked: the request the controller saves from is untouched
        $this->assertSame($input, $request->input());

        $log = OperationLog::where('id', '>', $maxId)->orderBy('id', 'desc')->first();
        $this->assertNotNull($log, "No operation-log row was written for \"{$path}\".");
        $this->assertStringNotContainsString('real-webhook-address', (string) $log->input);

        return json_decode($log->input, true) ?? [];
    }

    public function testWebhookUrlIsAlwaysHidden(): void
    {
        $this->assertContains('webhook_url', LogOperation::getHideColumns());

        // not configurable away: an emptied config keeps it
        config(['exment.operation_log.mask_columns' => []]);
        $this->assertContains('webhook_url', LogOperation::getHideColumns());
    }

    public function testNotifyActionSettingsAreLoggedMasked(): void
    {
        $input = $this->logged('notify/1', [
            'notify_view_name' => 'keep-me',
            'action_settings' => [
                'new_1' => [
                    'notify_action' => '3',
                    'webhook_url' => self::URL,
                    'mention_here' => '0',
                ],
                'new_2' => [
                    'notify_action' => '4',
                    'webhook_url' => self::URL,
                ],
            ],
        ]);

        $this->assertSame('keep-me', $input['notify_view_name']);
        foreach (['new_1', 'new_2'] as $key) {
            $this->assertSame('***', $input['action_settings'][$key]['webhook_url']);
        }
        // what is not an address is kept for auditing
        $this->assertSame('3', $input['action_settings']['new_1']['notify_action']);
        $this->assertSame('0', $input['action_settings']['new_1']['mention_here']);
    }

    public function testTopLevelFieldIsLoggedMasked(): void
    {
        $input = $this->logged('notify/1', [
            'webhook_url' => self::URL,
            'name' => 'keep-me',
        ]);

        $this->assertSame('***', $input['webhook_url']);
        $this->assertSame('keep-me', $input['name']);
    }

    public function testWithoutKeepingTheInputNoValueIsLogged(): void
    {
        LogPrivacy::$storeInput = false;

        $input = $this->logged('notify/1', [
            'action_settings' => ['new_1' => ['webhook_url' => self::URL]],
        ]);

        $this->assertSame('***', $input['action_settings']['new_1']['webhook_url']);
    }
}
