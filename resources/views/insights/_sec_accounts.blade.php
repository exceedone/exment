{{-- A card of the security of the insights (InsightsController::securityCard): $sec has its data --}}
<div class="box card exm-in-card">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('insights.sec.accounts') }}</h3><a class="exm-in-source" href="{{ $sec['accounts']['url'] }}">{{ exmtrans('insights.sec.settings') }}</a></div>
    <div class="box-body">
        <table class="exm-in-table"><tbody>
            <tr><td>{{ exmtrans('insights.sec.two_factor') }}</td><td class="num"><span class="exm-in-light is-{{ $sec['accounts']['two_factor'] ? 'ok' : 'warning' }}"></span> {{ $sec['accounts']['two_factor'] ? exmtrans('insights.sec.on') : exmtrans('insights.sec.off') }}</td></tr>
            @foreach ($sec['accounts']['mfa'] as $text => $count)
                <tr><td style="padding-left:18px">{{ $text }}</td><td class="num">{{ number_format($count) }}</td></tr>
            @endforeach
            <tr><td>{{ exmtrans('insights.sec.never_changed') }}</td><td class="num">{{ number_format($sec['accounts']['never_changed']) }} / {{ number_format($sec['accounts']['password_users']) }}</td></tr>
            @if ($sec['accounts']['expiration_days'] > 0)
                <tr><td>{{ exmtrans('insights.sec.expired', $sec['accounts']['expiration_days']) }}</td><td class="num" style="{{ $sec['accounts']['expired'] > 0 ? 'color:#d97706;font-weight:bold' : '' }}">{{ number_format($sec['accounts']['expired']) }}</td></tr>
            @else
                <tr><td colspan="2" class="exm-in-help">{{ exmtrans('insights.sec.no_expiration') }}</td></tr>
            @endif
        </tbody></table>
    </div>
</div>
