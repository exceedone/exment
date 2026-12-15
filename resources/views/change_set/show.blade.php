{{-- A change set (ISS03149): who asked, what it changes (by table), and the decision. All that an AI
     wrote (names, labels, choices, reasons) is shown as text: escaped, never a link. --}}
@php($name = fn ($id) => isset($id, $users[$id]) ? $users[$id]->getValue('user_name') : (isset($id) ? '#' . $id : '-'))
@php($yes = fn ($v) => $v ? exmtrans('change_set.yes') : exmtrans('change_set.no'))
<div class="box box-default" id="change-set-head" data-change-set="{{ $set->id }}" data-status="{{ $set->status }}">
    <div class="box-header with-border">
        <h3 class="box-title">{{ $set->number() }} {{ $set->title }}</h3>
        <span class="label {{ $set->isOpen() ? 'label-primary' : 'label-default' }}" style="margin-left:8px">{{ exmtrans('change_set.statuses.' . $set->status) }}</span>
        @if($set->is_ai) <span class="label label-info" id="change-set-ai">{{ exmtrans('change_set.ai_mark') }}</span>@endif
    </div>
    <div class="box-body">
        <dl class="dl-horizontal">
            <dt>{{ exmtrans('change_set.author') }}</dt><dd>{{ $name($set->author_user_id) }}</dd>
            <dt>{{ exmtrans('change_set.source') }}</dt><dd>{{ exmtrans('change_set.sources.' . $set->source) }}@if($set->source_detail) ({{ $set->source_detail }})@endif
                @if(!empty($set->ai_context['client'])) ・ {{ $set->ai_context['client'] }}@endif</dd>
            <dt>{{ exmtrans('change_set.created_at') }}</dt><dd>{{ $set->created_at?->format('Y-m-d H:i') }}</dd>
            @if($set->isOpen() && isset($set->expires_at))<dt>{{ exmtrans('change_set.expires_at') }}</dt><dd>{{ $set->expires_at->format('Y-m-d H:i') }}</dd>@endif
            @if(isset($set->decided_by))<dt>{{ exmtrans('change_set.decided_by') }}</dt><dd>{{ $name($set->decided_by) }} {{ $set->decided_at?->format('Y-m-d H:i') }}</dd>@endif
            @if(isset($set->decision_note))<dt>{{ exmtrans('change_set.reason') }}</dt><dd id="change-set-reason">{{ $set->decision_note }}</dd>@endif
            @if(isset($undoOf))<dt>{{ exmtrans('change_set.undo_of') }}</dt><dd><a href="{{ admin_urls('change_sets', $undoOf->id) }}">{{ $undoOf->number() }}</a></dd>@endif
            @if(isset($set->applied_result['undone_by']))<dt>{{ exmtrans('change_set.undone_by') }}</dt><dd><a href="{{ admin_urls('change_sets', $set->applied_result['undone_by']) }}">#{{ $set->applied_result['undone_by'] }}</a></dd>@endif
        </dl>
        @if(!empty($sameTable))
        <p class="text-warning" id="change-set-same-table">{{ exmtrans('change_set.message.same_table_waiting') }}: @foreach($sameTable as $other)<a href="{{ admin_urls('change_sets', $other) }}">#{{ $other }}</a> @endforeach</p>
        @endif
        @if(isset($set->applied_result['conflict']))
        <div class="callout callout-warning" id="change-set-conflict"><p>{{ exmtrans('change_set.message.conflict_help') }}</p><p>{{ $set->applied_result['conflict'] }}</p></div>
        @endif
        @if(isset($set->applied_result['error']))
        <div class="callout callout-danger" id="change-set-error"><p>{{ exmtrans('change_set.message.failed') }}</p><p>{{ $set->applied_result['error'] }}</p></div>
        @endif
        @if(!empty($set->applied_result['made']['url']))
        <p id="change-set-made"><a href="{{ $set->applied_result['made']['url'] }}">{{ exmtrans('change_set.open_made') }}</a></p>
        @endif
        @if(isset($set->applied_result['removed']) || isset($set->applied_result['kept']))
        <p id="change-set-undo-result">{{ exmtrans('change_set.removed') }}: {{ implode(', ', (array) ($set->applied_result['removed'] ?? [])) ?: '-' }}
            ・ {{ exmtrans('change_set.kept') }}: {{ implode(', ', (array) ($set->applied_result['kept'] ?? [])) ?: '-' }}</p>
        @endif
    </div>
</div>

@foreach($byTable as $tableName => $tableItems)
<div class="box box-default" data-change-set-table="{{ $tableName }}">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('change_set.kinds.table') }}: {{ $tableName !== '' ? $tableName : '-' }}</h3></div>
    <div class="box-body table-responsive">
        @php($columns = $tableItems->filter(fn ($i) => $i->kind === 'column'))
        @foreach($tableItems->filter(fn ($i) => $i->kind === 'table') as $item)
        <p class="text-success" data-change-set-item="{{ $item->id }}"><span class="label label-success">{{ exmtrans('change_set.ops.' . $item->op) }}</span>
            {{ exmtrans('change_set.kinds.table') }} 「{{ $item->after['label'] ?? '' }}」 ({{ $item->after['table'] ?? $item->target }})
            @if(!empty($item->after['description']))<br><span class="text-muted">{{ $item->after['description'] }}</span>@endif</p>
        @endforeach
        @if($columns->isNotEmpty())
        <table class="table table-condensed table-bordered" id="change-set-columns">
            <thead><tr>
                <th></th><th>{{ exmtrans('change_set.column.label') }}</th><th>{{ exmtrans('change_set.column.name') }}</th><th>{{ exmtrans('change_set.column.type') }}</th>
                <th>{{ exmtrans('change_set.column.required') }}</th><th>{{ exmtrans('change_set.column.choices') }}</th><th>{{ exmtrans('change_set.column.index') }}</th><th>{{ exmtrans('change_set.column.target') }}</th>
            </tr></thead>
            <tbody>
            @foreach($columns as $item)
                @php($c = (array) $item->after)
                <tr class="success" data-change-set-item="{{ $item->id }}">
                    <td><span class="label label-success">{{ exmtrans('change_set.ops.' . $item->op) }}</span></td>
                    <td>{{ $c['label'] ?? '' }}</td>
                    <td>{{ $c['name'] ?? '' }}</td>
                    <td>{{ $c['type'] ?? '' }}</td>
                    <td>{{ $yes(!empty($c['required'])) }}</td>
                    <td>{{ implode(', ', (array) ($c['choices'] ?? [])) }}</td>
                    <td>{{ $yes(!empty($c['indexed'])) }}@if(!empty($c['why']))<div class="small text-muted">{{ $c['why'] }}</div>@endif</td>
                    <td>{{ $c['target'] ?? '' }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
        @endif
        @foreach($tableItems->filter(fn ($i) => !in_array($i->kind, ['table', 'column'], true)) as $item)
        @php($a = (array) $item->after)
        <div class="text-success" style="margin-bottom:8px" data-change-set-item="{{ $item->id }}">
            <span class="label label-success">{{ exmtrans('change_set.ops.' . $item->op) }}</span>
            {{ exmtrans('change_set.kinds.' . $item->kind) }}:
            @switch($item->kind)
                @case('view')
                    「{{ $a['name'] ?? '' }}」 — {{ exmtrans('change_set.view.columns') }}: {{ implode(', ', (array) ($a['columns'] ?? [])) }}
                    @if(!empty($a['filters']))<br>{{ exmtrans('change_set.view.filters') }}: @foreach((array) $a['filters'] as $f){{ $f['column'] ?? '' }} {{ $f['condition'] ?? '' }} {{ is_array($f['value'] ?? null) ? implode(', ', $f['value']) : strval($f['value'] ?? '') }}@if(!$loop->last); @endif @endforeach @endif
                    @if(!empty($a['sorts']))<br>{{ exmtrans('change_set.view.sorts') }}: @foreach((array) $a['sorts'] as $s){{ $s['column'] ?? '' }} {{ $s['direction'] ?? 'asc' }}@if(!$loop->last), @endif @endforeach @endif
                    @break
                @case('menu')
                    「{{ $a['label'] ?? $item->target }}」 — {{ exmtrans('change_set.menu.folder') }}: {{ $a['folder'] ?? exmtrans('change_set.menu.top') }}
                    @break
                @case('relation')
                    {{ $a['parent'] ?? '' }} → {{ $a['child'] ?? '' }} ({{ $a['type'] ?? '' }})
                    @break
                @case('workflow')
                    「{{ $a['name'] ?? '' }}」 — @foreach((array) ($a['steps'] ?? []) as $step){{ $step['name'] ?? '' }}@if(!empty($step['actors'])) ({{ implode(', ', array_map(fn ($x) => ($x['type'] ?? '') . ':' . ($x['name'] ?? ''), (array) $step['actors'])) }})@endif @if(!$loop->last) → @endif @endforeach
                    @break
                @case('notify')
                    「{{ $a['name'] ?? '' }}」 — {{ exmtrans('change_set.notify.trigger') }}: {{ $a['trigger'] ?? '' }}
                    ・ {{ exmtrans('change_set.notify.targets') }}: {{ implode(', ', array_map(fn ($x) => ($x['type'] ?? '') . ':' . ($x['name'] ?? ''), (array) ($a['targets'] ?? []))) }}
                    ・ {{ exmtrans('change_set.notify.channels') }}: {{ implode(', ', (array) ($a['channels'] ?? [])) }}
                    @if(!empty($a['subject']))<br>{{ exmtrans('change_set.notify.subject') }}: {{ $a['subject'] }}@endif
                    @break
                @default
                    {{ $item->target }}
            @endswitch
        </div>
        @endforeach
        <details><summary>{{ exmtrans('change_set.details') }}</summary>
            <pre style="white-space:pre-wrap">{{ json_encode($tableItems->map(fn ($i) => ['kind' => $i->kind, 'op' => $i->op, 'target' => $i->target, 'after' => $i->after])->values(), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) }}</pre>
        </details>
    </div>
</div>
@endforeach

<div class="box box-default" id="change-set-decide">
    <div class="box-body">
        @if($set->isOpen())
            @if($whyNot === null)
            <form method="post" action="{{ admin_urls('change_sets', $set->id, 'approve') }}" style="display:inline-block;margin-right:12px" data-exment-confirm="{{ exmtrans('change_set.approve_confirm') }}">
                <input type="hidden" name="_token" value="{{ csrf_token() }}">
                <input type="text" class="form-control input-sm" name="note" maxlength="2000" placeholder="{{ exmtrans('change_set.note_optional') }}" style="display:inline-block;width:240px">
                <button type="submit" class="btn btn-success btn-sm" id="change-set-approve">{{ exmtrans('change_set.approve') }}</button>
            </form>
            @else
            <p class="text-muted" id="change-set-why-not">{{ $whyNot }}</p>
            @endif
            @if($whyNot === null || $whyNot === exmtrans('change_set.message.no_self_approve'))
            <form method="post" action="{{ admin_urls('change_sets', $set->id, 'reject') }}" style="display:inline-block;margin-right:12px">
                <input type="hidden" name="_token" value="{{ csrf_token() }}">
                <input type="text" class="form-control input-sm" name="note" maxlength="2000" required placeholder="{{ exmtrans('change_set.note_required') }}" style="display:inline-block;width:240px">
                <button type="submit" class="btn btn-danger btn-sm" id="change-set-reject">{{ exmtrans('change_set.reject') }}</button>
            </form>
            @endif
            @if($canWithdraw)
            <form method="post" action="{{ admin_urls('change_sets', $set->id, 'withdraw') }}" style="display:inline-block" data-exment-confirm="{{ exmtrans('change_set.withdraw_confirm') }}">
                <input type="hidden" name="_token" value="{{ csrf_token() }}">
                <button type="submit" class="btn btn-default btn-sm" id="change-set-withdraw">{{ exmtrans('change_set.withdraw') }}</button>
            </form>
            @endif
        @elseif($canUndo)
            <form method="post" action="{{ admin_urls('change_sets', $set->id, 'undo') }}" style="display:inline-block" data-exment-confirm="{{ exmtrans('change_set.undo_confirm') }}">
                <input type="hidden" name="_token" value="{{ csrf_token() }}">
                <button type="submit" class="btn btn-warning btn-sm" id="change-set-undo">{{ exmtrans('change_set.undo') }}</button>
                <span class="help-block" style="display:inline">{{ exmtrans('change_set.undo_help') }}</span>
            </form>
        @endif
        <a href="{{ admin_url('change_sets') }}" class="btn btn-default btn-sm pull-right">{{ exmtrans('change_set.back') }}</a>
    </div>
</div>
