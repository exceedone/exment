<?php

namespace Exceedone\Exment\Services\Storage;

use Illuminate\Support\Facades\DB;

/**
 * A queued step of the conversion (StorageConversionJob) that failed, kept in the storage history of the
 * table (custom_table_storage_transitions, a row that does not change the state: operation job_failed),
 * so the conversion page says it failed and why, and offers to run the step again. Pressing "again"
 * writes a job_retried row: the failure is shown only while it is the last row of the table.
 *
 * The reason is a code, never a message of the database (it may carry values).
 */
final class StorageJobFailure
{
    public const OPERATION_FAILED = 'job_failed';
    public const OPERATION_RETRIED = 'job_retried';

    /** the conversion was not available to the worker (a switch off) */
    public const REASON_UNAVAILABLE = 'unavailable';
    /** the page saw the server switch on, the worker off: the worker was started before .env changed */
    public const REASON_WORKER_RESTART = 'worker_restart';
    /** a precondition of the step refused it */
    public const REASON_REFUSED = 'refused';
    /** any other error (the class is kept) */
    public const REASON_ERROR = 'error';

    /** The steps that can be run again from the page. */
    public const STEPS = ['provision', 'backfill', 'verify', 'cleanup', 'index', 'shadow_cleanup', 'rehydrate'];

    public static function record(int $tableId, string $step, string $reason, ?string $errorClass = null): void
    {
        try {
            $storage = TableStorage::fresh($tableId);
            StorageAudit::record($tableId, $storage->state(), $storage->state(), $storage->generation(), $storage->generation(), [
                'operation' => self::OPERATION_FAILED,
                'step' => $step,
                'reason' => $reason,
                'error' => $errorClass,
            ]);
        } catch (\Throwable $ignored) {
            // recording the failure must not hide the failure itself
        }
    }

    public static function retried(int $tableId, string $step, ?int $actorUserId = null): void
    {
        $storage = TableStorage::fresh($tableId);
        StorageAudit::record($tableId, $storage->state(), $storage->state(), $storage->generation(), $storage->generation(), [
            'operation' => self::OPERATION_RETRIED,
            'step' => $step,
        ], $actorUserId);
    }

    /**
     * The failure to show: the last row of the storage history of the table, when it is a failure.
     *
     * @return array{step: string, reason: string, error: string|null, at: string|null}|null
     */
    public static function latest(int $tableId): ?array
    {
        if (!DB::connection()->getSchemaBuilder()->hasTable('custom_table_storage_transitions')) {
            return null;
        }
        $row = DB::table('custom_table_storage_transitions')->where('custom_table_id', $tableId)->orderByDesc('id')->first();
        if ($row === null) {
            return null;
        }
        $failure = self::failureOf(strval($row->attestation ?? ''));
        if ($failure === null) {
            return null;
        }
        return $failure + ['at' => isset($row->created_at) ? strval($row->created_at) : null];
    }

    /**
     * The tables whose last row of the storage history is a failure, for the list of the tables (one query;
     * the same rule as latest()).
     *
     * @return array<int, array{step: string, reason: string, error: string|null}>
     */
    public static function latestOfTables(): array
    {
        if (!DB::connection()->getSchemaBuilder()->hasTable('custom_table_storage_transitions')) {
            return [];
        }
        $last = DB::table('custom_table_storage_transitions')->selectRaw('max(id)')->groupBy('custom_table_id');
        $failures = [];
        foreach (DB::table('custom_table_storage_transitions')->whereIn('id', $last)->get(['custom_table_id', 'attestation']) as $row) {
            $failure = self::failureOf(strval($row->attestation ?? ''));
            if ($failure !== null) {
                $failures[intval($row->custom_table_id)] = $failure;
            }
        }
        return $failures;
    }

    /**
     * @return array{step: string, reason: string, error: string|null}|null the failure a row of the history tells, if it is one
     */
    private static function failureOf(string $attestation): ?array
    {
        $details = json_decode($attestation, true);
        if (!is_array($details) || ($details['operation'] ?? null) !== self::OPERATION_FAILED || !in_array($details['step'] ?? null, self::STEPS, true)) {
            return null;
        }
        return [
            'step' => strval($details['step']),
            'reason' => strval($details['reason'] ?? self::REASON_ERROR),
            'error' => isset($details['error']) ? strval($details['error']) : null,
        ];
    }
}
