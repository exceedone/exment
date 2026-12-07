{{-- The record of the runs of an automation: AutomationController@runs --}}
@php
    $statusLabel = ['success' => 'label-success', 'failed' => 'label-danger', 'skipped' => 'label-warning', 'invalid' => 'label-danger'];
@endphp
<div class="box box-default" id="automation-runs">
    <div class="box-header with-border">
        <h3 class="box-title">{{ exmtrans('automation.screen.runs_of', ['name' => $flow->name]) }}</h3>
        <div class="box-tools">
            <a href="{{ admin_urls('automations', $flow->id, 'edit') }}" class="btn btn-sm btn-default">{{ exmtrans('automation.screen.back_to_flow') }}</a>
        </div>
    </div>
    <div class="box-body">
        <p class="text-muted">{{ exmtrans('automation.screen.runs_help', ['days' => $days, 'max' => \Exceedone\Exment\Controllers\AutomationController::RUNS_SHOWN]) }}</p>
        @if(count($runs) === 0)
            <p class="automation-runs-empty">{{ exmtrans('automation.screen.runs_empty') }}</p>
        @else
        <table class="table exm-wrap table-condensed automation-runs-table">
            <thead><tr>
                <th>{{ exmtrans('automation.screen.at') }}</th>
                <th>{{ exmtrans('automation.screen.result') }}</th>
                <th>{{ exmtrans('automation.screen.trigger_record') }}</th>
                <th>{{ exmtrans('automation.screen.actions') }}</th>
                <th>ms</th>
            </tr></thead>
            <tbody>
                @foreach($runs as $run)
                <tr class="automation-run">
                    <td>{{ $run['at'] }}</td>
                    <td><span class="label {{ $statusLabel[$run['status']] ?? 'label-default' }}">{{ exmtrans('automation.screen.status.' . $run['status']) }}</span>
                        @if($run['dry_run'])<small class="text-muted">({{ exmtrans('automation.screen.dry_run') }})</small>@endif
                        @if($run['reason'] !== '')<br><small>{{ $run['reason'] }}</small>@endif</td>
                    <td><small>{{ $run['trigger'] }}</small></td>
                    <td><small>{!! implode('<br>', array_map('e', $run['actions'])) !!}</small></td>
                    <td>{{ $run['duration_ms'] }}</td>
                </tr>
                @endforeach
            </tbody>
        </table>
        @endif
    </div>
</div>
