{{-- Failed mails and queue: MailQueueController --}}
@php
    $confirm = function ($text) { return json_encode(strval($text), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); };
    $workerLabel = ['ok' => 'label-success', 'stale' => 'label-danger', 'unknown' => 'label-warning', 'unused' => 'label-default'];
@endphp
<div class="box box-default" id="mail-queue-status">
    <div class="box-header with-border">
        <h3 class="box-title">{{ exmtrans('mail_queue.queue_header') }}</h3>
    </div>
    <div class="box-body">
        <table class="table exm-wrap table-condensed mail-queue-status-table" style="max-width: 720px;">
            <tbody>
                <tr>
                    <th style="width: 40%;">{{ exmtrans('mail_queue.connection') }}</th>
                    <td><code class="mail-queue-connection">QUEUE_CONNECTION={{ $connection }}</code>
                        @if($driver !== $connection)<small class="text-muted">({{ $driver }})</small>@endif
                        @if(!$queueUsed)
                        <br><small class="text-muted mail-queue-sync">{{ exmtrans('mail_queue.sync_help') }}</small>
                        @endif
                    </td>
                </tr>
                <tr>
                    <th>{{ exmtrans('mail_queue.pending') }}</th>
                    <td class="mail-queue-pending">{{ is_null($pending) ? exmtrans('mail_queue.unknown') : number_format($pending) }}</td>
                </tr>
                <tr>
                    <th>{{ exmtrans('mail_queue.failed_jobs') }}</th>
                    <td class="mail-queue-failed-count">{{ is_null($failedCount) ? exmtrans('mail_queue.failed_jobs_unavailable') : number_format($failedCount) }}</td>
                </tr>
                <tr>
                    <th>{{ exmtrans('mail_queue.worker') }}</th>
                    <td>
                        <span class="label {{ $workerLabel[$workerState] ?? 'label-default' }} mail-queue-worker-{{ $workerState }}">{{ exmtrans('mail_queue.worker_state.' . $workerState) }}</span>
                        @if(isset($lastHeartbeat))
                        <small class="text-muted">{{ exmtrans('mail_queue.last_heartbeat', ['last' => $lastHeartbeat]) }}</small>
                        @endif
                        @if($workerState === 'stale' || $workerState === 'unknown')
                        <br><small class="text-muted">{{ exmtrans('mail_queue.worker_help', ['minutes' => $staleMinutes]) }}</small>
                        <pre style="white-space: pre-wrap; margin: 4px 0 0;">{{ $workerCommand }}</pre>
                        @endif
                    </td>
                </tr>
            </tbody>
        </table>

        @if(count($failedJobs) > 0)
        <details class="mail-queue-failed-jobs">
            <summary>{{ exmtrans('mail_queue.failed_jobs_list', ['count' => count($failedJobs)]) }}</summary>
            <div class="table-responsive" style="margin-top: 8px;">
            <table class="table exm-wrap table-condensed table-hover">
                <thead>
                    <tr>
                        <th>{{ exmtrans('mail_queue.column.failed_at') }}</th>
                        <th>{{ exmtrans('mail_queue.column.job') }}</th>
                        <th>{{ exmtrans('mail_queue.column.queue') }}</th>
                        <th>{{ exmtrans('mail_queue.column.error') }}</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                @foreach($failedJobs as $job)
                    <tr class="mail-queue-failed-job" data-id="{{ $job['id'] }}">
                        <td style="white-space: nowrap;">{{ $local($job['failed_at']) }}</td>
                        <td><code>{{ $job['name'] }}</code></td>
                        <td>{{ $job['connection'] }} / {{ $job['queue'] }}</td>
                        <td><small>{{ $job['exception'] }}</small></td>
                        <td class="text-right" style="white-space: nowrap;">
                            <form method="post" action="{{ $retryUrl }}" style="display:inline" onsubmit="return window.confirm({{ $confirm(exmtrans('mail_queue.confirm_retry')) }});">
                                <input type="hidden" name="_token" value="{{ csrf_token() }}">
                                <input type="hidden" name="id" value="{{ $job['id'] }}">
                                <button type="submit" class="btn btn-xs btn-primary mail-queue-retry">{{ exmtrans('mail_queue.retry') }}</button>
                            </form>
                            <form method="post" action="{{ $forgetUrl }}" style="display:inline" onsubmit="return window.confirm({{ $confirm(exmtrans('mail_queue.confirm_forget')) }});">
                                <input type="hidden" name="_token" value="{{ csrf_token() }}">
                                <input type="hidden" name="id" value="{{ $job['id'] }}">
                                <button type="submit" class="btn btn-xs btn-default mail-queue-forget">{{ exmtrans('mail_queue.forget') }}</button>
                            </form>
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
            </div>
        </details>
        @endif
    </div>
</div>

<div class="box box-default" id="mail-queue-failed-mails">
    <div class="box-header with-border">
        <h3 class="box-title">{{ exmtrans('mail_queue.failed_mails_header') }}</h3>
    </div>
    <div class="box-body">
        <p class="text-muted">{{ exmtrans('mail_queue.failed_mails_help', ['days' => $keepDays]) }}</p>

        <form method="get" action="{{ $indexUrl }}" class="form-inline mail-queue-filter" style="margin-bottom: 10px;">
            <div class="form-group">
                <label for="mail-queue-from">{{ exmtrans('mail_queue.filter.period') }}</label>
                <input type="date" class="form-control input-sm" id="mail-queue-from" name="from" value="{{ $filters['from'] }}">
                ～
                <input type="date" class="form-control input-sm" id="mail-queue-to" name="to" value="{{ $filters['to'] }}" aria-label="{{ exmtrans('mail_queue.filter.period') }}">
            </div>
            <div class="form-group" style="margin-left: 10px;">
                <label for="mail-queue-template">{{ exmtrans('mail_queue.filter.template') }}</label>
                <select class="form-control input-sm" id="mail-queue-template" name="template">
                    <option value="">{{ exmtrans('mail_queue.filter.all') }}</option>
                    @foreach($templates as $id => $label)
                    <option value="{{ $id }}" @if(strval($filters['template']) === strval($id)) selected @endif>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <button type="submit" class="btn btn-sm btn-default">{{ exmtrans('mail_queue.filter.search') }}</button>
        </form>

        @if(count($rows) === 0)
            <p class="mail-queue-no-failed">{{ exmtrans('mail_queue.no_failed_mails') }}</p>
        @else
        <form method="post" action="{{ $resendUrl }}" class="mail-queue-resend-form" onsubmit="return window.confirm({{ $confirm(exmtrans('mail_queue.confirm_resend_selected')) }});">
            <input type="hidden" name="_token" value="{{ csrf_token() }}">
            <div class="table-responsive">
            <table class="table exm-wrap table-hover mail-queue-table">
                <thead>
                    <tr>
                        <th style="width: 1%;"><span class="sr-only">{{ exmtrans('mail_queue.select') }}</span></th>
                        <th>{{ exmtrans('mail_queue.column.datetime') }}</th>
                        <th>{{ exmtrans('mail_queue.column.to') }}</th>
                        <th>{{ exmtrans('mail_queue.column.subject') }}</th>
                        <th>{{ exmtrans('mail_queue.column.error') }}</th>
                        <th>{{ exmtrans('mail_queue.column.tries') }}</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                @foreach($rows as $row)
                    <tr class="mail-queue-row" data-id="{{ $row['id'] }}">
                        <td>
                            @if(is_null($row['reason']))
                            <input type="checkbox" name="ids[]" value="{{ $row['id'] }}" aria-label="{{ exmtrans('mail_queue.select') }}">
                            @endif
                        </td>
                        <td style="white-space: nowrap;">{{ $row['datetime'] }}</td>
                        <td class="mail-queue-to">{{ $row['to'] }}</td>
                        <td>
                            {{ $row['subject'] }}
                            @if($row['template'] !== '')
                            <br><small class="text-muted">{{ $row['template'] }}</small>
                            @endif
                        </td>
                        <td><small>{{ $row['error'] }}</small></td>
                        <td>{{ $row['tries'] ?? '-' }}</td>
                        <td class="text-right" style="white-space: nowrap;">
                            @if(is_null($row['reason']))
                            <button type="submit" name="id" value="{{ $row['id'] }}" class="btn btn-sm btn-primary mail-queue-resend" onclick="return window.confirm({{ $confirm(exmtrans('mail_queue.confirm_resend')) }}) ? (this.form.onsubmit = null, true) : false;">{{ exmtrans('mail_queue.resend') }}</button>
                            @elseif($row['reason'] === 'resent')
                            <span class="label label-success mail-queue-resent">{{ exmtrans('mail_queue.resent') }}</span><br>
                            <small class="text-muted">{{ exmtrans('mail_queue.resent_by', ['user' => $row['resent_by'], 'at' => $row['resent_at']]) }}</small>
                            @else
                            <button type="button" class="btn btn-sm btn-default" disabled title="{{ $row['reason_text'] }}">{{ exmtrans('mail_queue.resend') }}</button>
                            <br><small class="text-muted mail-queue-unavailable" style="white-space: normal; display: inline-block; max-width: 240px;">{{ $row['reason_text'] }}</small>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
            </div>
            <button type="submit" class="btn btn-sm btn-primary mail-queue-resend-selected">{{ exmtrans('mail_queue.resend_selected') }}</button>
            <span class="text-muted" style="margin-left: 10px;">{{ exmtrans('mail_queue.total', ['count' => $total]) }}</span>
            @if(isset($prevUrl) || isset($nextUrl))
            <span class="pull-right">
                @if(isset($prevUrl))<a href="{{ $prevUrl }}" class="btn btn-sm btn-default">&laquo;</a>@endif
                <span class="text-muted">{{ $page }} / {{ $pages }}</span>
                @if(isset($nextUrl))<a href="{{ $nextUrl }}" class="btn btn-sm btn-default">&raquo;</a>@endif
            </span>
            @endif
        </form>
        @endif
    </div>
</div>
