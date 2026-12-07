{{-- The performance advice (ISS03041): TuningController::advice, from Services\Tuning\TuningAdvice --}}
<div class="box box-default" id="tuning-advice">
    <div class="box-body">
        <p>{{ exmtrans('tuning.advice.explain', ['days' => $keepDays]) }}</p>
        @if(!$counted)
        <p class="text-muted" id="tuning-advice-not-counted">{{ exmtrans('tuning.advice.not_counted') }}</p>
        @endif
        <p><a href="{{ $tuningUrl }}">{{ exmtrans('tuning.advice.back') }}</a></p>
    </div>
</div>

{{-- the pages with the most time in all --}}
<div class="box box-default" id="tuning-advice-pages">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('tuning.advice.pages') }}</h3></div>
    <div class="box-body">
        <p class="text-muted">{{ exmtrans('tuning.advice.pages_help') }}</p>
        @if(count($slowPages) === 0)
        <p class="text-muted">{{ exmtrans('tuning.advice.none') }}</p>
        @else
        <table class="table table-condensed">
            <thead><tr>
                <th>{{ exmtrans('tuning.advice.page') }}</th>
                <th class="text-right">{{ exmtrans('tuning.advice.count') }}</th>
                <th class="text-right">{{ exmtrans('tuning.advice.avg') }}</th>
                <th class="text-right">{{ exmtrans('tuning.advice.p95') }}</th>
                <th class="text-right">{{ exmtrans('tuning.advice.queries') }}</th>
                <th class="text-right">{{ exmtrans('tuning.advice.total') }}</th>
            </tr></thead>
            <tbody>
                @foreach($slowPages as $row)
                <tr>
                    <td>{{ $row['route'] === '*' ? exmtrans('tuning.advice.others') : $row['route'] }}@if($row['table_name'] !== '') / {{ $row['table_name'] }}@endif @if($row['view_name'] !== '') / {{ $row['view_name'] }}@endif</td>
                    <td class="text-right">{{ number_format($row['count']) }}</td>
                    <td class="text-right">{{ number_format($row['avg_ms']) }} ms</td>
                    <td class="text-right">{{ isset($row['p95_ms']) ? '< ' . number_format($row['p95_ms']) . ' ms' : '> ' . number_format(last(\Exceedone\Exment\Services\Tuning\UsageMeter::BUCKETS)) . ' ms' }}</td>
                    <td class="text-right">{{ $row['avg_queries'] }}</td>
                    <td class="text-right">{{ number_format($row['total_ms'] / 1000, 1) }} s</td>
                </tr>
                @endforeach
            </tbody>
        </table>
        @endif
    </div>
</div>

{{-- the data not counted yet: the advice of the columns and the tables would say "none" --}}
@if(!$dataCounted)
<div class="box box-warning" id="tuning-advice-data-not-counted">
    <div class="box-body">
        <p class="fw-bold">{{ exmtrans('tuning.advice.data_not_counted') }}</p>
        <form method="post" action="{{ $actionUrl }}" style="display:inline">
            <input type="hidden" name="_token" value="{{ csrf_token() }}">
            <input type="hidden" name="action" value="{{ \Exceedone\Exment\Services\Tuning\TuningAdvice::ACTION_COUNT }}">
            <button type="submit" class="btn btn-sm btn-primary">{{ exmtrans('tuning.advice.count_button') }}</button>
        </form>
        <span class="text-muted" style="margin-left:8px">{{ exmtrans('tuning.advice.count_help') }}</span>
    </div>
</div>
@endif

{{-- the search index of the columns the views use --}}
<div class="box box-default" id="tuning-advice-indexes">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('tuning.advice.indexes') }}</h3></div>
    <div class="box-body">
        <p class="text-muted">{{ exmtrans('tuning.advice.indexes_help') }}</p>
        @if(!$dataCounted)
        <p class="text-muted">{{ exmtrans('tuning.advice.data_not_counted_short') }}</p>
        @elseif(count($indexes) === 0)
        <p class="text-muted">{{ exmtrans('tuning.advice.none') }}</p>
        @else
        <form method="post" action="{{ $actionUrl }}" data-confirm="{{ exmtrans('tuning.advice.indexes_confirm') }}" onsubmit="return window.confirm(this.dataset.confirm);">
            <input type="hidden" name="_token" value="{{ csrf_token() }}">
            <input type="hidden" name="action" value="{{ \Exceedone\Exment\Services\SystemRequire\Tuning\UnindexedColumnTuning::ACTION }}">
            <table class="table table-condensed">
                <thead><tr>
                    <th></th>
                    <th>{{ exmtrans('tuning.advice.column') }}</th>
                    <th>{{ exmtrans('tuning.advice.uses') }}</th>
                    <th class="text-right">{{ exmtrans('tuning.advice.rows') }}</th>
                    <th class="text-right">{{ exmtrans('tuning.advice.count') }}</th>
                    <th class="text-right">{{ exmtrans('tuning.advice.avg') }}</th>
                </tr></thead>
                <tbody>
                    @foreach($indexes as $row)
                    <tr data-column-id="{{ $row['id'] }}">
                        <td>@if($row['choosable'])<input type="checkbox" name="choices[]" value="{{ $row['id'] }}" checked>@endif</td>
                        <td>{{ $row['table'] }} / {{ $row['column'] }}</td>
                        <td>{{ implode(', ', array_map(function ($use) { return exmtrans('tuning.item.unindexed_columns.use.' . $use); }, $row['uses'])) }}</td>
                        <td class="text-right">{{ number_format($row['rows']) }}</td>
                        <td class="text-right">{{ number_format($row['count']) }}</td>
                        <td class="text-right">{{ $row['count'] > 0 ? number_format($row['avg_ms']) . ' ms' : '-' }}</td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
            <button type="submit" class="btn btn-sm btn-primary">{{ exmtrans('tuning.advice.indexes_button') }}</button>
        </form>
        @endif
    </div>
</div>

{{-- the data in regular columns --}}
<div class="box box-default" id="tuning-advice-regular-columns">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('tuning.advice.regular_columns') }}</h3></div>
    <div class="box-body">
        <p class="text-muted">{{ exmtrans('tuning.advice.regular_columns_help') }}</p>
        @if(!$dataCounted)
        <p class="text-muted">{{ exmtrans('tuning.advice.data_not_counted_short') }}</p>
        @elseif(count($regularColumns) === 0)
        <p class="text-muted">{{ exmtrans('tuning.advice.none') }}</p>
        @else
        <table class="table table-condensed">
            <thead><tr>
                <th>{{ exmtrans('tuning.advice.table') }}</th>
                <th class="text-right">{{ exmtrans('tuning.advice.rows') }}</th>
                <th class="text-right">{{ exmtrans('tuning.advice.count') }}</th>
                <th class="text-right">{{ exmtrans('tuning.advice.avg') }}</th>
            </tr></thead>
            <tbody>
                @foreach($regularColumns as $row)
                <tr>
                    <td>{{ $row['table'] }}</td>
                    <td class="text-right">{{ number_format($row['rows']) }}</td>
                    <td class="text-right">{{ number_format($row['count']) }}</td>
                    <td class="text-right">{{ $row['count'] > 0 ? number_format($row['avg_ms']) . ' ms' : '-' }}</td>
                </tr>
                @endforeach
            </tbody>
        </table>
        @endif
    </div>
</div>

{{-- the old data and the settings left as at first --}}
@foreach(['old_data' => $oldData, 'settings' => $settings] as $key => $rows)
<div class="box box-default" id="tuning-advice-{{ str_replace('_', '-', $key) }}">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('tuning.advice.' . $key) }}</h3></div>
    <div class="box-body">
        @if(count($rows) === 0)
        <p class="text-muted">{{ exmtrans('tuning.advice.none') }}</p>
        @else
        <table class="table table-condensed">
            <tbody>
                @foreach($rows as $row)
                <tr><th style="width: 30%;">{{ $row['label'] }}</th><td>{{ $row['text'] }}</td></tr>
                @endforeach
            </tbody>
        </table>
        <p><a href="{{ $tuningUrl }}">{{ exmtrans('tuning.advice.back') }}</a></p>
        @endif
    </div>
</div>
@endforeach
