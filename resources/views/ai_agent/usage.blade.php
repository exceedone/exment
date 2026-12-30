{{-- How much data was given to AI (BYO AI, AiUsageController): never the data --}}
@php
    $fmt = fn ($n) => number_format(intval($n));
    $kb = fn ($n) => number_format(intval($n) / 1024, 1);
@endphp
<div class="box box-default">
    <div class="box-body">
        <p>
            <a href="{{ $prev }}" class="btn btn-sm btn-default" aria-label="{{ exmtrans('ai_usage.prev') }}"><i class="fa fa-chevron-left" aria-hidden="true"></i></a>
            <strong style="margin:0 8px">{{ $month }}</strong>
            <a href="{{ $next }}" class="btn btn-sm btn-default" aria-label="{{ exmtrans('ai_usage.next') }}"><i class="fa fa-chevron-right" aria-hidden="true"></i></a>
            <a href="{{ $csv }}" class="btn btn-sm btn-default pull-right" data-nopjax download data-ai-usage-csv><i class="fa fa-download" aria-hidden="true"></i> CSV</a>
            @if ($records)
                <a href="{{ admin_url('ai_usage/records') }}" class="btn btn-sm btn-default pull-right" style="margin-right:4px" data-ai-records-link><i class="fa fa-list" aria-hidden="true"></i> {{ exmtrans('byo_ai_security.records.open') }}</a>
            @endif
        </p>
        <p class="help-block">{{ exmtrans('ai_usage.help') }}</p>

        <h4>{{ exmtrans('ai_usage.today') }}</h4>
        <p>
            {{ exmtrans('ai_usage.calls') }}: {{ $fmt($today['calls']) }} ·
            {{ exmtrans('ai_usage.rows') }}: {{ $fmt($today['rows_sent']) }} ·
            KB: {{ $kb($today['bytes_sent']) }}
            @if (isset($site_percent))
                · {{ exmtrans('ai_usage.of_limit', ['percent' => $site_percent, 'mb' => intdiv($limit_site_bytes, 1048576)]) }}
            @endif
        </p>
        @if (isset($site_percent))
            <div class="progress" style="max-width:480px" role="progressbar" aria-valuenow="{{ $site_percent }}" aria-valuemin="0" aria-valuemax="100">
                <div class="progress-bar {{ $site_percent >= 100 ? 'progress-bar-danger' : ($site_percent >= 80 ? 'progress-bar-warning' : '') }}" style="width:{{ $site_percent }}%"></div>
            </div>
        @endif

        @php
            $lists = [
                'by_day' => array_map(fn ($r) => $r + ['name' => $r['key']], $days),
                'by_agent' => $agents,
                'by_user' => $users,
                'by_client' => array_map(fn ($r) => $r + ['name' => $r['key'] === '' ? '-' : $r['key']], $clients),
                'by_table' => $tables,
            ];
        @endphp
        @foreach ($lists as $title => $rows)
            <h4>{{ exmtrans('ai_usage.' . $title) }}</h4>
            @if (count($rows) === 0)
                <p class="help-block">{{ exmtrans('ai_usage.none') }}</p>
            @else
                <table class="table table-condensed table-striped" style="max-width:900px">
                    <thead><tr>
                        <th scope="col"></th>
                        <th scope="col" class="text-right">{{ exmtrans('ai_usage.calls') }}</th>
                        <th scope="col" class="text-right">{{ exmtrans('ai_usage.rows') }}</th>
                        <th scope="col" class="text-right">{{ exmtrans('ai_usage.values') }}</th>
                        <th scope="col" class="text-right">KB</th>
                        <th scope="col" class="text-right">{{ exmtrans('ai_usage.tokens') }}</th>
                        <th scope="col" class="text-right">{{ exmtrans('ai_usage.masked') }}</th>
                        <th scope="col" class="text-right">{{ exmtrans('ai_usage.flagged') }}</th>
                    </tr></thead>
                    <tbody>
                    @foreach ($rows as $row)
                        <tr>
                            <th scope="row">{{ $row['name'] }}</th>
                            <td class="text-right">{{ $fmt($row['calls']) }}</td>
                            <td class="text-right">{{ $fmt($row['rows_sent']) }}</td>
                            <td class="text-right">{{ $fmt($row['values_sent']) }}</td>
                            <td class="text-right">{{ $kb($row['bytes_sent']) }}</td>
                            <td class="text-right">{{ $fmt($row['input_tokens'] + $row['output_tokens']) }}</td>
                            <td class="text-right">{{ $fmt($row['masked']) }}</td>
                            <td class="text-right">{{ $fmt($row['flagged']) }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                    @if ($title === 'by_day' && count($total) > 0)
                        <tfoot><tr>
                            <th scope="row">{{ exmtrans('ai_usage.total') }}</th>
                            <td class="text-right">{{ $fmt($total[0]['calls']) }}</td>
                            <td class="text-right">{{ $fmt($total[0]['rows_sent']) }}</td>
                            <td class="text-right">{{ $fmt($total[0]['values_sent']) }}</td>
                            <td class="text-right">{{ $kb($total[0]['bytes_sent']) }}</td>
                            <td class="text-right">{{ $fmt($total[0]['input_tokens'] + $total[0]['output_tokens']) }}</td>
                            <td class="text-right">{{ $fmt($total[0]['masked']) }}</td>
                            <td class="text-right">{{ $fmt($total[0]['flagged']) }}</td>
                        </tr></tfoot>
                    @endif
                </table>
            @endif
        @endforeach
    </div>
</div>
