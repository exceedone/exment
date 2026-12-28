@php
    $storage = $status['storage'];
    $state = $storage['state'] ?? null;
    $disabled = !$execution['available'] ? 'disabled' : '';
    // the steps back to JSON are offered while the conversion is unavailable too: a restore needs them (ISS00064 H-08)
    $backDisabled = '';
    $stepsBack = \Exceedone\Exment\Jobs\StorageConversionJob::STEPS_BACK;
    // a text of the language for a code of the service; the code or the service's own text when there is none
    $sc = function (string $group, $code, $fallback = null, array $params = []) {
        $key = 'storage_conversion.' . $group . '.' . $code;
        return trans()->has('exment::exment.' . $key) ? exmtrans($key, $params) : ($fallback ?? $code);
    };
    // the database in the words of the user, for the advice of the preflight (no internal names on the screen)
    $driverName = ['mysql' => 'MySQL 8', 'sqlsrv' => 'SQL Server', 'mariadb' => 'MariaDB'][$execution['driver'] ?? ''] ?? ($execution['driver'] ?? '');
    // the advice of the driver says all there is: the service's own (English, developer) text is not shown
    $plainCodes = ['driver_unverified', 'sqlsrv_no_exment_backup', 'orphan_staging_column', 'state_not_json'];
    // a table that reads the typed columns needs no conversion: that is not a problem of the preflight (from 8.0 every new
    // table is so), it is said in one sentence instead
    $preflight = $status['preflight'] ?? ['eligible' => true, 'blockers' => [], 'warnings' => []];
    $readsPhysical = in_array($state, ['physical_read', 'cleaning', 'cleaned', 'rehydrating'], true);
    if ($readsPhysical) {
        $preflight['blockers'] = array_values(array_filter((array)($preflight['blockers'] ?? []), function ($item) {
            return ($item['code'] ?? '') !== 'state_not_json';
        }));
        // an advice for before the conversion
        $preflight['warnings'] = array_values(array_filter((array)($preflight['warnings'] ?? []), function ($item) {
            return ($item['code'] ?? '') !== 'driver_unverified';
        }));
    }
    // the limits of the database say that the table stays JSON: not of a table that has its typed columns already
    if (in_array($state, ['physical_read', 'cleaning', 'cleaned', 'rehydrating'], true)) {
        $preflight['blockers'] = array_values(array_filter((array)($preflight['blockers'] ?? []), function ($item) {
            return !in_array($item['code'] ?? '', ['too_many_columns', 'row_size_exceeded', 'inrow_size_exceeded'], true);
        }));
    }
    // the preparation runs in a queue worker: on the sync queue it would run inside the request (refused by the controller too)
    $queueInline = !empty($execution['queue_inline']);
    // a step of the table waits in the queue or runs: the preparation is not registered twice (refused by the controller too)
    $jobPending = !empty($status['job']) && empty($status['failure']);
    // the name of a state of the history in the language of the page (the code when there is none)
    $stateText = function ($code) {
        $key = 'storage_conversion.state_' . $code;
        return trans()->has('exment::exment.' . $key) ? exmtrans($key) : $code;
    };
    // a column in the words of the user: its display name, with the column name (the CSV and the log use it) after it
    $columnNames = [];
    foreach ($table->custom_columns_cache as $customColumn) {
        $columnNames[(string)$customColumn->column_name] = (string)$customColumn->column_view_name;
    }
    $modeText = function ($mode) {
        return $mode === 'physical' ? exmtrans('custom_table.storage_mode_physical') : ($mode === 'json' ? exmtrans('custom_table.storage_mode_json') : $mode);
    };
@endphp

@include('exment::storage-conversion.execution', ['execution' => $execution])
@include('exment::storage-conversion.sqlsrv-index-warning', ['mode' => $status['auto_index']['sqlsrv_index_mode'] ?? null])

{{-- the tables of the page stay inside their box: on a wide screen the cells wrap, on a narrow one the table scrolls sideways --}}
<style>
    /* wide: the cells wrap and the table has the width of its box */
    .sc-wrap { width: 100%; }
    .sc-wrap th, .sc-wrap td { white-space: normal !important; overflow-wrap: anywhere; }
    /* the table scrolls sideways inside this box; the box itself never makes the page wider (contain) */
    .sc-scroll { display: block; width: 100%; max-width: 100%; overflow-x: auto !important; contain: inline-size; -webkit-overflow-scrolling: touch; }
    /* narrow: the columns are not squeezed - the cells stay on one line and the table scrolls; a long text
       (an error, a failure) wraps inside a width of its own */
    @media (max-width: 991.98px) {
        .sc-wrap { width: auto; min-width: 100%; }
        .sc-wrap th, .sc-wrap td { white-space: nowrap !important; overflow-wrap: normal; }
        .sc-wrap td.sc-long { white-space: normal !important; overflow-wrap: anywhere; min-width: 16em; max-width: 24em; }
    }
</style>
<p><a href="{{ admin_url('storage_conversion') }}">&laquo; {{ exmtrans('storage_conversion.back') }}</a></p>

@if(!empty($status['plugin_warning']))
<div class="alert alert-warning exm-storage-plugin-warning"><i class="fa fa-exclamation-triangle"></i> {{ $status['plugin_warning'] }}</div>
@endif
@if(!empty($status['plugin_unknown_warning']))
<div class="alert alert-info exm-storage-plugin-unknown"><i class="fa fa-info-circle"></i> {{ $status['plugin_unknown_warning'] }}</div>
@endif

@if(!empty($status['late_rows']))
<div class="alert alert-warning exm-storage-late-rows"><i class="fa fa-exclamation-triangle"></i> {!! implode('<br>', array_map('esc_html', \Exceedone\Exment\Services\Storage\LateRows::texts($status['late_rows']))) !!}</div>
@endif

{{-- Status --}}
<div class="box card p-3 mb-3">
    <div class="box-header with-border border-bottom pb-2 mb-3">
        <h3 class="box-title fs-5 m-0">{{ $table->table_view_name }} <small class="text-muted">({{ $table->table_name }})</small></h3>
    </div>
    <div class="box-body">
        @if($storage)
            <dl class="row mb-0">
                <dt class="col-sm-3">{{ exmtrans('storage_conversion.col_mode') }}</dt><dd class="col-sm-9">{{ $modeText($storage['mode']) }}</dd>
                {{-- a state whose queued work is done says so (backfilled, verified); the state itself moves on the next action --}}
                <dt class="col-sm-3">{{ exmtrans('storage_conversion.col_state') }}</dt>@if(!empty($status['failure']))
                    {{-- a queued step failed and waits for "again": the state alone would read "in progress" (as on the list of tables) --}}
                    <dd class="col-sm-9 sc-state sc-state-failed"><span class="text-danger">{{ exmtrans('storage_conversion.job_failed', ['step' => $sc('job_step', $status['failure']['step']), 'reason' => $sc('job_reason', $status['failure']['reason'])]) }}</span> <small class="text-muted">{{ $stateText($status['display_state'] ?? $state) }}</small></dd>
                @else<dd class="col-sm-9 sc-state">{{ exmtrans('storage_conversion.state_' . ($status['display_state'] ?? $state)) }}</dd>@endif
                <dt class="col-sm-3">{{ exmtrans('storage_conversion.col_generation') }}</dt><dd class="col-sm-9">{{ $storage['generation'] }}</dd>
            </dl>
            {{-- asked for with typed columns and created as JSON: why (NewTableFallback), while it stays so --}}
            @php $fallbackNote = \Exceedone\Exment\Services\Storage\NewTableFallback::note($table); @endphp
            @if(!is_null($fallbackNote))
                <div class="alert alert-warning mt-2 mb-0 exm-storage-fallback"><i class="fa fa-exclamation-triangle"></i> {{ $fallbackNote }}</div>
            @endif
            {{-- the queued step: waiting for a worker or running (StorageJobProgress), with a hint after a while --}}
            @if(!empty($status['job']) && empty($status['failure']))
                @php $job = $status['job']; @endphp
                <p class="mt-2 mb-0 sc-job sc-job-{{ $job['phase'] }}"><i class="fa fa-spinner"></i>
                    {{ exmtrans('storage_conversion.job_' . $job['phase'], ['step' => $sc('job_step', $job['step']),
                        'since' => date($job['phase'] === 'queued' ? 'H:i' : 'Y-m-d H:i:s', $job['since']), 'ago' => max(0, intdiv(time() - (int)$job['since'], 60))]) }}</p>
                @if($job['hint'] === 'waiting_worker')
                    <div class="alert alert-warning mt-2 mb-0 sc-job-hint-waiting">{{ exmtrans('storage_conversion.job_hint_waiting_worker', ['minutes' => $job['minutes'], 'queues' => $execution['worker_queues'] ?? 'exment-storage,default']) }}</div>
                @elseif(in_array($job['hint'], ['stalled', 'not_queued', 'reserved_stale'], true))
                    {{-- reserved_stale: the jobs table (database driver) has the job taken by a worker and not moving --}}
                    <div class="alert alert-warning mt-2 mb-0 sc-job-hint-{{ str_replace('_', '-', $job['hint']) }}">
                        <div>{{ exmtrans('storage_conversion.job_hint_' . $job['hint'], ['minutes' => $job['minutes']]) }}</div>
                        <form method="POST" action="{{ $actionBase }}/requeue" class="mt-2 mb-0">{{ csrf_field() }}
                            <button type="submit" class="btn btn-default btn-sm" {{ in_array($job['step'], $stepsBack, true) ? '' : $disabled }}><i class="fa fa-repeat"></i> {{ exmtrans('storage_conversion.action_requeue') }}</button>
                        </form>
                    </div>
                @endif
            @endif
        @else
            <p class="text-muted mb-0">{{ exmtrans('storage_conversion.not_installed') }}</p>
        @endif
    </div>
</div>

{{-- Preflight (read-only; actions re-check their own preconditions) --}}
<div class="box card p-3 mb-3">
    <div class="box-header with-border border-bottom pb-2 mb-3">
        <h3 class="box-title fs-5 m-0">{{ exmtrans('storage_conversion.preflight') }}</h3>
    </div>
    <div class="box-body">
        <p class="text-muted">{{ exmtrans('storage_conversion.preflight_help') }}</p>
        @if($readsPhysical && empty($preflight['blockers']))
        <p class="sc-reads-physical">{{ exmtrans('storage_conversion.preflight_physical') }}</p>
        @else
        <p>{{ $preflight['eligible'] ? exmtrans('storage_conversion.preflight_ok') : exmtrans('storage_conversion.preflight_blocked') }}</p>
        @endif
        @foreach(['blockers', 'warnings'] as $kind)
            @if(!empty($preflight[$kind]))
                <h4 class="fs-6">{{ exmtrans('storage_conversion.' . $kind) }}</h4>
                <ul>
                    @foreach($preflight[$kind] as $item)
                        @php $itemCode = (string)($item['code'] ?? ''); @endphp
                        <li>@if(!empty($item['column'])) ({{ $item['column'] }})@endif {{ $sc('blocker_text', $itemCode, $item['message'] ?? '', ['driver' => $driverName]) }}@if(!in_array($itemCode, $plainCodes, true) && trans()->has('exment::exment.storage_conversion.blocker_text.' . $itemCode) && !empty($item['message'])) <small class="text-muted">({{ $item['message'] }})</small>@endif</li>
                    @endforeach
                </ul>
            @endif
        @endforeach
        {{-- the open points of the development (ConversionEligibility::DEPENDENCIES) stay in the data, not on the screen --}}
    </div>
</div>

{{-- Progress, findings, recoverable failures --}}
<div class="box card p-3 mb-3">
    <div class="box-header with-border border-bottom pb-2 mb-3">
        <h3 class="box-title fs-5 m-0">{{ exmtrans('storage_conversion.progress') }}</h3>
    </div>
    <div class="box-body table-responsive">
        @if(!empty($status['failure']))
            @php $failure = $status['failure']; @endphp
            <div class="alert alert-danger sc-job-failed">
                <strong>{{ exmtrans('storage_conversion.job_failed', ['step' => $sc('job_step', $failure['step']), 'reason' => $sc('job_reason', $failure['reason'])]) }}</strong>
                @if(!empty($failure['at']))<div><small>{{ $failure['at'] }}</small></div>@endif
                {{-- the internal name of the error, for the administrator who looks in the log: folded --}}
                @if(!empty($failure['error']))<details class="mt-1 sc-job-failed-detail"><summary><small>{{ exmtrans('storage_conversion.detail') }}</small></summary><span style="display: inline-block; margin-top: .25em; padding: .15em .5em; background: #fff; color: #333; border: 1px solid #ddd; border-radius: 4px; font-size: .9em; overflow-wrap: anywhere;">{{ $failure['error'] }}</span></details>@endif
                <form method="POST" action="{{ admin_url('storage_conversion/' . $table->id) }}/retry" class="mt-2 mb-0">{{ csrf_field() }}
                    <button type="submit" class="btn btn-default btn-sm" {{ in_array($failure['step'], $stepsBack, true) ? '' : $disabled }}><i class="fa fa-repeat"></i> {{ exmtrans('storage_conversion.action_retry') }}</button>
                    <small class="text-muted">{{ exmtrans('storage_conversion.job_failed_help') }}</small>
                </form>
            </div>
        @endif
        @if(empty($status['runs']))
            <p class="text-muted mb-0">{{ exmtrans('storage_conversion.no_runs') }}</p>
        @else
        <div class="sc-scroll"><table class="table sc-wrap">
            <thead><tr>
                <th>{{ exmtrans('storage_conversion.col_run') }}</th><th>{{ exmtrans('storage_conversion.col_status') }}</th>
                <th>{{ exmtrans('storage_conversion.col_checkpoint') }}</th><th>{{ exmtrans('storage_conversion.col_pending') }}</th>
                <th>{{ exmtrans('storage_conversion.col_counts') }}</th><th>{{ exmtrans('storage_conversion.col_error') }}</th>
            </tr></thead>
            <tbody>
            @foreach($status['runs'] as $kind => $run)
                <tr>
                    <td>{{ exmtrans('storage_conversion.run_' . $kind) }} #{{ $run['id'] }}</td>
                    {{-- a run whose job failed is not "in progress": it waits for "again" --}}
                    <td>@if(!empty($status['failure']) && $run['status'] === 'running')<span class="text-danger">{{ exmtrans('storage_conversion.job_failed_short') }}</span>@else{{ $sc('status_text', $run['status']) }}@endif @if($run['result']) / {{ $sc('status_text', $run['result']) }}@endif</td>
                    <td>{{ $run['checkpoint_id'] }} / {{ $run['boundary_id'] }}</td>
                    <td>{{ $run['pending'] }}</td>
                    {{-- the counters with their names; the ones that are 0 are left out (the rows always), and the cell wraps --}}
                    <td class="sc-run-counts sc-long" style="white-space: normal; min-width: 14em;"><small>
                        @foreach(['rows', 'written', 'unchanged', 'matched', 'deleted', 'pending_added', 'pending_resolved', 'batches'] as $c)
                            @if($c === 'rows' || ($run['counts'][$c] ?? 0) > 0)
                                <span style="display: inline-block; margin-right: .75em;">{{ $sc('count_text', $c) }}: {{ $run['counts'][$c] ?? 0 }}</span>
                            @endif
                        @endforeach
                    </small></td>
                    <td class="sc-long" style="white-space: normal;">@if($run['error'])<span class="text-danger">{{ \Illuminate\Support\Str::ucfirst($sc('job_reason', 'error')) }}</span> <small>{{ exmtrans('storage_conversion.error_recoverable') }}</small>
                        <details class="sc-run-error-detail"><summary><small>{{ exmtrans('storage_conversion.detail') }}</small></summary><span style="display: inline-block; margin-top: .25em; padding: .15em .5em; background: #fff; color: #333; border: 1px solid #ddd; border-radius: 4px; font-size: .9em; overflow-wrap: anywhere;">{{ $run['error'] }}</span></details>@endif</td>
                </tr>
            @endforeach
            </tbody>
        </table></div>
        @endif
    </div>
</div>

{{-- L5 findings of the completed verification (counts only) --}}
@if($status['l5_report'])
<div class="box card p-3 mb-3">
    <div class="box-header with-border border-bottom pb-2 mb-3">
        <h3 class="box-title fs-5 m-0">{{ exmtrans('storage_conversion.l5_report') }}</h3>
    </div>
    <div class="box-body">
        <p class="text-muted">{{ exmtrans('storage_conversion.l5_help') }}</p>
        @if(empty($status['l5_report']['l5']))
            <p>{{ exmtrans('storage_conversion.l5_none') }}</p>
        @else
        <div class="sc-scroll"><table class="table table-sm sc-wrap">
            <thead><tr><th>{{ exmtrans('storage_conversion.col_column') }}</th><th>{{ exmtrans('storage_conversion.col_reason') }}</th><th>{{ exmtrans('storage_conversion.col_count') }}</th></tr></thead>
            <tbody>
            @foreach($status['l5_report']['l5'] as $column => $reasons)
                @foreach($reasons as $reason => $count)
                    <tr><td>@if(($columnNames[$column] ?? '') !== ''){{ $columnNames[$column] }} <small class="text-muted">({{ $column }})</small>@else{{ $column }}@endif</td><td>{{ exmtrans('storage_conversion.reason_' . $reason) }}</td><td>{{ $count }}</td></tr>
                @endforeach
            @endforeach
            </tbody>
        </table></div>
        @endif
        <p><small>{{ exmtrans('storage_conversion.report_version') }}: <code>{{ $status['l5_report']['version'] }}</code></small></p>
    </div>
</div>
@endif

{{-- the rows whose values do not fit the typed columns: ids, columns and reasons, and the value of a reference that is no id (UnfitCells) --}}
@if(!empty($status['unfit']))
@php
    $unfit = $status['unfit'];
@endphp
<div class="box card p-3 mb-3 sc-unfit">
    <div class="box-header with-border border-bottom pb-2 mb-3">
        <h3 class="box-title fs-5 m-0">{{ exmtrans('storage_conversion.unfit_title') }}</h3>
    </div>
    <div class="box-body">
        @php
            // before the backfill is done the rows are not all known yet (value_original is written by it)
            $unfitUnknown = $state === 'dualwrite' || ($state === 'backfilling' && ($status['runs']['backfill']['status'] ?? null) !== 'completed');
        @endphp
        <p class="text-muted">@if(!$readsPhysical){{ exmtrans('storage_conversion.check_unfit_before') }} @endif{{ exmtrans('storage_conversion.unfit_help') }}</p>
        @if($unfit['out_of_range_rows'] > 0)
            <div class="alert alert-warning sc-unfit-out-of-range">{{ exmtrans('storage_conversion.unfit_out_of_range_rows', ['count' => $unfit['out_of_range_rows'] . ($unfit['complete'] ? '' : '+')]) }}</div>
        @endif
        @if(empty($unfit['groups']))
            <p class="sc-unfit-{{ $unfitUnknown ? 'unknown' : 'none' }}">{{ exmtrans($unfitUnknown ? 'storage_conversion.unfit_unknown' : 'storage_conversion.unfit_none') }}</p>
        @else
        <div class="table-responsive">
        {{-- fixed layout and wrapping cells: the explanation of a range is long, and the count and the ids stay on the screen --}}
        <table class="table table-sm sc-unfit-table" style="table-layout: fixed; width: 100%;">
            <thead><tr><th style="width: 20%;">{{ exmtrans('storage_conversion.col_column') }}</th><th>{{ exmtrans('storage_conversion.col_reason') }}</th><th style="width: 5em;">{{ exmtrans('storage_conversion.col_count') }}</th><th style="width: 24%;">{{ exmtrans('storage_conversion.col_rows') }}</th></tr></thead>
            <tbody>
            @foreach($unfit['groups'] as $column => $reasons)
                @foreach($reasons as $reason => $group)
                    @php
                        $range = $reason === 'out_of_range' && isset($unfit['types'][$column]) ? \Exceedone\Exment\Services\Storage\UnfitCells::rangeText($unfit['types'][$column]) : null;
                    @endphp
                    <tr>
                        <td style="white-space: normal; overflow-wrap: anywhere;">@if(($columnNames[$column] ?? '') !== ''){{ $columnNames[$column] }} <small class="text-muted">({{ $column }})</small>@else{{ $column }}@endif</td>
                        <td style="white-space: normal; overflow-wrap: anywhere;">{{ exmtrans('storage_conversion.reason_' . $reason) }}
                            @if($range)
                                <div class="small text-muted sc-unfit-range" style="white-space: normal;">{{ exmtrans('storage_conversion.' . $range[0], $range[1]) }} {{ exmtrans('storage_conversion.unfit_effect') }}</div>
                            @endif
                        </td>
                        <td>{{ $group['count'] }}</td>
                        <td class="sc-unfit-ids" style="white-space: normal; overflow-wrap: anywhere;">
                            @foreach($group['ids'] as $rowId => $deleted)
                                @if($deleted)
                                    <span class="text-muted">{{ $rowId }} ({{ exmtrans('storage_conversion.unfit_deleted') }})</span>
                                @else
                                    <a href="{{ admin_urls('data', $table->table_name, $rowId) }}" target="_blank" rel="noopener">{{ $rowId }}</a>
                                @endif
                                @if(isset($group['values'][$rowId]))
                                    <span class="sc-unfit-value">({{ $group['values'][$rowId] }})</span>
                                @endif
                            @endforeach
                            @if($group['count'] > count($group['ids']))
                                <span class="text-muted">{{ exmtrans('storage_conversion.unfit_more', ['count' => $group['count'] - count($group['ids'])]) }}</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            @endforeach
            </tbody>
        </table>
        </div>
        @endif
        @if(!$unfit['complete'])
            <p class="text-muted">{{ exmtrans('storage_conversion.unfit_partial', ['count' => \Exceedone\Exment\Services\Storage\UnfitCells::PAGE_SCAN_LIMIT]) }}</p>
        @endif
        <p><a href="{{ $actionBase }}/unfit_rows" class="sc-unfit-csv" target="_blank" rel="noopener" download><i class="fa fa-download"></i> {{ exmtrans('storage_conversion.unfit_csv') }}</a></p>
        @if($status['l5_report'])
            <p><small class="text-muted">{{ exmtrans('storage_conversion.unfit_not_in_version') }}</small></p>
        @endif
    </div>
</div>
@endif

{{-- Actions: offered by state; every one is re-checked by its service and refused while unavailable --}}
<style>
    .sc-actions form { background: #fff; border: 1px solid #e3e8ef; border-left: 4px solid #2563eb; border-radius: 10px; padding: 16px 18px; margin-bottom: 14px; box-shadow: 0 1px 2px rgba(16, 24, 40, .05); transition: box-shadow .15s ease, transform .15s ease; }
    .sc-actions form:hover { box-shadow: 0 4px 12px rgba(16, 24, 40, .09); transform: translateY(-1px); }
    .sc-actions form.sc-action--neutral { border-left-color: #94a3b8; }
    .sc-actions form.sc-action--warn { border-left-color: #f59e0b; background: #fffbeb; }
    .sc-actions form.sc-action--danger { border-left-color: #dc2626; background: #fef2f2; }
    .sc-actions form .btn { border-radius: 8px; font-weight: 600; padding: 8px 18px; }
    .sc-actions form .btn:disabled, .sc-actions form .btn.disabled { opacity: .45; cursor: not-allowed; }
    .sc-actions form input[type=text] { font-family: Consolas, Menlo, monospace; border-radius: 8px; }
    .sc-actions form p.text-muted { margin-bottom: 10px; line-height: 1.5; }
    .sc-actions .sc-danger-zone { display: flex; align-items: center; gap: 8px; margin: 22px 0 10px; color: #b91c1c; font-weight: 700; font-size: .85rem; letter-spacing: .04em; text-transform: uppercase; }
    .sc-actions .sc-danger-zone::after { content: ""; flex: 1; border-top: 1px dashed #fca5a5; }
</style>
<div class="box card p-3 mb-3">
    <div class="box-header with-border border-bottom pb-2 mb-3">
        <h3 class="box-title fs-5 m-0">{{ exmtrans('storage_conversion.actions') }}</h3>
    </div>
    <div class="box-body sc-actions">
        @if(is_string(session('storage_conversion_refused')))
            {{-- a command on a line of its own, to copy it --}}
            <div class="alert alert-danger sc-refused" style="overflow-wrap: anywhere;">{!! preg_replace_callback('/php artisan exment:[\x20-\x27\x2a-\x7e]+/', function ($m) {
                return '<code class="d-block my-2 p-2 bg-white text-dark sc-command" style="user-select: all;">' . trim($m[0]) . '</code>';
            }, e(session('storage_conversion_refused'))) !!}</div>
        @endif
        {{-- advice, not a condition: the saves stay right during a conversion; a plugin that writes the database itself may not --}}
        {{-- while the table can still be converted; the maintenance mode stops the queue by default (MaintenanceMode stop_queue), and the steps run on the queue --}}
        @if(!in_array($state, ['physical_read', 'cleaning', 'cleaned', 'rehydrating'], true))
        <p class="text-muted" id="sc-convert-when-quiet"><i class="fa fa-clock-o"></i> {{ exmtrans('storage_conversion.convert_when_quiet') }}
            <br>{{ exmtrans('storage_conversion.convert_when_quiet_saves') }}
            <br>{{ exmtrans('storage_conversion.convert_when_quiet_queue', ['label' => exmtrans('maintenance.stop_queue')]) }}</p>
        @endif
        {{-- prepare: in json, or to finish an incomplete preparation; once it is complete the next step is shown instead --}}
        @if($state === 'json' || ($state === 'provisioned' && empty($status['provision_complete'])))
            <form method="POST" action="{{ $actionBase }}/provision" class="mb-3 sc-action--neutral">{{ csrf_field() }}
                <button type="submit" class="btn btn-default" {{ ($queueInline || $jobPending) ? 'disabled' : $disabled }}><i class="fa fa-database"></i> {{ exmtrans('storage_conversion.action_provision') }}</button>
                @if($queueInline)
                <p class="text-muted mt-2 mb-0 sc-provision-needs-worker">{{ exmtrans('storage_conversion.queue_worker_required', ['queues' => $execution['worker_queues'] ?? 'exment-storage,default']) }}</p>
                @endif
            </form>
        @endif
        {{-- the typed columns are being added: the next step comes when every one is there (ISS00064) --}}
        @if($state === 'provisioning')
            <div class="alert alert-info sc-provisioning">{{ exmtrans('storage_conversion.provisioning_help') }}</div>
            {{-- a provision that stopped (failed, or no progress): its columns can be dropped and the table returned to JSON --}}
            @if(!empty($status['failure']) || in_array($status['job']['hint'] ?? null, ['stalled', 'reserved_stale'], true))
            <form method="POST" action="{{ $actionBase }}/deprovision" class="mb-3 sc-action--danger">{{ csrf_field() }}
                <p class="text-muted">{{ exmtrans('storage_conversion.deprovision_stopped_help') }}</p>
                <input type="text" name="confirm_table_name" class="form-control mb-2" placeholder="{{ $table->table_name }}" autocomplete="off" required>
                <button type="submit" class="btn btn-danger" {{ $backDisabled }}><i class="fa fa-trash"></i> {{ exmtrans('storage_conversion.action_deprovision') }}</button>
            </form>
            @endif
        @endif
        @if($state === 'provisioned')
            <form method="POST" action="{{ $actionBase }}/dualwrite" class="mb-3">{{ csrf_field() }}
                @include('exment::storage-conversion.before-you-begin')
                <button type="submit" class="btn btn-primary" {{ $disabled }}><i class="fa fa-play"></i> {{ exmtrans('storage_conversion.action_dualwrite') }}</button>
            </form>
            <div class="sc-danger-zone"><i class="fa fa-exclamation-triangle"></i> {{ exmtrans('storage_conversion.danger_zone') }}</div>
            {{-- the way back to JSON is two steps after a cancel: the cleanup, then the deprovision --}}
            <p class="sc-steps-back-to-json">{{ exmtrans('storage_conversion.steps_back_to_json') }}</p>
            <form method="POST" action="{{ $actionBase }}/cleanup" class="mb-3 sc-action--warn sc-confirm-form">{{ csrf_field() }}
                <p class="text-muted">{{ exmtrans('storage_conversion.cleanup_help') }}</p>
                <input type="text" name="confirm_table_name" class="form-control mb-2" placeholder="{{ $table->table_name }}" data-confirm-value="{{ $table->table_name }}" autocomplete="off" required>
                <button type="submit" class="btn btn-warning" {{ $backDisabled }}><i class="fa fa-eraser"></i> {{ exmtrans('storage_conversion.action_cleanup') }}</button>
            </form>
            <form method="POST" action="{{ $actionBase }}/deprovision" class="mb-3 sc-action--danger sc-confirm-form">{{ csrf_field() }}
                <p class="text-muted">{{ exmtrans('storage_conversion.deprovision_help') }}</p>
                {{-- after a cancel the typed columns still hold values until the cleanup of this generation finished: the
                     server would refuse, so the button waits for the cleanup and says why --}}
                @if(!empty($status['cleanup_needed']))
                <div class="alert alert-warning sc-deprovision-after-cleanup">{{ exmtrans('storage_conversion.deprovision_after_cleanup') }}</div>
                @endif
                <input type="text" name="confirm_table_name" class="form-control mb-2" placeholder="{{ $table->table_name }}" data-confirm-value="{{ $table->table_name }}" autocomplete="off" required>
                <button type="submit" class="btn btn-danger" {{ !empty($status['cleanup_needed']) ? 'disabled' : $backDisabled }}><i class="fa fa-trash"></i> {{ exmtrans('storage_conversion.action_deprovision') }}</button>
            </form>
            <script>
                // The button stays locked until the exact table name is typed; the server still validates it.
                (function () {
                    function sync(form) {
                        var input = form.querySelector('input[data-confirm-value]');
                        var btn = form.querySelector('button[type=submit]');
                        if (!input || !btn || btn.hasAttribute('data-server-disabled')) { return; }
                        btn.disabled = input.value.trim() !== input.getAttribute('data-confirm-value');
                    }
                    document.querySelectorAll('.sc-confirm-form').forEach(function (form) {
                        var btn = form.querySelector('button[type=submit]');
                        if (btn && btn.disabled) { btn.setAttribute('data-server-disabled', '1'); }
                        form.addEventListener('input', function () { sync(form); });
                        sync(form);
                    });
                })();
            </script>
        @endif
        @if(in_array($state, ['dualwrite', 'backfilling'], true))
            <form method="POST" action="{{ $actionBase }}/backfill" class="mb-3">{{ csrf_field() }}
                @if($state === 'dualwrite')
                    @include('exment::storage-conversion.attestation', ['codes' => $attestationCodes])
                @endif
                <button type="submit" class="btn btn-primary" {{ $disabled }}>{{ exmtrans($state === 'dualwrite' ? 'storage_conversion.action_backfill' : 'storage_conversion.action_resume') }}</button>
            </form>
        @endif
        @if(in_array($state, ['backfilling', 'verifying', 'physical_read'], true))
            @if(!$readsPhysical)<p class="text-muted mb-1">{{ exmtrans('storage_conversion.check_unfit_before') }}</p>@endif
            <form method="POST" action="{{ $actionBase }}/verify" class="mb-3">{{ csrf_field() }}
                <button type="submit" class="btn btn-default" {{ $disabled }}>{{ exmtrans('storage_conversion.action_verify') }}</button>
            </form>
        @endif
        @if($state === 'verifying')
            <form method="POST" action="{{ $actionBase }}/await_confirmation" class="mb-3">{{ csrf_field() }}
                <button type="submit" class="btn btn-primary" {{ $disabled }}>{{ exmtrans('storage_conversion.action_await_confirmation') }}</button>
            </form>
        @endif
        @if($state === 'awaiting_confirmation' && $status['l5_report'])
            <form method="POST" action="{{ $actionBase }}/cutover" class="mb-3 sc-action--danger">{{ csrf_field() }}
                <input type="hidden" name="run_id" value="{{ $status['l5_report']['run_id'] }}">
                <input type="hidden" name="generation" value="{{ $status['l5_report']['generation'] }}">
                <input type="hidden" name="report_version" value="{{ $status['l5_report']['version'] }}">
                <div class="form-check mb-2">
                    <input type="checkbox" class="form-check-input" id="confirm_l5" name="confirm_l5" value="1" required>
                    <label class="form-check-label" for="confirm_l5">{{ exmtrans('storage_conversion.confirm_l5') }}</label>
                </div>
                @include('exment::storage-conversion.attestation', ['codes' => $attestationCodes])
                <button type="submit" class="btn btn-danger" {{ $disabled }}>{{ exmtrans('storage_conversion.action_cutover') }}</button>
            </form>
        @endif
        @if(in_array($state, ['dualwrite', 'backfilling', 'verifying', 'awaiting_confirmation'], true))
            <form method="POST" action="{{ $actionBase }}/cancel" class="mb-3 sc-action--warn">{{ csrf_field() }}
                <button type="submit" class="btn btn-warning" {{ $backDisabled }}>{{ exmtrans('storage_conversion.action_cancel') }}</button>
            </form>
        @endif
        {{-- no JSON copy: the way back to JSON begins with writing it back (exment:storage-clean --rehydrate) --}}
        @if(in_array($state, ['cleaned', 'cleaning', 'rehydrating'], true))
            <form method="POST" action="{{ $actionBase }}/rehydrate" class="mb-3 sc-action--warn sc-rehydrate">{{ csrf_field() }}
                <p class="text-muted">{{ exmtrans('storage_conversion.rehydrate_help', ['rollback' => exmtrans('storage_conversion.action_rollback'), 'cancel' => exmtrans('storage_conversion.action_cancel'), 'cleanup' => exmtrans('storage_conversion.action_cleanup'), 'deprovision' => exmtrans('storage_conversion.action_deprovision')]) }}</p>
                <p>{{ exmtrans('storage_conversion.rehydrate_cost') }}</p>
                @if(!$execution['available'])
                    <p>{{ exmtrans('storage_conversion.rehydrate_not_verified', ['rollback' => exmtrans('storage_conversion.action_rollback'), 'accept' => exmtrans('storage_conversion.accept_json_as_source')]) }}</p>
                @endif
                @if($state !== 'rehydrating')
                    @include('exment::storage-conversion.attestation', ['codes' => $attestationCodes])
                @endif
                <button type="submit" class="btn btn-warning" {{ $jobPending ? 'disabled' : $backDisabled }}><i class="fa fa-undo"></i> {{ exmtrans($state === 'rehydrating' ? 'storage_conversion.action_rehydrate_again' : 'storage_conversion.action_rehydrate') }}</button>
            </form>
        @endif
        @if($state === 'initializing')
            <div class="alert alert-warning">{{ exmtrans('storage_conversion.initializing_help') }}</div>
            <form method="POST" action="{{ $actionBase }}/initialize" class="mb-3">{{ csrf_field() }}
                <button type="submit" class="btn btn-primary" {{ $disabled }}>{{ exmtrans('storage_conversion.action_initialize') }}</button>
            </form>
            <form method="POST" action="{{ $actionBase }}/cancel_initialize" class="mb-3">{{ csrf_field() }}
                <p class="text-muted">{{ exmtrans('storage_conversion.cancel_initialize_help') }}</p>
                <button type="submit" class="btn btn-warning" {{ $disabled }}>{{ exmtrans('storage_conversion.action_cancel_initialize') }}</button>
            </form>
            @if(\Exceedone\Exment\Services\Storage\StuckInitialization::isStuck($table))
                <p class="text-muted" id="sc-initializing-stuck">{{ exmtrans('storage_conversion.initializing_stuck_help', ['minutes' => \Exceedone\Exment\Services\Storage\StuckInitialization::DEFAULT_MINUTES]) }}
                    <code>php artisan exment:storage-release {{ $table->table_name }}</code></p>
            @endif
        @endif
        @if(in_array($state, ['physical_read', 'cleaned'], true))
            <form method="POST" action="{{ $actionBase }}/reconcile" class="mb-3">{{ csrf_field() }}
                <p class="text-muted">{{ exmtrans('storage_conversion.reconcile_help') }}</p>
                <button type="submit" class="btn btn-default" {{ $disabled }}>{{ exmtrans('storage_conversion.action_reconcile') }}</button>
            </form>
        @endif
        @if($state === 'physical_read')
            {{-- only a table created as physical (initialized), not one that was converted --}}
            @if(!empty($status['created_physical']))
                <p class="text-muted">{{ exmtrans('storage_conversion.direct_physical_help') }}</p>
            @endif
            <form method="POST" action="{{ $actionBase }}/rollback" class="mb-3 sc-action--warn">{{ csrf_field() }}
                <p class="text-muted">{{ exmtrans('storage_conversion.rollback_help') }}</p>
                <div class="form-check mb-2">
                    <input type="checkbox" class="form-check-input" id="accept_json_as_source" name="accept_json_as_source" value="1">
                    <label class="form-check-label" for="accept_json_as_source">{{ exmtrans('storage_conversion.accept_json_as_source') }}</label>
                </div>
                @include('exment::storage-conversion.attestation', ['codes' => $attestationCodes])
                <button type="submit" class="btn btn-warning" {{ $backDisabled }}>{{ exmtrans('storage_conversion.action_rollback') }}</button>
            </form>
        @endif
    </div>
</div>

{{-- Provisioning completeness (from the live schema) --}}
@if($state === 'provisioned' && empty($status['provision_complete']))
<div class="alert alert-warning">{{ exmtrans('storage_conversion.provision_incomplete') }}</div>
@endif

{{-- Bounded automatic indexes --}}
@if(!empty($status['auto_index']) && empty($status['auto_index']['error']))
@php $ai = $status['auto_index']; @endphp
<div class="box card p-3 mb-3">
    <div class="box-header with-border border-bottom pb-2 mb-3">
        <h3 class="box-title fs-5 m-0">{{ exmtrans('storage_conversion.auto_index') }}</h3>
    </div>
    <div class="box-body">
        <p class="text-muted">{{ exmtrans('storage_conversion.auto_index_help') }}</p>
        @if(!$ai['enabled'])
            <div class="alert alert-info">{{ exmtrans('storage_conversion.auto_index_disabled') }}</div>
        @else
            @if(($ai['budget'] ?? null) === null)
                {{-- no budget: the columns with the index setting still get their own index (ISS00064 H-21) --}}
                <div class="alert alert-info">{{ exmtrans('storage_conversion.auto_index_own_only') }}</div>
            @endif
            <p>{{ exmtrans('storage_conversion.auto_index_budget') }}: {{ $ai['existing'] }} / {{ $ai['limit'] }} ({{ exmtrans('storage_conversion.auto_index_engine_max') }} {{ $ai['engine_max'] }})</p>
        @endif
        @if(!empty($ai['candidates']))
        <div class="sc-scroll"><table class="table table-sm sc-wrap">
            <thead><tr><th>{{ exmtrans('storage_conversion.col_column') }}</th><th>{{ exmtrans('storage_conversion.col_index') }}</th><th>{{ exmtrans('storage_conversion.col_status') }}</th></tr></thead>
            <tbody>
            @foreach($ai['candidates'] as $c)
                <tr><td>{{ $c['column'] }}</td><td>{{ $c['index_name'] }}</td><td>{{ exmtrans('storage_conversion.index_' . $c['status']) }}</td></tr>
            @endforeach
            </tbody>
        </table></div>
        @endif
        @if(!empty($status['index_outcomes']))
        <h4 class="fs-6">{{ exmtrans('storage_conversion.auto_index_outcomes') }}</h4>
        <ul>
            @foreach($status['index_outcomes'] as $o)
                <li>{{ $o['finished_at'] ?? $o['status'] }}: {{ $o['index_name'] }} - {{ $sc('status_text', $o['result'] ?? $o['status']) }}@if($o['reason']) ({{ $sc('status_text', $o['reason']) }})@endif</li>
            @endforeach
        </ul>
        @endif
        @if($state === 'physical_read' && $ai['enabled'])
            <form method="POST" action="{{ $actionBase }}/auto_index">{{ csrf_field() }}
                <button type="submit" class="btn btn-default" {{ $disabled }}>{{ exmtrans('storage_conversion.action_auto_index') }}</button>
            </form>
        @endif
    </div>
</div>
@endif

{{-- Lifecycle --}}
@if(!empty($status['transitions']))
<div class="box card p-3 mb-3">
    <div class="box-header with-border border-bottom pb-2 mb-3">
        <h3 class="box-title fs-5 m-0">{{ exmtrans('storage_conversion.lifecycle') }}</h3>
    </div>
    <div class="box-body table-responsive">
        <div class="sc-scroll"><table class="table table-sm sc-wrap">
            <tbody>
            @foreach($status['transitions'] as $t)
                <tr><td>{{ $t['created_at'] }}</td>
                    <td @if(($t['operation'] ?? null) === 'job_failed') class="sc-long" @endif>
                        @if(($t['operation'] ?? null) === 'job_failed')
                            {{-- a step that failed, and "again": the state did not change --}}
                            {{ $stateText($t['to_state']) }}: <span class="text-danger">{{ exmtrans('storage_conversion.job_failed_short') }}</span>@if(!empty($t['step'])) ({{ $sc('job_step', $t['step']) }})@endif
                        @elseif(($t['operation'] ?? null) === 'job_retried')
                            {{-- the step was queued once more (the words of the "again" button are for the button only) --}}
                            {{ $stateText($t['to_state']) }}: <i class="fa fa-repeat" aria-hidden="true"></i>@if(!empty($t['step'])) {{ $sc('job_step', $t['step']) }}@endif
                        @elseif(($t['operation'] ?? null) === 'cells_repaired')
                            {{-- exment:storage-clean --repair (--take) wrote cells of rows: the state did not change --}}
                            {{ $stateText($t['to_state']) }}: {{ exmtrans('storage_conversion.cells_repaired_short') }}
                        @elseif(($t['operation'] ?? null) === 'late_rows_repaired')
                            {{-- rows saved in the old form while the table was converted (LateRows): the state did not change --}}
                            {{ $stateText($t['to_state']) }}: {{ exmtrans('storage_conversion.late_rows_repaired_short') }}
                        @else
                            {{ $stateText($t['from_state']) }} &rarr; {{ $stateText($t['to_state']) }}
                        @endif
                    </td>
                    <td>{{ $t['from_generation'] }} &rarr; {{ $t['to_generation'] }}</td></tr>
            @endforeach
            </tbody>
        </table></div>
    </div>
</div>
@endif
