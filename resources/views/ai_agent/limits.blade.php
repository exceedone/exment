{{-- The daily limits of the data given to AI, while the page of the guard of BYO AI is off (AiUsageController) --}}
<div class="box box-default">
    <div class="box-body">
        <h4 style="margin-top:0">{{ exmtrans('ai_guard.limits.header') }}</h4>
        <p class="help-block">{{ exmtrans('ai_guard.limits.help') }}</p>
        <form method="POST" action="{{ $action }}" class="form-inline" data-ai-usage-limits>
            {{ csrf_field() }}
            @foreach (['limit_site_mb' => ['site_mb', 1000000], 'limit_user_rows' => ['user_rows', 100000000]] as $name => [$text, $max])
                <div class="form-group @if ($errors->has($name)) has-error @endif" style="margin-right:12px">
                    <label for="ai-usage-{{ $name }}">{{ exmtrans('ai_guard.limits.' . $text) }}</label>
                    <input type="number" id="ai-usage-{{ $name }}" name="{{ $name }}" class="form-control input-sm" min="0" max="{{ $max }}" required value="{{ old($name, $values[$name]) }}">
                    @if ($errors->has($name))
                        <span class="help-block">{{ $errors->first($name) }}</span>
                    @endif
                </div>
            @endforeach
            <button type="submit" class="btn btn-sm btn-primary">{{ trans('admin.save') }}</button>
        </form>
    </div>
</div>
