{{-- A card of the security of the insights (InsightsController::securityCard): $sec has its data --}}
<div class="box card exm-in-card">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('insights.sec.logins') }}</h3><a class="exm-in-source" href="{{ $sec['logins']['url'] }}">{{ exmtrans('insights.source') }}</a></div>
    <div class="box-body">
        <table class="exm-in-table"><tbody>
            <tr><td>{{ exmtrans('insights.login_failure') }}</td><td class="num">{{ number_format($sec['logins']['failures']) }}</td></tr>
            <tr><td>{{ exmtrans('insights.login_lockout') }}</td><td class="num" style="{{ $sec['logins']['lockouts'] > 0 ? 'color:#d97706;font-weight:bold' : '' }}">{{ number_format($sec['logins']['lockouts']) }}</td></tr>
            <tr><td>{{ exmtrans('insights.sec.failure_ips') }}</td><td class="num">{{ number_format($sec['logins']['ips']) }}</td></tr>
            <tr><td>{{ exmtrans('insights.sec.new_places') }}</td><td class="num">{{ number_format($sec['logins']['new_places']) }}</td></tr>
        </tbody></table>
        @if ($perPerson && count($sec['logins']['names']) > 0)
            <table class="exm-in-table" style="margin-top:8px"><thead><tr><th>{{ exmtrans('insights.sec.names_tried') }}</th><th class="num">{{ exmtrans('insights.failures') }}</th></tr></thead><tbody>
            @foreach ($sec['logins']['names'] as $name => $count)
                <tr><td>{{ $name }}</td><td class="num">{{ number_format($count) }}</td></tr>
            @endforeach
            </tbody></table>
        @endif
        @if ($perPerson && count($sec['logins']['new_place_rows']) > 0)
            <table class="exm-in-table" style="margin-top:8px"><thead><tr><th>{{ exmtrans('insights.sec.new_places') }}</th><th>{{ exmtrans('insights.person') }}</th><th>IP</th></tr></thead><tbody>
            @foreach ($sec['logins']['new_place_rows'] as $r)
                <tr><td>{{ $r['created_at'] ?? '' }}</td><td>{{ $r['user_name'] ?? '' }}</td><td><code>{{ $r['ip'] ?? '' }}</code></td></tr>
            @endforeach
            </tbody></table>
        @endif
    </div>
</div>
