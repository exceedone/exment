<?php

namespace Exceedone\Exment\Services\Sync;

use Carbon\Carbon;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\SyncLink;
use Exceedone\Exment\Model\SyncMapping;
use Exceedone\Exment\Model\SyncRun;
use Exceedone\Exment\Model\SyncRunError;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * The export of the data sync: one record of Exment sent to the service by its connector
 * (SyncExporter), tried first (nothing sent) and sent when a person presses "Send". The link keeps
 * the id in the service: a record is never made twice there; the same values are not sent again.
 * Each send is a run (trigger "export") with its notes, as the imports are.
 */
class SyncExport
{
    public const TRIGGER = 'export';

    /** The link of a record of a mapping (sent or read before), or null. */
    public static function link(SyncMapping $mapping, CustomValue $record): ?SyncLink
    {
        /** @var SyncLink|null $link */
        $link = SyncLink::query()->where('sync_mapping_id', $mapping->id)->where('custom_value_id', $record->id)->orderBy('id')->first();
        return $link;
    }

    /**
     * The exporter of a mapping, or why there is none (for the person).
     *
     * @return array{0: SyncExporter|null, 1: string|null}
     */
    public static function exporter(SyncMapping $mapping): array
    {
        $connection = $mapping->connection;
        $connector = isset($connection) ? $connection->connectorInstance() : null;
        if (!$connector instanceof SyncExporter || !boolval(array_get($connector->capabilities($mapping->remote_object), 'export', false))) {
            return [null, strval(exmtrans('sync.export.not_possible'))];
        }
        $table = $mapping->customTable();
        if (!isset($table)) {
            return [null, strval(exmtrans('sync.message.not_ready'))];
        }
        $blocked = $connector->exportBlocked($mapping);
        return isset($blocked) ? [null, $blocked] : [$connector, null];
    }

    /**
     * The mappings a record can be sent with: of its table, whose connector can send it;
     * none for a person who is not a system administrator, or while the data sync is off.
     *
     * @return \Illuminate\Support\Collection<int, SyncMapping>
     */
    public static function mappingsFor(CustomValue $record): \Illuminate\Support\Collection
    {
        try {
            $user = \Exment::user();
            if (!isset($user) || !$user->isAdministrator() || !SyncEngine::enabled()) {
                return collect();
            }
            $table = $record->custom_table;
            if (!isset($table)) {
                return collect();
            }
            // any mapping of the table ("enabled" is its schedule of imports, not the export)
            return SyncMapping::query()->where('custom_table_id', $table->id)->orderBy('id')->get()
                ->filter(fn (SyncMapping $mapping) => isset(static::exporter($mapping)[0]))->values();
        } catch (\Throwable $e) {
            // the page of the record never fails for the button
            return collect();
        }
    }

    /**
     * The hash of the values sent.
     *
     * @param array<string, mixed> $values
     */
    public static function hash(array $values): string
    {
        ksort($values);
        return hash('sha256', strval(json_encode($values, JSON_UNESCAPED_UNICODE)));
    }

    /**
     * Try (nothing is sent) or send a record. The result of the connector, kept as a run.
     */
    public static function run(SyncMapping $mapping, CustomValue $record, bool $dry, ?int $userId = null): SyncExportResult
    {
        if (intval(optional($record->custom_table)->id) !== intval($mapping->custom_table_id)) {
            throw new SyncException(strval(exmtrans('sync.export.not_possible')));
        }
        [$exporter, $why] = static::exporter($mapping);
        if (!isset($exporter)) {
            throw new SyncException(strval($why));
        }

        $lock = Cache::lock('exment_sync_export_' . $mapping->id . '_' . $record->id, 120);
        if (!$lock->get()) {
            throw new SyncException(strval(exmtrans('sync.message.already_running')));
        }
        try {
            $run = new SyncRun();
            $run->sync_mapping_id = $mapping->id;
            $run->dry_run = $dry;
            $run->trigger = static::TRIGGER;
            $run->status = SyncRun::STATUS_RUNNING;
            $run->counts = array_fill_keys(SyncRun::COUNTS, 0);
            $run->started_at = Carbon::now();
            $run->created_user_id = $userId;
            $run->save();

            $link = static::link($mapping, $record);
            try {
                $values = $exporter->exportValues($mapping, $record);
                $hash = static::hash($values);
                if (isset($link) && $link->export_hash === $hash) {
                    $result = new SyncExportResult(SyncExportResult::UNCHANGED, $link->remote_id, $link->remote_url, [strval(exmtrans('sync.export.same'))]);
                } else {
                    $result = $exporter->export($mapping, $record, $values, $link, $dry);
                    // a record sent once is never made again in the service
                    if (isset($link) && $result->kind === SyncExportResult::CREATED) {
                        throw new SyncException(strval(exmtrans('sync.export.twice')));
                    }
                    if (!$dry && in_array($result->kind, [SyncExportResult::CREATED, SyncExportResult::UPDATED], true)) {
                        static::keep($mapping, $record, $link, $result, $hash);
                    }
                }
            } catch (\Throwable $e) {
                $message = $e instanceof SyncException ? $e->getMessage() : get_class($e);
                static::note($run, isset($link) ? $link->remote_id : null, $message);
                $run->add('errors');
                $run->status = SyncRun::STATUS_FAILED;
                $run->message = Str::limit($message, 2000);
                $run->finished_at = Carbon::now();
                $run->save();
                throw $e instanceof SyncException ? $e : new SyncException($message);
            }
            $run->add($result->kind === SyncExportResult::REVIEW ? 'review' : $result->kind);
            foreach ($result->notes as $note) {
                static::note($run, $result->remoteId, strval($note));
            }
            $run->status = SyncRun::STATUS_SUCCEEDED;
            $run->finished_at = Carbon::now();
            $run->save();
            return $result;
        } finally {
            $lock->release();
        }
    }

    /** The link after a send: the id in the service, what was sent. */
    protected static function keep(SyncMapping $mapping, CustomValue $record, ?SyncLink $link, SyncExportResult $result, string $hash): void
    {
        $remoteId = $result->remoteId ?? (isset($link) ? $link->remote_id : null);
        if (!isset($remoteId) || $remoteId === '') {
            throw new SyncException(strval(exmtrans('sync.export.no_id')));
        }
        if (!isset($link)) {
            /** @var SyncLink|null $same */
            $same = SyncLink::query()->where('sync_mapping_id', $mapping->id)->where('remote_id', $remoteId)->first();
            $link = $same ?? new SyncLink(['sync_mapping_id' => $mapping->id, 'remote_id' => $remoteId, 'direction' => 'export']);
        }
        $link->custom_value_id = $record->id;
        // http(s) only: a link of the service is shown as a link (SyncUrls)
        $link->remote_url = SyncUrls::safe($result->url) ?? SyncUrls::safe($link->remote_url);
        $link->export_hash = $hash;
        $link->exported_at = Carbon::now();
        $link->local_updated_at = Carbon::now();
        $link->save();
    }

    protected static function note(SyncRun $run, ?string $remoteId, string $message): void
    {
        SyncRunError::query()->create(['sync_run_id' => $run->id, 'remote_id' => $remoteId, 'message' => Str::limit($message, 2000)]);
    }
}
