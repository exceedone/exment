{{-- The reads and writes of the data (ISS00150, stage 3): DataAccessLogController --}}
<p>
    <a href="{{ $logUrl }}" class="btn btn-default btn-sm"><i class="fa fa-arrow-left" aria-hidden="true"></i> {{ exmtrans('log_management.header') }}</a>
</p>

<div class="box box-default" id="data-access-rows">
    <div class="box-header with-border">
        <h3 class="box-title">{{ exmtrans('data_access_log.header') }}</h3>
        <div class="box-tools"><a href="{{ $csvUrl }}" class="btn btn-default btn-sm" data-csv="1"><i class="fa fa-download" aria-hidden="true"></i> {{ exmtrans('data_access_log.csv_button') }}</a></div>
    </div>
    <div class="box-body">
        <form method="get" action="{{ $url }}" class="form-inline" style="margin-bottom:8px" pjax-container>
            <input type="text" class="form-control input-sm" name="from" value="{{ $filter['from'] }}" placeholder="YYYY-MM-DD HH:MM" aria-label="{{ exmtrans('log_management.filter.from') }}">
            ～
            <input type="text" class="form-control input-sm" name="to" value="{{ $filter['to'] }}" placeholder="YYYY-MM-DD HH:MM" aria-label="{{ exmtrans('log_management.filter.to') }}">
            <input type="text" class="form-control input-sm" name="user" value="{{ $filter['user'] }}" placeholder="{{ exmtrans('data_access_log.filter.user') }}">
            <select class="form-control input-sm" name="table" aria-label="{{ exmtrans('data_access_log.filter.table') }}">
                <option value="">{{ exmtrans('data_access_log.filter.all_tables') }}</option>
                @foreach($tables as $name => $label)
                    <option value="{{ $name }}" @if($filter['table'] === $name) selected @endif>{{ $label }}</option>
                @endforeach
            </select>
            <input type="text" class="form-control input-sm" name="record" value="{{ $filter['record'] }}" style="width:90px" placeholder="{{ exmtrans('data_access_log.filter.record') }}" aria-label="{{ exmtrans('data_access_log.filter.record') }}">
            <select class="form-control input-sm" name="kind" aria-label="{{ exmtrans('data_access_log.filter.kind') }}">
                <option value="">{{ exmtrans('data_access_log.filter.all_kinds') }}</option>
                @foreach($kinds as $kind)
                    <option value="{{ $kind }}" @if($filter['kind'] === $kind) selected @endif>{{ exmtrans('audit_report.data_kind.' . $kind) }}</option>
                @endforeach
            </select>
            <select class="form-control input-sm" name="via" aria-label="{{ exmtrans('data_access_log.filter.via') }}">
                <option value="">{{ exmtrans('data_access_log.filter.all_vias') }}</option>
                @foreach($vias as $via)
                    <option value="{{ $via }}" @if($filter['via'] === $via) selected @endif>{{ exmtrans('audit_report.via.' . $via) }}</option>
                @endforeach
            </select>
            <button type="submit" class="btn btn-default btn-sm"><i class="fa fa-search" aria-hidden="true"></i> {{ trans('admin.filter') }}</button>
        </form>
        <p class="text-muted small">{{ exmtrans('data_access_log.help') }}</p>
        <div class="table-responsive">
        <table class="table exm-wrap table-condensed table-striped">
            <thead>
                <tr>
                    <th>{{ exmtrans('log_management.column.datetime') }}</th>
                    <th>{{ exmtrans('data_access_log.column.what') }}</th>
                    <th>{{ exmtrans('data_access_log.column.via') }}</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
            @forelse($rows as $row)
                <tr data-data-access="{{ $row->id }}" data-kind="{{ $row->kind }}">
                    <td style="white-space:nowrap">{{ optional($row->created_at)->format('Y/m/d H:i:s') }}</td>
                    <td>{{ $sentence($row) }}@if($row->ip)<br><span class="text-muted small">{{ $ip($row->ip) }}</span>@endif</td>
                    <td class="small">{{ exmtrans('audit_report.via.' . $row->via) }}</td>
                    <td class="small" style="white-space:nowrap">
                        @if($link = $recordUrl($row))<a href="{{ $link }}">{{ exmtrans('data_access_log.open_record') }}</a>@endif
                        @if($link = $historyUrl($row)) · <a href="{{ $link }}" data-history="1">{{ exmtrans('data_access_log.history') }}</a>@endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="4" class="text-muted">{{ exmtrans('data_access_log.none') }}</td></tr>
            @endforelse
            </tbody>
        </table>
        </div>
        <div>
            @if($prevUrl) <a href="{{ $prevUrl }}" class="btn btn-default btn-sm">{{ exmtrans('data_access_log.prev') }}</a> @endif
            @if($nextUrl) <a href="{{ $nextUrl }}" class="btn btn-default btn-sm">{{ exmtrans('data_access_log.next') }}</a> @endif
        </div>
    </div>
</div>
