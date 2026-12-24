<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\AccountSuspensions;
use Exceedone\Exment\Services\Automation\FlowDefinition;
use Exceedone\Exment\Services\Automation\FlowRunner;
use Exceedone\Exment\Services\Automation\FlowText;
use Exceedone\Exment\Services\Automation\RunContext;
use Exceedone\Exment\Services\Automation\RunLimits;
use Exceedone\Exment\Services\Automation\Template;
use Exceedone\Exment\Services\Automation\WebhookResponseTooLarge;
use Exceedone\Exment\Services\Automation\WebhookSender;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\Support\StoredValues;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The engine of the automations (ISS00165): the definition, the values, the limits against
 * loops, the person a flow runs as, the actions done as that person, the test run, and the
 * webhook (https and allowed destinations only, nothing inside, time and size limits, no secret
 * in the body).
 */
class AutomationEngineTest extends UnitTestBase
{
    use StoredValues;
    use DatabaseTransactions;

    /** A public address written as an IP (no name to ask), as a destination of the tests. */
    protected const PUBLIC_URL = 'https://93.184.216.34/hook';

    /** @var array<int, array<string, mixed>> what the stub of the webhook was asked to send */
    protected array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        RunLimits::reset();
        $this->sent = [];
        WebhookSender::$transport = function (string $url, string $json, array $headers, array $options) {
            $this->sent[] = compact('url', 'json', 'headers', 'options');
            return ['ok' => true, 'status' => 200, 'error' => ''];
        };
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
    }

    protected function tearDown(): void
    {
        WebhookSender::$transport = null;
        RunLimits::reset();
        System::clearRequestSession();
        parent::tearDown();
    }

    // ---- the definition

    public function testAValidFlowHasNoError(): void
    {
        $this->assertSame([], FlowDefinition::errors($this->flow()));
    }

    public function testWhatIsWrongInAFlow(): void
    {
        $this->assertSame(['flow'], FlowDefinition::errors('x'));
        $this->assertContains('name', FlowDefinition::errors(['name' => ' '] + $this->flow()));
        $this->assertContains('trigger.type', FlowDefinition::errors(['trigger' => ['type' => 'email']] + $this->flow()));
        $this->assertContains('trigger.table', FlowDefinition::errors(['trigger' => ['type' => 'button', 'table' => '../users']] + $this->flow()));
        $this->assertContains('trigger.events', FlowDefinition::errors(['trigger' => ['type' => 'record_saved', 'table' => 't', 'events' => ['deleted']]] + $this->flow()));
        $this->assertContains('actions', FlowDefinition::errors(['actions' => []] + $this->flow()));
        $this->assertContains('actions.max', FlowDefinition::errors(['actions' => array_fill(0, FlowDefinition::MAX_ACTIONS + 1, $this->update())] + $this->flow()));
        $this->assertContains('actions.0.type', FlowDefinition::errors(['actions' => [['type' => 'run_php']]] + $this->flow()));
        $this->assertContains('actions.0.values.name', FlowDefinition::errors(['actions' => [['type' => 'update_value', 'values' => ['a b' => 'x']]]] + $this->flow()));
        $this->assertContains('actions.0.on_error', FlowDefinition::errors(['actions' => [$this->update() + ['on_error' => 'retry']]] + $this->flow()));
        $this->assertContains('actions.0.target.schedule', FlowDefinition::errors(['trigger' => ['type' => 'schedule'], 'actions' => [$this->update()]] + $this->flow()));
        $this->assertContains('actions.0.target', FlowDefinition::errors(['actions' => [['type' => 'webhook', 'target' => '', 'body' => ['a' => 'b']]]] + $this->flow()));
    }

    // ---- the values

    public function testTheValuesOfTheTriggerAndOfThePreviousActions(): void
    {
        $record = $this->record(['text' => 'Alpha', 'index_text' => '${value:text}']);
        $context = new RunContext($record, 'created');
        $context->add(1, ['id' => '42', 'table' => 'x']);
        $context->add(2, ['status' => '200']);
        $this->assertSame('Alpha #' . $record->id, Template::render('${value:text} #${id}', $context, false));
        $this->assertSame('200 / 42 / x', Template::render('${prev:status} / ${action.1:id} / ${action.1:table}', $context, false));
        $this->assertSame('[]', Template::render('[${value:no_such}${action.9:id}]', $context, false), 'a value not known is empty');
        $this->assertSame('${unknown:x}', Template::render('${unknown:x}', $context, false), 'not a placeholder: left as written');
        // a column may have "-" in its name: known as a placeholder and as a name
        $context->add(3, ['order-no' => 'A-1']);
        $this->assertSame('A-1 / A-1', Template::render('${prev:order-no} / ${action.3:order-no}', $context, false));
        $this->assertSame('[]', Template::render('[${value:order-no}]', $context, false), 'never the text of the placeholder itself');
        $this->assertSame([], FlowDefinition::errors([
            'name' => 'hyphen',
            'trigger' => ['type' => 'record_saved', 'table' => 'the-orders', 'events' => ['created']],
            'actions' => [
                ['type' => 'update_value', 'target' => 'trigger', 'values' => ['order-no' => '${value:order-no}']],
                ['type' => 'create_record', 'table' => 'the-orders', 'values' => ['order-no' => 'x']],
            ],
        ]));
        foreach (['-order', 'order no', "order\n", '../order', '1order'] as $no) {
            $this->assertFalse(FlowDefinition::isName($no), $no);
        }
        // a value holding a placeholder is not read again
        $this->assertSame('${value:text}', Template::render('${value:index_text}', $context, false));
    }

    public function testAnEncryptedColumnIsNotSentOutside(): void
    {
        $record = $this->record(['text' => 'Alpha', 'email' => 'secret@example.com']);
        $this->encrypt('email');
        $context = new RunContext($record);
        $left = [];
        $this->assertSame('Alpha:', Template::render('${value:text}:${value:email}', $context, true, $left));
        $this->assertSame(['${value:email}'], $left);
        // a column not encrypted is sent
        $this->assertSame('Alpha', Template::render('${value:text}', $context, true));
    }

    // ---- the limits against loops

    public function testTheDepthTheRunsAndTheSameFlowAgain(): void
    {
        $this->assertNull(RunLimits::begin('f1', 't:1'));
        $this->assertSame('again', RunLimits::begin('f1', 't:1'), 'a flow does not start itself again on the same record');
        $this->assertNull(RunLimits::begin('f2', 't:1'));
        $this->assertNull(RunLimits::begin('f3', 't:2'));
        $this->assertSame('depth', RunLimits::begin('f4', 't:3'), 'past ' . RunLimits::MAX_DEPTH . ' levels');
        RunLimits::end();
        RunLimits::end();
        RunLimits::end();
        $this->assertSame(0, RunLimits::depth());
        $this->assertNull(RunLimits::begin('f1', 't:1'), 'the next trigger starts fresh');
        RunLimits::end();

        // one trigger starts at most MAX_RUNS runs in all
        $this->assertNull(RunLimits::begin('root', null));
        for ($i = 1; $i < RunLimits::MAX_RUNS; $i++) {
            $this->assertNull(RunLimits::begin('child' . $i, null));
            RunLimits::end();
        }
        $this->assertSame('runs', RunLimits::begin('one-more', null));
        RunLimits::end();
    }

    public function testFlowsSideBySideOfOneTriggerCountTogether(): void
    {
        // one trigger running many flows one after the other (each back to depth 0): the 20 runs
        // are over all of them, the ones past it are not run
        $results = RunLimits::chain(function () {
            $results = [];
            for ($i = 1; $i <= RunLimits::MAX_RUNS + 5; $i++) {
                $reason = RunLimits::begin('flow' . $i, 't:1');
                $results[] = $reason;
                if ($reason === null) {
                    RunLimits::end();
                }
            }
            return $results;
        });
        $this->assertCount(RunLimits::MAX_RUNS, array_filter($results, fn ($r) => $r === null));
        $this->assertSame(array_fill(0, 5, 'runs'), array_slice($results, RunLimits::MAX_RUNS));

        // the same flow on the same record, side by side in one trigger: once
        $again = RunLimits::chain(function () {
            $first = RunLimits::begin('flow', 't:9');
            RunLimits::end();
            return [$first, RunLimits::begin('flow', 't:9')];
        });
        $this->assertSame([null, 'again'], $again);

        // the trigger is over: the next one starts fresh
        $this->assertNull(RunLimits::begin('flow1', 't:1'));
        RunLimits::end();
    }

    public function testAFlowInsideTooManyLevelsIsSkippedAndChangesNothing(): void
    {
        $record = $this->record(['text' => 'Before']);
        for ($i = 0; $i < RunLimits::MAX_DEPTH; $i++) {
            RunLimits::begin('outer' . $i, null);
        }
        $result = FlowRunner::run($this->flow([$this->update(['text' => 'After'])]), 'inner', TestDefine::TESTDATA_USER_LOGINID_ADMIN, new RunContext($record));
        $this->assertSame(['skipped', 'depth'], [$result['status'], $result['reason']]);
        $this->assertSame('Before', $this->fresh($record)->getValue('text'));
    }

    // ---- the person a flow runs as

    public function testAFlowWhoseMakerIsGoneOrSuspendedOrNoLongerAnAdministratorDoesNotRun(): void
    {
        $record = $this->record(['text' => 'Before']);
        $flow = $this->flow([$this->update(['text' => 'After'])]);

        $result = FlowRunner::run($flow, 'f', 99999, new RunContext($record));
        $this->assertSame(['skipped', 'creator_missing'], [$result['status'], $result['reason']]);

        $result = FlowRunner::run($flow, 'f', TestDefine::TESTDATA_USER_LOGINID_USER2, new RunContext($record));
        $this->assertSame(['skipped', 'creator_not_admin'], [$result['status'], $result['reason']]);

        if (AccountSuspensions::columnsExist()) {
            $user1 = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1);
            AccountSuspensions::suspend($user1, 'test');
            $result = FlowRunner::run($flow, 'f', $user1->id, new RunContext($record));
            $this->assertSame(['skipped', 'creator_disabled'], [$result['status'], $result['reason']]);
        }
        $this->assertSame('Before', $this->fresh($record)->getValue('text'));
        $this->assertSame([], $result['actions']);
    }

    public function testTheActionsRunAsTheMakerAndThePersonOfTheRequestIsPutBack(): void
    {
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_USER2), 'admin');
        $record = $this->record(['text' => 'Before'], true);
        $result = FlowRunner::run($this->flow([
            $this->update(['index_text' => 'Updated by ${id}']),
            ['type' => 'create_record', 'table' => TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL, 'values' => ['text' => 'Made after ${prev:id}', 'odd_even' => '${action.1:status}']],
        ]), 'f', TestDefine::TESTDATA_USER_LOGINID_ADMIN, new RunContext($record));
        $this->assertSame('success', $result['status'], strval(json_encode($result)));
        $this->assertSame('Updated by ' . $record->id, $this->fresh($record)->getValue('index_text'));
        $editAll = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL);
        $made = $editAll->getValueModel()->query()->where($this->storedKey($editAll, 'text'), 'Made after ' . $record->id)->first();
        $this->assertNotNull($made);
        $this->assertSame('updated', $made->getValue('odd_even'));
        $this->assertSame(TestDefine::TESTDATA_USER_LOGINID_USER2, strval(\Exment::user()->id), 'the person of the request is put back');
        $this->assertArrayNotHasKey('planned', $result['actions'][0], 'the record of a run keeps no values');
    }

    public function testAnActionTheMakerMayNotDoFails(): void
    {
        $record = $this->record(['text' => 'Before']);
        $flow = $this->flow([
            ['type' => 'create_record', 'table' => 'no_such_table', 'values' => ['text' => 'x']],
            $this->update(['text' => 'After']),
        ]);
        $result = FlowRunner::run($flow, 'f', TestDefine::TESTDATA_USER_LOGINID_ADMIN, new RunContext($record));
        $this->assertSame(['failed', 'action'], [$result['status'], $result['reason']]);
        $this->assertSame('table', $result['actions'][0]['error']);
        $this->assertCount(1, $result['actions'], 'stopped at the failure');
        $this->assertSame('Before', $this->fresh($record)->getValue('text'));

        // "continue": the next action still runs
        $flow['actions'][0]['on_error'] = 'continue';
        $result = FlowRunner::run($flow, 'f2', TestDefine::TESTDATA_USER_LOGINID_ADMIN, new RunContext($record));
        $this->assertSame(['success', 'some_actions'], [$result['status'], $result['reason']]);
        $this->assertSame('After', $this->fresh($record)->getValue('text'));

        // a column the table does not have
        $result = FlowRunner::run($this->flow([$this->update(['no_such_column' => 'x'])]), 'f3', TestDefine::TESTDATA_USER_LOGINID_ADMIN, new RunContext($this->record(['text' => 'C'])));
        $this->assertSame('column', $result['actions'][0]['error']);
    }

    // ---- the test run

    public function testATestRunWritesNothingAndSendsNothing(): void
    {
        $record = $this->record(['text' => 'Before']);
        $count = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL)->getValueModel()->query()->count();
        $result = FlowRunner::run($this->flow([
            $this->update(['text' => 'After']),
            ['type' => 'create_record', 'table' => TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL, 'values' => ['text' => 'New']],
            ['type' => 'webhook', 'target' => 'accounting', 'body' => ['name' => '${value:text}']],
        ]), 'f', TestDefine::TESTDATA_USER_LOGINID_ADMIN, new RunContext($record), $this->destinations(), true);
        $this->assertSame('success', $result['status']);
        $this->assertTrue($result['dry_run']);
        $this->assertSame(['planned', 'planned', 'planned'], array_column($result['actions'], 'status'));
        $this->assertSame(['text' => 'After'], $result['actions'][0]['planned']['values']);
        $this->assertSame(['name' => 'Before'], $result['actions'][2]['planned']['body']);
        $this->assertSame('Before', $this->fresh($record)->getValue('text'));
        $this->assertSame($count, CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL)->getValueModel()->query()->count());
        $this->assertSame([], $this->sent, 'nothing is sent outside');
    }

    // ---- the webhook

    public function testAWebhookGoesToAnAllowedHttpsDestinationOnly(): void
    {
        $this->assertTrue(WebhookSender::urlAllowed(self::PUBLIC_URL));
        foreach (['http://93.184.216.34/hook', 'https://user:pass@93.184.216.34/', 'https://127.0.0.1/', 'https://10.0.0.5/', 'https://192.168.1.1/',
            'https://169.254.169.254/latest/meta-data', 'https://[::1]/', 'https://[fd00:ec2::254]/', 'https://100.64.0.1/', 'https://0.0.0.0/', 'ftp://93.184.216.34/'] as $url) {
            $this->assertFalse(WebhookSender::urlAllowed($url), $url);
        }
        $this->assertSame('destination_unknown', WebhookSender::send('other', ['a' => 'b'], $this->destinations())['error']);
        $this->assertSame('not_https', WebhookSender::send('plain', ['a' => 'b'], $this->destinations())['error']);
        $this->assertSame('destination_not_allowed', WebhookSender::send('inside', ['a' => 'b'], $this->destinations())['error']);
        $this->assertSame([], $this->sent);
    }

    public function testAWebhookIsSignedLimitedAndPinned(): void
    {
        $record = $this->record(['text' => 'Alpha', 'email' => 'secret@example.com']);
        $this->encrypt('email');
        $result = FlowRunner::run($this->flow([
            ['type' => 'webhook', 'target' => 'accounting', 'body' => ['name' => '${value:text}', 'mail' => '${value:email}']],
        ]), 'f', TestDefine::TESTDATA_USER_LOGINID_ADMIN, new RunContext($record), $this->destinations());
        $this->assertSame('success', $result['status'], strval(json_encode($result)));
        $this->assertSame(['${value:email}'], $result['left_out']);
        $this->assertCount(1, $this->sent);
        $sent = $this->sent[0];
        $this->assertSame(['name' => 'Alpha', 'mail' => ''], json_decode($sent['json'], true));
        $this->assertStringNotContainsString('secret@example.com', $sent['json']);
        $this->assertStringNotContainsString('s3cr3t-key', $sent['json'], 'the secret of the destination signs, it is not sent');
        $this->assertSame('sha256=' . hash_hmac('sha256', $sent['headers']['X-Exment-Timestamp'] . '.' . $sent['json'], 's3cr3t-key'), $sent['headers']['X-Exment-Signature']);
        $this->assertFalse($sent['options']['allow_redirects']);
        // an answer longer than the limit stops the transfer: through the "progress" option of
        // Guzzle, not CURLOPT_NOPROGRESS / CURLOPT_PROGRESSFUNCTION (refused by Guzzle)
        $this->assertNoProgressInCurl($sent['options']);
        $progress = $sent['options']['progress'] ?? null;
        $this->assertIsCallable($progress);
        $progress(1000, 1000, 0, 0);
        foreach ([[WebhookSender::MAX_RESPONSE + 1, 10], [0, WebhookSender::MAX_RESPONSE + 1]] as [$total, $done]) {
            try {
                $progress($total, $done, 0, 0);
                $this->fail('an answer too large is stopped');
            } catch (WebhookResponseTooLarge $ex) {
                $this->assertSame('response_too_large', WebhookSender::errorCode($ex));
            }
        }
        $this->assertSame(10, WebhookSender::TIMEOUT);
        // a body too large is not sent
        $this->assertSame('body_too_large', WebhookSender::send('accounting', ['big' => str_repeat('x', WebhookSender::MAX_BODY)], $this->destinations())['error']);
    }

    public function testTheConnectionGoesToTheAddressChecked(): void
    {
        $options = WebhookSender::options('https://hooks.example.com/x', ['93.184.216.34']);
        $this->assertSame(['hooks.example.com:443:93.184.216.34'], $options['curl'][CURLOPT_RESOLVE]);
        // only CURLOPT_RESOLVE in "curl" (allowed by Guzzle 7 and 8)
        $this->assertSame([CURLOPT_RESOLVE], array_keys($options['curl']));
        $this->assertNoProgressInCurl($options);
        $this->assertArrayNotHasKey('curl', WebhookSender::options(self::PUBLIC_URL, ['93.184.216.34']), 'an address: nothing to pin');
        $options = WebhookSender::options('https://hooks.example.com:8443/x', ['2606:2800:220:1:248:1893:25c8:1946']);
        $this->assertSame(['hooks.example.com:8443:[2606:2800:220:1:248:1893:25c8:1946]'], $options['curl'][CURLOPT_RESOLVE]);
    }

    public function testAnAnswerTooLargeIsCutOffByGuzzle(): void
    {
        $max = WebhookSender::MAX_RESPONSE;
        // the length announced: stopped at the headers ("on_headers", called by the handlers of Guzzle)
        $limit = new \stdClass();
        $limit->cutOff = false;
        $options = WebhookSender::options(self::PUBLIC_URL, ['93.184.216.34'], $limit);
        $mock = new \GuzzleHttp\Handler\MockHandler([
            new \GuzzleHttp\Psr7\Response(200, ['Content-Length' => strval($max + 1)], str_repeat('x', $max + 1)),
            new \GuzzleHttp\Psr7\Response(200, ['Content-Length' => '2'], 'ok'),
        ]);
        $client = new \GuzzleHttp\Client(['handler' => \GuzzleHttp\HandlerStack::create($mock)]);
        try {
            $client->post(self::PUBLIC_URL, $options + ['body' => '{}']);
            $this->fail('an answer too large is stopped');
        } catch (\GuzzleHttp\Exception\GuzzleException $ex) {
            $this->assertTrue($limit->cutOff);
            $this->assertSame('response_too_large', WebhookSender::errorCode($ex));
        }
        // a short answer goes through
        $limit->cutOff = false;
        $this->assertSame(200, $client->post(self::PUBLIC_URL, $options + ['body' => '{}'])->getStatusCode());
        $this->assertFalse($limit->cutOff);

        // no length announced (chunked): stopped while it comes ("progress"), as the cURL handler
        // of Guzzle does (an exception of the callback aborts the transfer)
        $limit->cutOff = false;
        $received = 0;
        $handler = function (\Psr\Http\Message\RequestInterface $request, array $options) use (&$received) {
            $response = new \GuzzleHttp\Psr7\Response(200, ['Transfer-Encoding' => 'chunked']);
            try {
                $options['on_headers']($response);
                for ($i = 0; $i < 100; $i++) {
                    $received += 8192;
                    $options['progress'](0, $received, 0, 0);
                }
            } catch (\Throwable $ex) {
                return \GuzzleHttp\Promise\Create::rejectionFor(new \GuzzleHttp\Exception\ConnectException('aborted by the progress callback', $request, $ex));
            }
            return \GuzzleHttp\Promise\Create::promiseFor($response);
        };
        $client = new \GuzzleHttp\Client(['handler' => \GuzzleHttp\HandlerStack::create($handler)]);
        try {
            $client->post(self::PUBLIC_URL, $options + ['body' => '{}']);
            $this->fail('an answer too large is stopped');
        } catch (\GuzzleHttp\Exception\GuzzleException $ex) {
            $this->assertTrue($limit->cutOff);
            $this->assertSame('response_too_large', WebhookSender::errorCode($ex));
            $this->assertLessThanOrEqual($max + 8192, $received, 'stopped soon after the limit');
        }
    }

    public function testAnErrorOfTheConnectionIsAShortCodeWithItsWords(): void
    {
        $this->assertSame('timeout', WebhookSender::errorCode(new \RuntimeException('cURL error 28: Operation timed out after 10001 milliseconds')));
        $this->assertSame('send_failed', WebhookSender::errorCode(new \RuntimeException('cURL error 6: Could not resolve host: hooks.example.com')));
        $this->assertSame('response_too_large', WebhookSender::errorCode(new \RuntimeException('cURL error 42: aborted'), true));
        $before = app()->getLocale();
        try {
            foreach (['ja', 'en'] as $locale) {
                app()->setLocale($locale);
                foreach (['timeout', 'send_failed', 'response_too_large'] as $code) {
                    $text = FlowText::actionError($code);
                    $this->assertNotSame($code, $text, $locale . ': ' . $code . ' has its words');
                    $this->assertStringNotContainsString('cURL', $text);
                }
            }
        } finally {
            app()->setLocale($before);
        }
    }

    /** @param array<string, mixed> $options */
    protected function assertNoProgressInCurl(array $options): void
    {
        $curl = (array) ($options['curl'] ?? []);
        foreach (['CURLOPT_NOPROGRESS', 'CURLOPT_PROGRESSFUNCTION', 'CURLOPT_XFERINFOFUNCTION', 'CURLOPT_WRITEFUNCTION', 'CURLOPT_HEADERFUNCTION'] as $name) {
            if (defined($name)) {
                $this->assertArrayNotHasKey(constant($name), $curl, $name . ' is refused by Guzzle in "curl"');
            }
        }
    }

    // ---- the words for the screens

    public function testTheFlowAsLinesOfText(): void
    {
        $before = app()->getLocale();
        app()->setLocale('en');
        try {
            $lines = FlowText::describe($this->flow([
                $this->update(['index_text' => 'x']),
                ['type' => 'create_record', 'table' => TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL, 'values' => ['text' => 'y'], 'on_error' => 'continue'],
                ['type' => 'webhook', 'target' => 'accounting', 'body' => ['name' => 'z', 'id' => '${id}']],
            ]));
            $table = strval(CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL)->table_view_name);
            $this->assertSame('[Trigger] A record created or updated: ' . $table . ' (created / updated)', $lines[0]);
            $this->assertStringStartsWith('[Action 1] Update values: index_text of the record of the trigger', $lines[1]);
            // an update of the trigger has no line of what it gives (only the trigger itself)
            $this->assertStringContainsString('[Action 2] Create a record: ' . $table . ' (text) (goes on after a failure)', $lines[2]);
            $this->assertStringContainsString('${action.2:id}', $lines[3]);
            $this->assertStringContainsString('[Action 3] Send a webhook: destination "accounting" (name, id)', $lines[4]);
            $this->assertCount(6, $lines);
        } finally {
            app()->setLocale($before);
        }
    }

    public function testTheErrorsTheReasonsAndTheActionErrorsAsSentences(): void
    {
        $before = app()->getLocale();
        app()->setLocale('en');
        try {
            $codes = FlowDefinition::errors(['name' => '', 'trigger' => ['type' => 'x'], 'actions' => array_fill(0, FlowDefinition::MAX_ACTIONS + 1, ['type' => 'run_php'])]);
            $text = FlowText::errors($codes);
            $this->assertContains('Enter a name (up to 200 characters).', $text);
            $this->assertContains('At most ' . FlowDefinition::MAX_ACTIONS . ' actions.', $text);
            $this->assertContains('Action 1: Choose the kind of action.', $text);
            foreach ($text as $sentence) {
                $this->assertStringNotContainsString('exment::', $sentence, 'every code has its words');
            }
            $this->assertSame('Stopped: too many automations in a chain (up to ' . RunLimits::MAX_DEPTH . ' levels).', FlowText::reason('depth'));
            $this->assertSame('Not run: the person who made it is no longer a system administrator.', FlowText::reason('creator_not_admin'));
            $this->assertSame('The destination is not https.', FlowText::actionError('not_https'));
            $this->assertSame('HTTP 500', FlowText::actionError('HTTP 500'), 'a status of the connection as it is');
            $this->assertStringContainsString('${value:email}', FlowText::leftOut(['${value:email}']));
        } finally {
            app()->setLocale($before);
        }
    }

    public function testTheWordsOfTheAutomationsInEveryLanguage(): void
    {
        $flatten = function (array $a, string $prefix = '') use (&$flatten): array {
            $out = [];
            foreach ($a as $k => $v) {
                $out = array_merge($out, is_array($v) ? $flatten($v, $prefix . $k . '.') : [$prefix . $k]);
            }
            return $out;
        };
        $root = dirname(__DIR__, 2);
        $ja = $flatten((require $root . '/resources/lang/ja/exment.php')['automation']);
        // every code the engine gives has its words
        foreach (['trigger_type', 'trigger_table', 'trigger_events', 'actions_max', 'target_schedule', 'values_name', 'body_template'] as $code) {
            $this->assertContains('error.' . $code, $ja);
        }
        foreach (['definition', 'disabled', 'creator_missing', 'creator_disabled', 'creator_not_admin', 'depth', 'runs', 'again', 'action', 'some_actions'] as $reason) {
            $this->assertContains('reason.' . $reason, $ja);
        }
        foreach (['no_record', 'not_found', 'permission', 'workflow', 'column', 'table', 'type', 'exception', 'destination_unknown', 'not_https', 'destination_not_allowed', 'body_too_large', 'response_too_large', 'timeout', 'send_failed'] as $error) {
            $this->assertContains('action_error.' . $error, $ja);
        }
        foreach (glob($root . '/resources/lang/*/exment.php') ?: [] as $file) {
            $words = (require $file)['automation'] ?? null;
            $lang = basename(dirname($file));
            $this->assertIsArray($words, $lang);
            $this->assertSame($ja, $flatten($words), $lang . ': the same keys as ja');
        }
    }

    // ---- helpers

    /**
     * @param array<int, array<string, mixed>>|null $actions
     * @return array<string, mixed>
     */
    protected function flow(?array $actions = null): array
    {
        return [
            'name' => 'Test flow',
            'trigger' => ['type' => 'record_saved', 'table' => TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL, 'events' => ['created', 'updated']],
            'actions' => $actions ?? [$this->update()],
        ];
    }

    /**
     * @param array<string, string> $values
     * @return array<string, mixed>
     */
    protected function update(array $values = ['index_text' => 'x']): array
    {
        return ['type' => 'update_value', 'target' => 'trigger', 'values' => $values];
    }

    /** @return array<string, array{url: string, secret?: string}> */
    protected function destinations(): array
    {
        return [
            'accounting' => ['url' => self::PUBLIC_URL, 'secret' => 's3cr3t-key'],
            'plain' => ['url' => 'http://93.184.216.34/hook'],
            'inside' => ['url' => 'https://127.0.0.1/hook'],
        ];
    }

    /**
     * @param array<string, mixed> $values
     * @return \Exceedone\Exment\Model\CustomValue
     */
    protected function record(array $values, bool $asAdmin = false)
    {
        $before = \Exment::user();
        if ($asAdmin || !isset($before) || !$before->isAdministrator()) {
            $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
        }
        $record = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL)->getValueModel();
        $record->setValue($values);
        $record->saveOrFail();
        if (isset($before)) {
            $this->be($before, 'admin');
        }
        System::clearRequestSession();
        return $record;
    }

    /**
     * @param \Exceedone\Exment\Model\CustomValue $record
     * @return \Exceedone\Exment\Model\CustomValue|null
     */
    protected function fresh($record)
    {
        System::clearRequestSession();
        return CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL)->getValueModel()->query()->withoutGlobalScopes()->where('id', $record->id)->first();
    }

    protected function encrypt(string $column): void
    {
        $model = CustomColumn::getEloquent($column, TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL);
        $options = is_array($model->options) ? $model->options : [];
        $options['encrypted'] = '1';
        \DB::table('custom_columns')->where('id', $model->id)->update(['options' => json_encode($options)]);
        System::clearCache();
        System::clearRequestSession();
    }
}
