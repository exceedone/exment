{{-- BYO AI (ISS03067): one work of an AI worker, as people check it. $run from AiAgentReview::view(); $actions: the buttons (the page of the data). --}}
<div class="ai-agent-run" id="ai-agent-run-{{ $run['id'] }}" style="border-left:3px solid #d2d6de;padding:4px 0 4px 10px;margin-bottom:12px;overflow-wrap:anywhere">
    <div>
        <strong><i class="fa fa-android" aria-hidden="true"></i> {{ $run['agent'] }}</strong>
        <span class="label {{ $run['status'] === 'done' ? 'label-success' : ($run['status'] === 'failed' ? 'label-default' : 'label-warning') }}">{{ $run['status_label'] }}</span>
        @if (isset($run['undone_at']))
            <span class="label label-default">{{ exmtrans('ai_agent.run.undone_label') }}</span>
        @endif
        <span style="opacity:.7;font-size:.9em">{{ $run['created_at'] }}</span>
    </div>
    <div style="opacity:.8;font-size:.9em">
        @if (isset($run['requested_by'])){{ exmtrans('ai_agent.run.requested_by') }}: {{ $run['requested_by'] }} @endif
        @if (isset($run['acted_by'])) · {{ exmtrans('ai_agent.run.acted_by') }}: {{ $run['acted_by'] }} @endif
        @if (isset($run['client']) && $run['client'] !== '') · {{ exmtrans('ai_agent.run.client') }}: {{ $run['client'] }} @endif
        @if (!empty($run['client_flagged'])) <span class="label label-warning">{{ exmtrans('ai_guard.allow.flagged') }}</span> @endif
        @if (isset($run['reason'])) · {{ exmtrans('ai_agent.run.reason') }}: {!! $run['reason_html'] ?? e($run['reason']) !!} @endif
        @if (!empty($run['sent']['rows']) || !empty($run['sent']['kb'])) · {{ exmtrans('ai_agent.run.sent', $run['sent']) }} @endif
    </div>

    @if (count($run['values']) > 0)
        <table class="table table-condensed" style="margin:6px 0">
            <thead><tr><th>{{ exmtrans('ai_agent.run.columns') }}</th><th>{{ exmtrans('ai_agent.run.before') }}</th><th>{{ exmtrans('ai_agent.run.after') }}</th></tr></thead>
            <tbody>
            @foreach ($run['values'] as $value)
                <tr>
                    <td>{{ $value['label'] }}</td>
                    <td style="white-space:pre-wrap;opacity:.75">{{ $value['before'] }}</td>
                    <td style="white-space:pre-wrap">{{ $value['after'] }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif
    @if (!empty($run['children']))
        <div><strong>{{ exmtrans('ai_agent.run.children') }}</strong>
            <ul style="margin-bottom:4px">
                @foreach ($run['children'] as $child)
                    <li>
                        @if (isset($child['url']))<a href="{{ $child['url'] }}">{{ $child['table'] }}@if ($child['label'] !== '') : {{ $child['label'] }}@endif</a>@else<span style="opacity:.7">{{ $child['table'] }}</span>@endif
                        @if ($child['draft']) <span class="label label-warning" title="{{ exmtrans('ai_agent.run.draft_help') }}">{{ exmtrans('ai_agent.run.draft') }}</span> @endif
                        @foreach ($child['values'] as $value)
                            <div style="white-space:pre-wrap;font-size:.95em"><span style="opacity:.75">{{ $value['label'] }}:</span> {{ $value['value'] }}</div>
                        @endforeach
                    </li>
                @endforeach
            </ul>
        </div>
    @endif
    @if (isset($run['summary']) && $run['summary'] !== '')
        <div><strong>{{ exmtrans('ai_agent.run.summary') }}</strong><div style="white-space:pre-wrap">{{ $run['summary'] }}</div></div>
    @endif
    @if (isset($run['comment']) && $run['comment'] !== '')
        <div><strong>{{ exmtrans('ai_agent.run.comment') }}</strong><div style="white-space:pre-wrap">{{ $run['comment'] }}</div></div>
    @endif
    @if (count($run['notes']) > 0)
        <div><strong>{{ exmtrans('ai_agent.run.notes') }}</strong>
            <ul style="margin-bottom:4px">@foreach ($run['notes'] as $note)<li>{{ $note }}</li>@endforeach</ul>
        </div>
    @endif
    @if (count($run['references']) > 0)
        <div><strong>{{ exmtrans('ai_agent.run.references') }}</strong>
            <ul style="margin-bottom:4px">
                @foreach ($run['references'] as $reference)
                    <li>@if (isset($reference['url']))<a href="{{ $reference['url'] }}">{{ $reference['label'] }}</a>@else<span style="opacity:.7">{{ $reference['label'] }}</span>@endif</li>
                @endforeach
            </ul>
        </div>
    @endif
    @if (count($run['undo_skipped']) > 0)
        <div class="text-warning">{{ exmtrans('ai_agent.run.undo_skipped', ['columns' => implode(', ', $run['undo_skipped'])]) }}</div>
    @endif
    @if (!empty($run['undo_kept']))
        <div class="text-warning">{{ exmtrans('ai_agent.run.undo_kept', ['rows' => implode(', ', $run['undo_kept'])]) }}</div>
    @endif

    @if (!empty($actions) && isset($run['url']) && ($run['can_undo'] || $run['can_cancel']))
        <div style="margin-top:6px">
            @if ($run['can_undo'])
                <form method="POST" action="{{ $run['url'] }}/ai_runs/{{ $run['id'] }}/undo" style="display:inline" data-confirm="{{ exmtrans(empty($run['children']) ? 'ai_agent.run.undo_confirm' : 'ai_agent.run.undo_confirm_children') }}" onsubmit="return confirm(this.dataset.confirm);">
                    {{ csrf_field() }}
                    <button type="submit" class="btn btn-xs btn-default"><i class="fa fa-undo" aria-hidden="true"></i> {{ exmtrans('ai_agent.run.undo') }}</button>
                </form>
            @endif
            @if ($run['can_cancel'])
                <form method="POST" action="{{ $run['url'] }}/ai_runs/{{ $run['id'] }}/cancel" style="display:inline" data-confirm="{{ exmtrans('ai_agent.run.cancel_confirm') }}" onsubmit="return confirm(this.dataset.confirm);">
                    {{ csrf_field() }}
                    <button type="submit" class="btn btn-xs btn-default"><i class="fa fa-stop" aria-hidden="true"></i> {{ exmtrans('ai_agent.run.cancel') }}</button>
                </form>
            @endif
        </div>
    @endif
</div>
