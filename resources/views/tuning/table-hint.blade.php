{{-- The hint of the table settings page (ISS03088): the performance advice suggests the regular columns for this table. CustomTableController::form, from PlainColumnEstimate::hintFor --}}
@php($gains = array_filter($estimate['operations'] ?? []))
<div class="alert alert-info" id="tuning-plain-hint" style="margin-bottom:10px">
    <i class="fa fa-info-circle"></i>
    {{ exmtrans('tuning.advice.table_hint', ['rows' => number_format(intval($estimate['rows'] ?? 0))]) }}
    @if(count($gains) > 0)
    {{ exmtrans('tuning.advice.table_hint_gain', ['operations' => implode(', ', array_map(function ($operation) use ($gains) { return exmtrans('tuning.advice.estimate_operation.' . $operation) . ' ' . \Exceedone\Exment\Services\Tuning\PlainColumnEstimate::speedupText($gains[$operation]['speedup']); }, array_keys($gains)))]) }}
    @endif
    <a href="{{ $estimate['advice_url'] }}">{{ exmtrans('tuning.advice.table_hint_link') }}</a>
</div>
