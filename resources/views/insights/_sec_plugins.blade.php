{{-- A card of the security of the insights (InsightsController::securityCard): $sec has its data --}}
<div class="box card exm-in-card">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('insights.sec.plugins_keys') }}</h3><a class="exm-in-source" href="{{ $sec['plugins']['url'] }}">{{ exmtrans('insights.plugin') }}</a></div>
    <div class="box-body">
        <table class="exm-in-table"><tbody>
            <tr><td>{{ exmtrans('insights.sec.manual_plugins') }}</td><td class="num">{{ number_format(count($sec['plugins']['manual'])) }}</td></tr>
            @foreach (array_slice($sec['plugins']['manual'], 0, 8) as $p)
                <tr style="{{ $p['active'] ? '' : 'opacity:.55' }}"><td style="padding-left:18px" colspan="2">{{ $p['label'] }}</td></tr>
            @endforeach
            <tr><td><a href="{{ $sec['encryption']['url'] }}">{{ exmtrans('insights.sec.data_keys') }}</a></td>
                <td class="num"><span class="exm-in-light is-{{ !$sec['encryption']['configured'] ? 'warning' : ($sec['encryption']['unavailable'] ? 'ng' : 'ok') }}"></span>
                {{ !$sec['encryption']['configured'] ? exmtrans('insights.sec.keys_not_set') : exmtrans('insights.sec.keys_count', $sec['encryption']['keys']) }}</td></tr>
            @if ($sec['encryption']['keys'] > 1)
                <tr><td colspan="2" class="exm-in-help">{{ exmtrans('insights.sec.rotation') }}</td></tr>
            @endif
        </tbody></table>
        <p class="exm-in-help">{{ exmtrans('insights.sec.manual_plugins_help') }}</p>
    </div>
</div>
