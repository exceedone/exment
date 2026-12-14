{{-- The access by country (ISS00103). --}}
@if($disabledByServer)
    <div class="alert alert-warning" data-disabled-by-server="1">{{ exmtrans('country_filter.disabled_by_server') }}</div>
@endif
@if($trustsEveryProxy)
    <div class="alert alert-danger" data-trusts-every-proxy="1">{{ exmtrans('country_filter.trusts_every_proxy') }}</div>
@endif
@if($inside)
    <div class="alert alert-warning" data-inside="1">{{ exmtrans('country_filter.inside_ip', ['ip' => $ip]) }}</div>
@endif
@if(!$hasData)
    <div class="alert alert-warning" data-no-data="1">{{ exmtrans('country_filter.no_data') }}</div>
@endif

<div class="box box-default" id="country-filter-state">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('country_filter.state') }}</h3></div>
    <div class="box-body">
        <table class="table table-condensed" style="max-width:720px">
            <tr><th style="width:40%">{{ exmtrans('country_filter.now') }}</th>
                <td data-active="{{ $active ? 1 : 0 }}">{{ $active ? exmtrans('country_filter.active') : exmtrans('country_filter.inactive') }}</td></tr>
            <tr><th>{{ exmtrans('country_filter.your_ip') }}</th>
                <td data-mine="{{ $mine ?? '' }}">{{ $ip }} — {{ $mineLabel ?? exmtrans('country_filter.unknown_country') }}</td></tr>
            <tr><th>{{ exmtrans('country_filter.data') }}</th>
                <td data-made-at="{{ $meta['made_at'] ?? '' }}">{{ $madeAt ?? '-' }} ({{ number_format($meta['v4']) }} / {{ number_format($meta['v6']) }})
                    @if($failures > 0)<br><span class="text-danger">{{ exmtrans('country_filter.failures', ['days' => $failures]) }}</span>@endif</td></tr>
            <tr><th>{{ exmtrans('country_filter.blocked_today') }}</th><td data-blocked="{{ $blockedToday }}">{{ number_format($blockedToday) }}</td></tr>
            <tr><th>{{ exmtrans('country_filter.checked_last') }}</th>
                <td id="country-filter-checks">@forelse($checks as $i => $check)
                    <div @if($i > 0) class="small text-muted" @endif data-check-data="{{ $check['data'] }}">{{ $check['at'] }} — {{ exmtrans('country_filter.checks.data.' . $check['data']) }}@if(($check['htaccess'] ?? null) === 'written') ・ {{ exmtrans('country_filter.checks.htaccess_written') }}@elseif(!empty($check['htaccess']) && $check['htaccess'] !== 'same' && $check['htaccess'] !== 'removed') ・ <span class="text-danger">{{ exmtrans('country_filter.checks.htaccess_problem') }}</span>@endif</div>
                @empty
                    {{ exmtrans('country_filter.checks.none') }}
                @endforelse</td></tr>
        </table>
        <p class="help-block">{{ exmtrans('country_filter.data_help') }}</p>
        <p class="help-block">{{ exmtrans('country_filter.error_help') }}</p>
        <form method="post" action="{{ admin_url('country_filter/update') }}">
            <input type="hidden" name="_token" value="{{ csrf_token() }}">
            <button type="submit" class="btn btn-default btn-sm">{{ exmtrans('country_filter.update_now') }}</button>
        </form>
    </div>
</div>

<div class="box box-default" id="country-filter-settings">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('country_filter.settings') }}</h3></div>
    <form method="post" action="{{ admin_url('country_filter') }}" class="form-horizontal">
        <input type="hidden" name="_token" value="{{ csrf_token() }}">
        <div class="box-body">
            @if($errors->any())
                <div class="alert alert-danger" data-errors="1">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>
            @endif
            <div class="form-group row"><div class="col-sm-offset-3 col-sm-9">
                <label class="checkbox-inline"><input type="checkbox" name="on" value="1" @if(old('on', $settings['on'])) checked @endif> {{ exmtrans('country_filter.fields.on') }}</label>
            </div></div>
            <div class="form-group row"><label class="col-sm-3 control-label">{{ exmtrans('country_filter.fields.countries') }}</label>
                <div class="col-sm-9" id="country-filter-countries">
                    {{-- searched by the name or the code (select2); the codes are what is saved --}}
                    {{-- above the field: the list of select2 opens below it and would hide them --}}
                    <div style="margin-bottom:6px">
                        <button type="button" class="btn btn-default btn-sm" data-countries-only="JP">{{ exmtrans('country_filter.fields.countries_only', ['name' => $japan]) }}</button>
                        <button type="button" class="btn btn-default btn-sm" data-countries-clear="1">{{ exmtrans('country_filter.fields.countries_clear') }}</button>
                    </div>
                    <select name="countries[]" multiple class="form-control" style="min-height:160px" data-countries="1"
                        data-placeholder="{{ exmtrans('country_filter.fields.countries_placeholder') }}" data-no-result="{{ exmtrans('country_filter.fields.countries_no_result') }}">
                        @foreach($countries as $code => $label)
                            <option value="{{ $code }}" @if(in_array($code, (array)old('countries', $settings['countries']), true)) selected @endif>{{ $label }}</option>
                        @endforeach
                    </select>
                    <p class="help-block">{{ exmtrans('country_filter.fields.countries_help') }}</p>
                    @if(!$hasData)
                    <p class="help-block text-warning" data-countries-no-data="1">{{ exmtrans('country_filter.fields.countries_no_data', ['button' => exmtrans('country_filter.update_now')]) }}</p>
                    @endif
                </div></div>
            <div class="form-group row"><div class="col-sm-offset-3 col-sm-9">
                <label class="checkbox-inline"><input type="checkbox" name="unknown" value="1" @if(old('unknown', $settings['unknown'])) checked @endif> {{ exmtrans('country_filter.fields.unknown') }}</label>
            </div></div>
            <div class="form-group row"><label class="col-sm-3 control-label">{{ exmtrans('country_filter.fields.ips') }}</label>
                <div class="col-sm-9"><textarea name="ips" rows="4" class="form-control">{{ old('ips', $settings['ips']) }}</textarea>
                    <p class="help-block">{{ exmtrans('country_filter.fields.ips_help') }}</p>
                    @if(count($ownRules) > 0)
                    <ul class="list-unstyled small" id="country-filter-seen">
                        @foreach($ownRules as $rule)
                        @php($row = $seen[$rule] ?? null)
                        <li data-seen-rule="{{ $rule }}">{{ $rule }} — @if(isset($row['last'])){{ exmtrans('country_filter.seen_last', ['date' => $row['last']]) }}@elseif(isset($row['first'])){{ exmtrans('country_filter.seen_never', ['date' => $row['first']]) }}@else{{ exmtrans('country_filter.seen_unknown') }}@endif</li>
                        @endforeach
                    </ul>
                    <p class="help-block small">{{ exmtrans('country_filter.seen_help', ['days' => \Exceedone\Exment\Services\CountryFilter\CountryFilterChecks::UNSEEN_DAYS]) }}</p>
                    @endif</div></div>
            <div class="form-group row"><label class="col-sm-3 control-label">{{ exmtrans('country_filter.fields.scope') }}</label>
                <div class="col-sm-9"><select name="scope" class="form-control" style="max-width:360px">
                    @foreach(\Exceedone\Exment\Services\CountryFilter\CountryFilter::SCOPES as $scope)
                        <option value="{{ $scope }}" @if(old('scope', $settings['scope']) === $scope) selected @endif>{{ exmtrans('country_filter.scopes.' . $scope) }}</option>
                    @endforeach
                </select></div></div>
            <div class="form-group row"><label class="col-sm-3 control-label">{{ exmtrans('country_filter.htaccess.target') }}</label>
                <div class="col-sm-9"><select name="target" class="form-control" style="max-width:360px" data-target="1">
                    @foreach(\Exceedone\Exment\Services\CountryFilter\CountryFilter::TARGETS as $target)
                        <option value="{{ $target }}" @if(old('target', $settings['target']) === $target) selected @endif @if($target === 'htaccess' && !$apache) disabled @endif>{{ exmtrans('country_filter.htaccess.targets.' . $target) }}</option>
                    @endforeach
                </select>
                <p class="help-block">{{ exmtrans('country_filter.htaccess.target_help') }}</p>
                @if(!$apache)<p class="help-block" data-not-apache="1">{{ exmtrans('country_filter.htaccess.not_apache') }}</p>@endif
                @if($settings['target'] === 'htaccess' && !$htaccessCanSay)<p class="help-block text-warning" data-cannot-say="1">{{ exmtrans('country_filter.htaccess.cannot_say') }}</p>@endif
                @if(!empty($htaccess['at']))<p class="help-block" data-htaccess="{{ $htaccess['message'] ?? '' }}">{{ exmtrans('country_filter.htaccess.last', ['at' => $htaccess['at'], 'lines' => number_format(intval($htaccess['lines'] ?? 0))]) }} — {{ exmtrans('country_filter.htaccess.messages.' . ($htaccess['message'] ?? 'same'), ['blocks' => number_format(intval($htaccess['blocks'] ?? 0)), 'max' => number_format(\Exceedone\Exment\Services\CountryFilter\Htaccess::maxBlocks())]) }}</p>@endif
                </div></div>
            @if(session('country_filter_confirm'))
            <div class="form-group row"><div class="col-sm-offset-3 col-sm-9">
                <label class="checkbox-inline text-danger"><input type="checkbox" name="confirm_self" value="1" data-confirm-self="1"> {{ exmtrans('country_filter.fields.confirm_self') }}</label>
            </div></div>
            @endif
            <p class="help-block">{{ exmtrans('country_filter.way_back') }}</p>
        </div>
        <div class="box-footer"><button type="submit" class="btn btn-primary pull-right">{{ trans('admin.save') }}</button></div>
    </form>
</div>
<script>
(function () {
  // jQuery (select2) comes at the end of the page: on a full load, after it; by pjax, now
  var init = function () {
    var box = document.getElementById('country-filter-countries');
    if (!box || box.getAttribute('data-ready')) { return; }
    box.setAttribute('data-ready', '1');
    var select = box.querySelector('select[data-countries]');
    var $ = window.jQuery;
    var select2 = !!($ && $.fn && $.fn.select2);
    if (select2) {
        $(select).select2({
            width: '100%',
            placeholder: select.getAttribute('data-placeholder'),
            closeOnSelect: false,
            language: { noResults: function () { return select.getAttribute('data-no-result'); } }
        });
    }
    var choose = function (codes) {
        Array.prototype.forEach.call(select.options, function (option) { option.selected = codes.indexOf(option.value) >= 0; });
        if (select2) { $(select).trigger('change'); } else { select.dispatchEvent(new Event('change')); }
    };
    box.querySelectorAll('[data-countries-only]').forEach(function (button) {
        button.addEventListener('click', function () { choose([button.getAttribute('data-countries-only')]); });
    });
    box.querySelector('[data-countries-clear]').addEventListener('click', function () { choose([]); });
  };
  if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); } else { init(); }
})();
</script>
