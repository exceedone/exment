{{-- The page of the contracts (ContractApp, the contract pack made an application) --}}
@if(!isset($table))
<div class="box box-default" id="contract-app-none">
    <div class="box-body">
        <p>{{ exmtrans('contract_app.no_pack') }}</p>
        <a href="{{ admin_url('template') }}" class="btn btn-default btn-sm">{{ exmtrans('contract_app.install') }}</a>
    </div>
</div>
@else
@php($money = fn ($v) => number_format((float) $v))
<div class="row" id="contract-app-tiles">
    @foreach([['in_force', 'fa-check-circle', 'text-primary'], ['end_30', 'fa-hourglass-end', 'text-danger'], ['end_90', 'fa-calendar', 'text-warning'], ['notice_soon', 'fa-bell', 'text-danger']] as [$key, $icon, $color])
    <div class="col-sm-3 col-xs-6">
        <div class="box box-default" data-contract-tile="{{ $key }}">
            <div class="box-body text-center">
                <div class="{{ $color }}" style="font-size:28px;font-weight:600">{{ $summary[$key] }}</div>
                <div class="text-muted"><i class="fa {{ $icon }}" aria-hidden="true"></i> {{ exmtrans('contract_app.tiles.' . $key) }}</div>
            </div>
        </div>
    </div>
    @endforeach
</div>

<div class="box box-default" id="contract-app-notices">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('contract_app.notices_header', ['days' => \Exceedone\Exment\Services\ContractApp::NOTICE_DAYS]) }}</h3></div>
    <div class="box-body table-responsive">
        @if(count($summary['notices']) === 0)
        <p class="text-muted">{{ exmtrans('contract_app.none') }}</p>
        @else
        <table class="table table-condensed">
            <thead><tr><th>{{ exmtrans('contract_app.notice_by') }}</th><th>{{ exmtrans('contract_app.contract') }}</th><th>{{ exmtrans('contract_app.partner') }}</th><th>{{ exmtrans('contract_app.end_date') }}</th><th>{{ exmtrans('contract_app.auto_renewal') }}</th></tr></thead>
            <tbody>
            @foreach($summary['notices'] as $row)
                <tr data-contract-notice="{{ $row['id'] }}">
                    <td class="{{ !empty($row['notice_late']) ? 'text-danger' : '' }}" style="white-space:nowrap">{{ $row['notice_by']->format('Y-m-d') }}</td>
                    <td><a href="{{ $row['url'] }}">{{ $row['contract_no'] }} {{ $row['title'] }}</a></td>
                    <td>{{ $row['partner'] }}</td>
                    <td style="white-space:nowrap">{{ $row['end_date']->format('Y-m-d') }}</td>
                    <td>{{ $row['auto_renewal'] ? exmtrans('contract_app.yes') : '' }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
        @endif
    </div>
</div>

<div class="box box-default" id="contract-app-ending">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('contract_app.ending_header', ['days' => \Exceedone\Exment\Services\ContractApp::SOON_DAYS]) }}</h3>
        <a href="{{ admin_url('data/' . $table->table_name) }}" class="btn btn-default btn-xs" style="margin-left:8px">{{ exmtrans('contract_app.all') }}</a></div>
    <div class="box-body table-responsive">
        @if(count($summary['ending']) === 0)
        <p class="text-muted">{{ exmtrans('contract_app.none') }}</p>
        @else
        <table class="table table-condensed">
            <thead><tr><th>{{ exmtrans('contract_app.end_date') }}</th><th>{{ exmtrans('contract_app.contract') }}</th><th>{{ exmtrans('contract_app.partner') }}</th><th>{{ exmtrans('contract_app.type') }}</th><th>{{ exmtrans('contract_app.status') }}</th><th>{{ exmtrans('contract_app.auto_renewal') }}</th><th style="text-align:right">{{ exmtrans('contract_app.amount') }}</th></tr></thead>
            <tbody>
            @foreach($summary['ending'] as $row)
                <tr data-contract-ending="{{ $row['id'] }}">
                    <td style="white-space:nowrap">{{ $row['end_date']->format('Y-m-d') }}</td>
                    <td><a href="{{ $row['url'] }}">{{ $row['contract_no'] }} {{ $row['title'] }}</a></td>
                    <td>{{ $row['partner'] }}</td>
                    <td>{{ $row['type_text'] }}</td>
                    <td>{{ $row['status_text'] }}</td>
                    <td>{{ $row['auto_renewal'] ? exmtrans('contract_app.yes') : '' }}</td>
                    <td style="text-align:right">{{ $money($row['amount']) }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
        @endif
    </div>
</div>

<div class="box box-default" id="contract-app-amounts">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('contract_app.amounts_header') }}</h3></div>
    <div class="box-body table-responsive">
        <table class="table table-condensed" style="max-width:560px">
            <thead><tr><th>{{ exmtrans('contract_app.type') }}</th><th style="text-align:right">{{ exmtrans('contract_app.count') }}</th><th style="text-align:right">{{ exmtrans('contract_app.amount') }}</th></tr></thead>
            <tbody>
            @foreach($summary['by_type'] as $type => $sum)
                <tr data-contract-type="{{ $type }}"><td>{{ $type }}</td><td style="text-align:right">{{ $sum['count'] }}</td><td style="text-align:right">{{ $money($sum['amount']) }}</td></tr>
            @endforeach
            <tr style="font-weight:600" data-contract-total><td>{{ exmtrans('contract_app.total') }}</td><td style="text-align:right">{{ $summary['in_force'] }}</td><td style="text-align:right">{{ $money($summary['amount']) }}</td></tr>
            </tbody>
        </table>
        <p class="help-block">{{ exmtrans('contract_app.help') }}</p>
    </div>
</div>
@endif
