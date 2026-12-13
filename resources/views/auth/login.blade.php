@extends('exment::auth.layout')
@section('content')
    <p class="login-box-msg">{{ trans('admin.login') }}</p>
    @include('exment::maintenance.login_notice')
    {{-- a message set before coming back here (an expired page): this page has no alerts of its own --}}
    @if(session()->has('error') && session('error') instanceof \Illuminate\Support\MessageBag)
        <div class="alert alert-danger py-2 small exm-login-error" role="alert">{{ session('error')->first('message') ?: session('error')->first('title') }}</div>
    @endif

    @if($show_default_form)
        <form style="margin-bottom:0px;" action="{{ admin_url('auth/login') }}" method="post">
        <div class="mb-3 {!! !$errors->has('username') ?: 'is-invalid' !!}">
            @if($errors->has('username')) 
                @foreach($errors->get('username') as $message)
                    <label class="control-label mb-1 text-danger fw-bold" for="inputError"><i class="fa fa-times-circle-o"></i>{{$message}}</label><br>
                @endforeach 
            @endif
            <div class="position-relative">
                <input type="text" class="form-control {!! !$errors->has('username') ?: 'is-invalid' !!}" placeholder="{{ exmtrans('login.email_or_usercode') }}" name="username" value="{{ old('username') }}" required>
                <span class="position-absolute top-50 end-0 translate-middle-y pe-3"><i class="fa fa-user"></i></span>
            </div>
        </div>
            <div class="mb-3 {!! !$errors->has('password') ?: 'is-invalid' !!}">
                @if($errors->has('password')) 
                    @foreach($errors->get('password') as $message)
                        <label class="control-label" for="inputError"><i class="fa fa-times-circle-o"></i>{{$message}}</label><br>
                    @endforeach 
                @endif
                <div class="position-relative">
                    <input type="password" class="form-control" placeholder="{{ trans('admin.password') }}" name="password" required>
                    <span class="position-absolute top-50 end-0 translate-middle-y pe-3"><i class="fa fa-lock"></i></span>
                </div>
            </div>
            <div class="row">
                <div class="col-12 text-center mb-2">
                    @if(config('admin.auth.remember'))
                        <label class="form-check">
                            <input class="form-check-input" type="checkbox" name="remember" value="1" {{ old('remember') ? 'checked' : '' }}>
                            {{ trans('admin.remember_me') }}
                        </label>
                    @endif
                </div>
                <div class="col-12 col-sm-8 offset-sm-2 text-center">
                    <input type="hidden" name="_token" value="{{ csrf_token() }}">
                    @include('exment::auth.login_providers')
                </div>
            </div>
        </form>

        @if($show_default_login_provider)
            <div style="margin:10px 0; text-align:center;">
                <p class="m-0"><a style="color: #3c8dbc;" href="{{admin_url('auth/forget')}}" class="text-decoration-none">{{ exmtrans('login.forget_password') }}</a></p>
            </div>
        @endif
    @endif

    @if(count($login_providers) > 0)
        <div class="social-auth-links text-center m-0">
            @if($show_default_form)
                <p class="m-1">- OR -</p>
            @endif
            @foreach($login_providers as $login_provider_name => $login_provider)
                @include('exment::auth.login_button_style')
            @endforeach
            @foreach($login_providers as $login_provider_name => $login_provider)
                <a href="{{ $login_provider['login_url'] }}" class="btn w-100 mt-1 btn-social click_disabled {{ $login_provider['btn_name'] ?? '' }}">
                    <i class=" fa {{ $login_provider['font_owesome'] ?? '' }}"></i> {{ $login_provider['display_name'] }}
                </a>
            @endforeach
            @if($errors->has('sso_error'))
                <div class="is-invalid">
                    @foreach($errors->get('sso_error') as $message)
                        <label class="control-label mt-1 text-danger fw-bold" for="inputError"><i class="fa fa-times-circle-o"></i>{{$message}}</label><br>
                        {{-- the SAML login is stopped (old libraries): how the administrators fix it --}}
                        @if($message === strval(exmtrans('login.message.saml_library_stopped')))
                            <small class="exment-saml-library-stopped-admin d-block text-muted">{{ exmtrans('login.message.saml_library_stopped_admin') }}</small>
                        @endif
                    @endforeach 
                </div>
            @endif
        </div>
    @endif

    {{-- the language of the login page (ISS02835) --}}
    @php($exmentLocales = \Exceedone\Exment\Services\UserLocale::allowedOptions())
    @if(count($exmentLocales) > 1)
        <form method="POST" action="{{ admin_url('auth/login_locale') }}" class="exment-login-locale text-center mt-3 mb-0">
            <input type="hidden" name="_token" value="{{ csrf_token() }}">
            <label for="exment-login-locale" class="visually-hidden">{{ exmtrans('user.locale') }}</label>
            <i class="fa fa-language" aria-hidden="true"></i>
            <select id="exment-login-locale" name="locale" class="form-select form-select-sm d-inline-block w-auto">
                @foreach($exmentLocales as $exmentLocale => $exmentLocaleLabel)
                    <option value="{{ $exmentLocale }}" @if($exmentLocale === \App::getLocale()) selected @endif>{{ $exmentLocaleLabel }}</option>
                @endforeach
            </select>
            <noscript><button type="submit" class="btn btn-sm btn-default">OK</button></noscript>
        </form>
        <script>
            (function () {
                var select = document.getElementById('exment-login-locale');
                if (select) {
                    select.addEventListener('change', function () { select.form.submit(); });
                }
            })();
        </script>
    @endif
@endsection

<style>
    .form-control.is-invalid {
        background-image: none !important;
    }
</style>