{{-- The accounts not used and the accounts stopped (ISS00151, stage 1). --}}
@php($name = fn ($id) => isset($users[$id]) ? $users[$id]->getValue('user_name') . ' (' . $users[$id]->getValue('user_code') . ')' : (isset($id) ? '#' . $id : exmtrans('account_inactivity.auto')))
<div class="box box-default" id="account-inactivity-settings">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('account_inactivity.settings') }}</h3></div>
    <form method="post" action="{{ admin_url('account_inactivity/settings') }}" class="form-horizontal">
        <input type="hidden" name="_token" value="{{ csrf_token() }}">
        <div class="box-body">
            <p class="help-block">{{ exmtrans('account_inactivity.settings_help') }}</p>
            <p class="help-block" data-counting-help>{{ exmtrans('account_inactivity.counting_help') }}</p>
            <div class="form-group row"><label class="col-sm-3 control-label">{{ exmtrans('account_inactivity.warn_days') }}</label>
                <div class="col-sm-2"><input type="number" class="form-control" name="warn_days" min="1" max="3650" required value="{{ $settings['warn_days'] }}"></div></div>
            <div class="form-group row"><label class="col-sm-3 control-label">{{ exmtrans('account_inactivity.stop_days') }}</label>
                <div class="col-sm-2"><input type="number" class="form-control" name="stop_days" min="0" max="3650" required value="{{ $settings['stop_days'] }}"></div>
                <div class="col-sm-6"><p class="help-block">{{ exmtrans('account_inactivity.stop_days_help') }}</p></div></div>
            <div class="form-group row"><div class="col-sm-offset-3 col-sm-8">
                <label class="checkbox-inline"><input type="checkbox" name="exclude_admins" value="1" @if($settings['exclude_admins']) checked @endif> {{ exmtrans('account_inactivity.exclude_admins') }}</label><br>
                <label class="checkbox-inline"><input type="checkbox" name="exclude_api" value="1" @if($settings['exclude_api']) checked @endif> {{ exmtrans('account_inactivity.exclude_api') }}</label>
                <p class="help-block">{{ exmtrans('account_inactivity.last_admin_help') }}</p>
            </div></div>
            <div class="form-group row"><label class="col-sm-3 control-label">{{ exmtrans('account_inactivity.leave_column') }}</label>
                <div class="col-sm-3"><select class="form-control" name="leave_column">
                    <option value="">{{ exmtrans('account_inactivity.leave_column_none') }}</option>
                    @foreach($dateColumns as $columnName => $columnLabel)
                    <option value="{{ $columnName }}" @if($settings['leave_column'] === $columnName) selected @endif>{{ $columnLabel }}</option>
                    @endforeach
                </select></div>
                <div class="col-sm-3"><select class="form-control" name="leave_action">
                    @foreach(\Exceedone\Exment\Services\AccountInactivity::LEAVE_ACTIONS as $action)
                    <option value="{{ $action }}" @if($settings['leave_action'] === $action) selected @endif>{{ exmtrans('account_inactivity.leave_actions.' . $action) }}</option>
                    @endforeach
                </select></div>
                <div class="col-sm-offset-3 col-sm-8"><p class="help-block">{{ exmtrans('account_inactivity.leave_help', ['max' => \Exceedone\Exment\Services\AccountInactivity::leaveLimit()]) }}</p>
                    @if(session()->has('account_inactivity_confirm'))
                    <div class="alert alert-warning" id="account-inactivity-confirm">
                        <label><input type="checkbox" name="confirm_stop" value="{{ session('account_inactivity_confirm') }}"> {{ exmtrans('account_inactivity.confirm_check', ['count' => session('account_inactivity_confirm')]) }}</label>
                    </div>
                    @endif
                </div></div>
            <div class="form-group row"><label class="col-sm-3 control-label">{{ exmtrans('account_inactivity.excluded_users') }}</label>
                <div class="col-sm-6"><textarea class="form-control" name="excluded" rows="3" maxlength="4000" placeholder="{{ exmtrans('account_inactivity.user_placeholder') }}">{{ collect($settings['excluded_users'])->map(fn ($id) => isset($users[$id]) ? $users[$id]->getValue('user_code') : '')->filter()->implode("\n") }}</textarea></div></div>
        </div>
        <div class="box-footer"><button type="submit" class="btn btn-default pull-right">{{ trans('admin.save') }}</button></div>
    </form>
</div>

<div class="box box-default" id="account-inactivity-suspend">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('account_inactivity.suspend_title') }}</h3></div>
    <form method="post" action="{{ admin_url('account_inactivity/suspend') }}" class="form-horizontal" data-exment-confirm="{{ exmtrans('account_inactivity.suspend_confirm') }}">
        <input type="hidden" name="_token" value="{{ csrf_token() }}">
        <div class="box-body">
            <p class="help-block">{{ exmtrans('account_inactivity.suspend_help') }}</p>
            <div class="form-group row"><label class="col-sm-3 control-label">{{ exmtrans('account_inactivity.user') }}</label>
                <div class="col-sm-6"><input type="text" class="form-control" name="user" required maxlength="256" placeholder="{{ exmtrans('account_inactivity.user_placeholder') }}"></div></div>
            <div class="form-group row"><label class="col-sm-3 control-label">{{ exmtrans('account_inactivity.reason') }}</label>
                <div class="col-sm-6"><input type="text" class="form-control" name="reason" required maxlength="500"></div></div>
        </div>
        <div class="box-footer"><button type="submit" class="btn btn-warning pull-right">{{ exmtrans('account_inactivity.suspend') }}</button></div>
    </form>
</div>

@if(count($leavers) > 0 || count($withoutOrganization) > 0)
<div class="box box-warning" id="account-inactivity-attention">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('account_inactivity.attention') }}</h3></div>
    <div class="box-body table-responsive">
        <table class="table table-condensed">
            <thead><tr><th>{{ exmtrans('account_inactivity.user') }}</th><th>{{ exmtrans('account_inactivity.why') }}</th></tr></thead>
            <tbody>
            @foreach($leavers as $userId => $date)
                <tr data-account-leaver="{{ $userId }}"><td>{{ $name($userId) }}</td><td>{{ exmtrans('account_inactivity.left_on', ['date' => $date]) }}</td></tr>
            @endforeach
            @foreach($withoutOrganization as $userId)
                <tr data-account-no-org="{{ $userId }}"><td>{{ $name($userId) }}</td><td>{{ exmtrans('account_inactivity.no_organization') }}</td></tr>
            @endforeach
            </tbody>
        </table>
        <p class="help-block">{{ exmtrans('account_inactivity.attention_help') }}</p>
    </div>
</div>
@endif

<div class="box box-default" id="account-inactivity-list">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('account_inactivity.list') }}</h3></div>
    <div class="box-body table-responsive">
        <table class="table table-condensed">
            <thead><tr><th>{{ exmtrans('account_inactivity.user') }}</th><th>{{ exmtrans('account_inactivity.state') }}</th><th>{{ exmtrans('account_inactivity.since') }}</th><th>{{ exmtrans('account_inactivity.reason') }}</th><th></th></tr></thead>
            <tbody>
            @foreach($logins as $login)
                <tr data-account="{{ $login->base_user_id }}">
                    <td>{{ $name($login->base_user_id) }}</td>
                    <td>{{ exmtrans(isset($login->suspended_at) ? 'account_inactivity.states.suspended' : 'account_inactivity.states.warned') }}</td>
                    <td>{{ \Carbon\Carbon::parse(strval($login->suspended_at ?? $login->inactivity_warned_at))->format('Y-m-d H:i') }}</td>
                    <td>{{ $login->suspended_reason }}</td>
                    <td>
                        @if(isset($login->suspended_at))
                        <form method="post" action="{{ admin_urls('account_inactivity', $login->id, 'restore') }}" style="margin:0" data-exment-confirm="{{ exmtrans('account_inactivity.restore_confirm') }}">
                            <input type="hidden" name="_token" value="{{ csrf_token() }}">
                            <input type="text" class="form-control input-sm" name="reason" required maxlength="500" placeholder="{{ exmtrans('account_inactivity.reason') }}" style="display:inline-block;width:auto;max-width:180px">
                            <button type="submit" class="btn btn-xs btn-default" data-account-restore="{{ $login->id }}">{{ exmtrans('account_inactivity.restore') }}</button>
                        </form>
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
</div>

<div class="box box-default" id="account-inactivity-logs">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('account_inactivity.logs') }}</h3></div>
    <div class="box-body table-responsive">
        <table class="table table-condensed">
            <thead><tr><th>{{ exmtrans('account_inactivity.when') }}</th><th>{{ exmtrans('account_inactivity.user') }}</th><th>{{ exmtrans('account_inactivity.what') }}</th><th>{{ exmtrans('account_inactivity.by') }}</th><th>{{ exmtrans('account_inactivity.reason') }}</th></tr></thead>
            <tbody>
            @foreach($logs as $log)
                <tr data-account-log="{{ $log->id }}" data-action="{{ $log->action }}">
                    <td>{{ optional($log->created_at)->format('Y-m-d H:i') }}</td>
                    <td>{{ $name($log->base_user_id) }}</td>
                    <td>{{ exmtrans('account_inactivity.actions.' . $log->action) }}</td>
                    <td>{{ $name($log->by_user_id) }}</td>
                    <td>{{ $log->reason }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
</div>
