@extends('exment::install.layout') 
@section('content')
        <p class="login-box-msg text-center">{{ trans('admin.setting') }}(4/4) : {{ exmtrans('install.installing.header')}}</p>

        <form action="{{ admin_url('install') }}" method="post">
            
            <div class="form-group text-danger {!! !$errors->has('database_canconnection') ?: 'has-error' !!}">
                @if($errors->has('install_error')) @foreach($errors->get('install_error') as $message)
                <label class="control-label" for="inputError"><i class="fa fa-times-circle-o"></i>{{$message}}</label></br>
                @endforeach @endif
            </div>


            <div class="row">
                <!-- /.col -->
                <div class="col-xs-12 col-sm-10 col-sm-offset-1 ps-5" style="margin-bottom:2em;">
                    @if($errors->has('APP_DEBUG')) @foreach($errors->get('APP_DEBUG') as $message)
                    <label class="control-label" for="inputError"><i class="fa fa-times-circle-o"></i>{{$message}}</label></br>
                    @endforeach @endif

                    <label class=" fw-bold">{{exmtrans('install.installing.debug')}}:</label>
                    <input type="checkbox" class="form-control" name="APP_DEBUG" value="1" {{ boolval(old('APP_DEBUG')) ? 'checked'  : '' }} />
                    <p class="small">
                        <i class="fa fa-info-circle"></i>&nbsp;{{exmtrans('install.help.debug')}}
                    </p>
                </div>

                {{-- the prefixes of the three layers (ISS03105): public, app (the screens), manage --}}
                @php
                    $prefixView = isset($prefixRules, $prefixDefaults) ? ['prefixDefaults' => $prefixDefaults, 'prefixRules' => $prefixRules] : \Exceedone\Exment\Services\Installer\InstallingForm::prefixViewData();
                    $prefixFields = [
                        'public' => 'EXMENT_PUBLIC_ROUTE_PREFIX',
                        'app' => 'ADMIN_ROUTE_PREFIX',
                        'manage' => 'EXMENT_MANAGE_ROUTE_PREFIX',
                    ];
                @endphp
                @foreach($prefixFields as $layer => $field)
                <div class="col-xs-12 col-sm-10 col-sm-offset-1 ps-5" style="margin-bottom:1.5em;">
                    @if($errors->has($field)) @foreach($errors->get($field) as $message)
                    <label class="control-label text-danger" for="inputError"><i class="fa fa-times-circle-o"></i>{{$message}}</label></br>
                    @endforeach @endif

                    <label class=" fw-bold" for="{{ $field }}">{{ exmtrans('install.route_prefix.label.' . $layer) }}:</label>
                    <input type="text" class="form-control exment-route-prefix" id="{{ $field }}" name="{{ $field }}" data-layer="{{ $layer }}" maxlength="{{ $layer === 'manage' ? 129 : 64 }}" value="{{ old($field, $prefixView['prefixDefaults'][$field]) }}" autocomplete="off" />
                    <p class="small text-danger exment-route-prefix-error" data-layer="{{ $layer }}" hidden></p>
                    <p class="small">
                        <i class="fa fa-info-circle"></i>&nbsp;{{ exmtrans('install.route_prefix.help.' . $layer, ['url' => url('/')]) }}
                        @if($layer === 'manage')
                        <br>{{ exmtrans('install.route_prefix.help.manage_later') }}
                        @endif
                    </p>
                </div>
                @endforeach

                <div class="col-xs-12 col-sm-10 col-sm-offset-1 ps-5" style="margin-bottom:2em;">
                    <p class="small">{{ exmtrans('install.route_prefix.help.rule') }}</p>
                    <label class=" fw-bold">{{ exmtrans('install.route_prefix.preview') }}:</label>
                    <ul class="small" id="exment-route-prefix-preview" style="padding-left:1.5em;">
                        <li>{{ exmtrans('install.route_prefix.preview_items.public') }}: <code data-preview="public"></code></li>
                        <li>{{ exmtrans('install.route_prefix.preview_items.app') }}: <code data-preview="app"></code></li>
                        <li>{{ exmtrans('install.route_prefix.preview_items.manage') }}: <code data-preview="manage"></code></li>
                    </ul>
                </div>
                <script>
                (function () {
                    var rules = @json($prefixView['prefixRules']);
                    var base = @json(rtrim(url('/'), '/'));
                    function field(layer) { return document.querySelector('.exment-route-prefix[data-layer="' + layer + '"]'); }
                    function clean(v) { return String(v || '').trim().replace(/^\/+|\/+$/g, ''); }
                    function normalize(v, max) {
                        v = clean(v);
                        if (v === '') { return ''; }
                        var segments = v.split('/');
                        if (segments.length > max) { return null; }
                        for (var i = 0; i < segments.length; i++) {
                            if (!/^[A-Za-z0-9_-]{1,64}$/.test(segments[i])) { return null; }
                        }
                        return v;
                    }
                    function first(v) { return v.split('/')[0]; }
                    // the same rules as RoutePrefixes::validate() (the server checks again)
                    function validate(values) {
                        var errors = {};
                        function set(layer, error) { if (!errors[layer]) { errors[layer] = error; } }
                        var p = normalize(values.public, 1), a = normalize(values.app, 1);
                        var given = clean(values.manage) !== '';
                        var m = given ? normalize(values.manage, 2) : ((a || '') === '' ? rules.manageSegment : a + '/' + rules.manageSegment);
                        if (p === null || /[A-Z]/.test(p)) { errors.public = 'format'; }
                        if (a === null) { errors.app = 'format'; }
                        if (m === null || m === '' || (given && /[A-Z]/.test(m))) { errors.manage = 'format'; }
                        if (Object.keys(errors).length > 0) { return {errors: errors, manage: m}; }
                        var lower = {public: p.toLowerCase(), app: a.toLowerCase(), manage: m.toLowerCase()};
                        ['public', 'app', 'manage'].forEach(function (layer) {
                            if (lower[layer] !== '' && rules.reserved.indexOf(first(lower[layer])) >= 0) { errors[layer] = 'reserved'; }
                        });
                        if (lower.manage === lower.app || lower.manage === lower.public) { set('manage', 'same'); }
                        var ms = lower.manage.split('/');
                        if (ms.length === 2 && ms[0] !== lower.app) { set('manage', 'nested'); }
                        if (ms.length === 2 && rules.used.indexOf(ms[1]) >= 0) { set('manage', 'used'); }
                        if (lower.app === '') {
                            if (ms.length === 1 && rules.used.indexOf(ms[0]) >= 0) { set('manage', 'used'); }
                            if (lower.public !== '' && rules.used.indexOf(lower.public) >= 0) { set('public', 'used'); }
                        }
                        return {errors: errors, manage: m};
                    }
                    function url(prefix, rest) { prefix = clean(prefix); return base + (prefix === '' ? '' : '/' + prefix) + '/' + (rest || ''); }
                    function update() {
                        var values = {public: field('public').value, app: field('app').value, manage: field('manage').value};
                        var result = validate(values);
                        ['public', 'app', 'manage'].forEach(function (layer) {
                            var box = document.querySelector('.exment-route-prefix-error[data-layer="' + layer + '"]');
                            var error = result.errors[layer];
                            box.textContent = error ? rules.messages[layer][error] : '';
                            box.hidden = !error;
                        });
                        document.querySelector('[data-preview="public"]').textContent = url(values.public, '');
                        document.querySelector('[data-preview="app"]').textContent = url(values.app, '');
                        document.querySelector('[data-preview="manage"]').textContent = result.manage ? url(result.manage, 'system') : '-';
                    }
                    document.querySelectorAll('.exment-route-prefix').forEach(function (input) { input.addEventListener('input', update); });
                    update();
                })();
                </script>

                <!-- /.col -->
                <p class="col-xs-12 col-sm-10 col-sm-offset-1 ps-5">{{ exmtrans('install.help.installing') }}<br><span class="small">{{ exmtrans('install.help.installing_timeout') }}</span></p>
            </div>
            
            <div class="row">
                <div class="col-xs-12 col-sm-4">
                    <a href="{{admin_urls('install', 'reset')}}" class="btn btn-default btn-block w-100 click_disabled">{{trans('admin.reset')}}</a>
                </div>
                
                <div class="col-xs-12 col-sm-8">
                    <input type="hidden" name="_token" value="{{ csrf_token() }}">
                    <button style="background-color: #3c8dbc;border-color: #367fa9;" type="submit" class="btn btn-primary btn-block w-100">{{ exmtrans('install.installing.installing') }}</button>
                </div>
                <!-- /.col -->
            </div>
        </form>
        
@endsection