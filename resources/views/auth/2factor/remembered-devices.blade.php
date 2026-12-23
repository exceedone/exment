<div id="remembered-devices">
    <p class="text-muted small">{{ exmtrans('2factor.help.remembered_devices') }}</p>
    <div class="table-responsive">
    <table class="table table-condensed table-striped">
        <thead>
            <tr>
                <th>{{ exmtrans('2factor.device_user_agent') }}</th>
                <th>{{ exmtrans('2factor.device_created_at') }}</th>
                <th>{{ exmtrans('2factor.device_last_used_at') }}</th>
                <th>{{ exmtrans('2factor.device_expires_at') }}</th>
            </tr>
        </thead>
        <tbody>
        @forelse($devices as $device)
            <tr>
                <td class="small">{{ $device->user_agent }}</td>
                <td style="white-space:nowrap">{{ \Carbon\Carbon::parse($device->created_at)->format('Y/m/d H:i') }}</td>
                <td style="white-space:nowrap">{{ $device->last_used_at ? \Carbon\Carbon::parse($device->last_used_at)->format('Y/m/d H:i') : '' }}</td>
                <td style="white-space:nowrap">{{ \Carbon\Carbon::parse($device->expires_at)->format('Y/m/d H:i') }}</td>
            </tr>
        @empty
            <tr><td colspan="4" class="text-muted">{{ exmtrans('2factor.no_remembered_devices') }}</td></tr>
        @endforelse
        </tbody>
    </table>
    </div>
    @if(count($devices) > 0)
    <form action="{{ $action }}" method="post" data-confirm="{{ exmtrans('2factor.message.devices_clear_confirm') }}" onsubmit="return confirm(this.dataset.confirm);">
        <input type="hidden" name="_token" value="{{ csrf_token() }}">
        <button type="submit" class="btn btn-sm btn-warning"><i class="fa fa-eraser"></i> {{ exmtrans('2factor.devices_clear') }}</button>
    </form>
    @endif
</div>
