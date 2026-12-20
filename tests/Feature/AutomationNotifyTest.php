<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\MailKeyName;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\AutomationFlow;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\Storage\ValueKey;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\NotifyNavbar;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Automation\Automations;
use Exceedone\Exment\Services\Automation\FlowDefinition;
use Exceedone\Exment\Services\Automation\FlowReferences;
use Exceedone\Exment\Services\Automation\NotifyAction;
use Exceedone\Exment\Services\Automation\RunContext;
use Exceedone\Exment\Services\Automation\RunLimits;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Exceedone\Exment\Tests\TestTrait;

/**
 * The action "notify" of the automations (ISS00165): a mail template of Exment to people, as a mail
 * and / or a notification in Exment, through NotifyService. Checked when kept (the template, the
 * people, the column); a test run says who would get it and sends nothing.
 */
class AutomationNotifyTest extends FeatureTestBase
{
    use TestTrait;
    use DatabaseTransactions;

    protected string $templateKey = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        config(['mail.default' => 'log', 'queue.default' => 'sync']);
        System::clearRequestSession();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
        RunLimits::reset();
        $template = getModelName(SystemTableName::MAIL_TEMPLATE)::query()->orderBy('id')->first();
        $this->assertNotNull($template, 'a mail template of the test data');
        $this->templateKey = strval($template->getValue('mail_key_name'));
    }

    protected function tearDown(): void
    {
        RunLimits::reset();
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $notify
     * @return array<string, mixed>
     */
    protected function flow(array $notify): array
    {
        return [
            'name' => 'notify ' . uniqid(),
            'trigger' => ['type' => 'record_saved', 'table' => TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL, 'events' => ['updated']],
            'actions' => [$notify + ['type' => 'notify']],
        ];
    }

    /**
     * @return \Exceedone\Exment\Model\CustomValue
     */
    protected function record()
    {
        $record = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL)->getValueModel();
        $record->setValue(['text' => 'notify ' . uniqid()]);
        $record->saveOrFail();
        return $record;
    }

    public function testTheFormOfANotifyAction(): void
    {
        $this->assertSame([], FlowDefinition::errors($this->flow(['template' => $this->templateKey, 'to' => ['created_user', 'user:1', 'organization:2', 'column:user']])));
        $this->assertContains('actions.0.template', FlowDefinition::errors($this->flow(['to' => ['created_user']])));
        $this->assertContains('actions.0.to', FlowDefinition::errors($this->flow(['template' => $this->templateKey, 'to' => []])));
        $this->assertContains('actions.0.to', FlowDefinition::errors($this->flow(['template' => $this->templateKey, 'to' => ['everyone']])));
        $this->assertContains('actions.0.channels', FlowDefinition::errors($this->flow(['template' => $this->templateKey, 'to' => ['created_user'], 'channels' => ['fax']])));
    }

    public function testWhatItNamesIsCheckedWhenKept(): void
    {
        $this->assertSame([], FlowReferences::problems($this->flow(['template' => $this->templateKey, 'to' => ['created_user', 'user:' . TestDefine::TESTDATA_USER_LOGINID_USER1]])));
        $problems = FlowReferences::problems($this->flow(['template' => 'no_such_template', 'to' => ['user:999999', 'column:text']]));
        $this->assertCount(3, $problems);
        $this->assertStringContainsString('no_such_template', $problems[0]);
        $this->assertStringContainsString('user:999999', $problems[1]);
        $this->assertStringContainsString('text', $problems[2]);
    }

    public function testATestRunSaysWhoWouldGetItAndANavbarNotificationIsSent(): void
    {
        $record = $this->record();
        $user1 = getModelName(SystemTableName::USER)::find(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $flow = new AutomationFlow(['enabled' => true, 'created_user_id' => intval(TestDefine::TESTDATA_USER_LOGINID_ADMIN)]);
        $this->assertSame([], $flow->setFlow($this->flow(['template' => $this->templateKey, 'channels' => ['navbar'], 'to' => ['user:' . $user1->id, 'user:' . $user1->id]])));
        $flow->save();

        $navbar = fn () => NotifyNavbar::query()->withoutGlobalScopes()->where('target_user_id', $user1->id)->count();
        $before = $navbar();

        // a test run: who, nothing sent
        $test = Automations::run($flow, new RunContext($record, 'updated'), [], true);
        $this->assertSame('planned', $test['actions'][0]['status']);
        $this->assertSame([strval($user1->getLabel())], $test['actions'][0]['planned']['to'], 'each person once');
        $this->assertSame(['navbar'], $test['actions'][0]['planned']['channels']);
        $this->assertSame($before, $navbar());

        // a run: the notification in Exment
        RunLimits::reset();
        $done = Automations::run($flow, new RunContext($record, 'updated'), []);
        $this->assertSame('success', $done['status'], strval(json_encode($done)));
        $this->assertSame(['sent' => '1'], $done['actions'][0]['gives']);
        $this->assertSame($before + 1, $navbar());
    }

    public function testTheTemplateOfASaveSaysCreatedOrUpdated(): void
    {
        // the words a notify setting fills on a save: ${create_or_update}, ${target_user}
        $record = $this->record();
        $prms = NotifyAction::prms(new RunContext($record, 'created'));
        $this->assertSame(exmtrans('common.created'), $prms['create_or_update']);
        $this->assertSame('created', $prms['saved_type']);
        $this->assertSame($record->updated_user, $prms['target_user']);
        foreach (['updated', 'workflow', 'button'] as $event) {
            $this->assertSame(exmtrans('common.updated'), NotifyAction::prms(new RunContext($record, $event))['create_or_update'], $event);
        }
        $this->assertSame([], NotifyAction::prms(new RunContext(null, 'schedule')));

        // the template "data_saved_notify" sent by a flow: "[site] The data was created"
        $template = getModelName(SystemTableName::MAIL_TEMPLATE)::query()->where(ValueKey::of(SystemTableName::MAIL_TEMPLATE, 'mail_key_name'), MailKeyName::DATA_SAVED_NOTIFY)->first();
        $this->assertNotNull($template);
        $user1 = getModelName(SystemTableName::USER)::find(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $flow = new AutomationFlow(['enabled' => true, 'created_user_id' => intval(TestDefine::TESTDATA_USER_LOGINID_ADMIN)]);
        $this->assertSame([], $flow->setFlow($this->flow(['template' => MailKeyName::DATA_SAVED_NOTIFY, 'channels' => ['navbar'], 'to' => ['user:' . $user1->id]])));
        $flow->save();
        $subject = function () use ($user1) {
            return strval(NotifyNavbar::query()->withoutGlobalScopes()->where('target_user_id', $user1->id)->orderByDesc('id')->value('notify_subject'));
        };
        foreach (['created' => 'common.created', 'updated' => 'common.updated'] as $event => $word) {
            RunLimits::reset();
            $done = Automations::run($flow, new RunContext($record, $event), []);
            $this->assertSame('success', $done['status'], strval(json_encode($done)));
            $this->assertStringContainsString(strval(exmtrans($word)), $subject(), $event);
            $this->assertStringNotContainsString('${', $subject());
        }
    }

    public function testNobodyToSendToIsAFailure(): void
    {
        $flow = new AutomationFlow(['enabled' => true, 'created_user_id' => intval(TestDefine::TESTDATA_USER_LOGINID_ADMIN)]);
        $flow->setFlow([
            'name' => 'notify schedule ' . uniqid(),
            'trigger' => ['type' => 'schedule', 'cron' => '0 9 * * *'],
            'actions' => [['type' => 'notify', 'template' => $this->templateKey, 'to' => ['created_user']]],
        ]);
        $flow->save();
        // a schedule has no record: nobody made it
        $this->assertNotSame([], FlowReferences::problems($flow->flow()));
        $result = Automations::run($flow, new RunContext(null, 'schedule'), []);
        $this->assertSame('failed', $result['status']);
        $this->assertSame('no_one', $result['actions'][0]['error']);
    }
}
