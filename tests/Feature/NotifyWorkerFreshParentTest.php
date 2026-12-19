<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\NotifyAction;
use Exceedone\Exment\Enums\NotifyTrigger;
use Exceedone\Exment\Jobs\NotifyUserJob;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\Notify;
use Exceedone\Exment\Model\NotifyNavbar;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\ShadowlessQuery;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A queue worker runs many jobs in one process: each job reads the records as they are now.
 * The notification to the person in charge of the parent went to the person in charge before,
 * after it was changed, until the worker was restarted (the parent read by an earlier job was
 * kept in the process).
 *
 * Runs two jobs through a worker of the database queue, in this process; the person in charge is
 * changed between them by another process (a write to the database only). No transaction (the
 * table of the jobs): what it makes is removed at the end.
 */
class NotifyWorkerFreshParentTest extends FeatureTestBase
{
    /** @var bool */
    protected $madeJobsTable = false;

    /** @var Notify|null */
    protected $notify;

    /** @var CustomValue[] */
    protected $children = [];

    /** @var array<string, mixed>|null */
    protected $parentValue;

    /** @var CustomValue|null */
    protected $parent;

    /**
     * @var string|null the typed column of the person in charge on a table without the JSON copy of the
     *     single-valued columns (physical only): the write of another process goes there, not to the JSON
     */
    protected $userColumn;

    /** @var mixed the typed column of the person in charge as it was */
    protected $userTyped;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        if (!Schema::hasTable('jobs')) {
            Schema::create('jobs', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('queue')->index();
                $table->longText('payload');
                $table->unsignedTinyInteger('attempts');
                $table->unsignedInteger('reserved_at')->nullable();
                $table->unsignedInteger('available_at');
                $table->unsignedInteger('created_at');
            });
            $this->madeJobsTable = true;
        }
        config(['queue.connections.database.driver' => 'database', 'queue.connections.database.table' => 'jobs', 'queue.connections.database.queue' => 'default']);
    }

    protected function tearDown(): void
    {
        if (isset($this->notify)) {
            NotifyNavbar::withoutGlobalScopes()->where('notify_id', $this->notify->id)->delete();
            $this->notify->delete();
        }
        foreach ($this->children as $child) {
            $child->forceDelete();
        }
        if (isset($this->parent, $this->userColumn)) {
            \DB::table(getDBTableName($this->parent->custom_table))->where('id', $this->parent->id)->update([$this->userColumn => $this->userTyped]);
        } elseif (isset($this->parent, $this->parentValue)) {
            \DB::table(getDBTableName($this->parent->custom_table))->where('id', $this->parent->id)->update(['value' => json_encode($this->parentValue)]);
        }
        if ($this->madeJobsTable) {
            Schema::dropIfExists('jobs');
        } elseif (Schema::hasTable('jobs')) {
            \DB::table('jobs')->where('payload', 'like', '%NotifyUserJob%')->delete();
        }
        System::clearCache();
        parent::tearDown();
    }

    public function testEachJobReadsThePersonInChargeOfTheParentAsItIsNow(): void
    {
        $child = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE);
        $parent = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE);
        $parentUser = CustomColumn::getEloquent('user', $parent);

        $this->parent = $parent->getValueModel()->query()->firstOrFail();
        $this->parentValue = (array) $this->parent->getAttribute('value');
        if (ShadowlessQuery::appliesTo($parent) && $parentUser instanceof CustomColumn) {
            $this->userColumn = PhysicalNaming::stagingColumn($parentUser);
            $this->userTyped = \DB::table(getDBTableName($parent))->where('id', $this->parent->id)->value($this->userColumn);
        }
        // two records under the parent, made before the notification (nothing told on their save)
        foreach (['first', 'second'] as $text) {
            $value = $child->getValueModel();
            $value->parent_id = $this->parent->id;
            $value->parent_type = $parent->table_name;
            $value->setValue('text', 'worker parent ' . $text);
            $value->save();
            $this->children[] = $value;
        }

        $this->notify = new Notify();
        $this->notify->notify_view_name = 'worker parent ' . uniqid();
        $this->notify->target_id = $child->id;
        $this->notify->notify_trigger = NotifyTrigger::CREATE_UPDATE_DATA;
        $this->notify->mail_template_id = 6;
        $this->notify->active_flg = 1;
        $this->notify->trigger_settings = ['notify_saved_trigger' => ['created', 'updated']];
        $this->notify->action_settings = [[
            'notify_action' => NotifyAction::SHOW_PAGE,
            'notify_action_target' => ["{$parentUser->id}?view_pivot_column_id=" . Define::PARENT_ID_NAME . "&view_pivot_table_id={$child->id}"],
        ]];
        $this->notify->save();

        // the first job: user1 is in charge of the parent
        $this->setPersonInCharge(TestDefine::TESTDATA_USER_LOGINID_USER1);
        System::clearCache();
        $this->work($this->children[0]);
        $this->assertSame([intval(TestDefine::TESTDATA_USER_LOGINID_USER1)], $this->told($this->children[0]));

        // another process changes the person in charge to user2 (this process is not told)
        $this->setPersonInCharge(TestDefine::TESTDATA_USER_LOGINID_USER2);

        // the second job, by the same worker: user2
        $this->work($this->children[1]);
        $this->assertSame([intval(TestDefine::TESTDATA_USER_LOGINID_USER2)], $this->told($this->children[1]));
    }

    /**
     * A write to the database only, as another process does it.
     */
    protected function setPersonInCharge(string $userId): void
    {
        if (isset($this->userColumn)) {
            \DB::table(getDBTableName($this->parent->custom_table))->where('id', $this->parent->id)->update([$this->userColumn => intval($userId)]);
            return;
        }
        $value = (array) $this->parentValue;
        $value['user'] = $userId;
        \DB::table(getDBTableName($this->parent->custom_table))->where('id', $this->parent->id)->update(['value' => json_encode($value)]);
    }

    protected function work(CustomValue $value): void
    {
        NotifyUserJob::dispatch(intval($this->notify->id), strval($value->custom_table->table_name), intval($value->id), [], intval(\Exment::getUserId()))
            ->onConnection('database');
        $this->assertSame(0, \Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--queue' => 'default']));
    }

    /**
     * @return array<int, int>
     */
    protected function told(CustomValue $value): array
    {
        return NotifyNavbar::withoutGlobalScopes()
            ->where('notify_id', $this->notify->id)
            ->where('parent_id', $value->id)
            ->pluck('target_user_id')->map(fn ($id) => intval($id))->sort()->values()->all();
    }
}
