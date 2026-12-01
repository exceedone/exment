@extends('exment::auth.layout')
@section('content')
    @if(!isset($token))
        <p class="login-box-msg" id="guest-invite-unusable">{{ exmtrans('guest.invite.not_usable') }}</p>
    @else
        <p class="login-box-msg">{{ exmtrans(!empty($passwordOnly) ? 'guest.password.welcome' : 'guest.invite.welcome') }}</p>
        <p class="text-center"><strong>{{ $email }}</strong>@if(isset($company))<br>{{ $company }}@endif</p>
        <form action="{{ admin_urls('auth', 'guest', $token) }}" method="post" id="guest-invite-form">
            @if(empty($passwordOnly))
            <div class="form-group mb-3 {!! !$errors->has('user_name') ?: 'has-error' !!}">
                @foreach($errors->get('user_name') as $message)<label class="control-label">{{ $message }}</label><br>@endforeach
                <input type="text" class="form-control" placeholder="{{ exmtrans('guest.invite.your_name') }}" name="user_name" value="{{ old('user_name') }}" required maxlength="256">
            </div>
            @else
            @foreach($errors->get('user_name') as $message)<p class="text-danger">{{ $message }}</p>@endforeach
            @endif
            <div class="form-group mb-3 {!! !$errors->has('password') ?: 'has-error' !!}">
                @foreach($errors->get('password') as $message)<label class="control-label">{{ $message }}</label><br>@endforeach
                <input type="password" class="form-control" placeholder="{{ trans('admin.password') }}" name="password" required>
            </div>
            <div class="form-group mb-3">
                <input type="password" class="form-control" placeholder="{{ trans('admin.password_confirmation') }}" name="password_confirmation" required>
            </div>
            <div class="form-group mb-3 {!! !$errors->has('terms') ?: 'has-error' !!}">
                <label><input type="checkbox" name="terms" value="1"> {{ exmtrans('guest.invite.terms') }}</label>
                @foreach($errors->get('terms') as $message)<br><label class="control-label">{{ $message }}</label>@endforeach
            </div>
            <div class="row">
                <div class="col-8 offset-md-2 text-center">
                    <input type="hidden" name="_token" value="{{ csrf_token() }}">
                    <button type="submit" class="btn btn-primary btn-block btn-flat">{{ exmtrans('guest.invite.start') }}</button>
                </div>
            </div>
        </form>
    @endif
    <div style="margin:10px 0; text-align:center;">
        <p><a style="color:#3c8dbc" href="{{ admin_url('auth/login') }}" class="text-decoration-none">{{ exmtrans('login.back_login_page') }}</a></p>
    </div>
@endsection
