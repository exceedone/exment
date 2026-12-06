{{-- The amounts of a month as bars (ExpenseApp) --}}
@if(count($rows) === 0)
<p class="text-muted">{{ exmtrans('expense_app.none') }}</p>
@else
@php($most = max(1, max($rows)))
<table class="table table-condensed">
    <tbody>
    @foreach($rows as $name => $amount)
        <tr data-expense-{{ $key }}="{{ $name }}"><td>{{ $name }}</td>
            <td style="width:45%"><div role="img" aria-label="{{ number_format((float) $amount) }}" style="height:12px;background:var(--exm-ui-accent, #3c8dbc);width:{{ round($amount / $most * 100, 1) }}%"></div></td>
            <td style="width:8em;text-align:right">{{ number_format((float) $amount) }}</td></tr>
    @endforeach
    </tbody>
</table>
@endif
