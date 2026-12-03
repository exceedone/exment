<div class="box box-primary" id="guest-switch-to-user">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('guest.switch.to_user_title') }}：{{ isset($user) ? $user->getValue('user_name') . ' <' . $user->getValue('email') . '>' : '#' . $login->base_user_id }}</h3></div>
    <form method="post" action="{{ admin_urls('guests', $login->id, 'switch', 'to-user') }}" class="form-horizontal" data-exment-confirm="{{ exmtrans('guest.switch.to_user_confirm') }}">
        <input type="hidden" name="_token" value="{{ csrf_token() }}">
        <div class="box-body">
            <p class="help-block">{{ exmtrans('guest.switch.to_user_help') }}</p>
            <table class="table table-condensed">
                <tbody>
                <tr><th style="width:30%">{{ exmtrans('guest.switch.domain') }}</th><td data-guest-switch-domain>{{ $domain }}</td></tr>
                <tr><th>{{ exmtrans('guest.invite.company') }}</th><td>{{ isset($profile) ? $profile->company : '' }}</td></tr>
                <tr><th>{{ exmtrans('guest.until') }}</th><td>{{ isset($profile, $profile->expires_at) ? $profile->expires_at->format('Y-m-d H:i') : exmtrans('guest.no_end') }}</td></tr>
                </tbody>
            </table>
            <div class="form-group row"><label class="col-sm-2 control-label">{{ exmtrans('guest.switch.kinds.role_groups') }}</label>
                <div class="col-sm-8">
                    @foreach($roleGroups as $group)
                        <label class="checkbox-inline"><input type="checkbox" name="role_groups[]" value="{{ $group->id }}"> {{ $group->role_group_view_name ?? $group->role_group_name }}</label>
                    @endforeach
                </div></div>
            <div class="form-group row"><label class="col-sm-2 control-label">{{ exmtrans('guest.switch.kinds.organizations') }}</label>
                <div class="col-sm-8">
                    @foreach($organizations as $org)
                        <label class="checkbox-inline"><input type="checkbox" name="organizations[]" value="{{ $org->id }}"> {{ $org->getValue('organization_name') }}</label>
                    @endforeach
                </div></div>
            <div class="form-group row"><div class="col-sm-offset-2 col-sm-8">
                <label class="checkbox-inline"><input type="checkbox" name="new_password" value="1" checked> {{ exmtrans('guest.switch.new_password') }}</label>
            </div></div>
            <div class="form-group row"><label class="col-sm-2 control-label">{{ exmtrans('guest.switch.reason') }}</label>
                <div class="col-sm-8"><textarea class="form-control" name="reason" rows="2" maxlength="2000" required></textarea></div></div>
        </div>
        <div class="box-footer">
            <a href="{{ admin_url('guests') }}" class="btn btn-default">{{ trans('admin.cancel') }}</a>
            <button type="submit" class="btn btn-primary pull-right">{{ exmtrans('guest.switch.to_user') }}</button>
        </div>
    </form>
</div>
