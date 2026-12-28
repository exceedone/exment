<?php

namespace Exceedone\Exment\Controllers;

use ExmentAdminCore\Admin\Layout\Content;
use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Exceptions\StorageConversionException;
use Exceedone\Exment\Jobs\StorageConversionJob;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\Storage\ConversionAvailability;
use Exceedone\Exment\Services\Storage\ConversionSwitch;
use Exceedone\Exment\Services\Storage\CutoverConfirmation;
use Exceedone\Exment\Services\Storage\DrainAttestation;
use Exceedone\Exment\Services\Storage\PhysicalColumnLifecycle;
use Exceedone\Exment\Services\Storage\PhysicalSchemaManager;
use Exceedone\Exment\Services\Storage\PhysicalTableInitializer;
use Exceedone\Exment\Services\Storage\StagingCleanup;
use Exceedone\Exment\Services\Storage\StorageJobFailure;
use Exceedone\Exment\Services\Storage\StorageJobProgress;
use Exceedone\Exment\Services\Storage\StorageConversionStatus;
use Exceedone\Exment\Services\Storage\StorageTransitions;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Services\Storage\UnfitCells;
use Exceedone\Exment\Services\Features;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;

/**
 * Hybrid storage management screen (Stage B block 5). System Administrator only.
 *
 * GET pages are read-only (StorageConversionStatus: preflight, state, progress, L5 findings,
 * errors). Off by default: while execution is unavailable and the site has nothing of the conversion,
 * every page and action answers 404 (assertReachable); otherwise they work whether or not execution is available. Every POST is an authenticated,
 * CSRF-protected (adminweb middleware) explicit action that calls the existing storage services,
 * which re-check their own preconditions under their own locks; queued work is dispatched as
 * StorageConversionJob. While ConversionAvailability is unavailable (production binding
 * UnavailableConversion) every action is refused before any service call and the page says so.
 * Confirmations and raw-writer attestations are what the administrator submits - never
 * pre-filled as confirmed, never inferred from elapsed time.
 */
class StorageConversionController extends AdminControllerBase
{
    public function __construct()
    {
        $this->setPageInfo(exmtrans('storage_conversion.header'), exmtrans('storage_conversion.header'), exmtrans('storage_conversion.description'), 'fa-database');
    }

    /** System-admin gate, first in every action (see SafetyCheckController::authorizeSystemAdmin). */
    protected function authorizeSystemAdmin(): void
    {
        $user = \Exment::user();
        if (!$user || !$user->hasPermission(Permission::SYSTEM)) {
            abort(403);
        }
        $this->assertReachable();
    }

    /**
     * Off by default, also by the address: while the conversion is not available and the site has nothing of it
     * (ConversionSwitch::pageReachable), the page and its actions answer 404 as a feature that is off
     * (Features::deny). A site with a converted table or a history keeps the page for the steps back to JSON.
     */
    protected function assertReachable(): void
    {
        if (ConversionSwitch::pageReachable(app(ConversionAvailability::class))) {
            return;
        }
        $request = request();
        $message = strval(exmtrans('feature.message_not_used'));
        $note = ConversionSwitch::unavailableReason();
        if ($request->expectsJson() || $request->ajax()) {
            throw new HttpResponseException(response()->json(['result' => false, 'message' => $message, 'toastr' => $message], 404, [Features::DENIED_HEADER => ConversionSwitch::FEATURE]));
        }
        $data = [
            'message' => $message,
            'note' => strval($note),
            // Feature management lists the feature only while the server allows it
            'feature_url' => ConversionSwitch::serverEnabled() ? admin_url('feature') : null,
            'home_url' => admin_url(''),
        ];
        try {
            $content = new Content();
            $content->header(exmtrans('storage_conversion.header'))->row(view('exment::feature.denied', $data)->render());
            $body = $content->render();
        } catch (\Throwable $ex) {
            $body = view('exment::feature.denied', $data)->render();
        }
        throw new HttpResponseException(response($body, 404, [Features::DENIED_HEADER => ConversionSwitch::FEATURE]));
    }

    public function index(Request $request, Content $content)
    {
        $this->authorizeSystemAdmin();
        $status = app(StorageConversionStatus::class);
        return $this->AdminContent($content)->body(view('exment::storage-conversion.index', [
            'execution' => $status->execution(),
            'tables' => $status->tables(),
        ]));
    }

    public function show(Request $request, Content $content, $id)
    {
        $this->authorizeSystemAdmin();
        $table = $this->table($id);
        if (\Exceedone\Exment\Services\Storage\ConversionEligibility::isSystemTable($table)) {
            return $this->refuseSystemTable($table, 'info');
        }
        $status = app(StorageConversionStatus::class);
        return $this->AdminContent($content)->body(view('exment::storage-conversion.show', [
            'execution' => $status->execution(),
            'table' => $table,
            'status' => $status->table($table),
            'attestationCodes' => DrainAttestation::REQUIRED,
            'actionBase' => admin_url('storage_conversion/' . $table->id),
        ]));
    }

    /**
     * Every row whose values do not fit the typed columns, as CSV: row id, column, reason, deleted, and the value of a reference
     * that is no id. Read-only, like the page; no other value (UnfitCells).
     *
     * @param mixed $id
     * @return \Symfony\Component\HttpFoundation\StreamedResponse
     */
    public function unfitCsv(Request $request, $id)
    {
        $this->authorizeSystemAdmin();
        $table = $this->table($id);
        $filename = 'unfit_rows_' . $table->table_name . '_' . date('YmdHis') . '.csv';
        return response()->streamDownload(function () use ($table) {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fputcsv($out, ['id', 'column', 'reason', 'deleted', 'value'], ',', '"', '');
            UnfitCells::each($table, function (int $rowId, string $column, string $reason, bool $deleted, ?string $value) use ($out) {
                fputcsv($out, [$rowId, $column, $reason, $deleted ? '1' : '0', self::csvText($value ?? '')], ',', '"', '');
            });
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** A text a spreadsheet does not take for a formula. */
    private static function csvText(string $text): string
    {
        return preg_match('/^[=+\-@\t\r]/', $text) === 1 ? "'" . $text : $text;
    }

    // ------------------------------------------------------------------ actions

    /**
     * @param mixed $id
     * @return \Illuminate\Http\RedirectResponse
     */
    public function provision(Request $request, $id)
    {
        return $this->act($id, function (CustomTable $table) {
            // the preparation is meant to run in a queue worker; the page disables the button on the sync queue
            $this->assertQueueWorker();
            // a step of the table already waits or runs: not twice (the page disables the button too)
            if (StorageJobProgress::status((int)$table->id) !== null && StorageJobFailure::latest((int)$table->id) === null) {
                throw new StorageConversionException(strval(exmtrans('storage_conversion.job_already_queued')), []);
            }
            $this->dispatchFor($table, StorageConversionJob::OP_PROVISION);
            return 'message_queued';
        });
    }

    /**
     * @param mixed $id
     * @return \Illuminate\Http\RedirectResponse
     */
    public function dualwrite(Request $request, $id)
    {
        return $this->act($id, function (CustomTable $table) {
            app(StorageTransitions::class)->startDualWrite($table, (int)\Exment::getUserId());
            return 'message_done';
        });
    }

    /**
     * dualwrite -> backfilling with the submitted drain attestation, or resume a running backfill.
     *
     * @param mixed $id
     * @return \Illuminate\Http\RedirectResponse
     */
    public function backfill(Request $request, $id)
    {
        return $this->act($id, function (CustomTable $table) use ($request) {
            $this->assertQueueWorker();
            if (TableStorage::fresh($table)->state() === StorageState::DUALWRITE) {
                app(StorageTransitions::class)->startBackfill($table, $this->attestation($request), (int)\Exment::getUserId());
            }
            $this->dispatchFor($table, StorageConversionJob::OP_BACKFILL);
            return 'message_queued';
        });
    }

    /**
     * backfilling -> verifying (backfill complete), or (re)run verification in verifying / physical_read.
     *
     * @param mixed $id
     * @return \Illuminate\Http\RedirectResponse
     */
    public function verify(Request $request, $id)
    {
        return $this->act($id, function (CustomTable $table) {
            $this->assertQueueWorker();
            if (TableStorage::fresh($table)->state() === StorageState::BACKFILLING) {
                app(StorageTransitions::class)->startVerification($table, (int)\Exment::getUserId());
            }
            $this->dispatchFor($table, StorageConversionJob::OP_VERIFY);
            return 'message_queued';
        });
    }

    /**
     * @param mixed $id
     * @return \Illuminate\Http\RedirectResponse
     */
    public function awaitConfirmation(Request $request, $id)
    {
        return $this->act($id, function (CustomTable $table) {
            app(StorageTransitions::class)->awaitConfirmation($table, (int)\Exment::getUserId());
            return 'message_done';
        });
    }

    /**
     * L5 confirmation + raw-writer exclusion attestation -> cutover.
     *
     * @param mixed $id
     * @return \Illuminate\Http\RedirectResponse
     */
    public function cutover(Request $request, $id)
    {
        return $this->act($id, function (CustomTable $table) use ($request) {
            if (!$request->boolean('confirm_l5')) {
                throw new StorageConversionException('cutover refused: the L5 report was not confirmed', []);
            }
            $confirmation = new CutoverConfirmation(
                (int)\Exment::getUserId(),
                (int)$request->get('run_id'),
                (int)$request->get('generation'),
                (string)$request->get('report_version'),
                new \DateTimeImmutable()
            );
            app(StorageTransitions::class)->cutover($table, $confirmation, $this->attestation($request), (int)\Exment::getUserId());
            $this->queueOwnIndexes($table);
            return 'message_done';
        });
    }

    /**
     * @param mixed $id
     * @return \Illuminate\Http\RedirectResponse
     */
    public function cancel(Request $request, $id)
    {
        return $this->act($id, function (CustomTable $table) {
            app(StorageTransitions::class)->cancel($table, (int)\Exment::getUserId());
            // not back to JSON yet: the message says the two steps that are (staging cleanup, then deprovision)
            return 'message_cancelled';
        }, true);
    }

    /**
     * @param mixed $id
     * @return \Illuminate\Http\RedirectResponse
     */
    public function rollback(Request $request, $id)
    {
        return $this->act($id, function (CustomTable $table) use ($request) {
            app(StorageTransitions::class)->rollback($table, $this->attestation($request), $request->boolean('accept_json_as_source'), (int)\Exment::getUserId());
            return 'message_done';
        }, true);
    }

    /** So many records a site without a queue worker writes back inside the request (10,000: about 10 seconds). */
    private const REHYDRATE_IN_THE_REQUEST = 10000;

    /**
     * A table that keeps no JSON copy (cleaned): the copy is written back (what exment:storage-clean --rehydrate does), the
     * first step of the way back to JSON. Started again in rehydrating (a run that was stopped goes on).
     *
     * @param mixed $id
     * @return \Illuminate\Http\RedirectResponse
     */
    public function rehydrate(Request $request, $id)
    {
        return $this->act($id, function (CustomTable $table) use ($request) {
            // two presses at one moment: the second one finds the lock, not a half made step
            $lock = \Illuminate\Support\Facades\Cache::lock("exment_storage_rehydrate_{$table->id}", 600);
            if (!$lock->get()) {
                throw new StorageConversionException(strval(exmtrans('storage_conversion.job_already_queued')), []);
            }
            try {
                if (StorageJobProgress::status((int)$table->id) !== null && StorageJobFailure::latest((int)$table->id) === null) {
                    throw new StorageConversionException(strval(exmtrans('storage_conversion.job_already_queued')), []);
                }
                $this->refuseTooLargeForTheRequest($table, StorageConversionJob::OP_REHYDRATE);
                if (TableStorage::fresh($table)->state() !== StorageState::REHYDRATING) {
                    $this->attestation($request);
                    app(StorageTransitions::class)->startRehydrate($table, (int)\Exment::getUserId());
                }
                $this->dispatchFor($table, StorageConversionJob::OP_REHYDRATE);
            } finally {
                $lock->release();
            }
            return 'message_queued';
        }, true);
    }

    /**
     * Without a queue worker the step runs inside the request: a large table is written back by the command.
     *
     * @throws StorageConversionException
     */
    private function refuseTooLargeForTheRequest(CustomTable $table, string $step): void
    {
        if ($step === StorageConversionJob::OP_REHYDRATE && StorageConversionStatus::queueRunsInline()
            && \DB::table(getDBTableName($table))->offset(self::REHYDRATE_IN_THE_REQUEST)->limit(1)->exists()) {
            throw new StorageConversionException(strval(exmtrans('storage_conversion.rehydrate_on_the_server', ['command' => "php artisan exment:storage-clean {$table->table_name} --rehydrate"])), []);
        }
    }

    /**
     * Staging cleanup after cancellation: typed table name as explicit intent.
     *
     * @param mixed $id
     * @return \Illuminate\Http\RedirectResponse
     */
    public function cleanup(Request $request, $id)
    {
        return $this->act($id, function (CustomTable $table) use ($request) {
            app(StagingCleanup::class)->startConfirmed($table, (string)$request->get('confirm_table_name'));
            $this->dispatchFor($table, StorageConversionJob::OP_CLEANUP);
            return 'message_queued';
        }, true);
    }

    /**
     * Run again the queued step that failed last (StorageJobFailure): the page shows the failure with this
     * button. The failure is closed in the history (job_retried) and the same step is queued again; the
     * cleanup and the rehydrate (steps back to JSON) are offered while the conversion is unavailable too.
     *
     * @param mixed $id
     * @return \Illuminate\Http\RedirectResponse
     */
    public function retry(Request $request, $id)
    {
        // read by the id alone: act() checks the administrator and the table first
        $failure = StorageJobFailure::latest(intval($id));
        $step = $failure['step'] ?? null;
        return $this->act($id, function (CustomTable $table) use ($step) {
            if ($step === null) {
                throw new StorageConversionException(exmtrans('storage_conversion.message_retry_nothing'), []);
            }
            if (in_array($step, [StorageConversionJob::OP_PROVISION, StorageConversionJob::OP_BACKFILL, StorageConversionJob::OP_VERIFY], true)) {
                $this->assertQueueWorker();
            }
            $this->refuseTooLargeForTheRequest($table, $step);
            StorageJobFailure::retried((int)$table->id, $step, (int)\Exment::getUserId());
            $this->dispatchFor($table, $step);
            return 'message_queued';
        }, in_array($step, StorageConversionJob::STEPS_BACK, true));
    }

    /**
     * Queue again the step that has made no progress for a while: a worker that was stopped or restarted while it ran
     * the step leaves the job reserved until retry_after of the queue connection (HINT_RESERVED_STALE: read from the
     * jobs table, database driver only; HINT_STALLED: from the cache, any driver), or the job never reached the queue
     * (HINT_NOT_QUEUED).
     *
     * Safe while the old delivery is still alive or comes back later: the new job carries a new delivery token, so the
     * old one stops at its next check (before it starts, before each batch, before it queues a next part), and every
     * step continues from the database under its locks and does nothing twice (StorageConversionJob). The reserved row
     * of the old job is deleted (database driver), so the queue does not deliver it again after retry_after.
     * The cleanup and the rehydrate are steps back to JSON.
     *
     * @param mixed $id
     * @return \Illuminate\Http\RedirectResponse
     */
    public function requeue(Request $request, $id)
    {
        $job = StorageJobProgress::status(intval($id));
        $hints = [StorageJobProgress::HINT_STALLED, StorageJobProgress::HINT_NOT_QUEUED, StorageJobProgress::HINT_RESERVED_STALE];
        $step = ($job !== null && in_array($job['hint'], $hints, true)) ? $job['step'] : null;
        return $this->act($id, function (CustomTable $table) use ($step, $job) {
            if ($step === null || !in_array($step, StorageJobFailure::STEPS, true)) {
                throw new StorageConversionException(exmtrans('storage_conversion.message_requeue_nothing'), []);
            }
            $this->refuseTooLargeForTheRequest($table, $step);
            $generation = TableStorage::fresh($table)->generation();
            // the uniqueness lock of the step (normally released when the old job started) must not drop the new job
            (new \Illuminate\Bus\UniqueLock(app(\Illuminate\Contracts\Cache\Repository::class)))
                ->release(new StorageConversionJob((int)$table->id, $step, $generation));
            // first the new delivery (its token replaces the old one), then the reserved row of the old job
            StorageConversionJob::enqueue((int)$table->id, $step, $generation);
            if (isset($job['job_id'], $job['reserved_at'])) {
                StorageJobProgress::deleteReserved($job['job_id'], $job['reserved_at']);
            }
            return 'message_queued';
        }, in_array($step, StorageConversionJob::STEPS_BACK, true));
    }

    /**
     * Queue the bounded automatic index job (physical_read; one index per job; budget required).
     *
     * @param mixed $id
     * @return \Illuminate\Http\RedirectResponse
     */
    public function autoIndex(Request $request, $id)
    {
        return $this->act($id, function (CustomTable $table) {
            if (TableStorage::fresh($table)->state() !== StorageState::PHYSICAL_READ) {
                throw new StorageConversionException('automatic indexes refused: the table does not read physical', []);
            }
            if (!app(\Exceedone\Exment\Services\Storage\StorageAutoIndexer::class)->plan($table)['enabled']) {
                throw new StorageConversionException('automatic indexes are disabled: no configured index budget', []);
            }
            $this->dispatchFor($table, StorageConversionJob::OP_INDEX);
            return 'message_queued';
        });
    }

    /**
     * The table now reads the typed columns, which have no index yet: queue the indexes of the columns whose
     * index setting is on, so the conversion does not leave them without (ISS00064 H-21). A failure here is not a
     * failure of the cutover: the action stays available on the screen.
     */
    private function queueOwnIndexes(CustomTable $table): void
    {
        try {
            if (app(\Exceedone\Exment\Services\Storage\StorageAutoIndexer::class)->plan($table)['enabled']) {
                $this->dispatchFor($table, StorageConversionJob::OP_INDEX);
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('storage: the indexes of the index setting were not queued after the cutover', ['table_id' => $table->id, 'error' => get_class($e)]);
        }
    }

    /**
     * Drop the (empty) staging columns and return to json - DDL, run synchronously, resumable.
     *
     * @param mixed $id
     * @return \Illuminate\Http\RedirectResponse
     */
    public function deprovision(Request $request, $id)
    {
        return $this->act($id, function (CustomTable $table) use ($request) {
            if (!hash_equals((string)$table->table_name, (string)$request->get('confirm_table_name'))) {
                throw new StorageConversionException('deprovision refused: the typed table name does not match', []);
            }
            try {
                app(PhysicalSchemaManager::class)->deprovision($table);
            } catch (StorageConversionException $ex) {
                // a staging column still holds values (a cancelled conversion): say what to do first, in plain words
                if (($ex->details()['code'] ?? null) === PhysicalSchemaManager::REFUSAL_HOLDS_VALUES) {
                    throw new StorageConversionException(strval(exmtrans('storage_conversion.message_deprovision_holds_values')), []);
                }
                throw $ex;
            }
            return 'message_done';
        }, true);
    }

    /**
     * Resume the initialization of a table created as physical (retry after a failed DDL step).
     *
     * @param mixed $id
     * @return \Illuminate\Http\RedirectResponse
     */
    public function initialize(Request $request, $id)
    {
        return $this->act($id, function (CustomTable $table) {
            app(PhysicalTableInitializer::class)->initialize($table, (int)\Exment::getUserId());
            return 'message_done';
        });
    }

    /**
     * Cancel an initialization (only while the table is empty): drop the empty typed columns, back to JSON.
     *
     * @param mixed $id
     * @return \Illuminate\Http\RedirectResponse
     */
    public function cancelInitialize(Request $request, $id)
    {
        return $this->act($id, function (CustomTable $table) {
            app(PhysicalTableInitializer::class)->cancel($table, (int)\Exment::getUserId());
            return 'message_done';
        });
    }

    /**
     * Recovery of an interrupted column step on a table that reads physical: schema = definition (idempotent).
     *
     * @param mixed $id
     * @return \Illuminate\Http\RedirectResponse
     */
    public function reconcile(Request $request, $id)
    {
        return $this->act($id, function (CustomTable $table) {
            app(PhysicalColumnLifecycle::class)->reconcile($table, (int)\Exment::getUserId());
            return 'message_done';
        });
    }

    // ------------------------------------------------------------------ helpers

    /**
     * Run one administrative action: admin gate, execution boundary, refusal reporting.
     *
     * @param mixed $id
     * @return \Illuminate\Http\RedirectResponse
     */
    protected function act($id, \Closure $action, bool $stepBack = false)
    {
        $this->authorizeSystemAdmin();
        $table = $this->table($id);
        // a system table is never handled here, also by its address: an existing one stays JSON, one a new 8.0 site
        // made with typed columns is kept so by Exment (a step back to JSON would leave its typed columns behind)
        if (\Exceedone\Exment\Services\Storage\ConversionEligibility::isSystemTable($table)) {
            return $this->refuseSystemTable($table, 'error');
        }
        $back = redirect(admin_url('storage_conversion/' . $table->id));
        // a step back to JSON (cancel, rollback, cleanup, deprovision) is allowed while the conversion is
        // unavailable: a restore is refused until every table is JSON again (ISS00064 H-08)
        if (!$stepBack && !app(ConversionAvailability::class)->isAvailable()) {
            // which switch is off (ConversionSwitch), so the administrator knows what to turn on
            $switches = array_intersect(app(ConversionAvailability::class)->missing(), [ConversionSwitch::MISSING_SERVER, ConversionSwitch::MISSING_FEATURE]);
            $why = implode(' ', array_map(function ($code) {
                return ConversionSwitch::noteOf(strval($code));
            }, $switches));
            admin_toastr(trim(exmtrans('storage_conversion.message_unavailable') . ' ' . $why), 'error');
            return $back;
        }
        try {
            $message = $action($table);
            admin_toastr(exmtrans('storage_conversion.' . $message));
        } catch (StorageConversionException $ex) {
            // service messages carry codes and table names, never cell values
            $message = exmtrans('storage_conversion.message_refused') . ' ' . $ex->getMessage();
            admin_toastr($message, 'error');
            // on the page too: a command to copy is gone with the toast
            $back->with('storage_conversion_refused', $message);
            // what was written stays; the boxes are ticked again
            $back->withInput(request()->only('attest_measures'));
        }
        return $back;
    }

    /**
     * A system table: back to the list, with how it is stored (the list shows it without a link). Nothing changes.
     */
    protected function refuseSystemTable(CustomTable $table, string $level): \Illuminate\Http\RedirectResponse
    {
        $key = TableStorage::fresh($table)->isJson() ? 'system_table_json' : 'system_table_column';
        admin_toastr(strval(exmtrans('storage_conversion.' . $key)), $level);
        return redirect(admin_url('storage_conversion'));
    }

    /**
     * The administrator's explicit attestation from the submitted form: every box and what was done are required
     * (the page says the same sentence when the browser cannot send the form).
     *
     * @throws StorageConversionException
     */
    protected function attestation(Request $request): DrainAttestation
    {
        $confirmations = [];
        foreach (DrainAttestation::REQUIRED as $code) {
            $confirmations[$code] = $request->boolean('attest_' . $code);
        }
        if (in_array(false, $confirmations, true) || trim((string)$request->get('attest_measures')) === '') {
            throw new StorageConversionException(strval(exmtrans('storage_conversion.attest_incomplete')), []);
        }
        $user = \Exment::user();
        return new DrainAttestation(
            (string)($user ? $user->getUserId() : ''),
            new \DateTimeImmutable(),
            $confirmations,
            trim((string)$request->get('attest_measures'))
        );
    }

    /**
     * The preparation, the backfill and the verification go on through the queue (the backfill and the
     * verification a part at a time). On the sync driver the job runs inside this request and dispatches
     * the next part from inside itself: one request for the whole table, which times out on a large one.
     * Refused before anything changes (ISS00064 H-09), with the same sentence the page shows.
     *
     * @throws StorageConversionException
     */
    protected function assertQueueWorker(): void
    {
        if (StorageConversionStatus::queueRunsInline()) {
            throw new StorageConversionException(strval(exmtrans('storage_conversion.queue_worker_required', ['queues' => StorageJobProgress::workerQueues()])), []);
        }
    }

    protected function dispatchFor(CustomTable $table, string $operation): void
    {
        StorageConversionJob::enqueue((int)$table->id, $operation, TableStorage::fresh($table)->generation());
    }

    /**
     * @param mixed $id
     */
    protected function table($id): CustomTable
    {
        $table = CustomTable::getEloquent($id);
        if (!($table instanceof CustomTable)) {
            abort(404);
        }
        return $table;
    }
}
