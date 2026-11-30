<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\SyncConnection;
use Exceedone\Exment\Model\SyncLink;
use Exceedone\Exment\Model\SyncMapping;
use Exceedone\Exment\Model\SyncReview;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Sync\ChangesPage;
use Exceedone\Exment\Services\Sync\RemoteItem;
use Exceedone\Exment\Services\Sync\RemoteObject;
use Exceedone\Exment\Services\Sync\SyncConnector;
use Exceedone\Exment\Services\Sync\SyncConnectors;
use Exceedone\Exment\Services\Sync\SyncEngine;
use Exceedone\Exment\Services\Sync\SyncWriter;
use Exceedone\Exment\Services\Sync\SyncWriteResult;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * A connector of the test that asks a person first (SyncWriteResult::review): an item whose title
 * starts like a record already there may be that record. Once decided, it updates the record or
 * makes a new one. Nothing is sent anywhere.
 */
class FakeReviewConnector implements SyncConnector, SyncWriter
{
    /** @var array<int, RemoteItem> */
    public static array $items = [];

    /** @var array<int, string> what write() did: "review r1", "update r1 #5", "create r1" */
    public static array $did = [];

    public function key(): string
    {
        return 'fakereview';
    }

    public function label(): string
    {
        return 'Fake review';
    }

    public function settingFields(): array
    {
        return [];
    }

    public function secretFields(): array
    {
        return [];
    }

    public function test(SyncConnection $connection): ?string
    {
        return null;
    }

    public function objects(SyncConnection $connection): array
    {
        return [new RemoteObject('contacts', 'Contacts')];
    }

    public function fields(SyncConnection $connection, string $object): array
    {
        return [];
    }

    public function changes(SyncConnection $connection, string $object, ?string $cursor, int $limit): ChangesPage
    {
        return new ChangesPage(static::$items, null, true);
    }

    public function allIds(SyncConnection $connection, string $object): ?array
    {
        return null;
    }

    public function attachments(SyncConnection $connection, string $object, RemoteItem $item): array
    {
        return [];
    }

    public function capabilities(string $object): array
    {
        return ['import' => true];
    }

    public function callsPerMinute(): int
    {
        return 0;
    }

    public function write(SyncMapping $mapping, RemoteItem $item, bool $dry): SyncWriteResult
    {
        $title = strval($item->values['title'] ?? '');
        $table = $mapping->customTable();
        $decision = SyncReview::decision(intval($mapping->id), $item->id);
        if (!isset($decision)) {
            $candidates = [];
            foreach ($table->getValueModel()->query()->get() as $record) {
                /** @var CustomValue $record */
                $text = strval($record->getValue('text'));
                if ($text !== '' && strpos($title, $text) === 0) {
                    $candidates[] = ['id' => intval($record->id), 'label' => $text];
                }
            }
            if (count($candidates) > 0) {
                static::$did[] = 'review ' . $item->id;
                return SyncWriteResult::review($title, $candidates);
            }
        }
        if ($dry) {
            return new SyncWriteResult(SyncWriteResult::CREATED);
        }
        if (isset($decision) && $decision !== SyncReview::NEW) {
            /** @var CustomValue $record */
            $record = $table->getValueModel()->query()->findOrFail(intval($decision));
            $record->setValue('text', $title);
            $record->saved_notify(false);
            $record->save();
            static::$did[] = 'update ' . $item->id . ' #' . $record->id;
            return new SyncWriteResult(SyncWriteResult::UPDATED, intval($record->id));
        }
        $record = $table->getValueModel();
        $record->setValue('text', $title);
        $record->saved_notify(false);
        $record->save();
        static::$did[] = 'create ' . $item->id;
        return new SyncWriteResult(SyncWriteResult::CREATED, intval($record->id));
    }
}

/**
 * The reviews of the data sync (SyncReview): an item the connector cannot match for sure waits for
 * a person on the screen of the mapping; their decision (a candidate, or a new record) is written by
 * the next run; only the choices offered are taken, by system administrators only.
 */
class SyncReviewTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        config(['exment.features_locked' => '', 'queue.default' => 'sync']);
        Features::save([SyncEngine::FEATURE => ['enabled' => true, 'role_groups' => null]]);
        System::clearCache();
        Features::reset();
        SyncConnectors::register(new FakeReviewConnector());
        FakeReviewConnector::$items = [];
        FakeReviewConnector::$did = [];
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function tearDown(): void
    {
        SyncConnectors::forget('fakereview');
        System::clearCache();
        Features::reset();
        parent::tearDown();
    }

    protected function table(): CustomTable
    {
        /** @var CustomTable $table */
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT);
        return $table;
    }

    protected function mapping(): SyncMapping
    {
        $connection = new SyncConnection(['name' => 'review test', 'connector' => 'fakereview', 'settings' => [], 'enabled' => true]);
        $connection->save();
        /** @var SyncMapping $mapping */
        $mapping = SyncMapping::query()->create([
            'sync_connection_id' => $connection->id,
            'name' => 'contacts',
            'remote_object' => 'contacts',
            'custom_table_id' => $this->table()->id,
            'interval_minutes' => 30,
            'conflict_rule' => SyncMapping::CONFLICT_REMOTE,
            'delete_rule' => SyncMapping::DELETE_MARK,
            'field_map' => [],
            'options' => ['check_deletes' => false],
            'enabled' => true,
        ]);
        return $mapping;
    }

    /**
     * A whole run here: the job of a part waits for the commit, which a test inside a transaction
     * never makes, so the parts are stepped one after another.
     */
    protected function runAll(SyncMapping $mapping, bool $dry, string $trigger): \Exceedone\Exment\Model\SyncRun
    {
        $run = SyncEngine::start($mapping, $dry, $trigger);
        for ($i = 0; $i < 20 && $run->refresh()->status === \Exceedone\Exment\Model\SyncRun::STATUS_RUNNING; $i++) {
            SyncEngine::step($run);
        }
        return $run->refresh();
    }

    protected function record(string $text): CustomValue
    {
        $record = $this->table()->getValueModel();
        $record->setValue('text', $text);
        $record->saved_notify(false);
        $record->save();
        return $record;
    }

    public function testAnItemWaitsForAPersonThenTheNextRunWritesIt(): void
    {
        $acme = $this->record('ReviewAcme');
        $count = $this->table()->getValueModel()->query()->count();
        FakeReviewConnector::$items = [
            new RemoteItem('r1', ['title' => 'ReviewAcme Inc.']),
            new RemoteItem('r2', ['title' => 'ReviewAcme Japan']),
        ];
        $mapping = $this->mapping();

        // a dry run keeps no review
        $dry = $this->runAll($mapping, true, 'manual');
        $dry->refresh();
        $this->assertSame(2, $dry->count('review'), json_encode([$dry->status, $dry->counts, \Exceedone\Exment\Model\SyncRunError::query()->where('sync_run_id', $dry->id)->pluck('message')]));
        $this->assertSame(0, SyncReview::query()->where('sync_mapping_id', $mapping->id)->count());

        // the run: both wait, nothing written, no link
        $run = $this->runAll($mapping->refresh(), false, 'manual');
        $this->assertSame(2, $run->refresh()->count('review'));
        $this->assertSame(0, $run->count('errors'));
        $this->assertSame($count, $this->table()->getValueModel()->query()->count());
        $this->assertSame(0, SyncLink::query()->where('sync_mapping_id', $mapping->id)->count());
        $reviews = SyncReview::waiting(intval($mapping->id));
        $this->assertCount(2, $reviews);
        $this->assertSame('ReviewAcme Inc.', $reviews[0]->remote_label);
        $this->assertSame([['id' => intval($acme->id), 'label' => 'ReviewAcme']], $reviews[0]->candidates);

        // again: the same reviews, not twice
        $mapping->refresh();
        $mapping->cursor = null;
        $mapping->save();
        $this->runAll($mapping, false, 'manual');
        $this->assertSame(2, SyncReview::query()->where('sync_mapping_id', $mapping->id)->count());

        // the screen of the mapping shows them
        $page = (string) $this->get(admin_urls('sync', 'mappings', $mapping->id, 'edit'))->assertOk()->getContent();
        $this->assertStringContainsString('id="sync-reviews"', $page);
        $this->assertStringContainsString('ReviewAcme Inc.', $page);
        $this->assertStringContainsString('value="' . $acme->id . '"', $page);

        // only a choice offered is taken: r1 is the record, r2 a new one; a record not offered is not
        $r1 = $reviews[0];
        $r2 = $reviews[1];
        $other = $this->record('SomethingElse');
        $this->post(admin_urls('sync', 'mappings', $mapping->id, 'reviews'), ['decision' => [$r1->id => strval($other->id), $r2->id => 'later']])
            ->assertRedirect(admin_urls('sync', 'mappings', $mapping->id, 'edit'));
        $this->assertNull($r1->fresh()->decision);
        $this->assertNull($r2->fresh()->decision);
        $this->post(admin_urls('sync', 'mappings', $mapping->id, 'reviews'), ['decision' => [$r1->id => strval($acme->id), $r2->id => SyncReview::NEW]])
            ->assertRedirect(admin_urls('sync', 'mappings', $mapping->id, 'edit'));
        $this->assertSame(strval($acme->id), $r1->fresh()->decision);
        $this->assertSame(SyncReview::NEW, $r2->fresh()->decision);
        $this->assertSame(intval(TestDefine::TESTDATA_USER_LOGINID_ADMIN), $r1->fresh()->decided_user_id);
        // read again from the start by the next run
        $this->assertNull($mapping->fresh()->cursor);

        // the next run writes them as decided, and the reviews are done
        FakeReviewConnector::$did = [];
        $last = $this->runAll($mapping->refresh(), false, 'manual');
        $last->refresh();
        $this->assertSame(1, $last->count('updated'));
        $this->assertSame(1, $last->count('created'));
        $this->assertSame(0, $last->count('review'));
        $this->assertSame(['update r1 #' . $acme->id, 'create r2'], FakeReviewConnector::$did);
        $this->assertSame('ReviewAcme Inc.', strval($acme->fresh()->getValue('text')));
        $this->assertSame(intval($acme->id), intval(SyncLink::query()->where('sync_mapping_id', $mapping->id)->where('remote_id', 'r1')->value('custom_value_id')));
        $this->assertCount(0, SyncReview::waiting(intval($mapping->id)));
        $this->assertNotNull($r1->fresh()->resolved_at);
    }

    public function testOnlyTheSystemAdministratorsDecide(): void
    {
        $acme = $this->record('ReviewOnly');
        FakeReviewConnector::$items = [new RemoteItem('u1', ['title' => 'ReviewOnly Ltd.'])];
        $mapping = $this->mapping();
        $this->runAll($mapping, false, 'manual');
        /** @var SyncReview $review */
        $review = SyncReview::waiting(intval($mapping->id))->first();
        $this->assertNotNull($review);

        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1));
        // as ajax: a page of a refusal ends the process otherwise (the test would stop unseen)
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        $this->post(admin_urls('sync', 'mappings', $mapping->id, 'reviews'), ['decision' => [$review->id => strval($acme->id)]])
            ->assertStatus(403);
        $this->assertNull($review->fresh()->decision);

        // a review of another mapping is not decided through this one
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $another = $this->mapping();
        $this->post(admin_urls('sync', 'mappings', $another->id, 'reviews'), ['decision' => [$review->id => strval($acme->id)]]);
        $this->assertNull($review->fresh()->decision);
    }
}
