{{-- The automations: AutomationController@index --}}
@php
    $statusLabel = ['success' => 'label-success', 'failed' => 'label-danger', 'skipped' => 'label-warning', 'invalid' => 'label-danger'];
@endphp
<div class="box box-default" id="automation-list">
    <div class="box-header with-border">
        <h3 class="box-title">{{ exmtrans('automation.screen.list') }}</h3>
        <div class="box-tools">
            <a href="{{ admin_urls('automations', 'create') }}" class="btn btn-sm btn-success automation-create"><i class="fa fa-plus"></i> {{ exmtrans('automation.screen.create') }}</a>
        </div>
    </div>
    <div class="box-body">
        <p class="text-muted">{{ exmtrans('automation.screen.list_help') }}</p>
        @if(count($rows) === 0)
            <p class="automation-empty">{{ exmtrans('automation.screen.empty') }}</p>
        @else
        <table class="table exm-wrap table-condensed automation-table">
            <thead>
                <tr>
                    <th>{{ exmtrans('automation.screen.name') }}</th>
                    <th>{{ exmtrans('automation.screen.trigger') }}</th>
                    <th>{{ exmtrans('automation.screen.last_run') }}</th>
                    <th>{{ exmtrans('automation.screen.use') }}</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                @foreach($rows as $row)
                <tr class="automation-row" data-id="{{ $row['id'] }}">
                    <td><a href="{{ admin_urls('automations', $row['id'], 'edit') }}">{{ $row['name'] }}</a></td>
                    <td><small>{{ $row['trigger'] }}</small></td>
                    <td>
                        @if(isset($row['last_status']))
                            <span class="label {{ $statusLabel[$row['last_status']] ?? 'label-default' }}">{{ exmtrans('automation.screen.status.' . $row['last_status']) }}</span>
                            @if($row['last_dry_run'])<small class="text-muted">({{ exmtrans('automation.screen.dry_run') }})</small>@endif
                            <br><small class="text-muted">{{ $row['last_at'] }}</small>
                        @else
                            <small class="text-muted">-</small>
                        @endif
                    </td>
                    <td>
                        <form method="post" action="{{ admin_urls('automations', $row['id'], 'toggle') }}" style="display:inline"
                            data-exment-confirm="{{ exmtrans($row['enabled'] ? 'automation.screen.confirm_off' : 'automation.screen.confirm_on') }}" data-exment-confirm-cancel="{{ trans('admin.cancel') }}">
                            <input type="hidden" name="_token" value="{{ csrf_token() }}">
                            <input type="hidden" name="enabled" value="{{ $row['enabled'] ? 0 : 1 }}">
                            @if($row['enabled'])
                                <button type="submit" class="btn btn-xs btn-success automation-toggle">{{ exmtrans('automation.screen.on') }}</button>
                            @else
                                <button type="submit" class="btn btn-xs btn-default automation-toggle">{{ exmtrans('automation.screen.off') }}</button>
                            @endif
                        </form>
                    </td>
                    <td class="text-right">
                        <a href="{{ admin_urls('automations', $row['id'], 'runs') }}" class="btn btn-xs btn-default">{{ exmtrans('automation.screen.runs') }}</a>
                        <form method="post" action="{{ admin_urls('automations', $row['id'], 'delete') }}" style="display:inline"
                            data-exment-confirm="{{ exmtrans('automation.screen.confirm_delete') }}" data-exment-confirm-cancel="{{ trans('admin.cancel') }}" data-exment-confirm-danger="1">
                            <input type="hidden" name="_token" value="{{ csrf_token() }}">
                            <button type="submit" class="btn btn-xs btn-danger automation-delete">{{ trans('admin.delete') }}</button>
                        </form>
                    </td>
                </tr>
                @endforeach
            </tbody>
        </table>
        @endif
    </div>
</div>
@php
    $automationErrors = (array) session('automation_errors', []);
@endphp
<div class="box box-default" id="automation-destinations">
    <div class="box-header with-border">
        <h3 class="box-title">{{ exmtrans('automation.screen.destinations') }}</h3>
    </div>
    <div class="box-body">
        <p class="text-muted">{{ exmtrans('automation.screen.destinations_help', ['max' => $maxDestinations]) }}</p>
        @if(count($automationErrors) > 0)
        <div class="alert alert-danger automation-errors">@foreach($automationErrors as $error){{ $error }}@if(!$loop->last)<br>@endif @endforeach</div>
        @endif
        @if(count($destinations) === 0)
            <p class="automation-destinations-empty">{{ exmtrans('automation.screen.destinations_empty') }}</p>
        @else
        <table class="table exm-wrap table-condensed automation-destinations-table" style="max-width: 900px;">
            <thead><tr>
                <th>{{ exmtrans('automation.screen.destination_name') }}</th>
                <th>{{ exmtrans('automation.screen.destination_url') }}</th>
                <th>{{ exmtrans('automation.screen.destination_secret') }}</th>
                <th></th>
            </tr></thead>
            <tbody>
                @foreach($destinations as $destinationName => $destination)
                <tr class="automation-destination">
                    <td><code>{{ $destinationName }}</code></td>
                    <td><small>{{ $destination['url'] }}</small></td>
                    <td>{{ $destination['has_secret'] ? exmtrans('automation.screen.destination_has_secret') : '-' }}</td>
                    <td class="text-right">
                        <form method="post" action="{{ admin_urls('automations', 'destinations', 'delete') }}" style="display:inline"
                            data-exment-confirm="{{ exmtrans('automation.screen.confirm_destination_remove') }}" data-exment-confirm-cancel="{{ trans('admin.cancel') }}" data-exment-confirm-danger="1">
                            <input type="hidden" name="_token" value="{{ csrf_token() }}">
                            <input type="hidden" name="name" value="{{ $destinationName }}">
                            <button type="submit" class="btn btn-xs btn-danger automation-destination-remove">{{ trans('admin.delete') }}</button>
                        </form>
                    </td>
                </tr>
                @endforeach
            </tbody>
        </table>
        @endif
        <form method="post" action="{{ admin_urls('automations', 'destinations') }}" class="form-inline automation-destination-form" autocomplete="off">
            <input type="hidden" name="_token" value="{{ csrf_token() }}">
            <input type="text" name="name" class="form-control input-sm" maxlength="100" placeholder="{{ exmtrans('automation.screen.destination_name') }}" value="{{ old('name') }}">
            <input type="url" name="url" class="form-control input-sm" style="min-width: 360px;" placeholder="https://" value="{{ old('url') }}">
            <input type="password" name="secret" class="form-control input-sm" placeholder="{{ exmtrans('automation.screen.destination_secret') }}" autocomplete="new-password">
            <button type="submit" class="btn btn-sm btn-default automation-destination-add">{{ exmtrans('automation.screen.destination_add') }}</button>
            <p class="help-block">{{ exmtrans('automation.screen.destination_secret_help') }}</p>
        </form>
    </div>
</div>
