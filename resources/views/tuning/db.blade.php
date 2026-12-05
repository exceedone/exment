{{-- the upkeep of the database (ISS02989): DbMaintenance, the actions of TuningController::dbAction --}}
@php
    $mb = function ($bytes) { return number_format($bytes / 1024 / 1024, 1) . ' MB'; };
    $time = function ($seconds) { return $seconds < 60 ? exmtrans('tuning.db.seconds', ['count' => $seconds]) : exmtrans('tuning.db.minutes', ['count' => (int) ceil($seconds / 60)]); };
    $compactable = array_values(array_filter($db['tables'], function ($t) { return $t['compactable']; }));
    // the date of the statistics, when the database tells it (else no column)
    $stats = count(array_filter(array_column($db['tables'], 'analyzed_at'))) > 0;
@endphp
<div class="box box-default" id="tuning-db" data-driver="{{ $db['driver'] }}">
    <div class="box-header with-border">
        <h3 class="box-title">{{ exmtrans('tuning.db.header') }}</h3>
    </div>
    <div class="box-body">
        <p>{{ exmtrans('tuning.db.explain') }}</p>
        @if(!$db['backup'])
        <p class="text-warning" id="tuning-db-no-backup">{{ exmtrans('tuning.db.no_backup', ['days' => $db['backupDays']]) }}</p>
        @endif

        {{-- the tables, the biggest first --}}
        <table class="table table-condensed" style="max-width: 1100px;">
            <thead><tr>
                <th>{{ exmtrans('tuning.db.table') }}</th>
                <th class="text-right">{{ exmtrans('tuning.db.rows') }}</th>
                <th class="text-right">{{ exmtrans('tuning.db.size') }}</th>
                @if($db['driver'] !== 'sqlsrv')<th class="text-right">{{ exmtrans('tuning.db.free') }}</th>@endif
                @if($stats)<th>{{ exmtrans('tuning.db.analyzed_at') }}</th>@endif
                <th></th>
            </tr></thead>
            <tbody>
            @foreach($db['tables'] as $t)
                <tr data-db-table="{{ $t['name'] }}">
                    <td>{{ $t['label'] ?? $t['name'] }}@if(isset($t['label']))<div class="small text-muted">{{ $t['name'] }}</div>@endif</td>
                    <td class="text-right">{{ number_format($t['rows']) }}</td>
                    <td class="text-right">{{ $mb($t['bytes']) }}</td>
                    @if($db['driver'] !== 'sqlsrv')<td class="text-right">{{ $mb($t['free']) }}@if($t['compactable']) <span class="label label-warning" data-compactable="1">{{ exmtrans('tuning.db.compactable') }}</span>@endif</td>@endif
                    @if($stats)<td class="small">{{ $t['analyzed_at'] ?? '-' }}</td>@endif
                    <td style="white-space:nowrap">
                        {{-- compacting: only when pressed; the confirm says the table is copied and locked a moment, how long, how much space --}}
                        <form method="post" action="{{ admin_urls('tuning', 'action') }}" style="display:inline" class="tuning-db-optimize"
                            onsubmit="return window.confirm(this.dataset.confirm);"
                            data-confirm="{{ exmtrans('tuning.db.optimize_confirm', ['table' => $t['label'] ?? $t['name'], 'size' => $mb($t['bytes']), 'time' => $time($t['seconds']), 'needs' => $mb($t['bytes'])]) }}">
                            <input type="hidden" name="_token" value="{{ csrf_token() }}">
                            <input type="hidden" name="action" value="db_optimize">
                            <input type="hidden" name="table" value="{{ $t['name'] }}">
                            <input type="hidden" name="understood" value="1">
                            <button type="submit" class="btn btn-xs btn-default" @if(!$db['backup']) disabled title="{{ exmtrans('tuning.db.no_backup', ['days' => $db['backupDays']]) }}" @endif>{{ exmtrans('tuning.db.optimize') }}</button>
                        </form>
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
        <p class="small text-muted">{{ exmtrans('tuning.db.optimize_help') }}@if(isset($db['diskFree'])) {{ exmtrans('tuning.db.disk_free', ['free' => $mb($db['diskFree'])]) }}@else {{ exmtrans('tuning.db.disk_unknown') }}@endif</p>

        {{-- the statistics: light --}}
        <form method="post" action="{{ admin_urls('tuning', 'action') }}" id="tuning-db-analyze" style="margin-bottom:12px" onsubmit="return window.confirm(this.dataset.confirm);" data-confirm="{{ exmtrans('tuning.db.analyze_confirm') }}">
            <input type="hidden" name="_token" value="{{ csrf_token() }}">
            <input type="hidden" name="action" value="db_analyze">
            <button type="submit" class="btn btn-sm btn-primary">{{ exmtrans('tuning.db.analyze') }}</button>
            <span class="small text-muted">{{ exmtrans('tuning.db.analyze_help') }}</span>
        </form>

        {{-- the search indexes nothing used (MySQL 8) --}}
        @if(count($db['unused']) > 0)
        <div id="tuning-db-unused">
            <h4>{{ exmtrans('tuning.db.unused_header') }}</h4>
            <p class="small text-muted">{{ exmtrans('tuning.db.unused_help') }}</p>
            <ul>@foreach($db['unused'] as $u)<li>{{ $u['label'] ?? $u['table'] }} : {{ $u['index'] }}</li>@endforeach</ul>
        </div>
        @endif

        {{-- the plan: the hour an administrator chose --}}
        <form method="post" action="{{ admin_urls('tuning', 'action') }}" id="tuning-db-plan" class="form-inline" style="margin-top:12px">
            <input type="hidden" name="_token" value="{{ csrf_token() }}">
            <input type="hidden" name="action" value="db_plan">
            <h4>{{ exmtrans('tuning.db.plan_header') }}</h4>
            <p class="small text-muted">{{ exmtrans('tuning.db.plan_help') }}</p>
            <label>{{ exmtrans('tuning.db.plan_hour') }}
                <select name="hour" class="form-control input-sm">
                    <option value="">{{ exmtrans('tuning.db.plan_none') }}</option>
                    @for($h = 0; $h < 24; $h++)<option value="{{ $h }}" @if($db['plan']['hour'] === $h) selected @endif>{{ sprintf('%02d:15', $h) }}</option>@endfor
                </select>
            </label>
            <div class="checkbox"><label><input type="checkbox" name="analyze" value="1" @if($db['plan']['analyze']) checked @endif> {{ exmtrans('tuning.db.plan_analyze') }}</label></div>
            @foreach($compactable as $t)
            <div class="checkbox"><label><input type="checkbox" name="optimize[]" value="{{ $t['name'] }}" @if(in_array($t['name'], $db['plan']['optimize'], true)) checked @endif> {{ exmtrans('tuning.db.plan_optimize', ['table' => $t['label'] ?? $t['name'], 'time' => $time($t['seconds'])]) }}</label></div>
            @endforeach
            @foreach(array_diff($db['plan']['optimize'], array_column($compactable, 'name')) as $name)
            <div class="checkbox"><label><input type="checkbox" name="optimize[]" value="{{ $name }}" checked> {{ exmtrans('tuning.db.plan_optimize', ['table' => $name, 'time' => '-']) }}</label></div>
            @endforeach
            <div><button type="submit" class="btn btn-sm btn-default">{{ exmtrans('tuning.db.plan_save') }}</button></div>
        </form>

        {{-- what was done --}}
        @if(count($db['log']) > 0)
        <h4 style="margin-top:16px">{{ exmtrans('tuning.db.log_header') }}</h4>
        <table class="table table-condensed small" id="tuning-db-log" style="max-width: 900px;">
            <tbody>
            @foreach($db['log'] as $entry)
                <tr><td>{{ $entry['at'] ?? '' }}</td><td>{{ exmtrans('tuning.db.actions.' . ($entry['action'] ?? '')) }}</td><td>{{ implode(', ', array_slice((array) ($entry['tables'] ?? []), 0, 5)) }}@if(count((array) ($entry['tables'] ?? [])) > 5) …@endif</td><td>{{ exmtrans('tuning.db.by.' . ($entry['by'] ?? 'screen')) }}</td></tr>
            @endforeach
            </tbody>
        </table>
        @endif
    </div>
</div>
