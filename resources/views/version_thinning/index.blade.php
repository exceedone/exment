{{-- The thinning of the older versions of the attachments (ISS02982): VersionThinningController. --}}
@php($old = fn ($key) => old($key, $settings[$key]))
<div class="box box-default" id="version-thinning-settings">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('version_thinning.policy') }}</h3></div>
    <form method="post" action="{{ $url }}/settings" class="form-horizontal">
        <input type="hidden" name="_token" value="{{ csrf_token() }}">
        <div class="box-body">
            <p class="help-block">{{ exmtrans('version_thinning.policy_help') }}</p>
            <div class="form-group row"><label class="col-sm-3 control-label">{{ exmtrans('version_thinning.mode') }}</label>
                <div class="col-sm-8">
                    @foreach(\Exceedone\Exment\Services\VersionThinning::MODES as $mode)
                    <div class="radio"><label><input type="radio" name="mode" value="{{ $mode }}" @if($old('mode') === $mode) checked @endif> <strong>{{ exmtrans('version_thinning.modes.' . $mode) }}</strong></label>
                        <p class="help-block">{{ exmtrans('version_thinning.modes_help.' . $mode) }}</p></div>
                    @endforeach
                </div></div>
            <div class="form-group row"><label class="col-sm-3 control-label">{{ exmtrans('version_thinning.count') }}</label>
                <div class="col-sm-2"><input type="number" class="form-control" name="count" min="1" max="10000" required value="{{ $old('count') }}"></div></div>
            <div class="form-group row"><label class="col-sm-3 control-label">{{ exmtrans('version_thinning.days') }}</label>
                <div class="col-sm-2"><input type="number" class="form-control" name="days" min="0" max="36500" required value="{{ $old('days') }}"></div>
                <div class="col-sm-6"><p class="help-block">{{ exmtrans('version_thinning.days_help') }}</p></div></div>
            <div class="form-group row"><label class="col-sm-3 control-label">{{ exmtrans('version_thinning.max') }}</label>
                <div class="col-sm-2"><input type="number" class="form-control" name="max" min="1" max="10000" required value="{{ $old('max') }}"></div>
                <div class="col-sm-6"><p class="help-block">{{ exmtrans('version_thinning.max_help') }}</p></div></div>
            <div class="form-group row"><label class="col-sm-3 control-label">{{ exmtrans('version_thinning.batch') }}</label>
                <div class="col-sm-2"><input type="number" class="form-control" name="batch" min="1" max="100000" required value="{{ $old('batch') }}"></div>
                <div class="col-sm-6"><p class="help-block">{{ exmtrans('version_thinning.batch_help') }}</p></div></div>
            <div class="form-group row"><label class="col-sm-3 control-label">{{ exmtrans('version_thinning.trash_days') }}</label>
                <div class="col-sm-2"><input type="number" class="form-control" name="trash_days" min="1" max="3650" required value="{{ $old('trash_days') }}"></div>
                <div class="col-sm-6"><p class="help-block">{{ exmtrans('version_thinning.trash_days_help') }}</p></div></div>
            {{-- S3 only: the older versions to a cheaper storage class (ISS02982, stage 2d) --}}
            @if(\Exceedone\Exment\Services\VersionThinning::onS3())
            <div class="form-group row" data-ia-days><label class="col-sm-3 control-label">{{ exmtrans('version_thinning.ia_days') }}</label>
                <div class="col-sm-2"><input type="number" class="form-control" name="ia_days" min="0" max="3650" value="{{ $old('ia_days') }}"></div>
                <div class="col-sm-6"><p class="help-block">{{ exmtrans('version_thinning.ia_days_help') }}</p></div></div>
            @endif
            @if(session()->has('version_thinning_confirm'))
            @php($confirm = session('version_thinning_confirm'))
            <div class="form-group row"><div class="col-sm-offset-3 col-sm-8"><div class="alert alert-warning" id="version-thinning-confirm">
                <label><input type="checkbox" name="confirm" value="{{ $confirm['versions'] }}"> {{ exmtrans('version_thinning.confirm_check', ['count' => $confirm['versions'], 'size' => bytesToHuman($confirm['bytes'])]) }}</label>
            </div></div></div>
            @endif
        </div>
        <div class="box-footer"><button type="submit" class="btn btn-default pull-right">{{ trans('admin.save') }}</button></div>
    </form>
</div>

<div class="box box-default" id="version-thinning-tables">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('version_thinning.table_policies') }}</h3></div>
    <form method="post" action="{{ $url }}/policies">
        <input type="hidden" name="_token" value="{{ csrf_token() }}">
        <div class="box-body table-responsive">
            <p class="help-block">{{ exmtrans('version_thinning.table_policies_help') }}</p>
            @if(count($tables) === 0)
                <p class="help-block">{{ exmtrans('version_thinning.no_tables') }}</p>
            @else
            <table class="table table-condensed">
                <thead><tr><th>{{ exmtrans('version_thinning.table') }}</th><th style="width:220px">{{ exmtrans('version_thinning.mode') }}</th><th style="width:110px">{{ exmtrans('version_thinning.count') }}</th><th style="width:110px">{{ exmtrans('version_thinning.days') }}</th><th style="width:110px">{{ exmtrans('version_thinning.max') }}</th></tr></thead>
                <tbody>
                @foreach($tables as $tableName => $table)
                    @php($tp = old('policies.' . $tableName, $table['policy'] ?? ['mode' => 'inherit']))
                    <tr data-table-policy="{{ $tableName }}">
                        <td>{{ $table['label'] }}<div class="help-block" style="margin:0">{{ $tableName }}</div></td>
                        <td><select class="form-control input-sm" name="policies[{{ $tableName }}][mode]">
                            @foreach(\Exceedone\Exment\Services\VersionThinning::POLICY_MODES as $mode)
                                <option value="{{ $mode }}" @selected(($tp['mode'] ?? 'inherit') === $mode)>{{ exmtrans('version_thinning.policy_modes.' . $mode) }}</option>
                            @endforeach
                        </select></td>
                        <td><input type="number" class="form-control input-sm" name="policies[{{ $tableName }}][count]" min="1" max="10000" value="{{ $tp['count'] ?? $settings['count'] }}"></td>
                        <td><input type="number" class="form-control input-sm" name="policies[{{ $tableName }}][days]" min="0" max="36500" value="{{ $tp['days'] ?? $settings['days'] }}"></td>
                        <td><input type="number" class="form-control input-sm" name="policies[{{ $tableName }}][max]" min="1" max="10000" value="{{ $tp['max'] ?? $settings['max'] }}"></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
            @endif
            @if(session()->has('version_thinning_tables_confirm'))
            @php($tconfirm = session('version_thinning_tables_confirm'))
            <div class="alert alert-warning" id="version-thinning-tables-confirm">
                <label><input type="checkbox" name="confirm" value="{{ $tconfirm['versions'] }}"> {{ exmtrans('version_thinning.confirm_check', ['count' => $tconfirm['versions'], 'size' => bytesToHuman($tconfirm['bytes'])]) }}</label>
            </div>
            @endif
        </div>
        @if(count($tables) > 0)
        <div class="box-footer"><button type="submit" class="btn btn-default pull-right">{{ trans('admin.save') }}</button></div>
        @endif
    </form>
</div>

<div class="box box-default" id="version-thinning-preview">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('version_thinning.preview') }}</h3></div>
    <div class="box-body">
        @if(isset($preview))
            @if(intval($preview['versions']) === 0 && intval($preview['file_versions'] ?? 0) === 0)
            <p data-preview-versions="0">{{ exmtrans('version_thinning.preview_none') }}</p>
            @elseif(intval($preview['versions']) > 0)
            <p data-preview-versions="{{ $preview['versions'] }}">{{ exmtrans('version_thinning.preview_result', ['versions' => $preview['versions'], 'documents' => $preview['documents'], 'size' => bytesToHuman($preview['bytes']), 'nights' => $preview['nights']]) }}@if($preview['estimated']) {{ exmtrans('version_thinning.estimated') }}@endif</p>
            @endif
            @if(($preview['file_versions'] ?? 0) > 0)
            <p data-preview-file-versions="{{ $preview['file_versions'] }}">{{ exmtrans('version_thinning.preview_files', ['versions' => $preview['file_versions'], 'files' => $preview['files'], 'size' => bytesToHuman($preview['file_bytes'])]) }}</p>
            @endif
        @else
            <p class="help-block">{{ exmtrans('version_thinning.preview_help') }}</p>
        @endif
        <a class="btn btn-default btn-sm" href="{{ $url }}?preview=1"><i class="fa fa-calculator"></i> {{ exmtrans('version_thinning.preview_button') }}</a>
        <form method="post" action="{{ $url }}/run" style="display:inline" data-exment-confirm="{{ exmtrans('version_thinning.run_confirm') }}">
            <input type="hidden" name="_token" value="{{ csrf_token() }}">
            <button type="submit" class="btn btn-warning btn-sm"><i class="fa fa-scissors"></i> {{ exmtrans('version_thinning.run') }}</button>
        </form>
    </div>
</div>

<div class="box box-default" id="version-thinning-trash">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('version_thinning.trash') }}</h3></div>
    <div class="box-body">
        <p data-trash-count="{{ $trash['count'] }}" data-trash-file-count="{{ $trash['file_count'] }}">{{ exmtrans('version_thinning.trash_count', ['count' => $trash['count']]) }}@if($trash['file_count'] > 0) {{ exmtrans('version_thinning.trash_files', ['count' => $trash['file_count']]) }}@endif @if(isset($trash['next_purge'])) {{ exmtrans('version_thinning.next_purge', ['date' => $trash['next_purge']]) }}@endif</p>
        @if($trash['count'] + $trash['file_count'] > 0)
        <form method="post" action="{{ $url }}/restore" data-exment-confirm="{{ exmtrans('version_thinning.restore_confirm', ['count' => $trash['count'] + $trash['file_count']]) }}">
            <input type="hidden" name="_token" value="{{ csrf_token() }}">
            <button type="submit" class="btn btn-default btn-sm"><i class="fa fa-undo"></i> {{ exmtrans('version_thinning.restore') }}</button>
        </form>
        @endif
    </div>
</div>

<div class="box box-default" id="version-thinning-storage">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('version_thinning.storage') }}</h3></div>
    <div class="box-body">
        @if(count($stats) === 0)
            <p class="help-block" data-storage-empty>{{ exmtrans('version_thinning.storage_none') }}</p>
        @else
            <p class="help-block">{{ exmtrans('version_thinning.storage_at', ['at' => \Exceedone\Exment\Services\UserTimezone::display(strval($stats['at'] ?? ''))]) }}@if(($stats['documents']['unknown'] ?? 0) > 0) {{ exmtrans('version_thinning.storage_unknown', ['count' => $stats['documents']['unknown']]) }}@endif</p>
            <table class="table table-condensed" data-storage-totals>
                <thead><tr><th></th><th>{{ exmtrans('version_thinning.storage_versions') }}</th><th>{{ exmtrans('version_thinning.storage_size') }}</th><th>{{ exmtrans('version_thinning.trash') }}</th></tr></thead>
                <tbody>
                    <tr><th>{{ exmtrans('version_thinning.storage_documents') }}</th><td>{{ $stats['documents']['versions'] ?? 0 }}</td><td>{{ bytesToHuman($stats['documents']['bytes'] ?? 0) }}</td><td>{{ $stats['documents']['trash'] ?? 0 }} ({{ bytesToHuman($stats['documents']['trash_bytes'] ?? 0) }})</td></tr>
                    <tr><th>{{ exmtrans('version_thinning.storage_files') }}</th><td>{{ $stats['files']['versions'] ?? 0 }}</td><td>{{ bytesToHuman($stats['files']['bytes'] ?? 0) }}</td><td>{{ $stats['files']['trash'] ?? 0 }} ({{ bytesToHuman($stats['files']['trash_bytes'] ?? 0) }})</td></tr>
                </tbody>
            </table>
            @foreach(['tables' => 'storage_by_table', 'workspaces' => 'storage_by_workspace', 'users' => 'storage_by_user'] as $part => $title)
                @if(count($stats[$part] ?? []) > 0)
                <h4 style="font-size:1em;margin-top:16px">{{ exmtrans('version_thinning.' . $title) }}</h4>
                <table class="table table-condensed" data-storage-part="{{ $part }}">
                    <thead><tr><th>{{ exmtrans('version_thinning.' . $title) }}</th><th style="width:120px">{{ exmtrans('version_thinning.storage_versions') }}</th><th style="width:120px">{{ exmtrans('version_thinning.storage_size') }}</th></tr></thead>
                    <tbody>
                    @foreach(array_slice($stats[$part], 0, 20) as $row)
                        {{-- by creator: a user in the trash still by name; none recorded, or deleted for good: "Unknown" (a number tells nobody who it was) --}}
                        @php($storageUser = $part === 'users' && intval($row['id'] ?? 0) > 0 ? getModelName(\Exceedone\Exment\Enums\SystemTableName::USER)::withTrashed()->find($row['id']) : null)
                        @php($storageLabel = $part === 'users' ? (isset($storageUser) ? $storageUser->getLabel() : exmtrans('version_thinning.creator_unknown')) : ($row['label'] ?? ''))
                        <tr><td>{{ $storageLabel }}</td><td>{{ intval($row['versions'] ?? 0) }}</td><td>{{ bytesToHuman(intval($row['bytes'] ?? 0)) }}</td></tr>
                    @endforeach
                    </tbody>
                </table>
                @endif
            @endforeach
        @endif
        @if(count($monthly) > 0)
            <h4 style="font-size:1em;margin-top:16px">{{ exmtrans('version_thinning.storage_monthly') }}</h4>
            <table class="table table-condensed" data-storage-monthly>
                <thead><tr><th>{{ exmtrans('version_thinning.storage_month') }}</th><th>{{ exmtrans('version_thinning.log_trashed') }}</th><th>{{ exmtrans('version_thinning.log_purged') }}</th></tr></thead>
                <tbody>
                @foreach($monthly as $month => $row)
                    <tr><td>{{ $month }}</td><td>{{ intval($row['trashed'] ?? 0) }} ({{ bytesToHuman(intval($row['bytes'] ?? 0)) }})</td><td>{{ intval($row['purged'] ?? 0) }}</td></tr>
                @endforeach
                </tbody>
            </table>
        @endif
        <form method="post" action="{{ $url }}/stats" style="margin-top:8px">
            <input type="hidden" name="_token" value="{{ csrf_token() }}">
            <button type="submit" class="btn btn-default btn-sm"><i class="fa fa-refresh"></i> {{ exmtrans('version_thinning.storage_count') }}</button>
        </form>
    </div>
</div>

<div class="box box-default" id="version-thinning-log">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('version_thinning.log') }}</h3></div>
    <div class="box-body table-responsive no-padding">
        @if(count($log) === 0)
            <p class="help-block" style="padding:10px">{{ exmtrans('version_thinning.log_empty') }}</p>
        @else
        <table class="table table-hover">
            <thead><tr><th>{{ exmtrans('version_thinning.log_at') }}</th><th>{{ exmtrans('version_thinning.mode') }}</th><th>{{ exmtrans('version_thinning.log_trashed') }}</th><th>{{ exmtrans('version_thinning.log_sources') }}</th><th>{{ exmtrans('version_thinning.log_purged') }}</th><th>{{ exmtrans('version_thinning.log_by') }}</th></tr></thead>
            <tbody>
            @foreach($log as $row)
                @php($user = isset($row['by']) ? getModelName(\Exceedone\Exment\Enums\SystemTableName::USER)::find($row['by']) : null)
                <tr>
                    <td>{{ \Exceedone\Exment\Services\UserTimezone::display(strval($row['at'] ?? '')) }}</td>
                    <td>{{ ($row['mode'] ?? '') === 'restore' ? exmtrans('version_thinning.restored', ['count' => intval($row['restored'] ?? 0)]) : exmtrans('version_thinning.modes.' . (in_array($row['mode'] ?? null, \Exceedone\Exment\Services\VersionThinning::MODES, true) ? $row['mode'] : 'auto')) }}</td>
                    <td>{{ intval($row['trashed'] ?? 0) + intval($row['file_trashed'] ?? 0) }} ({{ bytesToHuman(intval($row['bytes'] ?? 0) + intval($row['file_bytes'] ?? 0)) }})</td>
                    <td>{{ \Exceedone\Exment\Services\VersionThinning::sourcesText($row) }}</td>
                    <td>{{ intval($row['purged'] ?? 0) + intval($row['file_purged'] ?? 0) }}</td>
                    <td>{{ isset($row['by']) ? (isset($user) ? $user->getLabel() : '#' . intval($row['by'])) : exmtrans('version_thinning.night') }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
        @endif
    </div>
</div>
