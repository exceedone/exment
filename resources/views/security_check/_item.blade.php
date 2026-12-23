{{-- One item of the security check, checked (SecurityCheckController::item): shown in its column of the page --}}
@php
$set = $item->getResultClassSet();
$ok = $item->checkResult() == 'ok';
@endphp
<h4 class="require_item_header">
    <i class="fa {{ $set['fontawesome'] }}" aria-hidden="true" style="color: {{ $set['color'] }}"></i>
    {{ $item->getLabel() }}
</h4>
<p>{{ $item->getExplain() }}</p>
<p>{{ exmtrans('security_check.now') }} : <span class="bold">{{ $item->getResultText() }}</span></p>

@if(!$ok)
    <p class="text-warning">{{ $item->getMessage() }}</p>
    @if(!is_null($fixText = $item->getFixText()))
    <pre class="security_fix" style="white-space: pre-wrap;">{{ $fixText }}</pre>
    @endif
@endif

<div class="security_buttons">
    @if(!$ok && $item->canFix())
    <form method="post" action="{{ $fixUrl }}" style="display:inline" data-confirm="{{ exmtrans('security_check.fix_confirm') }}" onsubmit="return confirm(this.dataset.confirm);">
        <input type="hidden" name="_token" value="{{ csrf_token() }}">
        <input type="hidden" name="item" value="{{ $item->getKey() }}">
        <button type="submit" class="btn btn-sm btn-warning">{{ exmtrans('security_check.fix') }}</button>
    </form>
    @endif
    @if(!is_null($url = $item->getSettingUrl()))
    <a href="{{ $url }}" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-default">
        {{ exmtrans('system_require.check_setting') }}
    </a>
    @endif
</div>
