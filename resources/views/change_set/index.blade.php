{{-- The change sets (ISS03149): the drafts waiting for a decision first, the rules of stage 1. --}}
@php($name = fn ($id) => isset($id, $users[$id]) ? $users[$id]->getValue('user_name') : (isset($id) ? '#' . $id : '-'))
<div class="box box-default" id="change-set-list">
    <div class="box-header with-border">
        <h3 class="box-title">{{ exmtrans('change_set.list') }}</h3>
        <div class="box-tools">
            <a href="{{ admin_url('change_sets') }}" class="btn btn-sm {{ $status === null ? 'btn-primary' : 'btn-default' }}">{{ exmtrans('change_set.filter_all') }}</a>
            @foreach(\Exceedone\Exment\Model\ChangeSet::STATUSES as $s)
            <a href="{{ admin_url('change_sets') }}?status={{ $s }}" class="btn btn-sm {{ $status === $s ? 'btn-primary' : 'btn-default' }}" data-change-set-filter="{{ $s }}">{{ exmtrans('change_set.statuses.' . $s) }}</a>
            @endforeach
        </div>
    </div>
    <form method="post" action="{{ admin_urls('change_sets', 'bulk') }}" data-exment-confirm="{{ exmtrans('change_set.bulk_confirm') }}">
        <input type="hidden" name="_token" value="{{ csrf_token() }}">
        <div class="box-body table-responsive">
            @if($sets->isEmpty())
            <p class="text-muted" id="change-set-none">{{ exmtrans('change_set.message.none') }}</p>
            @else
            <table class="table table-condensed table-hover">
                <thead><tr>
                    <th style="width:24px"></th>
                    <th>{{ exmtrans('change_set.number') }}</th>
                    <th>{{ exmtrans('change_set.title') }}</th>
                    <th>{{ exmtrans('change_set.author') }}</th>
                    <th>{{ exmtrans('change_set.created_at') }}</th>
                    <th>{{ exmtrans('change_set.status') }}</th>
                    <th>{{ exmtrans('change_set.decided_by') }}</th>
                </tr></thead>
                <tbody>
                @foreach($sets as $set)
                    <tr data-change-set="{{ $set->id }}" data-status="{{ $set->status }}">
                        <td>@if($set->status === \Exceedone\Exment\Model\ChangeSet::DRAFT)<input type="checkbox" name="ids[]" value="{{ $set->id }}" aria-label="{{ $set->number() }}">@endif</td>
                        <td><a href="{{ admin_urls('change_sets', $set->id) }}">{{ $set->number() }}</a></td>
                        <td><a href="{{ admin_urls('change_sets', $set->id) }}">{{ $set->title }}</a>
                            @if($set->is_ai) <span class="label label-info" data-change-set-ai="{{ $set->id }}">{{ exmtrans('change_set.ai_mark') }}</span>@endif
                            @if(!empty($sameTable[$set->id])) <span class="label label-warning" data-change-set-same-table="{{ $set->id }}" title="{{ implode(', ', array_map(fn ($i) => '#' . $i, $sameTable[$set->id])) }}">{{ exmtrans('change_set.message.same_table_waiting') }}</span>@endif</td>
                        <td>{{ $name($set->author_user_id) }}</td>
                        <td>{{ $set->created_at?->format('Y-m-d H:i') }}</td>
                        <td><span class="label {{ $set->isOpen() ? 'label-primary' : 'label-default' }}">{{ exmtrans('change_set.statuses.' . $set->status) }}</span></td>
                        <td>{{ isset($set->decided_by) ? $name($set->decided_by) : '' }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
            @endif
        </div>
        @if($sets->contains(fn ($s) => $s->status === \Exceedone\Exment\Model\ChangeSet::DRAFT))
        <div class="box-footer"><p class="help-block pull-left">{{ exmtrans('change_set.bulk_help') }}</p><button type="submit" class="btn btn-primary pull-right" id="change-set-bulk">{{ exmtrans('change_set.bulk_approve') }}</button></div>
        @endif
    </form>
</div>

<div class="box box-default collapsed-box" id="change-set-settings">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('change_set.settings') }}</h3>
        <div class="box-tools pull-right"><button type="button" class="btn btn-box-tool" data-widget="collapse"><i class="fa fa-plus"></i></button></div></div>
    <form method="post" action="{{ admin_urls('change_sets', 'settings') }}">
        <input type="hidden" name="_token" value="{{ csrf_token() }}">
        <div class="box-body">
            <div class="checkbox"><label><input type="checkbox" name="require_ai" value="1" @if($rule->active) checked @endif> {{ exmtrans('change_set.require_ai') }}</label></div>
            <div class="checkbox"><label><input type="checkbox" name="self_approve" value="1" @if($rule->self_approve) checked @endif> {{ exmtrans('change_set.self_approve') }}</label>
                <p class="help-block">{{ exmtrans('change_set.self_approve_help') }}</p></div>
            <h4>{{ exmtrans('change_set.tables') }}</h4>
            <p class="help-block">{{ exmtrans('change_set.tables_help') }}</p>
            @foreach($tables as $table)
            <div class="checkbox"><label><input type="checkbox" name="exempt[]" value="{{ $table->id }}" @if(in_array(intval($table->id), $exempt, true)) checked @endif> {{ $table->table_view_name }} ({{ $table->table_name }})</label></div>
            @endforeach
        </div>
        <div class="box-footer"><button type="submit" class="btn btn-primary pull-right" id="change-set-settings-save">{{ trans('admin.save') }}</button></div>
    </form>
</div>
