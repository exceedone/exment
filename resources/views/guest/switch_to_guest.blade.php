<div class="box box-warning" id="guest-switch-to-guest">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('guest.switch.to_guest_title') }}：{{ isset($user) ? $user->getValue('user_name') . ' <' . $user->getValue('email') . '>' : '#' . $login->base_user_id }}</h3></div>
    <form method="post" action="{{ admin_url('guests/switch/to-guest') }}" class="form-horizontal" data-exment-confirm="{{ exmtrans('guest.switch.to_guest_confirm') }}">
        <input type="hidden" name="_token" value="{{ csrf_token() }}">
        <input type="hidden" name="login_user_id" value="{{ $login->id }}">
        <div class="box-body">
            <p class="help-block">{{ exmtrans('guest.switch.to_guest_always') }}</p>
            @if(!empty($withoutPassword))
            <div class="callout callout-info" id="guest-switch-password-link"><p>{{ exmtrans('guest.switch.password_link_note', ['days' => \Exceedone\Exment\Services\Guest\GuestInvitations::DAYS]) }}</p></div>
            @endif
            <table class="table table-condensed">
                <thead><tr><th>{{ exmtrans('guest.switch.what') }}</th><th>{{ exmtrans('guest.switch.now') }}</th><th>{{ exmtrans('guest.switch.then') }}</th></tr></thead>
                <tbody>
                @foreach($choices as $kind => $ways)
                    <tr data-guest-switch-kind="{{ $kind }}">
                        <td>{{ exmtrans('guest.switch.kinds.' . $kind) }}</td>
                        <td>
                            @if(is_array($inventory[$kind]))
                                {{ count($inventory[$kind]) === 0 ? exmtrans('guest.switch.none') : implode('、', $inventory[$kind]) }}
                            @else
                                {{ $inventory[$kind] }}
                            @endif
                        </td>
                        <td>
                            @foreach($ways as $i => $way)
                            <label class="radio-inline"><input type="radio" name="choice_{{ $kind }}" value="{{ $way }}" @if($i === 0) checked @endif> {{ exmtrans('guest.switch.' . $way) }}</label>
                            @endforeach
                        </td>
                    </tr>
                @endforeach
                <tr>
                    <td>{{ exmtrans('guest.switch.kinds.api_keys') }}</td>
                    <td>{{ count($inventory['api_keys']) === 0 ? exmtrans('guest.switch.none') : implode('、', $inventory['api_keys']) }}</td>
                    <td>{{ exmtrans('guest.switch.always_revoked') }}</td>
                </tr>
                </tbody>
            </table>
            <div class="form-group row"><label class="col-sm-2 control-label">{{ exmtrans('guest.switch.transfer_to') }}</label>
                <div class="col-sm-6"><input type="text" class="form-control" name="transfer_to" maxlength="256" placeholder="{{ exmtrans('guest.switch.who_placeholder') }}">
                    <p class="help-block">{{ exmtrans('guest.switch.transfer_to_help') }}</p></div></div>
            <div class="form-group row"><label class="col-sm-2 control-label">{{ exmtrans('guest.switch.reason') }}</label>
                <div class="col-sm-8"><textarea class="form-control" name="reason" rows="2" maxlength="2000" required></textarea></div></div>
            <div class="form-group row"><label class="col-sm-2 control-label">{{ exmtrans('guest.invite.company') }}</label>
                <div class="col-sm-6"><input type="text" class="form-control" name="company" maxlength="256"></div></div>
            <div class="form-group row"><label class="col-sm-2 control-label">{{ exmtrans('guest.invite.guest_until') }}</label>
                <div class="col-sm-3"><input type="date" class="form-control" name="guest_until"></div></div>
        </div>
        <div class="box-footer">
            <a href="{{ admin_url('guests') }}" class="btn btn-default">{{ trans('admin.cancel') }}</a>
            <button type="submit" class="btn btn-warning pull-right">{{ exmtrans('guest.switch.to_guest') }}</button>
        </div>
    </form>
</div>
