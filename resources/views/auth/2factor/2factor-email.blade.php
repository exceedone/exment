@extends('exment::auth.layout') 
@section('content')
        <p class="login-box-msg">{{ exmtrans('2factor.2factor') }}</p>

        <form action="{{ admin_url('auth-2factor/verify') }}" method="post">
            <div class="form-group mb-3 has-feedback {!! !$errors->has('verify_code') ?: 'has-error' !!}">
                @if(!empty($google_unavailable))
                <p class="text-warning" role="status"><i class="fa fa-exclamation-triangle"></i> {{ $google_unavailable }}</p>
                @endif
                <p>
                    {!! $email_send_verify !!}
                </p>

                @if(!empty($resent))
                <p class="text-success" role="status"><i class="fa fa-check"></i> {{ $resent }}</p>
                @endif
                @if(!empty($resend_wait))
                <p class="text-warning" role="status"><i class="fa fa-clock-o"></i> {{ $resend_wait }}</p>
                @endif

                @if($errors->has('verify_code')) @foreach($errors->get('verify_code') as $message)
                <label class="control-label" for="inputError"><i class="fa fa-times-circle-o"></i>{{$message}}</label></br>
                @endforeach @endif

                <input type="text" class="form-control" placeholder="{{ exmtrans('2factor.message.input_number') }}" name="verify_code" value="{{ old('verify_code') }}" required />
            </div>
            
            @include('exment::auth.2factor.2factor-remember')

            <div class="row">
                <div class="col-xs-12 col-sm-8 col-sm-offset-2">
                    <input type="hidden" name="_token" value="{{ csrf_token() }}">
                    <button type="submit" class="btn btn-primary btn-block btn-flat submit_disabled">{{ exmtrans('2factor.login') }}</button>
                </div>
            </div>
        </form>

        <form action="{{ admin_url('auth-2factor/resend') }}" method="post" style="margin-top:10px; text-align:center;">
            <input type="hidden" name="_token" value="{{ csrf_token() }}">
            <button type="submit" class="btn btn-link btn-sm" id="auth-2factor-resend">{{ exmtrans('2factor.resend_code') }}</button>
        </form>

        <div style="margin:10px 0; text-align:center;">
            <p><a href="{{admin_url('auth-2factor/logout')}}">{{ trans('admin.back') }}</a></p>
        </div>
        
<!-- /.login-box -->
@endsection