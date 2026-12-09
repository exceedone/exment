@extends('exment::auth.layout')
@section('content')
        <p class="login-box-msg">{{ exmtrans('2factor.2factor') }}</p>

        <div class="form-group mb-3">
            <p id="2factor-grace-message">{{ $grace_message }}</p>
        </div>

        <div class="row">
            <div class="col-xs-12 col-sm-8 col-sm-offset-2">
                <form action="{{ admin_url('auth-2factor/enroll') }}" method="post" style="margin-bottom:10px;">
                    <input type="hidden" name="_token" value="{{ csrf_token() }}">
                    <button type="submit" class="btn btn-primary btn-block btn-flat submit_disabled">{{ exmtrans('2factor.grace_enroll') }}</button>
                </form>
                <form action="{{ admin_url('auth-2factor/later') }}" method="post">
                    <input type="hidden" name="_token" value="{{ csrf_token() }}">
                    <button type="submit" class="btn btn-default btn-block btn-flat submit_disabled">{{ exmtrans('2factor.grace_later') }}</button>
                </form>
            </div>
        </div>

        <div style="margin:10px 0; text-align:center;">
            <p><a href="{{admin_url('auth-2factor/logout')}}">{{ trans('admin.back') }}</a></p>
        </div>
@endsection
