<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\SyncConnection;
use Exceedone\Exment\Model\SyncLink;
use Exceedone\Exment\Model\SyncMapping;
use Exceedone\Exment\Model\SyncRun;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Sync\ChangesPage;
use Exceedone\Exment\Services\Sync\RemoteField;
use Exceedone\Exment\Services\Sync\RemoteItem;
use Exceedone\Exment\Services\Sync\RemoteObject;
use Exceedone\Exment\Services\Sync\SyncConnector;
use Exceedone\Exment\Services\Sync\SyncConnectors;
use Exceedone\Exment\Services\Sync\SyncEngine;
use Exceedone\Exment\Services\Sync\SyncExport;
use Exceedone\Exment\Services\Sync\SyncExporter;
use Exceedone\Exment\Services\Sync\SyncExportResult;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * A connector of the test with an export: its "service" is the static list $remote (nothing is
 * sent anywhere). It reads the same list back (the import), to show nothing is made twice.
 */
class FakeExportConnector implements SyncConnector, SyncExporter
{
    /** @var array<string, array<string, mixed>> the service: id => values */
    public static array $remote = [];

    /** the beginning of the links the service gives (a test gives one that is not http) */
    public static string $base = 'https://fake.invalid/';

    /**
     * The items of the "service" now (read again each time: an export changes them).
     *
     * @phpstan-impure
     * @return array<string, array<string, mixed>>
     */
    public static function remote(): array
    {
        return static::$remote;
    }

    /** @var array<int, string> what export() did: "create x1", "update x1" */
    public static array $did = [];

    public static ?string $blocked = null;

    public function key(): string
    {
        return 'fakeexport';
    }

    public function label(): string
    {
        return 'Fake export';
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
        return [new RemoteObject('notes', 'Notes')];
    }

    public function fields(SyncConnection $connection, string $object): array
    {
        return [new RemoteField('title', 'Title', 'text')];
    }

    public function changes(SyncConnection $connection, string $object, ?string $cursor, int $limit): ChangesPage
    {
        $items = [];
        foreach (static::$remote as $id => $values) {
            $items[] = new RemoteItem(strval($id), $values);
        }
        return new ChangesPage($items, null, true);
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
        return ['import' => true, 'export' => true];
    }

    public function callsPerMinute(): int
    {
        return 0;
    }

    public function exportBlocked(SyncMapping $mapping): ?string
    {
        return static::$blocked;
    }

    public function exportValues(SyncMapping $mapping, CustomValue $record): array
    {
        return ['title' => strval($record->getValue('text'))];
    }

    public function export(SyncMapping $mapping, CustomValue $record, array $values, ?SyncLink $link, bool $dry): SyncExportResult
    {
        $summary = ['Title' => strval($values['title'])];
        if (isset($link)) {
            if (!$dry) {
                static::$remote[$link->remote_id] = $values;
                static::$did[] = 'update ' . $link->remote_id;
            }
            return new SyncExportResult(SyncExportResult::UPDATED, $link->remote_id, 'https://fake.invalid/' . $link->remote_id, [], $summary);
        }
        if ($dry) {
            return new SyncExportResult(SyncExportResult::CREATED, null, null, [], $summary);
        }
        $id = 'x' . (count(static::$remote) + 1);
        static::$remote[$id] = $values;
        static::$did[] = 'create ' . $id;
        return new SyncExportResult(SyncExportResult::CREATED, $id, static::$base . $id, [], $summary);
    }
}

/**
 * The export of the data sync (SyncExport): tried first (nothing sent), sent when a person
 * presses "Send", the id in the service kept; the second time updated or not sent, never made
 * again; the import of the same item makes no new record; blocked (for example read only), and
 * system administrators only.
 */
class SyncExportTest extends FeatureTestBase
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
        SyncConnectors::register(new FakeExportConnector());
        FakeExportConnector::$remote = [];
        FakeExportConnector::$did = [];
        FakeExportConnector::$blocked = null;
        FakeExportConnector::$base = 'https://fake.invalid/';
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function tearDown(): void
    {
        SyncConnectors::forget('fakeexport');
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
        $connection = new SyncConnection(['name' => 'export test', 'connector' => 'fakeexport', 'settings' => [], 'enabled' => true]);
        $connection->save();
        /** @var SyncMapping $mapping */
        $mapping = SyncMapping::query()->create([
            'sync_connection_id' => $connection->id,
            'name' => 'notes',
            'remote_object' => 'notes',
            'custom_table_id' => $this->table()->id,
            'interval_minutes' => 30,
            'conflict_rule' => SyncMapping::CONFLICT_REMOTE,
            'delete_rule' => SyncMapping::DELETE_MARK,
            'field_map' => [['remote' => 'title', 'column' => 'text']],
            'options' => ['check_deletes' => false],
            'enabled' => true,
        ]);
        return $mapping;
    }

    protected function record(string $text): CustomValue
    {
        $record = $this->table()->getValueModel();
        $record->setValue('text', $text);
        $record->saved_notify(false);
        $record->save();
        return $record;
    }

    protected function url(SyncMapping $mapping, CustomValue $record): string
    {
        return admin_urls('sync', 'mappings', $mapping->id, 'export', $record->id);
    }

    public function testTriedThenSentOnceThenUpdatedNeverMadeAgain(): void
    {
        $mapping = $this->mapping();
        $record = $this->record('ExportNote one');
        $back = admin_urls('data', $this->table()->table_name, $record->id);

        // tried: nothing sent, what would be sent, the button
        $page = (string) $this->get($this->url($mapping, $record))->assertOk()->getContent();
        $this->assertStringContainsString('id="sync-export"', $page);
        $this->assertStringContainsString('ExportNote one', $page);
        $this->assertStringContainsString('data-sync-export-send', $page);
        $this->assertSame([], FakeExportConnector::remote());
        $this->assertSame(0, SyncLink::query()->where('sync_mapping_id', $mapping->id)->count());

        // sent: made once, the id in the service kept
        $this->post($this->url($mapping, $record))->assertRedirect($back);
        $this->assertSame(['create x1'], FakeExportConnector::$did);
        /** @var SyncLink $link */
        $link = SyncLink::query()->where('sync_mapping_id', $mapping->id)->firstOrFail();
        $this->assertSame('x1', $link->remote_id);
        $this->assertSame(intval($record->id), intval($link->custom_value_id));
        $this->assertSame('https://fake.invalid/x1', $link->remote_url);
        $this->assertSame('export', $link->direction);
        $this->assertNotNull($link->exported_at);
        $run = SyncRun::query()->where('sync_mapping_id', $mapping->id)->where('dry_run', false)->orderByDesc('id')->firstOrFail();
        $this->assertSame('export', $run->trigger);
        $this->assertSame(1, $run->count('created'));

        // again with the same values: not sent
        $this->post($this->url($mapping, $record))->assertRedirect($back);
        $this->assertSame(['create x1'], FakeExportConnector::$did);

        // changed: the one in the service updated, not made again
        $record->setValue('text', 'ExportNote one, changed');
        $record->saved_notify(false);
        $record->save();
        $page = (string) $this->get($this->url($mapping, $record))->assertOk()->getContent();
        $this->assertStringContainsString('https://fake.invalid/x1', $page);
        $this->post($this->url($mapping, $record))->assertRedirect($back);
        $this->assertSame(['create x1', 'update x1'], FakeExportConnector::$did);
        $this->assertCount(1, FakeExportConnector::remote());
        $this->assertSame(['x1' => 'ExportNote one, changed'], array_map(fn ($values) => $values['title'] ?? null, FakeExportConnector::remote()));
        $this->assertSame(1, SyncLink::query()->where('sync_mapping_id', $mapping->id)->count());

        // the import of the same item: no new record, the record linked
        $count = $this->table()->getValueModel()->query()->count();
        $import = SyncEngine::start($mapping->refresh(), false, 'manual');
        for ($i = 0; $i < 20 && $import->refresh()->status === SyncRun::STATUS_RUNNING; $i++) {
            SyncEngine::step($import);
        }
        $import->refresh();
        $this->assertSame(0, $import->count('created'));
        $this->assertSame(0, $import->count('errors'));
        $this->assertSame($count, $this->table()->getValueModel()->query()->count());
        $this->assertSame(1, SyncLink::query()->where('sync_mapping_id', $mapping->id)->count());
    }

    public function testTheFieldsBeforeAndAfterOnThePageAndInTheLog(): void
    {
        $mapping = $this->mapping();
        $record = $this->record('ExportNote before');

        // the first time: every field is new
        $page = (string) $this->get($this->url($mapping, $record))->assertOk()->getContent();
        $this->assertStringContainsString('id="sync-export-changes"', $page);
        $this->assertStringContainsString('data-state="added"', $page);
        $this->post($this->url($mapping, $record));
        /** @var SyncLink $link */
        $link = SyncLink::query()->where('sync_mapping_id', $mapping->id)->firstOrFail();
        $this->assertSame(['title' => 'ExportNote before'], $link->export_values, 'what was sent is kept for the next time');

        // changed: the page shows the field before and after
        $record->setValue('text', 'ExportNote after');
        $record->saved_notify(false);
        $record->save();
        $page = (string) $this->get($this->url($mapping, $record))->assertOk()->getContent();
        $this->assertStringContainsString('data-state="changed"', $page);
        $this->assertStringContainsString('ExportNote before', $page);
        $this->assertStringContainsString('ExportNote after', $page);

        // sent: the log of the run names the field with its values
        $this->post($this->url($mapping, $record));
        $run = SyncRun::query()->where('sync_mapping_id', $mapping->id)->where('dry_run', false)->orderByDesc('id')->firstOrFail();
        $notes = \Exceedone\Exment\Model\SyncRunError::query()->where('sync_run_id', $run->id)->pluck('message')->implode("\n");
        $this->assertStringContainsString('title: ExportNote before -> ExportNote after', $notes);
        $this->assertSame(['title' => 'ExportNote after'], $link->refresh()->export_values);

        // the same again: nothing sent, no fields in the log
        $this->post($this->url($mapping, $record));
        $run = SyncRun::query()->where('sync_mapping_id', $mapping->id)->where('dry_run', false)->orderByDesc('id')->firstOrFail();
        $notes = \Exceedone\Exment\Model\SyncRunError::query()->where('sync_run_id', $run->id)->pluck('message')->implode("\n");
        $this->assertStringNotContainsString(' -> ', $notes);
    }

    public function testTheValuesSentAreForgottenAfterTheirDays(): void
    {
        config(['exment.sync_export_values_days' => 30]);
        $mapping = $this->mapping();
        $record = $this->record('ExportNote first');
        $this->post($this->url($mapping, $record));
        $record->setValue('text', 'ExportNote second');
        $record->saved_notify(false);
        $record->save();
        $this->post($this->url($mapping, $record));
        /** @var SyncLink $link */
        $link = SyncLink::query()->where('sync_mapping_id', $mapping->id)->firstOrFail();
        $run = SyncRun::query()->where('sync_mapping_id', $mapping->id)->where('dry_run', false)->orderByDesc('id')->firstOrFail();
        $note = fn () => \Exceedone\Exment\Model\SyncRunError::query()->where('sync_run_id', $run->id)->pluck('message')->implode("
");
        $this->assertStringContainsString('title: ExportNote first -> ExportNote second', $note());

        // within the days: kept
        $this->assertSame(['links' => 0, 'notes' => 0], SyncExport::forgetValues(Carbon::now()->addDays(29)));
        // past them: the values go, the names of the fields stay, the hash stays
        $forgot = SyncExport::forgetValues(Carbon::now()->addDays(31));
        $this->assertGreaterThanOrEqual(1, $forgot['links']);
        $this->assertGreaterThanOrEqual(1, $forgot['notes']);
        $this->assertNull($link->refresh()->export_values);
        $this->assertNotNull($link->export_hash);
        $this->assertStringNotContainsString(' -> ', $note());
        $this->assertStringNotContainsString('ExportNote', $note());
        $this->assertStringContainsString('title', $note());

        // the page: sent before, its values not kept
        $page = (string) $this->get($this->url($mapping, $record))->assertOk()->getContent();
        $this->assertStringContainsString('data-state="unknown"', $page);
    }

    public function testNoDaysKeepsNoValue(): void
    {
        config(['exment.sync_export_values_days' => 0]);
        $mapping = $this->mapping();
        $record = $this->record('ExportNote none');
        $this->post($this->url($mapping, $record));
        /** @var SyncLink $link */
        $link = SyncLink::query()->where('sync_mapping_id', $mapping->id)->firstOrFail();
        $this->assertNull($link->export_values);
        $this->assertNotNull($link->export_hash);
        $run = SyncRun::query()->where('sync_mapping_id', $mapping->id)->where('dry_run', false)->orderByDesc('id')->firstOrFail();
        $notes = \Exceedone\Exment\Model\SyncRunError::query()->where('sync_run_id', $run->id)->pluck('message')->implode("
");
        $this->assertStringContainsString('title', $notes);
        $this->assertStringNotContainsString('ExportNote', $notes);
    }

    public function testTheValuesOfSecretsAreMasked(): void
    {
        $mapping = $this->mapping();
        $mapping->field_map = [
            ['remote' => 'title', 'column' => 'text'],
            ['remote' => 'api_token', 'column' => 'text'],
            ['remote' => 'note', 'column' => 'login_password'],
        ];
        $shown = SyncExport::shown($mapping, ['title' => 'Plain', 'api_token' => 'tok-123', 'note' => 'pw-456', 'list' => ['a', 'b']]);
        $this->assertSame('Plain', $shown['title']);
        $this->assertSame(SyncExport::MASK, $shown['api_token'], 'the name in the service tells a secret');
        $this->assertSame(SyncExport::MASK, $shown['note'], 'the name of the column tells a secret');
        $this->assertSame('a, b', $shown['list']);
        $this->assertStringNotContainsString('tok-123', strval(json_encode($shown)));

        // compared: masked values are the same each time
        $link = new SyncLink(['export_values' => ['title' => 'Plain', 'api_token' => SyncExport::MASK]]);
        $rows = collect(SyncExport::changes($mapping, $shown, $link))->keyBy('field');
        $this->assertSame('same', $rows['title']['state']);
        $this->assertSame('same', $rows['api_token']['state']);
        $this->assertSame('added', $rows['note']['state']);
    }

    public function testTheButtonOnThePageOfTheRecord(): void
    {
        $mapping = $this->mapping();
        $record = $this->record('ExportNote button');
        $show = admin_urls('data', $this->table()->table_name, $record->id);

        // the administrator: "Send to ..." opens the page that tries it
        $page = (string) $this->get($show)->assertOk()->getContent();
        $this->assertStringContainsString('id="sync-export-button"', $page);
        $this->assertStringContainsString('data-sync-export="' . $mapping->id . '"', $page);
        $this->assertStringContainsString(e($this->url($mapping, $record)), $page);
        $this->assertSame([], FakeExportConnector::$did, 'the page of the record sends nothing');

        // a mapping that cannot send (blocked): no button
        FakeExportConnector::$blocked = 'read only';
        $this->assertStringNotContainsString('id="sync-export-button"', (string) $this->get($show)->getContent());
        FakeExportConnector::$blocked = null;
        // its schedule of imports off: the button still (the schedule is not the export)
        $mapping->enabled = false;
        $mapping->save();
        $this->assertStringContainsString('id="sync-export-button"', (string) $this->get($show)->getContent());
        $mapping->enabled = true;
        $mapping->save();

        // the data sync off: no button
        Features::save([SyncEngine::FEATURE => ['enabled' => false, 'role_groups' => null]]);
        System::clearCache();
        Features::reset();
        $this->assertStringNotContainsString('id="sync-export-button"', (string) $this->get($show)->getContent());
        Features::save([SyncEngine::FEATURE => ['enabled' => true, 'role_groups' => null]]);
        System::clearCache();
        Features::reset();

        // a user who may see the record but is not a system administrator: no button
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1));
        $res = $this->get($show);
        if ($res->getStatusCode() === 200) {
            $this->assertStringNotContainsString('id="sync-export-button"', (string) $res->getContent());
        }
    }

    public function testBlockedAndOnlyTheSystemAdministrators(): void
    {
        $mapping = $this->mapping();
        $record = $this->record('ExportNote two');

        // blocked (for example the connection allowed to read only): told, nothing sent, no button
        FakeExportConnector::$blocked = 'Connect again with read and write.';
        $page = (string) $this->get($this->url($mapping, $record))->assertOk()->getContent();
        $this->assertStringContainsString('Connect again with read and write.', $page);
        $this->assertStringNotContainsString('data-sync-export-send', $page);
        $this->post($this->url($mapping, $record));
        $this->assertSame([], FakeExportConnector::$did);
        FakeExportConnector::$blocked = null;

        // a record of another table: not found
        $this->get(admin_urls('sync', 'mappings', $mapping->id, 'export', 99999999))->assertStatus(404);

        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1));
        // as ajax: a page of a refusal ends the process otherwise (the test would stop unseen)
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        $this->get($this->url($mapping, $record))->assertStatus(403);
        $this->post($this->url($mapping, $record))->assertStatus(403);
        $this->assertSame([], FakeExportConnector::$did);
    }

    public function testALinkOfTheServiceThatIsNotHttpIsNotKept(): void
    {
        $mapping = $this->mapping();
        $record = $this->record('ExportNote script');
        FakeExportConnector::$base = 'javascript:alert(1)//';
        $this->post($this->url($mapping, $record));
        /** @var SyncLink $link */
        $link = SyncLink::query()->where('sync_mapping_id', $mapping->id)->firstOrFail();
        $this->assertSame('x1', $link->remote_id);
        $this->assertNull($link->remote_url);
        // nor shown as a link, even when a row has one from before
        SyncLink::query()->whereKey($link->id)->update(['remote_url' => 'javascript:alert(1)']);
        $page = (string) $this->get($this->url($mapping, $record))->assertOk()->getContent();
        $this->assertStringNotContainsString('javascript:alert', $page);
    }
}
