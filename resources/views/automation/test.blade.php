{{-- A test run of an automation: AutomationController@test --}}
@php
    $statusLabel = ['success' => 'label-success', 'failed' => 'label-danger', 'skipped' => 'label-warning', 'invalid' => 'label-danger'];
    $actionLabel = ['planned' => 'label-info', 'done' => 'label-success', 'failed' => 'label-danger'];
@endphp
<div class="box box-default" id="automation-test-result">
    <div class="box-header with-border">
        <h3 class="box-title">{{ exmtrans('automation.screen.test_result', ['name' => $flow->name]) }}</h3>
        <div class="box-tools">
            <a href="{{ admin_urls('automations', $flow->id, 'edit') }}" class="btn btn-sm btn-default">{{ exmtrans('automation.screen.back_to_flow') }}</a>
        </div>
    </div>
    <div class="box-body">
        <p class="text-muted">{{ exmtrans('automation.screen.test_nothing_changed') }}</p>
        <p>
            <span class="label {{ $statusLabel[$status] ?? 'label-default' }} automation-test-status">{{ exmtrans('automation.screen.status.' . $status) }}</span>
            @if(isset($record))<small class="text-muted">{{ exmtrans('automation.screen.tried_on', ['record' => $record->getLabel()]) }}</small>@endif
        </p>
        @if($reason !== '')<p class="automation-test-reason">{{ $reason }}</p>@endif
        @if($left_out !== '')<p class="text-warning automation-test-left-out">{{ $left_out }}</p>@endif
        @if(count($actions) > 0)
        <table class="table exm-wrap table-condensed automation-test-actions">
            <thead><tr><th>#</th><th>{{ exmtrans('automation.screen.action') }}</th><th>{{ exmtrans('automation.screen.result') }}</th><th>{{ exmtrans('automation.screen.would_do') }}</th></tr></thead>
            <tbody>
                @foreach($actions as $action)
                <tr>
                    <td>{{ $action['index'] }}</td>
                    <td>{{ $action['type'] }}</td>
                    <td><span class="label {{ $actionLabel[$action['status']] ?? 'label-default' }}">{{ exmtrans('automation.screen.action_status.' . $action['status']) }}</span>
                        @if($action['error'] !== '')<br><small class="text-danger">{{ $action['error'] }}</small>@endif</td>
                    <td>@if(isset($action['planned']))<pre style="white-space: pre-wrap; margin: 0;">{{ $action['planned'] }}</pre>@endif</td>
                </tr>
                @endforeach
            </tbody>
        </table>
        @endif
    </div>
</div>
