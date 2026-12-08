{{-- The page of the expenses (ExpenseApp, the expenses of the request pack made an application) --}}
@php($money = fn ($v) => number_format((float) $v))
@if(!isset($summary))
<div class="box box-default" id="expense-app-none">
    <div class="box-body">
        <p>{{ exmtrans('expense_app.no_pack') }}</p>
    </div>
</div>
@else
<div class="row" id="expense-app-tiles">
    <div class="col-sm-3 col-xs-6"><div class="box box-default" data-expense-tile="month"><div class="box-body text-center">
        <div class="text-primary" style="font-size:24px;font-weight:600">{{ $money($summary['month_amount']) }}</div>
        <div class="text-muted">{{ exmtrans('expense_app.tiles.month', ['month' => $summary['month']]) }}</div>
        <div class="small">{{ exmtrans('expense_app.count', ['count' => $summary['month_count']]) }}</div>
    </div></div></div>
    <div class="col-sm-3 col-xs-6"><div class="box box-default" data-expense-tile="waiting"><div class="box-body text-center">
        <div class="text-warning" style="font-size:24px;font-weight:600">{{ $summary['waiting_count'] }}</div>
        <div class="text-muted">{{ exmtrans('expense_app.tiles.waiting') }}</div>
        <div class="small">{{ $money($summary['waiting_amount']) }}</div>
    </div></div></div>
</div>

<div class="box box-default" id="expense-app-waiting">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('expense_app.waiting_header') }}</h3>
        <a href="{{ $summary['url'] }}" class="btn btn-default btn-xs" style="margin-left:8px">{{ exmtrans('expense_app.all') }}</a></div>
    <div class="box-body table-responsive">
        @if(count($summary['waiting']) === 0)
        <p class="text-muted">{{ exmtrans('expense_app.none') }}</p>
        @else
        <table class="table table-condensed">
            <thead><tr><th>{{ exmtrans('expense_app.apply_date') }}</th><th>{{ exmtrans('expense_app.title') }}</th><th>{{ exmtrans('expense_app.applicant') }}</th>@if($summary['has_department'])<th>{{ exmtrans('expense_app.department') }}</th>@endif<th style="text-align:right">{{ exmtrans('expense_app.days') }}</th><th style="text-align:right">{{ exmtrans('expense_app.amount') }}</th></tr></thead>
            <tbody>
            @foreach($summary['waiting'] as $row)
                <tr data-expense-waiting="{{ $row['id'] }}">
                    <td style="white-space:nowrap">{{ isset($row['date']) ? $row['date']->format('Y-m-d') : '' }}</td>
                    <td><a href="{{ $row['url'] }}">{{ $row['title'] !== '' ? $row['title'] : '#' . $row['id'] }}</a></td>
                    <td>{{ $row['applicant'] }}</td>
                    @if($summary['has_department'])<td>{{ $row['department'] }}</td>@endif
                    <td style="text-align:right">{{ $row['days'] }}</td>
                    <td style="text-align:right">{{ $money($row['amount']) }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
        @endif
    </div>
</div>

<div class="row">
    @if($summary['has_department'])
    <div class="col-md-6">
        <div class="box box-default" id="expense-app-departments">
            <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('expense_app.departments_header', ['month' => $summary['month']]) }}</h3></div>
            <div class="box-body table-responsive">
                @include('exment::expense_app.bars', ['rows' => $summary['by_department'], 'key' => 'department'])
            </div>
        </div>
    </div>
    @endif
    @if(isset($summary['by_account']))
    <div class="col-md-6">
        <div class="box box-default" id="expense-app-accounts">
            <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('expense_app.accounts_header', ['month' => $summary['month']]) }}</h3></div>
            <div class="box-body table-responsive">
                @include('exment::expense_app.bars', ['rows' => $summary['by_account'], 'key' => 'account'])
            </div>
        </div>
    </div>
    @endif
</div>
<p class="help-block">{{ exmtrans('expense_app.help') }}</p>
@endif
