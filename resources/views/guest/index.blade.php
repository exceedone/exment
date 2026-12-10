<div class="box box-default" id="guest-invite">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('guest.invite.title') }}</h3></div>
    <form method="post" action="{{ admin_url('guests/invite') }}" class="form-horizontal">
        <input type="hidden" name="_token" value="{{ csrf_token() }}">
        <div class="box-body">
            <p class="help-block">{{ exmtrans('guest.invite.help', ['days' => $days]) }}</p>
            <div class="form-group row"><label class="col-sm-2 control-label">{{ exmtrans('guest.invite.email') }}</label>
                <div class="col-sm-6"><input type="email" class="form-control" name="email" required maxlength="256"></div></div>
            <div class="form-group row"><label class="col-sm-2 control-label">{{ exmtrans('guest.invite.company') }}</label>
                <div class="col-sm-6"><input type="text" class="form-control" name="company" maxlength="256"></div></div>
            <div class="form-group row"><label class="col-sm-2 control-label">{{ exmtrans('guest.invite.purpose') }}</label>
                <div class="col-sm-6"><textarea class="form-control" name="purpose" rows="2" maxlength="2000"></textarea></div></div>
            <div class="form-group row"><label class="col-sm-2 control-label">{{ exmtrans('guest.invite.guest_until') }}</label>
                <div class="col-sm-3"><input type="date" class="form-control" name="guest_until"></div></div>
        </div>
        <div class="box-footer"><button type="submit" class="btn btn-primary pull-right">{{ exmtrans('guest.invite.send') }}</button></div>
    </form>
</div>

<div class="box box-default" id="guest-rules">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('guest.rules.title') }}</h3></div>
    <form method="post" action="{{ admin_url('guests/rules') }}" class="form-horizontal">
        <input type="hidden" name="_token" value="{{ csrf_token() }}">
        <div class="box-body">
            <p class="help-block" data-guest-count>{{ exmtrans('guest.rules.count', ['guests' => $guestCount, 'waiting' => $waitingCount, 'max' => $maxGuests]) }}</p>
            <div class="form-group row"><label class="col-sm-2 control-label">{{ exmtrans('guest.rules.allowed_domains') }}</label>
                <div class="col-sm-6"><textarea class="form-control" name="allowed_domains" rows="2" maxlength="4000">{{ implode("\n", $rules['allowed_domains']) }}</textarea>
                    <p class="help-block">{{ exmtrans('guest.rules.allowed_domains_help') }}</p></div></div>
            <div class="form-group row"><label class="col-sm-2 control-label">{{ exmtrans('guest.rules.denied_domains') }}</label>
                <div class="col-sm-6"><textarea class="form-control" name="denied_domains" rows="2" maxlength="4000">{{ implode("\n", $rules['denied_domains']) }}</textarea>
                    <p class="help-block">{{ exmtrans('guest.rules.denied_domains_help') }}</p></div></div>
            <div class="form-group row"><label class="col-sm-2 control-label">{{ exmtrans('guest.rules.max_guests') }}</label>
                <div class="col-sm-2"><input type="number" min="1" class="form-control" name="max_guests" value="{{ $rules['max_guests'] }}" placeholder="{{ $userCount }}"></div>
                <div class="col-sm-6"><p class="help-block">{{ exmtrans('guest.rules.max_guests_help') }}</p></div></div>
            <div class="form-group row"><label class="col-sm-2 control-label">{{ exmtrans('guest.rules.idle_days') }}</label>
                <div class="col-sm-2"><input type="number" min="0" max="3650" class="form-control" name="idle_days" value="{{ $rules['idle_days'] }}"></div>
                <div class="col-sm-6"><p class="help-block">{{ exmtrans('guest.rules.idle_days_help') }}</p></div></div>
            <div class="form-group row"><div class="col-sm-offset-2 col-sm-8">
                <label class="checkbox-inline"><input type="checkbox" name="require_2factor" value="1" @if($rules['require_2factor']) checked @endif> {{ exmtrans('guest.rules.require_2factor') }}</label>
                <p class="help-block">{{ exmtrans('guest.rules.require_2factor_help') }}</p>
            </div></div>
        </div>
        <div class="box-footer"><button type="submit" class="btn btn-primary pull-right">{{ trans('admin.save') }}</button></div>
    </form>
</div>

<div class="box box-default" id="guest-switch">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('guest.switch.to_guest_title') }}</h3></div>
    <form method="get" action="{{ admin_url('guests/switch/to-guest') }}" class="form-horizontal">
        <div class="box-body">
            <p class="help-block">{{ exmtrans('guest.switch.to_guest_help') }}</p>
            <div class="form-group row"><label class="col-sm-2 control-label">{{ exmtrans('guest.switch.who') }}</label>
                <div class="col-sm-6"><input type="text" class="form-control" name="user" required maxlength="256" placeholder="{{ exmtrans('guest.switch.who_placeholder') }}"></div></div>
        </div>
        <div class="box-footer"><button type="submit" class="btn btn-default pull-right">{{ exmtrans('guest.switch.check') }}</button></div>
    </form>
</div>

@php($tabUrl = fn ($t) => admin_url('guests') . '?tab=' . $t)
<ul class="nav nav-tabs" id="guest-tabs" style="margin-bottom:12px">
    @foreach(['guests' => exmtrans('guest.list'), 'invitations' => exmtrans('guest.invite.list'), 'records' => exmtrans('guest.records.title')] as $t => $label)
    <li class="nav-item {{ $tab === $t ? 'active' : '' }}"><a href="{{ $tabUrl($t) }}" data-tab="{{ $t }}" class="nav-link {{ $tab === $t ? 'active' : '' }}" @if($tab === $t) aria-current="page" @endif>{{ $label }}</a></li>
    @endforeach
</ul>

@if($tab === 'invitations')
<div class="box box-default" id="guest-invitations">
    <div class="box-body table-responsive">
        <table class="table table-condensed">
            <thead><tr><th>{{ exmtrans('guest.invite.email') }}</th><th>{{ exmtrans('guest.invite.company') }}</th><th>{{ exmtrans('guest.invite.state') }}</th><th>{{ exmtrans('guest.invite.expires_at') }}</th><th></th></tr></thead>
            <tbody>
            @foreach($invitations as $invitation)
                <tr data-guest-invitation="{{ $invitation->id }}">
                    <td>{{ $invitation->email }}@if(isset($invitation->for_user_id)) <span class="label label-default">{{ exmtrans('guest.password.label') }}</span>@endif</td>
                    <td>{{ $invitation->company }}</td>
                    <td>{{ exmtrans('guest.invite.states.' . $invitation->state()) }}</td>
                    <td>{{ $invitation->expires_at->format('Y-m-d H:i') }}</td>
                    <td>
                        @if($invitation->usable())
                        <form method="post" action="{{ admin_urls('guests', 'invitations', $invitation->id, 'revoke') }}" style="margin:0" data-exment-confirm="{{ exmtrans('guest.invite.revoke_confirm') }}">
                            <input type="hidden" name="_token" value="{{ csrf_token() }}">
                            <button type="submit" class="btn btn-xs btn-default">{{ exmtrans('guest.invite.revoke') }}</button>
                        </form>
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
</div>
@elseif($tab === 'records')
<div class="box box-default" id="guest-records">
    <div class="box-body table-responsive">
        <p class="help-block">{{ exmtrans('guest.records.help') }}</p>
        <table class="table table-condensed">
            <thead><tr><th>{{ exmtrans('guest.records.when') }}</th><th>{{ exmtrans('guest.name') }}</th><th>{{ exmtrans('guest.records.what') }}</th><th>{{ exmtrans('guest.records.by') }}</th><th>{{ exmtrans('guest.records.reason') }}</th></tr></thead>
            <tbody>
            @foreach($records as $record)
                @php($person = $recordUsers[$record->base_user_id] ?? null)
                @php($by = isset($record->switched_user_id) ? ($recordUsers[$record->switched_user_id] ?? null) : null)
                <tr data-guest-record="{{ $record->id }}" data-direction="{{ $record->direction }}">
                    <td>{{ optional($record->created_at)->format('Y-m-d H:i') }}</td>
                    <td>{{ isset($person) ? $person->getValue('user_name') . ' <' . $person->getValue('email') . '>' : '#' . $record->base_user_id }}</td>
                    <td>{{ exmtrans('guest.records.directions.' . $record->direction) }}@if($record->direction === 'extend' && isset($record->changes['to'])) ({{ substr(strval($record->changes['to']), 0, 10) }}@if(!empty($record->changes['back'])), {{ exmtrans('guest.records.back') }}@endif)@endif</td>
                    <td>{{ isset($by) ? $by->getValue('user_name') : (isset($record->switched_user_id) ? '#' . $record->switched_user_id : exmtrans('guest.records.system')) }}</td>
                    <td style="white-space:pre-wrap">{{ $record->reason }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
</div>
@else
<div class="box box-default" id="guest-list">
    <div class="box-body table-responsive">
        <table class="table table-condensed">
            <thead><tr><th>{{ exmtrans('guest.name') }}</th><th>{{ exmtrans('guest.invite.company') }}</th><th>{{ exmtrans('guest.until') }}</th><th></th></tr></thead>
            <tbody>
            @foreach($profiles->unique('base_user_id') as $profile)
                @php($user = $users[$profile->base_user_id] ?? null)
                <tr data-guest="{{ $profile->login_user_id }}">
                    <td>{{ isset($user) ? $user->getValue('user_name') . ' <' . $user->getValue('email') . '>' : '#' . $profile->base_user_id }}</td>
                    <td>{{ $profile->company }}</td>
                    <td>{{ isset($profile->expires_at) ? $profile->expires_at->format('Y-m-d H:i') : '-' }}@if($profile->isExpired()) ({{ exmtrans('guest.ended_label') }})@endif</td>
                    <td>
                        <a href="{{ admin_urls('guests', $profile->login_user_id, 'switch', 'to-user') }}" class="btn btn-xs btn-default" style="margin-bottom:2px">{{ exmtrans('guest.switch.to_user') }}</a>
                        @if(!$profile->isExpired())
                        <form method="post" action="{{ admin_urls('guests', $profile->login_user_id, 'end') }}" style="margin:0 0 2px" data-exment-confirm="{{ exmtrans('guest.end_confirm') }}">
                            <input type="hidden" name="_token" value="{{ csrf_token() }}">
                            <button type="submit" class="btn btn-xs btn-warning">{{ exmtrans('guest.end') }}</button>
                        </form>
                        @endif
                        @if(!$profile->isExpired() && !in_array(intval($profile->base_user_id), $withPassword, true))
                        <form method="post" action="{{ admin_urls('guests', $profile->login_user_id, 'password-link') }}" style="margin:0 0 2px" data-exment-confirm="{{ exmtrans('guest.password.resend_confirm') }}">
                            <input type="hidden" name="_token" value="{{ csrf_token() }}">
                            <button type="submit" class="btn btn-xs btn-default" data-guest-password-link="{{ $profile->login_user_id }}">{{ exmtrans('guest.password.resend') }}</button>
                        </form>
                        @endif
                        <details data-guest-extend="{{ $profile->login_user_id }}">
                            <summary class="btn btn-xs btn-default">{{ exmtrans($profile->isExpired() ? 'guest.extend.back' : 'guest.extend.title') }}</summary>
                            <form method="post" action="{{ admin_urls('guests', $profile->login_user_id, 'extend') }}" style="margin:6px 0">
                                <input type="hidden" name="_token" value="{{ csrf_token() }}">
                                <label style="display:block">{{ exmtrans('guest.extend.until') }}
                                    <input type="date" class="form-control input-sm" name="guest_until" required min="{{ \Carbon\Carbon::tomorrow()->toDateString() }}"
                                        value="{{ \Carbon\Carbon::now()->max($profile->expires_at ?? \Carbon\Carbon::now())->addDays(\Exceedone\Exment\Services\Guest\GuestInvitations::GUEST_DAYS)->toDateString() }}"></label>
                                <label style="display:block">{{ exmtrans('guest.extend.reason') }}
                                    <textarea class="form-control input-sm" name="reason" rows="2" required maxlength="2000"></textarea></label>
                                <button type="submit" class="btn btn-xs btn-primary">{{ exmtrans($profile->isExpired() ? 'guest.extend.back' : 'guest.extend.title') }}</button>
                            </form>
                        </details>
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
</div>
@endif
