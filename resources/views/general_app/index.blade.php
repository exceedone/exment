{{-- The page of general affairs (GeneralApp, the general affairs pack made an application) --}}
@if(!isset($summary['bookings']) && !isset($summary['filings']) && !isset($summary['inspections']))
<div class="box box-default" id="general-app-none">
    <div class="box-body">
        <p>{{ exmtrans('general_app.no_pack') }}</p>
    </div>
</div>
@else
<div class="row" id="general-app-tiles">
    @if(isset($summary['bookings']))
    <div class="col-sm-3 col-xs-6"><div class="box box-default" data-general-tile="today"><div class="box-body text-center">
        <div class="text-primary" style="font-size:24px;font-weight:600">{{ $summary['bookings']['today'] }}</div>
        <div class="text-muted">{{ exmtrans('general_app.tiles.today') }}</div>
    </div></div></div>
    <div class="col-sm-3 col-xs-6"><div class="box box-default" data-general-tile="now"><div class="box-body text-center">
        <div class="text-info" style="font-size:24px;font-weight:600">{{ $summary['bookings']['now'] }}</div>
        <div class="text-muted">{{ exmtrans('general_app.tiles.now') }}</div>
        @if(isset($summary['bookings']['bookable']))<div class="small">{{ exmtrans('general_app.bookable', ['count' => $summary['bookings']['bookable']]) }}</div>@endif
    </div></div></div>
    @endif
    @if(isset($summary['filings']))
    <div class="col-sm-3 col-xs-6"><div class="box box-default" data-general-tile="soon"><div class="box-body text-center">
        <div class="text-warning" style="font-size:24px;font-weight:600">{{ $summary['filings']['soon'] }}</div>
        <div class="text-muted">{{ exmtrans('general_app.tiles.soon') }}</div>
    </div></div></div>
    <div class="col-sm-3 col-xs-6"><div class="box box-default" data-general-tile="late"><div class="box-body text-center">
        <div class="text-danger" style="font-size:24px;font-weight:600">{{ $summary['filings']['late'] }}</div>
        <div class="text-muted">{{ exmtrans('general_app.tiles.late') }}</div>
    </div></div></div>
    @endif
</div>

@if(isset($summary['filings']))
<div class="box box-default" id="general-app-filings">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('general_app.filings_header', ['days' => \Exceedone\Exment\Services\GeneralApp::FILING_DAYS]) }}</h3>
        <a href="{{ $summary['filings']['url'] }}" class="btn btn-default btn-xs" style="margin-left:8px">{{ exmtrans('general_app.all_filings') }}</a></div>
    <div class="box-body table-responsive">
        @if(count($summary['filings']['list']) === 0)
        <p class="text-muted">{{ exmtrans('general_app.none') }}</p>
        @else
        <table class="table table-condensed">
            <thead><tr><th>{{ exmtrans('general_app.due_date') }}</th><th>{{ exmtrans('general_app.filing') }}</th><th>{{ exmtrans('general_app.type') }}</th><th>{{ exmtrans('general_app.authority') }}</th><th>{{ exmtrans('general_app.status') }}</th><th>{{ exmtrans('general_app.owner') }}</th></tr></thead>
            <tbody>
            @foreach($summary['filings']['list'] as $row)
                <tr data-general-filing="{{ $row['id'] }}">
                    <td style="white-space:nowrap" class="{{ $row['late'] ? 'text-danger' : '' }}">{{ $row['date']->format('Y-m-d') }}</td>
                    <td><a href="{{ $row['url'] }}">{{ $row['name'] !== '' ? $row['name'] : '#' . $row['id'] }}</a></td>
                    <td>{{ $row['type'] }}</td><td>{{ $row['authority'] }}</td><td>{{ $row['status'] }}</td><td>{{ $row['owner'] }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
        @endif
    </div>
</div>
@endif

@if(isset($summary['inspections']))
<div class="box box-default" id="general-app-inspections">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('general_app.inspections_header', ['days' => \Exceedone\Exment\Services\GeneralApp::FILING_DAYS]) }}</h3>
        <a href="{{ $summary['inspections']['url'] }}" class="btn btn-default btn-xs" style="margin-left:8px">{{ exmtrans('general_app.all_inspections') }}</a></div>
    <div class="box-body table-responsive">
        @if(count($summary['inspections']['list']) === 0)
        <p class="text-muted">{{ exmtrans('general_app.none') }}</p>
        @else
        <table class="table table-condensed">
            <thead><tr><th>{{ exmtrans('general_app.next_date') }}</th><th>{{ exmtrans('general_app.inspection') }}</th><th>{{ exmtrans('general_app.target') }}</th><th>{{ exmtrans('general_app.cycle') }}</th><th>{{ exmtrans('general_app.owner') }}</th><th>{{ exmtrans('general_app.vendor') }}</th></tr></thead>
            <tbody>
            @foreach($summary['inspections']['list'] as $row)
                <tr data-general-inspection="{{ $row['id'] }}">
                    <td style="white-space:nowrap" class="{{ $row['late'] ? 'text-danger' : '' }}">{{ $row['date']->format('Y-m-d') }}</td>
                    <td><a href="{{ $row['url'] }}">{{ $row['title'] !== '' ? $row['title'] : '#' . $row['id'] }}</a></td>
                    <td>{{ $row['target'] }}</td><td>{{ $row['cycle'] }}</td><td>{{ $row['owner'] }}</td><td>{{ $row['vendor'] }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
        @endif
    </div>
</div>
@endif

@if(isset($summary['bookings']))
<div class="box box-default" id="general-app-bookings">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('general_app.bookings_header', ['days' => \Exceedone\Exment\Services\GeneralApp::BOOKING_DAYS]) }}</h3>
        <a href="{{ $summary['bookings']['url'] }}" class="btn btn-default btn-xs" style="margin-left:8px">{{ exmtrans('general_app.all_bookings') }}</a></div>
    <div class="box-body table-responsive">
        @if(count($summary['bookings']['list']) === 0)
        <p class="text-muted">{{ exmtrans('general_app.none') }}</p>
        @else
        <table class="table table-condensed">
            <thead><tr><th>{{ exmtrans('general_app.when') }}</th><th>{{ exmtrans('general_app.resource') }}</th><th>{{ exmtrans('general_app.title') }}</th><th>{{ exmtrans('general_app.booked_by') }}</th></tr></thead>
            <tbody>
            @foreach($summary['bookings']['list'] as $row)
                <tr data-general-booking="{{ $row['id'] }}" class="{{ $row['now'] ? 'info' : '' }}">
                    <td style="white-space:nowrap">{{ $row['start']->format('Y-m-d H:i') }} – {{ $row['end']->isSameDay($row['start']) ? $row['end']->format('H:i') : $row['end']->format('Y-m-d H:i') }}@if($row['now']) <span class="label label-info">{{ exmtrans('general_app.in_use') }}</span>@endif</td>
                    <td>{{ $row['resource'] }}</td>
                    <td><a href="{{ $row['url'] }}">{{ $row['title'] !== '' ? $row['title'] : '#' . $row['id'] }}</a></td>
                    <td>{{ $row['booked_by'] }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
        @endif
    </div>
</div>
@endif
<p class="help-block">{{ exmtrans('general_app.help') }}</p>
@endif
