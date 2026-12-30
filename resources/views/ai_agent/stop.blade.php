{{-- The stop of all of BYO AI (AiGuard): the button, or the red band and the button to resume --}}
@if (isset($stopped))
    <div class="alert alert-danger">
        <p><strong><i class="fa fa-stop-circle" aria-hidden="true"></i> {{ $texts['site_stopped'] ?? exmtrans('ai_guard.stop.site_stopped') }}</strong></p>
        <p>{{ $stopped }}</p>
        @if ($data_only ?? false)
        <p class="small">{{ $texts['stop_all_help'] }}</p>
        @endif
        <form method="POST" action="{{ $resume_url }}" style="display:inline" data-confirm="{{ $texts['resume_all_confirm'] ?? exmtrans('ai_guard.stop.resume_all_confirm') }}" onsubmit="return confirm(this.dataset.confirm);">
            {{ csrf_field() }}
            <button type="submit" class="btn btn-sm btn-default"><i class="fa fa-play" aria-hidden="true"></i> {{ $texts['resume_all'] ?? exmtrans('ai_guard.stop.resume_all') }}</button>
        </form>
    </div>
@else
    <div class="box box-danger">
        <div class="box-body">
            <form method="POST" action="{{ $stop_url }}" class="form-inline" data-confirm="{{ $texts['stop_all_confirm'] ?? exmtrans('ai_guard.stop.stop_all_confirm') }}" onsubmit="return confirm(this.dataset.confirm);">
                {{ csrf_field() }}
                <span class="help-block" style="margin:0 0 6px 0">{{ $texts['stop_all_help'] ?? exmtrans('ai_guard.stop.stop_all_help') }}</span>
                <input type="text" name="reason" class="form-control input-sm" maxlength="{{ $max }}" style="min-width:280px" placeholder="{{ exmtrans('ai_guard.stop.reason_placeholder') }}" aria-label="{{ exmtrans('ai_guard.stop.reason_placeholder') }}">
                <button type="submit" class="btn btn-sm btn-danger"><i class="fa fa-stop-circle" aria-hidden="true"></i> {{ $texts['stop_all'] ?? exmtrans('ai_guard.stop.stop_all') }}</button>
            </form>
        </div>
    </div>
@endif
