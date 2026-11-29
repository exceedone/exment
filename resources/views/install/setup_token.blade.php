@extends('exment::install.layout')
@section('content')
    <p class="login-box-msg text-center">{{ exmtrans('install.setup_token.label') }}</p>

    <form action="{{ $action }}" method="post">
        <div class="mb-3 {!! !$errors->has('setup_token') ?: 'has-error' !!}">
            @if($errors->has('setup_token'))
                @foreach($errors->get('setup_token') as $message)
                    <label class="form-label text-danger" for="inputError">
                        <i class="fas fa-times-circle"></i> {{$message}}
                    </label><br>
                @endforeach
            @endif

            <label class="form-label fw-bold">{{ exmtrans('install.setup_token.label') }}:</label>
            <input type="password" name="setup_token" class="form-control" value="" autocomplete="off" required />
            <small class="form-text text-muted">{{ exmtrans('install.setup_token.help') }}</small>
        </div>

        <div class="row">
            <div class="col-12 col-sm-8 offset-sm-2 d-flex justify-content-start">
                <input type="hidden" name="_token" value="{{ csrf_token() }}">
                <button style="background-color: #3c8dbc;border-color: #367fa9;" type="submit" class="btn btn-primary w-100 btn-install-next">{{ trans('admin.next') }}</button>
            </div>
        </div>
    </form>
@endsection
