{{-- The alerts of the logs (ISS00150, stage 1). --}}
<div class="box box-default" id="log-alerts-settings">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('log_alerts.settings') }}</h3></div>
    <form method="post" action="{{ admin_url('log_alerts/settings') }}" class="form-horizontal">
        <input type="hidden" name="_token" value="{{ csrf_token() }}">
        <div class="box-body">
            <p class="help-block">{{ exmtrans('log_alerts.settings_help') }}</p>
            @foreach(['export_times' => 100000, 'read_rows' => 1000000, 'fail_user' => 10000, 'fail_ip' => 100000] as $key => $max)
            <div class="form-group row"><label class="col-sm-4 control-label">{{ exmtrans('log_alerts.fields.' . $key) }}</label>
                <div class="col-sm-2"><input type="number" class="form-control" name="{{ $key }}" min="0" max="{{ $max }}" required value="{{ $settings[$key] }}"></div></div>
            @endforeach
            <div class="form-group row"><label class="col-sm-4 control-label">{{ exmtrans('log_alerts.fields.night') }}</label>
                <div class="col-sm-2"><input type="number" class="form-control" name="night_from" min="0" max="23" required value="{{ $settings['night_from'] }}"></div>
                <div class="col-sm-1" style="padding-top:7px;text-align:center">〜</div>
                <div class="col-sm-2"><input type="number" class="form-control" name="night_to" min="0" max="23" required value="{{ $settings['night_to'] }}"></div></div>
            <div class="form-group row"><div class="col-sm-offset-4 col-sm-8">
                <label class="checkbox-inline"><input type="checkbox" name="weekend" value="1" @if($settings['weekend']) checked @endif> {{ exmtrans('log_alerts.fields.weekend') }}</label>
            </div></div>
            <div class="form-group row"><label class="col-sm-4 control-label">{{ exmtrans('log_alerts.fields.quiet_hours') }}</label>
                <div class="col-sm-2"><input type="number" class="form-control" name="quiet_hours" min="1" max="168" required value="{{ $settings['quiet_hours'] }}"></div></div>
        </div>
        <div class="box-footer"><button type="submit" class="btn btn-default pull-right">{{ trans('admin.save') }}</button></div>
    </form>
</div>

<div class="box box-default" id="log-alerts-list">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('log_alerts.list') }}</h3></div>
    <div class="box-body table-responsive">
        <table class="table table-condensed">
            <thead><tr><th>{{ exmtrans('log_alerts.when') }}</th><th>{{ exmtrans('log_alerts.what') }}</th></tr></thead>
            <tbody>
            @foreach($alerts as $alert)
                <tr data-log-alert="{{ $alert->id }}" data-kind="{{ $alert->kind }}">
                    <td style="white-space:nowrap">{{ optional($alert->created_at)->format('Y-m-d H:i') }}</td>
                    <td>{{ \Exceedone\Exment\Services\LogManagement\LogAlerts::text($alert, isset($alert->base_user_id) ? ($users[$alert->base_user_id] ?? null) : null) }}
                        @if(!$alert->notified)<span class="text-muted" data-quiet="1">（{{ exmtrans('log_alerts.quiet') }}）</span>@endif</td>
                </tr>
            @endforeach
            @if($alerts->isEmpty())
                <tr><td colspan="2">{{ exmtrans('log_alerts.none') }}</td></tr>
            @endif
            </tbody>
        </table>
    </div>
</div>
