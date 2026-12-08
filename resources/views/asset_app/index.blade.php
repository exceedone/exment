{{-- The page of the assets (AssetApp, the asset pack made an application) --}}
@php($money = fn ($v) => number_format((float) $v))
@if(!isset($summary['items']) && !isset($summary['lending']))
<div class="box box-default" id="asset-app-none">
    <div class="box-body">
        <p>{{ exmtrans('asset_app.no_pack') }}</p>
        <a href="{{ admin_url('template') }}" class="btn btn-default btn-sm">{{ exmtrans('asset_app.install') }}</a>
    </div>
</div>
@else
<div class="row" id="asset-app-tiles">
    @if(isset($summary['items']))
    <div class="col-sm-3 col-xs-6"><div class="box box-default" data-asset-tile="count"><div class="box-body text-center">
        <div class="text-primary" style="font-size:24px;font-weight:600">{{ $summary['items']['count'] }}</div>
        <div class="text-muted">{{ exmtrans('asset_app.tiles.count') }}</div>
        <div class="small">{{ exmtrans('asset_app.purchase', ['amount' => $money($summary['items']['amount'])]) }}</div>
    </div></div></div>
    @endif
    @if(isset($summary['lending']))
    <div class="col-sm-3 col-xs-6"><div class="box box-default" data-asset-tile="lent"><div class="box-body text-center">
        <div class="text-info" style="font-size:24px;font-weight:600">{{ $summary['lending']['out'] }}</div>
        <div class="text-muted">{{ exmtrans('asset_app.tiles.lent') }}</div>
    </div></div></div>
    <div class="col-sm-3 col-xs-6"><div class="box box-default" data-asset-tile="late"><div class="box-body text-center">
        <div class="text-danger" style="font-size:24px;font-weight:600">{{ $summary['lending']['late_count'] }}</div>
        <div class="text-muted">{{ exmtrans('asset_app.tiles.late') }}</div>
    </div></div></div>
    @endif
    @if(isset($summary['items']) && count($summary['items']['due_columns']) > 0)
    <div class="col-sm-3 col-xs-6"><div class="box box-default" data-asset-tile="due"><div class="box-body text-center">
        <div class="text-warning" style="font-size:24px;font-weight:600">{{ $summary['items']['due_count'] }}</div>
        <div class="text-muted">{{ exmtrans('asset_app.tiles.due', ['days' => \Exceedone\Exment\Services\AssetApp::SOON_DAYS]) }}</div>
    </div></div></div>
    @endif
</div>

@if(isset($summary['items']))
<div class="box box-default" id="asset-app-states">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('asset_app.states_header') }}</h3>
        <a href="{{ $summary['items']['url'] }}" class="btn btn-default btn-xs" style="margin-left:8px">{{ exmtrans('asset_app.all_items') }}</a></div>
    <div class="box-body">
        @foreach($summary['items']['states'] as $key => $n)
            <span class="label label-default" style="font-size:13px;margin-right:8px" data-asset-state="{{ $key }}">{{ exmtrans('asset_app.states.' . $key) }} {{ $n }}</span>
        @endforeach
    </div>
</div>

@if(count($summary['items']['due_columns']) > 0)
<div class="box box-default" id="asset-app-due">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('asset_app.due_header', ['days' => \Exceedone\Exment\Services\AssetApp::SOON_DAYS]) }}</h3></div>
    <div class="box-body table-responsive">
        @if(count($summary['items']['due']) === 0)
        <p class="text-muted">{{ exmtrans('asset_app.none') }}</p>
        @else
        <table class="table table-condensed">
            <thead><tr><th>{{ exmtrans('asset_app.date') }}</th><th>{{ exmtrans('asset_app.kind') }}</th><th>{{ exmtrans('asset_app.asset') }}</th><th>{{ exmtrans('asset_app.category') }}</th><th>{{ exmtrans('asset_app.location') }}</th></tr></thead>
            <tbody>
            @foreach($summary['items']['due'] as $row)
                <tr data-asset-due="{{ $row['id'] }}-{{ $row['kind'] }}">
                    <td style="white-space:nowrap" class="{{ $row['late'] ? 'text-danger' : '' }}">{{ $row['date']->format('Y-m-d') }}</td>
                    <td>{{ exmtrans('asset_app.kinds.' . $row['kind']) }}</td>
                    <td><a href="{{ $row['url'] }}">{{ $row['name'] }}</a></td>
                    <td>{{ $row['category'] }}</td><td>{{ $row['location'] }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
        @endif
    </div>
</div>
@endif
@endif

@if(isset($summary['lending']))
<div class="box box-default" id="asset-app-late">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('asset_app.late_header') }}</h3>
        <a href="{{ $summary['lending']['url'] }}" class="btn btn-default btn-xs" style="margin-left:8px">{{ exmtrans('asset_app.all_lending') }}</a></div>
    <div class="box-body table-responsive">
        @if(count($summary['lending']['late']) === 0)
        <p class="text-muted">{{ exmtrans('asset_app.none') }}</p>
        @else
        <table class="table table-condensed">
            <thead><tr><th>{{ exmtrans('asset_app.due_date') }}</th><th>{{ exmtrans('asset_app.asset') }}</th><th>{{ exmtrans('asset_app.borrower') }}</th><th>{{ exmtrans('asset_app.lend_date') }}</th><th style="text-align:right">{{ exmtrans('asset_app.days_late') }}</th></tr></thead>
            <tbody>
            @foreach($summary['lending']['late'] as $row)
                <tr data-asset-late="{{ $row['id'] }}">
                    <td style="white-space:nowrap" class="text-danger">{{ $row['date']->format('Y-m-d') }}</td>
                    <td><a href="{{ $row['url'] }}">{{ $row['asset'] !== '' ? $row['asset'] : '#' . $row['id'] }}</a></td>
                    <td>{{ $row['borrower'] }}</td>
                    <td style="white-space:nowrap">{{ isset($row['lend_date']) ? $row['lend_date']->format('Y-m-d') : '' }}</td>
                    <td style="text-align:right">{{ $row['days'] }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
        @endif
    </div>
</div>
@endif

@if(isset($summary['items']))
<div class="box box-default" id="asset-app-categories">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('asset_app.categories_header') }}</h3></div>
    <div class="box-body table-responsive">
        <table class="table table-condensed" style="max-width:640px">
            <thead><tr><th>{{ exmtrans('asset_app.category') }}</th><th style="text-align:right">{{ exmtrans('asset_app.count') }}</th><th style="text-align:right">{{ exmtrans('asset_app.amount') }}</th></tr></thead>
            <tbody>
            @foreach($summary['items']['by_category'] as $name => $row)
                <tr data-asset-category="{{ $name }}"><td>{{ $name }}</td><td style="text-align:right">{{ $row['count'] }}</td><td style="text-align:right">{{ $money($row['amount']) }}</td></tr>
            @endforeach
            <tr data-asset-total style="font-weight:600"><td>{{ exmtrans('asset_app.total') }}</td><td style="text-align:right">{{ $summary['items']['count'] }}</td><td style="text-align:right">{{ $money($summary['items']['amount']) }}</td></tr>
            </tbody>
        </table>
        <p class="help-block">{{ exmtrans('asset_app.help') }}</p>
    </div>
</div>
@endif
@endif
