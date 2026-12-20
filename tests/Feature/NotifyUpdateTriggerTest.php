<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Enums\NotifyAction;
use Exceedone\Exment\Enums\NotifyActionTarget;
use Exceedone\Exment\Enums\NotifyTrigger;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\Notify;
use Exceedone\Exment\Model\NotifyNavbar;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * A notification of "data was updated" is sent for an update right after the record was made,
 * by the API, by the form and by a save of the model, once for each update (8.0 sent none:
 * the mail sent log of the "created" notification, which has the record since 8.0, stopped
 * every update for 5 minutes). The "created" one is sent once.
 */
class NotifyUpdateTriggerTest extends ApiTestBase
{
    use DatabaseTransactions;

    /** @var CustomValue */
    private $user1;

    /** @var Notify */
    private $notify;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        Carbon::setTestNow(Carbon::create(2026, 12, 17, 10, 0, 0));
        // the notifications are made at once in the test (not after the response)
        config(['exment.notify_mode' => 'sync']);

        $admin = LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->assertInstanceOf(LoginUser::class, $admin);
        $this->be($admin);

        $user1 = getModelName(SystemTableName::USER)::where(\Exceedone\Exment\Services\Storage\ValueKey::of(\Exceedone\Exment\Enums\SystemTableName::USER, 'user_code'), 'user1')->first();
        $this->assertNotNull($user1);
        $this->user1 = $user1;

        $target = function ($action) {
            return [
                'notify_action' => $action,
                'notify_action_target' => [NotifyActionTarget::FIXED_USER],
                'target_users' => [$this->user1->id],
            ];
        };
        $notify = new Notify();
        $notify->notify_view_name = 'notify_update_trigger_test';
        $notify->target_id = $this->targetTable()->id;
        $notify->notify_trigger = NotifyTrigger::CREATE_UPDATE_DATA;
        $notify->mail_template_id = 6;
        $notify->active_flg = 1;
        $notify->trigger_settings = ['notify_saved_trigger' => ['created', 'updated']];
        $notify->action_settings = [$target(NotifyAction::EMAIL), $target(NotifyAction::SHOW_PAGE)];
        $notify->save();
        $this->notify = $notify;
        System::clearCache();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        System::clearCache();
        parent::tearDown();
    }

    private function targetTable(): CustomTable
    {
        /** @var CustomTable $table */
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL);
        return $table;
    }

    private function makeRecord(string $text): CustomValue
    {
        $value = $this->targetTable()->getValueModel();
        $value->setValue('text', $text)->save();
        System::clearRequestSession();
        return $value;
    }

    private function reloadRecord(CustomValue $value): CustomValue
    {
        System::clearRequestSession();
        $record = $this->targetTable()->getValueModel()->query()->withoutGlobalScopes()->where('id', $value->id)->first();
        $this->assertInstanceOf(CustomValue::class, $record);
        return $record;
    }

    private function mailCount(CustomValue $value): int
    {
        $index_user = CustomColumn::getEloquent('user', SystemTableName::MAIL_SEND_LOG)->getIndexColumnName();
        return getModelName(SystemTableName::MAIL_SEND_LOG)::query()
            ->where($index_user, $this->user1->id)
            ->where('parent_id', $value->id)
            ->where('parent_type', $this->targetTable()->table_name)
            ->count();
    }

    private function alertCount(CustomValue $value): int
    {
        return NotifyNavbar::withoutGlobalScopes()
            ->where('notify_id', $this->notify->id)
            ->where('parent_id', $value->id)
            ->where('target_user_id', $this->user1->id)
            ->count();
    }

    public function testCreateIsToldOnce(): void
    {
        $value = $this->makeRecord('created');

        $this->assertSame(1, $this->mailCount($value), 'one mail for the create');
        $this->assertSame(1, $this->alertCount($value), 'one alert for the create');
    }

    public function testAnUpdateOfTheModelIsTold(): void
    {
        $value = $this->makeRecord('created');
        $this->at(0, 10);
        $value->setValue('text', 'updated')->save();

        $this->assertSame(2, $this->mailCount($value), 'the update is told with a mail');
        $this->assertSame(2, $this->alertCount($value), 'the update is told with an alert, once');

        // the next update too
        $this->at(1);
        $value->setValue('text', 'updated again')->save();
        $this->assertSame(3, $this->mailCount($value));
        $this->assertSame(3, $this->alertCount($value));
    }

    public function testAnUpdateByTheApiIsTold(): void
    {
        $value = $this->makeRecord('created');
        $token = $this->getAdminAccessToken([ApiScope::VALUE_WRITE]);
        $this->at(0, 10);

        $this->withHeaders(['Authorization' => "Bearer $token"])
            ->putJson(admin_urls('api', 'data', $this->targetTable()->table_name, $value->id), ['value' => ['text' => 'updated by api']])
            ->assertStatus(200);

        $this->assertSame('updated by api', $this->reloadRecord($value)->getValue('text'));
        $this->assertSame(2, $this->mailCount($value), 'the update by the API is told with a mail');
        $this->assertSame(2, $this->alertCount($value), 'the update by the API is told with an alert, once');
    }

    public function testAnUpdateByTheFormIsTold(): void
    {
        $value = $this->makeRecord('created');
        $this->at(0, 10);

        $response = $this->put(admin_url('data/' . $this->targetTable()->table_name . '/' . $value->id), ['value' => ['text' => 'updated by form']]);
        $this->assertLessThan(500, $response->getStatusCode(), 'the save did not fail');

        $this->assertSame('updated by form', $this->reloadRecord($value)->getValue('text'));
        $this->assertSame(2, $this->mailCount($value), 'the update by the form is told with a mail');
        $this->assertSame(2, $this->alertCount($value), 'the update by the form is told with an alert, once');
    }

    /**
     * A site that sets EXMENT_NOTIFY_SAVED_SKIP_MINUTES keeps the check: the update right after
     * the mail of the create is not told again.
     */
    public function testTheMinutesSetBySiteStillSkip(): void
    {
        config(['exment.notify_update_skip_minutes' => 5]);
        $value = $this->makeRecord('created');
        $this->at(0, 10);
        $value->setValue('text', 'updated')->save();

        $this->assertSame(1, $this->mailCount($value));
        $this->assertSame(1, $this->alertCount($value));
    }

    /**
     * The config/exment.php copied to a site (at the install, and in the zips) has the old key with
     * 5 written in. Merged as ExmentServiceProvider does (mergeConfigFrom: the site wins, a key it
     * does not have comes from the package), it does not stop the "updated" notifications.
     */
    public function testAPublishedConfigWithTheOldFiveDoesNotSkip(): void
    {
        $this->mergeAsSite(['notify_saved_skip_minutes' => 5]);
        $this->assertSame(0, Notify::savedSkipMinutes(), 'the old key of the copy is not read');

        $value = $this->makeRecord('created');
        $this->at(0, 10);
        $value->setValue('text', 'updated')->save();
        $this->at(0, 20);
        $value->setValue('text', 'updated again')->save();

        $this->assertSame(3, $this->mailCount($value), 'every update is told');
        $this->assertSame(3, $this->alertCount($value));
    }

    /**
     * EXMENT_NOTIFY_SAVED_SKIP_MINUTES=5 in .env still turns the check on, with the copied config too.
     */
    public function testTheEnvValueStillSkips(): void
    {
        $name = 'EXMENT_NOTIFY_SAVED_SKIP_MINUTES';
        $before = [getenv($name), $_ENV[$name] ?? null, $_SERVER[$name] ?? null];
        putenv("$name=5");
        $_ENV[$name] = '5';
        $_SERVER[$name] = '5';
        try {
            $this->mergeAsSite(['notify_saved_skip_minutes' => 5]);
        } finally {
            if ($before[0] === false) {
                putenv($name);
            } else {
                putenv("$name=" . $before[0]);
            }
            foreach (['_ENV' => $before[1], '_SERVER' => $before[2]] as $global => $was) {
                if (is_null($was)) {
                    unset($GLOBALS[$global][$name]);
                } else {
                    $GLOBALS[$global][$name] = $was;
                }
            }
        }
        $this->assertSame(5, Notify::savedSkipMinutes(), 'the value of .env is read');

        $value = $this->makeRecord('created');
        $this->at(0, 10);
        $value->setValue('text', 'updated')->save();

        $this->assertSame(1, $this->mailCount($value), 'the update within the minutes is not told');
        $this->assertSame(1, $this->alertCount($value));
    }

    /**
     * Set the keys of this check as a site with its own config/exment.php gets them: the package file
     * (read now, with the .env of now) merged with the copy, the copy winning (mergeConfigFrom).
     *
     * @param array<string, mixed> $published the keys of the copy that differ from the package
     */
    private function mergeAsSite(array $published): void
    {
        /** @var array<string, mixed> $package */
        $package = require dirname(__DIR__, 2) . '/config/exment.php';
        $this->assertArrayHasKey('notify_update_skip_minutes', $package);
        // the copy was written before the new key
        $copy = $package;
        unset($copy['notify_update_skip_minutes']);
        $copy = array_merge($copy, $published);
        $merged = array_merge($package, $copy);
        // only the keys of this check: the rest of the config of the test stays as it is
        config([
            'exment.notify_saved_skip_minutes' => $merged['notify_saved_skip_minutes'] ?? null,
            'exment.notify_update_skip_minutes' => $merged['notify_update_skip_minutes'] ?? null,
        ]);
    }

    private function at(int $minutes, int $seconds = 0): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 17, 10, $minutes, $seconds));
    }
}
