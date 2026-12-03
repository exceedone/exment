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

    /** What is shown and kept instead of the value of a secret column. */
    public const MASK = '***';

    /**
     * The values as they are shown and kept (the run, the link): the values of the columns that are
     * encrypted, or whose name tells a secret, masked; long values cut.
     *
     * @param array<string, mixed> $values field of the service => value
     * @return array<string, string>
     */
    public static function shown(SyncMapping $mapping, array $values): array
    {
        $columns = [];
        foreach ((array)$mapping->field_map as $pair) {
            $columns[strval($pair['remote'] ?? '')] = strval($pair['column'] ?? '');
        }
        $table = $mapping->customTable();
        $shown = [];
        foreach ($values as $field => $value) {
            $field = strval($field);
            $columnName = $columns[$field] ?? '';
            $column = isset($table) && $columnName !== '' ? \Exceedone\Exment\Model\CustomColumn::getEloquent($columnName, $table) : null;
            if (static::isSecret($field, $columnName, $column)) {
                $shown[$field] = static::MASK;
                continue;
            }
            $text = is_array($value) ? implode(', ', array_map(fn ($one) => is_scalar($one) ? strval($one) : strval(json_encode($one, JSON_UNESCAPED_UNICODE)), $value)) : (is_scalar($value) || is_null($value) ? strval($value) : strval(json_encode($value, JSON_UNESCAPED_UNICODE)));
            $shown[$field] = Str::limit($text, 200);
        }
        ksort($shown);
        return $shown;
    }

    /**
     * Whether a field is a secret: its column is encrypted, or its name (in the service or in
     * Exment) tells a password, a secret, a token or a key.
     *
     * @param mixed $column
     */
    public static function isSecret(string $field, string $columnName, $column): bool
    {
        if (isset($column) && \Exceedone\Exment\Services\Encryption\EncryptedColumns::isEncrypted($column)) {
            return true;
        }
        return preg_match('/pass(word)?|secret|token|api_?key|private_?key|credential/i', $field . ' ' . $columnName) === 1;
    }

    /**
     * The fields compared with what was sent last (the link keeps it, masked).
     *
     * @param array<string, string> $shown shown()
     * @return array<int, array{field: string, column: string, before: ?string, after: string, state: string}>
     */
    public static function changes(SyncMapping $mapping, array $shown, ?SyncLink $link): array
    {
        $columns = [];
        foreach ((array)$mapping->field_map as $pair) {
            $columns[strval($pair['remote'] ?? '')] = strval($pair['column'] ?? '');
        }
        $before = isset($link) && is_array($link->export_values) ? $link->export_values : null;
        // sent before, its values not kept (past their days, or 0 days): not known, not "new"
        $sent = isset($link) && isset($link->exported_at);
        $rows = [];
        foreach ($shown as $field => $after) {
            $old = is_null($before) ? null : (array_key_exists($field, $before) ? strval($before[$field]) : null);
            $state = is_null($before) ? ($sent ? 'unknown' : 'added') : (is_null($old) ? 'added' : ($old === $after ? 'same' : 'changed'));
            $rows[] = ['field' => strval($field), 'column' => $columns[$field] ?? '', 'before' => $old, 'after' => $after, 'state' => $state];
        }
        return $rows;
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
                $shown = static::shown($mapping, $values);
                $changes = static::changes($mapping, $shown, $link);
                if (isset($link) && $link->export_hash === $hash) {
                    $result = new SyncExportResult(SyncExportResult::UNCHANGED, $link->remote_id, $link->remote_url, [strval(exmtrans('sync.export.same'))]);
                } else {
                    $result = $exporter->export($mapping, $record, $values, $link, $dry);
                    // a record sent once is never made again in the service
                    if (isset($link) && $result->kind === SyncExportResult::CREATED) {
                        throw new SyncException(strval(exmtrans('sync.export.twice')));
                    }
                    if (!$dry && in_array($result->kind, [SyncExportResult::CREATED, SyncExportResult::UPDATED], true)) {
                        static::keep($mapping, $record, $link, $result, $hash, $shown);
                    }
                }
                $result->changes = $changes;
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
            // the fields in the log of the run: added and changed ones with their values (masked)
            $changed = array_values(array_filter($result->changes, fn ($row) => $row['state'] !== 'same'));
            if (count($changed) > 0 && $result->kind !== SyncExportResult::UNCHANGED) {
                // the names of the fields on the first line; their values on the next one, kept for
                // the days of the setting (forgetValues() cuts the note at its first line)
                $message = strval(exmtrans('sync.export.log_fields', ['kind' => exmtrans('sync.export.kind.' . $result->kind), 'fields' => implode(' / ', array_column($changed, 'field'))]));
                if (static::valuesDays() > 0) {
                    $message .= static::VALUES_LINE . implode(' / ', array_map(function ($row) {
                        return $row['field'] . ': ' . ($row['before'] ?? '-') . ' -> ' . $row['after'];
                    }, $changed));
                }
                static::note($run, $result->remoteId, $message);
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
    /**
     * @param array<string, string> $shown what was sent, as shown (masked): compared the next time
     */
    protected static function keep(SyncMapping $mapping, CustomValue $record, ?SyncLink $link, SyncExportResult $result, string $hash, array $shown = []): void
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
        // the values as shown, kept for the days of the setting (0: none, the hash tells what changed)
        $link->export_values = static::valuesDays() > 0 ? $shown : null;
        $link->exported_at = Carbon::now();
        $link->local_updated_at = Carbon::now();
        $link->save();
    }

    /** What starts the values in a note of the fields (the line after the names). */
    // only these notes are cut (another note may have a line break of its own)
    public const VALUES_LINE = "\n↳ ";

    /**
     * The days the values sent are kept (config exment.sync_export_values_days; 0: none).
     */
    public static function valuesDays(): int
    {
        return max(0, intval(config('exment.sync_export_values_days', 30)));
    }

    /**
     * Remove the values sent older than the days of the setting: from the links (the hash stays)
     * and from the notes of the runs (their first line, the names of the fields, stays). With 0
     * days, all of them. Run with the data sync (every few minutes while it is used).
     *
     * @return array{links: int, notes: int}
     */
    public static function forgetValues(?Carbon $now = null): array
    {
        $before = ($now ?? Carbon::now())->copy()->subDays(static::valuesDays());
        $links = SyncLink::query()->whereNotNull('export_values')
            ->where(function ($query) use ($before) {
                $query->whereNull('exported_at')->orWhere('exported_at', '<', $before);
            })->update(['export_values' => null]);
        $notes = 0;
        SyncRunError::query()->where('created_at', '<', $before)->where('message', 'like', '%' . static::VALUES_LINE . '%')
            ->orderBy('id')->chunkById(500, function ($rows) use (&$notes) {
                foreach ($rows as $row) {
                    /** @var SyncRunError $row */
                    $row->message = strstr(strval($row->message), static::VALUES_LINE, true) ?: strval($row->message);
                    $row->save();
                    $notes++;
                }
            });
        return ['links' => intval($links), 'notes' => $notes];
    }

    protected static function note(SyncRun $run, ?string $remoteId, string $message): void
    {
        SyncRunError::query()->create(['sync_run_id' => $run->id, 'remote_id' => $remoteId, 'message' => Str::limit($message, 2000)]);
    }
}
