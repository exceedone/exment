{{-- A card of the security of the insights (InsightsController::securityCard): $sec has its data --}}
<div class="box card exm-in-card">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('insights.sec.backup') }}</h3><a class="exm-in-source" href="{{ $sec['backup']['url'] }}">{{ exmtrans('insights.sec.settings') }}</a></div>
    <div class="box-body">
        @php $b = $sec['backup']['last']; @endphp
        <table class="exm-in-table"><tbody>
            @if ($b)
                <tr><td>{{ exmtrans('insights.sec.backup_last') }}</td><td class="num"><span class="exm-in-light is-{{ $b['days'] !== null && $b['days'] > 7 ? 'warning' : 'ok' }}"></span> {{ $b['at'] }}</td></tr>
                <tr><td>{{ exmtrans('insights.sec.backup_db') }}</td><td class="num"><span class="exm-in-light is-{{ $b['database'] === null ? 'warning' : ($b['database'] ? 'ok' : 'ng') }}"></span>
                    {{ $b['database'] === null ? exmtrans('insights.sec.unknown') : ($b['database'] ? exmtrans('insights.sec.yes') : exmtrans('insights.sec.no')) }}</td></tr>
                @if (!is_null($b['size']))<tr><td>{{ exmtrans('insights.sec.size') }}</td><td class="num" data-size="{{ $b['size'] }}">{{ number_format($b['size'] / 1048576, 1) }} MB</td></tr>@endif
            @else
                <tr><td colspan="2"><span class="exm-in-light is-ng"></span> {{ exmtrans('insights.sec.backup_none') }}</td></tr>
            @endif
            @if ($sec['backup']['failed'])
                <tr><td>{{ exmtrans('insights.sec.backup_failed') }}</td><td class="num" style="color:#b91c1c">{{ $sec['backup']['failed']['at'] }}</td></tr>
                <tr><td colspan="2" class="exm-in-help">{{ $sec['backup']['failed']['message'] }}</td></tr>
            @endif
        </tbody></table>
        @if ($b && $b['database'] === false)
            <p class="exm-in-help" style="color:#b91c1c">{{ exmtrans('insights.sec.backup_db_help') }}</p>
        @endif
    </div>
</div>
