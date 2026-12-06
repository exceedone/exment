{{-- The page of the people (HrApp, the HR pack made an application): personal data, as the viewer may read it --}}
@if(!isset($summary['people']) && !isset($summary['plans']))
<div class="box box-default" id="hr-app-none">
    <div class="box-body">
        <p>{{ exmtrans('hr_app.no_pack') }}</p>
    </div>
</div>
@else
<div class="row" id="hr-app-tiles">
    @if(isset($summary['people']))
    <div class="col-sm-3 col-xs-6"><div class="box box-default" data-hr-tile="count"><div class="box-body text-center">
        <div class="text-primary" style="font-size:24px;font-weight:600">{{ $summary['people']['count'] }}</div>
        <div class="text-muted">{{ exmtrans('hr_app.tiles.count') }}</div>
        <div class="small">{{ exmtrans('hr_app.states.leave') }} {{ $summary['people']['states']['leave'] }}</div>
    </div></div></div>
    @endif
    @if(isset($summary['plans']))
    <div class="col-sm-3 col-xs-6"><div class="box box-default" data-hr-tile="join"><div class="box-body text-center">
        <div class="text-success" style="font-size:24px;font-weight:600">{{ $summary['plans']['join'] }}</div>
        <div class="text-muted">{{ exmtrans('hr_app.tiles.join', ['days' => \Exceedone\Exment\Services\HrApp::PLAN_DAYS]) }}</div>
    </div></div></div>
    <div class="col-sm-3 col-xs-6"><div class="box box-default" data-hr-tile="leave"><div class="box-body text-center">
        <div class="text-muted" style="font-size:24px;font-weight:600">{{ $summary['plans']['leave'] }}</div>
        <div class="text-muted">{{ exmtrans('hr_app.tiles.leave', ['days' => \Exceedone\Exment\Services\HrApp::PLAN_DAYS]) }}</div>
    </div></div></div>
    @endif
    @if(isset($summary['people']) && count($summary['people']['due_columns']) > 0)
    <div class="col-sm-3 col-xs-6"><div class="box box-default" data-hr-tile="due"><div class="box-body text-center">
        <div class="text-warning" style="font-size:24px;font-weight:600">{{ $summary['people']['due_count'] }}</div>
        <div class="text-muted">{{ exmtrans('hr_app.tiles.due', ['days' => \Exceedone\Exment\Services\HrApp::SOON_DAYS]) }}</div>
    </div></div></div>
    @endif
</div>

@if(isset($summary['plans']))
<div class="box box-default" id="hr-app-plans">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('hr_app.plans_header', ['days' => \Exceedone\Exment\Services\HrApp::PLAN_DAYS]) }}</h3>
        <a href="{{ $summary['plans']['url'] }}" class="btn btn-default btn-xs" style="margin-left:8px">{{ exmtrans('hr_app.all_procedures') }}</a></div>
    <div class="box-body table-responsive">
        @if(count($summary['plans']['list']) === 0)
        <p class="text-muted">{{ exmtrans('hr_app.none') }}</p>
        @else
        <table class="table table-condensed">
            <thead><tr><th>{{ exmtrans('hr_app.scheduled_date') }}</th><th>{{ exmtrans('hr_app.type') }}</th><th>{{ exmtrans('hr_app.person') }}</th><th>{{ exmtrans('hr_app.status') }}</th><th>{{ exmtrans('hr_app.owner') }}</th></tr></thead>
            <tbody>
            @foreach($summary['plans']['list'] as $row)
                <tr data-hr-plan="{{ $row['id'] }}">
                    <td style="white-space:nowrap" class="{{ $row['late'] ? 'text-danger' : '' }}">{{ $row['date']->format('Y-m-d') }}</td>
                    <td>{{ $row['type_text'] }}</td>
                    <td><a href="{{ $row['url'] }}">{{ $row['name'] !== '' ? $row['name'] : '#' . $row['id'] }}</a></td>
                    <td>{{ $row['status_text'] }}</td><td>{{ $row['owner'] }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
        @endif
    </div>
</div>
@endif

@if(isset($summary['people']))
@if(count($summary['people']['due_columns']) > 0)
<div class="box box-default" id="hr-app-due">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('hr_app.due_header', ['days' => \Exceedone\Exment\Services\HrApp::SOON_DAYS]) }}</h3></div>
    <div class="box-body table-responsive">
        @if(count($summary['people']['due']) === 0)
        <p class="text-muted">{{ exmtrans('hr_app.none') }}</p>
        @else
        <table class="table table-condensed">
            <thead><tr><th>{{ exmtrans('hr_app.date') }}</th><th>{{ exmtrans('hr_app.kind') }}</th><th>{{ exmtrans('hr_app.person') }}</th><th>{{ exmtrans('hr_app.department') }}</th><th>{{ exmtrans('hr_app.detail') }}</th></tr></thead>
            <tbody>
            @foreach($summary['people']['due'] as $row)
                <tr data-hr-due="{{ $row['id'] }}-{{ $row['kind'] }}">
                    <td style="white-space:nowrap" class="{{ $row['late'] ? 'text-danger' : '' }}">{{ $row['date']->format('Y-m-d') }}</td>
                    <td>{{ exmtrans('hr_app.kinds.' . $row['kind']) }}</td>
                    <td><a href="{{ $row['url'] }}">{{ $row['name'] !== '' ? $row['name'] : '#' . $row['id'] }}</a></td>
                    <td>{{ $row['department'] }}</td><td>{{ $row['detail'] }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
        @endif
    </div>
</div>
@endif

<div class="row">
    <div class="col-md-6">
        <div class="box box-default" id="hr-app-departments">
            <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('hr_app.departments_header') }}</h3>
                <a href="{{ $summary['people']['url'] }}" class="btn btn-default btn-xs" style="margin-left:8px">{{ exmtrans('hr_app.all_people') }}</a></div>
            <div class="box-body table-responsive">
                @php($most = max(1, count($summary['people']['by_department']) > 0 ? max($summary['people']['by_department']) : 1))
                <table class="table table-condensed">
                    <tbody>
                    @foreach($summary['people']['by_department'] as $name => $n)
                        <tr data-hr-department="{{ $name }}"><td>{{ $name }}</td>
                            <td style="width:45%"><div role="img" aria-label="{{ $n }}" style="height:12px;background:var(--exm-ui-accent, #3c8dbc);width:{{ round($n / $most * 100, 1) }}%"></div></td>
                            <td style="width:4em;text-align:right">{{ $n }}</td></tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <div class="col-md-6">
        <div class="box box-default" id="hr-app-types">
            <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('hr_app.types_header') }}</h3></div>
            <div class="box-body table-responsive">
                <table class="table table-condensed">
                    <tbody>
                    @foreach($summary['people']['by_type'] as $name => $n)
                        <tr data-hr-type="{{ $name }}"><td>{{ $name }}</td><td style="width:4em;text-align:right">{{ $n }}</td></tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
<p class="help-block">{{ exmtrans('hr_app.help') }}</p>
@endif
@endif
