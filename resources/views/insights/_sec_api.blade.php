{{-- A card of the security of the insights (InsightsController::securityCard): $sec has its data --}}
<div class="box card exm-in-card">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('insights.sec.api') }}</h3><a class="exm-in-source" href="{{ $sec['api']['url'] }}">{{ exmtrans('insights.sec.settings') }}</a></div>
    <div class="box-body">
        <table class="exm-in-table"><tbody>
            <tr><td>{{ exmtrans('insights.sec.keys_active') }}</td><td class="num">{{ number_format($sec['api']['active']) }}</td></tr>
            <tr><td style="padding-left:18px">{{ exmtrans('insights.sec.keys_long') }}</td><td class="num">{{ number_format($sec['api']['marks']['long_expiry']) }}</td></tr>
            <tr><td style="padding-left:18px">{{ exmtrans('insights.sec.keys_any_ip') }}</td><td class="num">{{ number_format($sec['api']['marks']['any_ip']) }}</td></tr>
            <tr><td style="padding-left:18px">{{ exmtrans('insights.sec.keys_unused', \Exceedone\Exment\Services\Insights\InsightSecurity::UNUSED_DAYS) }}</td><td class="num">{{ number_format($sec['api']['marks']['unused']) }}</td></tr>
            <tr><td>{{ exmtrans('insights.api_key_refused') }}</td><td class="num">{{ number_format($sum($api['api_key_refused'])) }}</td></tr>
            <tr><td>{{ exmtrans('insights.sec.mcp_refused') }}</td><td class="num">{{ number_format($sec['api']['mcp_refused']) }}</td></tr>
            <tr><td>{{ exmtrans('insights.webhook_failed') }}</td><td class="num">{{ number_format($sum($delivery['webhook_failed'])) }}</td></tr>
        </tbody></table>
    </div>
</div>
