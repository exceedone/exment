{{-- The chain of the logs (ISS00150, stage 2). The keys and the places the copies go are never shown. --}}
<div class="box box-default" id="log-integrity-state">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('log_integrity.state') }}</h3></div>
    <div class="box-body">
        @if(!$hasKey)
            <div class="alert alert-warning" data-no-key="1">{{ exmtrans('log_integrity.no_key') }}</div>
        @endif
        <table class="table table-condensed" style="max-width:720px">
            <tr><th style="width:40%">{{ exmtrans('log_integrity.key') }}</th>
                <td data-key-state="{{ $hasKey ? 'yes' : 'no' }}">{{ $hasKey ? exmtrans('log_integrity.key_yes', ['count' => $keyCount]) : exmtrans('log_integrity.key_no') }}</td></tr>
            <tr><th>{{ exmtrans('log_integrity.forward') }}</th>
                <td data-forward="{{ $forward }}">{{ exmtrans('log_integrity.forwards.' . $forward) }}</td></tr>
            <tr><th>{{ exmtrans('log_integrity.verified_at') }}</th>
                <td>{{ $verified['at'] ?? exmtrans('log_integrity.never') }}</td></tr>
        </table>
        <p class="help-block">{{ exmtrans('log_integrity.help') }}</p>
        @if($forward === 'none')
            <p class="help-block" data-no-copies="1">{{ exmtrans('log_integrity.no_copies') }}</p>
        @elseif($forward === 'syslog')
            <p class="help-block">{{ exmtrans('log_integrity.syslog_udp') }}</p>
        @endif
    </div>
    @if($hasKey)
    <div class="box-footer">
        <form method="post" action="{{ admin_url('log_integrity/verify') }}">
            <input type="hidden" name="_token" value="{{ csrf_token() }}">
            <button type="submit" class="btn btn-default pull-right">{{ exmtrans('log_integrity.verify_now') }}</button>
        </form>
    </div>
    @endif
</div>

@if(!empty($verified['tables']))
<div class="box box-default" id="log-integrity-result">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('log_integrity.result') }}</h3>
        @if(!\Exceedone\Exment\Services\LogManagement\LogChain::clean($verified['tables']))
            <span class="label label-danger" data-clean="0">{{ exmtrans('log_integrity.not_clean') }}</span>
        @elseif(!($verified['complete'] ?? false))
            <span class="label label-warning" data-clean="partway">{{ exmtrans('log_integrity.partway', ['count' => number_format(collect($verified['tables'])->sum('left'))]) }}</span>
        @else
            <span class="label label-success" data-clean="1">{{ exmtrans('log_integrity.clean') }}</span>
        @endif
    </div>
    <div class="box-body table-responsive">
        <table class="table table-condensed">
            <thead><tr>
                <th>{{ exmtrans('log_integrity.columns.table') }}</th>
                <th>{{ exmtrans('log_integrity.columns.checked') }}</th>
                <th>{{ exmtrans('log_integrity.columns.changed') }}</th>
                <th>{{ exmtrans('log_integrity.columns.deleted') }}</th>
                <th>{{ exmtrans('log_integrity.columns.broken') }}</th>
                <th>{{ exmtrans('log_integrity.columns.no_key') }}</th>
                <th>{{ exmtrans('log_integrity.columns.unchained') }}</th>
                <th>{{ exmtrans('log_integrity.columns.cut_end') }}</th>
                <th>{{ exmtrans('log_integrity.columns.left') }}</th>
                <th>{{ exmtrans('log_integrity.columns.ids') }}</th>
            </tr></thead>
            <tbody>
            @foreach($verified['tables'] as $table => $r)
                <tr data-table="{{ $table }}">
                    <td>{{ exmtrans('log_management.types.' . (\Exceedone\Exment\Services\LogManagement\LogChain::tables()[$table]['type'] ?? $table)) }}</td>
                    <td>{{ number_format($r['checked'] ?? 0) }}</td>
                    <td>{{ number_format($r['n_changed'] ?? 0) }}</td>
                    <td>{{ number_format($r['n_deleted'] ?? 0) }}</td>
                    <td>{{ number_format($r['n_broken'] ?? 0) }}</td>
                    <td data-no-key-rows="{{ $r['n_no_key'] ?? 0 }}">{{ number_format($r['n_no_key'] ?? 0) }}</td>
                    <td data-unchained="{{ $r['n_unchained'] ?? 0 }}">{{ number_format($r['n_unchained'] ?? 0) }}</td>
                    <td>{{ ($r['cut_end'] ?? false) ? exmtrans('log_integrity.yes') : '-' }}</td>
                    <td>{{ ($r['complete'] ?? false) ? '-' : number_format($r['left'] ?? 0) }}</td>
                    <td>{{ implode(', ', array_slice(array_unique(array_merge($r['changed'] ?? [], $r['deleted'] ?? [], $r['broken'] ?? [], $r['unchained'] ?? [])), 0, 20)) }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
        <p class="help-block">{{ exmtrans('log_integrity.result_help') }}</p>
    </div>
</div>
@endif

<div class="box box-default" id="log-integrity-cuts">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('log_integrity.cuts') }}</h3></div>
    <div class="box-body table-responsive">
        <p class="help-block">{{ exmtrans('log_integrity.cuts_help') }}</p>
        <table class="table table-condensed">
            <thead><tr><th>{{ exmtrans('log_integrity.columns.when') }}</th><th>{{ exmtrans('log_integrity.columns.table') }}</th><th>{{ exmtrans('log_integrity.columns.upto') }}</th></tr></thead>
            <tbody>
            @foreach($cuts as $cut)
                <tr data-cut="{{ $cut->id }}"><td>{{ $cut->created_at }}</td>
                    <td>{{ exmtrans('log_management.types.' . (\Exceedone\Exment\Services\LogManagement\LogChain::tables()[$cut->table_name]['type'] ?? $cut->table_name)) }}</td><td>{{ $cut->upto_row_id }}</td></tr>
            @endforeach
            @if($cuts->isEmpty())
                <tr><td colspan="3">{{ exmtrans('log_integrity.no_cuts') }}</td></tr>
            @endif
            </tbody>
        </table>
    </div>
</div>
