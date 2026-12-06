{{-- A card of the security of the insights (InsightsController::securityCard): $sec has its data --}}
<div class="box card exm-in-card">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('insights.sec.admins') }}</h3><a class="exm-in-source" href="{{ $sec['admins']['audit_url'] }}">{{ exmtrans('insights.source') }}</a></div>
    <div class="box-body">
        <table class="exm-in-table"><tbody>
            <tr><td><a href="{{ $sec['admins']['url'] }}">{{ exmtrans('insights.sec.admin_count') }}</a></td><td class="num">{{ number_format($sec['admins']['count']) }}</td></tr>
            <tr><td>{{ exmtrans('insights.sec.admin_changes') }}</td><td class="num" style="{{ $sec['admins']['changes'] > 0 ? 'color:#d97706;font-weight:bold' : '' }}">{{ number_format($sec['admins']['changes']) }}</td></tr>
        </tbody></table>
        @if ($perPerson && count($sec['admins']['change_rows']) > 0)
            <table class="exm-in-table" style="margin-top:8px"><thead><tr><th>{{ exmtrans('insights.sec.when') }}</th><th>{{ exmtrans('insights.sec.by') }}</th><th>{{ exmtrans('insights.sec.role_group') }}</th></tr></thead><tbody>
            @foreach ($sec['admins']['change_rows'] as $r)
                <tr><td>{{ $r['created_at'] ?? '' }}</td><td>{{ $r['changed_user'] ?? '' }}</td><td>{{ $r['role_group'] ?? '' }} <span class="exm-in-help">{{ $r['change'] ?? '' }}</span></td></tr>
            @endforeach
            </tbody></table>
        @endif
    </div>
</div>
