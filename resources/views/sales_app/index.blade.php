{{-- The page of the sales outlook (SalesApp, the sales pack made an application) --}}
@php($money = fn ($v) => number_format((float) $v))
@if(!isset($summary['deals']) && !isset($summary['orders']) && !isset($summary['invoices']))
<div class="box box-default" id="sales-app-none">
    <div class="box-body">
        <p>{{ exmtrans('sales_app.no_pack') }}</p>
        <a href="{{ admin_url('feature') }}" class="btn btn-default btn-sm">{{ exmtrans('sales_app.install') }}</a>
    </div>
</div>
@else
<div class="row" id="sales-app-tiles">
    @if(isset($summary['deals']))
    <div class="col-sm-3 col-xs-6"><div class="box box-default" data-sales-tile="open"><div class="box-body text-center">
        <div class="text-primary" style="font-size:24px;font-weight:600">{{ $summary['deals']['open_count'] }}</div>
        <div class="text-muted">{{ exmtrans('sales_app.tiles.open') }}</div>
        <div class="small">{{ exmtrans('sales_app.expected', ['amount' => $money($summary['deals']['open_amount'])]) }}</div>
    </div></div></div>
    @endif
    @if(isset($summary['orders']))
    <div class="col-sm-3 col-xs-6"><div class="box box-default" data-sales-tile="orders"><div class="box-body text-center">
        <div class="text-success" style="font-size:24px;font-weight:600">{{ $money($summary['orders']['month']) }}</div>
        <div class="text-muted">{{ exmtrans('sales_app.tiles.orders') }}</div>
    </div></div></div>
    @endif
    @if(isset($summary['invoices']))
    <div class="col-sm-3 col-xs-6"><div class="box box-default" data-sales-tile="unpaid"><div class="box-body text-center">
        <div class="text-warning" style="font-size:24px;font-weight:600">{{ $money($summary['invoices']['unpaid']) }}</div>
        <div class="text-muted">{{ exmtrans('sales_app.tiles.unpaid') }}</div>
    </div></div></div>
    <div class="col-sm-3 col-xs-6"><div class="box box-default" data-sales-tile="overdue"><div class="box-body text-center">
        <div class="text-danger" style="font-size:24px;font-weight:600">{{ $summary['invoices']['overdue_count'] }}</div>
        <div class="text-muted">{{ exmtrans('sales_app.tiles.overdue') }}</div>
        <div class="small">{{ $money($summary['invoices']['overdue_amount']) }}</div>
    </div></div></div>
    @endif
</div>

@if(isset($summary['deals']))
<div class="box box-default" id="sales-app-stages">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('sales_app.stages_header') }}</h3>
        <a href="{{ $summary['deals']['url'] }}" class="btn btn-default btn-xs" style="margin-left:8px">{{ exmtrans('sales_app.all_deals') }}</a></div>
    <div class="box-body table-responsive">
        @php($most = max(1, max(array_map(fn ($s) => $s['amount'], $summary['deals']['stages']))))
        <table class="table table-condensed" style="max-width:720px">
            <thead><tr><th>{{ exmtrans('sales_app.stage') }}</th><th style="text-align:right">{{ exmtrans('sales_app.count') }}</th><th style="text-align:right">{{ exmtrans('sales_app.expected_amount') }}</th><th style="width:40%"></th></tr></thead>
            <tbody>
            @foreach($summary['deals']['stages'] as $key => $stage)
                <tr data-sales-stage="{{ $key }}"><td>{{ $stage['label'] !== '' ? $stage['label'] : exmtrans('sales_app.stages.' . $key) }}</td><td style="text-align:right">{{ $stage['count'] }}</td><td style="text-align:right">{{ $money($stage['amount']) }}</td>
                    <td><div role="img" aria-label="{{ $money($stage['amount']) }}" style="height:12px;background:var(--exm-ui-accent, #3c8dbc);width:{{ round($stage['amount'] / $most * 100, 1) }}%"></div></td></tr>
            @endforeach
            <tr data-sales-stage="won" class="text-success"><td>{{ exmtrans('sales_app.won_month') }}</td><td style="text-align:right">{{ $summary['deals']['won_month']['count'] }}</td><td style="text-align:right">{{ $money($summary['deals']['won_month']['amount']) }}</td><td></td></tr>
            </tbody>
        </table>
    </div>
</div>

<div class="box box-default" id="sales-app-next">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('sales_app.next_header', ['days' => \Exceedone\Exment\Services\SalesApp::NEXT_DAYS]) }}</h3></div>
    <div class="box-body table-responsive">
        @if(count($summary['deals']['next']) === 0)
        <p class="text-muted">{{ exmtrans('sales_app.none') }}</p>
        @else
        <table class="table table-condensed">
            <thead><tr><th>{{ exmtrans('sales_app.next_action') }}</th><th>{{ exmtrans('sales_app.deal') }}</th><th>{{ exmtrans('sales_app.stage') }}</th><th>{{ exmtrans('sales_app.owner') }}</th><th style="text-align:right">{{ exmtrans('sales_app.expected_amount') }}</th></tr></thead>
            <tbody>
            @foreach($summary['deals']['next'] as $row)
                <tr data-sales-next="{{ $row['id'] }}">
                    <td style="white-space:nowrap" class="{{ $row['late'] ? 'text-danger' : '' }}">{{ $row['date']->format('Y-m-d') }}</td>
                    <td><a href="{{ $row['url'] }}">{{ $row['name'] }}</a></td>
                    <td>{{ $row['stage'] }}</td><td>{{ $row['owner'] }}</td>
                    <td style="text-align:right">{{ $money($row['amount']) }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
        @endif
    </div>
</div>
@endif

@if(isset($summary['invoices']))
<div class="box box-default" id="sales-app-overdue">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('sales_app.overdue_header') }}</h3>
        <a href="{{ $summary['invoices']['url'] }}" class="btn btn-default btn-xs" style="margin-left:8px">{{ exmtrans('sales_app.all_invoices') }}</a></div>
    <div class="box-body table-responsive">
        @if(count($summary['invoices']['overdue']) === 0)
        <p class="text-muted">{{ exmtrans('sales_app.none') }}</p>
        @else
        <table class="table table-condensed">
            <thead><tr><th>{{ exmtrans('sales_app.due_date') }}</th><th>{{ exmtrans('sales_app.invoice') }}</th><th>{{ exmtrans('sales_app.customer') }}</th><th style="text-align:right">{{ exmtrans('sales_app.days_late') }}</th><th style="text-align:right">{{ exmtrans('sales_app.amount') }}</th></tr></thead>
            <tbody>
            @foreach($summary['invoices']['overdue'] as $row)
                <tr data-sales-overdue="{{ $row['id'] }}">
                    <td style="white-space:nowrap" class="text-danger">{{ $row['date']->format('Y-m-d') }}</td>
                    <td><a href="{{ $row['url'] }}">{{ $row['name'] }}</a></td>
                    <td>{{ $row['customer'] }}</td>
                    <td style="text-align:right">{{ $row['days'] }}</td>
                    <td style="text-align:right">{{ $money($row['amount']) }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
        @endif
    </div>
</div>
@endif

@if(isset($summary['orders']))
<div class="box box-default" id="sales-app-orders">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('sales_app.orders_header', ['months' => \Exceedone\Exment\Services\SalesApp::MONTHS]) }}</h3>
        <a href="{{ $summary['orders']['url'] }}" class="btn btn-default btn-xs" style="margin-left:8px">{{ exmtrans('sales_app.all_orders') }}</a></div>
    <div class="box-body table-responsive">
        @php($most = max(1, max($summary['orders']['months'])))
        <table class="table table-condensed" style="max-width:720px">
            <tbody>
            @foreach($summary['orders']['months'] as $month => $total)
                <tr data-sales-month="{{ $month }}"><td style="width:7em">{{ $month }}</td>
                    <td><div role="img" aria-label="{{ $money($total) }}" style="height:12px;background:var(--exm-ui-accent, #3c8dbc);width:{{ round($total / $most * 100, 1) }}%;min-width:{{ $total > 0 ? '2px' : '0' }}"></div></td>
                    <td style="width:9em;text-align:right">{{ $money($total) }}</td></tr>
            @endforeach
            </tbody>
        </table>
        <p class="help-block">{{ exmtrans('sales_app.help') }}</p>
    </div>
</div>
@endif
@endif
