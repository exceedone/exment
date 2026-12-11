<?php

namespace Exceedone\Exment\Tests\Unit\Line;

use Exceedone\Exment\Middleware\LogOperation;
use Exceedone\Exment\Model\OperationLog;
use Exceedone\Exment\Services\LogManagement\LogPrivacy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A LINE plugin keeps its channel secret and channel access token in its settings
 * (line_channel_secret / line_channel_access_token, or channel_secret /
 * channel_access_token). The settings screen posts them, so the row the operation log
 * stores must hold "***" instead of the values. Driven through LogOperation::handle()
 * so the stored row is what is asserted.
 */
class LinePluginOperationLogMaskTest extends TestCase
{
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

        $log = OperationLog::where('id', '>', $maxId)->orderBy('id', 'desc')->first();
        $this->assertNotNull($log, "No operation-log row was written for \"{$path}\".");
        foreach (['real-line-secret', 'real-line-token', 'real-secret', 'real-token'] as $raw) {
            $this->assertStringNotContainsString($raw, (string) $log->input);
        }

        return json_decode($log->input, true) ?? [];
    }

    public function testLinePrefixedNamesAreAlwaysHidden(): void
    {
        $this->assertContains('line_channel_secret', LogOperation::getHideColumns());
        $this->assertContains('line_channel_access_token', LogOperation::getHideColumns());

        // not configurable away: an emptied config keeps them
        config(['exment.operation_log.mask_columns' => []]);
        $this->assertContains('line_channel_secret', LogOperation::getHideColumns());
        $this->assertContains('line_channel_access_token', LogOperation::getHideColumns());
    }

    public function testPluginSettingsAreLoggedMasked(): void
    {
        $input = $this->logged('plugin/1', [
            'custom_options' => [
                'line_channel_secret' => 'real-line-secret',
                'line_channel_access_token' => 'real-line-token',
                'channel_secret' => 'real-secret',
                'channel_access_token' => 'real-token',
                'channel_id' => '1234567890',
            ],
        ]);

        $options = $input['custom_options'];
        foreach (['line_channel_secret', 'line_channel_access_token', 'channel_secret', 'channel_access_token'] as $key) {
            $this->assertSame('***', $options[$key], "\"{$key}\" reached admin_operation_log unmasked.");
        }
        // the channel id is public (shown on the LINE console), keep it for auditing
        $this->assertSame('1234567890', $options['channel_id']);
    }

    public function testTopLevelFieldsAreLoggedMasked(): void
    {
        $input = $this->logged('plugins/exment_line/settings', [
            'line_channel_secret' => 'real-line-secret',
            'line_channel_access_token' => 'real-line-token',
            'channel_secret' => 'real-secret',
            'channel_access_token' => 'real-token',
            'name' => 'keep-me',
        ]);

        foreach (['line_channel_secret', 'line_channel_access_token', 'channel_secret', 'channel_access_token'] as $key) {
            $this->assertSame('***', $input[$key], "\"{$key}\" reached admin_operation_log unmasked.");
        }
        $this->assertSame('keep-me', $input['name']);
    }

    public function testLinePrefixedNamesAreHiddenInRecordValuesToo(): void
    {
        // a plugin may keep its channels in a custom table: the line_ names are masked
        // even inside the values of a record
        $input = $this->logged('data/line_channel', [
            'value' => [
                'line_channel_secret' => 'real-line-secret',
                'line_channel_access_token' => 'real-line-token',
                'channel_name' => 'Support',
            ],
        ]);

        $this->assertSame('***', $input['value']['line_channel_secret']);
        $this->assertSame('***', $input['value']['line_channel_access_token']);
        $this->assertSame('Support', $input['value']['channel_name']);
    }
}
