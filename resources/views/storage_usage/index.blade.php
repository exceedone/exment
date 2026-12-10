{{-- The page "Storage usage" (ISS03075): StorageUsageController. --}}
@php
    $groups = $breakdown['groups'];
    $total = max(1, array_sum(array_map('intval', array_filter($groups, 'is_numeric'))));
    $ago = function ($timestamp) {
        return isset($timestamp) ? \Carbon\Carbon::createFromTimestamp(intval($timestamp))->locale(app()->getLocale())->diffForHumans() : '-';
    };
    $measuredAt = \Carbon\Carbon::createFromTimestamp(intval($breakdown['measured_at']))->setTimezone(config('app.timezone'))->format('Y-m-d H:i');
    $deletable = 0;
    foreach ($breakdown['temps'] as $temp) {
        $deletable += intval($temp['deletable_bytes']);
    }
@endphp
<div id="storage-usage">
@foreach($sections as $section)
    <div class="storage-usage-section">{!! $section !!}</div>
@endforeach

<div class="box box-default" id="storage-usage-breakdown">
    <div class="box-header with-border">
        <h3 class="box-title">{{ exmtrans('storage_usage.breakdown') }}</h3>
        <div class="box-tools">
            <a href="{{ $url }}?refresh=1" class="btn btn-sm btn-default storage-usage-refresh"><i class="fa fa-refresh"></i> {{ exmtrans('storage_usage.refresh') }}</a>
        </div>
    </div>
    <div class="box-body">
        <table class="table table-condensed storage-usage-groups" style="max-width: 760px;">
            <thead><tr>
                <th>{{ exmtrans('storage_usage.column.item') }}</th>
                <th class="text-right" style="width: 130px;">{{ exmtrans('storage_usage.column.size') }}</th>
                <th style="width: 260px;"></th>
            </tr></thead>
            <tbody>
            @foreach(\Exceedone\Exment\Services\StorageUsage::GROUPS as $group)
                @php($bytes = $groups[$group] ?? null)
                <tr class="storage-usage-group" data-key="{{ $group }}">
                    <td>{{ exmtrans('storage_usage.groups.' . $group) }}
                        @if(!empty($breakdown['remote'][$group]))<small class="text-muted"> ({{ exmtrans('storage_usage.remote') }})</small>@endif
                        @if($group === 'temp')<br><small class="text-muted">{{ exmtrans('storage_usage.temp_help') }}</small>@endif
                        @if($group === 'db' && is_null($bytes))<br><small class="text-muted">{{ exmtrans('storage_usage.no_tables') }}</small>@endif
                    </td>
                    <td class="text-right storage-usage-size" style="white-space: nowrap;">{{ is_null($bytes) ? '-' : bytesToHuman(intval($bytes)) }}</td>
                    <td>@if(!is_null($bytes))<div class="storage-usage-bar" style="width: 240px; max-width: 100%; height: 8px; margin-top: 7px; background: #e9ecef; border-radius: 4px; overflow: hidden;"><div style="height: 8px; width: {{ min(100, round(intval($bytes) * 100 / $total, 1)) }}%; background: #3c8dbc;"></div></div>@endif</td>
                </tr>
            @endforeach
            </tbody>
            <tfoot><tr>
                <th>{{ exmtrans('storage_usage.total') }}</th>
                <th class="text-right storage-usage-total" style="white-space: nowrap;">{{ bytesToHuman(array_sum(array_map('intval', array_filter($groups, 'is_numeric')))) }}</th>
                <th></th>
            </tr></tfoot>
        </table>
        <p class="help-block">
            {{ exmtrans('storage_usage.measured_at', ['time' => $measuredAt, 'minutes' => $cacheMinutes]) }}
            @if($breakdown['partial'])
            <br><span class="text-warning storage-usage-partial"><i class="fa fa-exclamation-triangle"></i> {{ exmtrans('storage_usage.partial') }}</span>
            @endif
        </p>
    </div>
</div>

<div class="row">
    <div class="col-md-6">
        <div class="box box-default" id="storage-usage-tables">
            <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('storage_usage.tables_header', ['count' => \Exceedone\Exment\Services\StorageUsage::TOP]) }}</h3></div>
            <div class="box-body">
            @if(count($breakdown['tables']) === 0)
                <p class="text-muted storage-usage-no-tables">{{ exmtrans('storage_usage.no_tables') }}</p>
            @else
                <table class="table table-condensed table-hover">
                    <thead><tr>
                        <th>{{ exmtrans('storage_usage.column.table') }}</th>
                        <th class="text-right">{{ exmtrans('storage_usage.column.rows') }}</th>
                        <th class="text-right">{{ exmtrans('storage_usage.column.size') }}</th>
                    </tr></thead>
                    <tbody>
                    @foreach($breakdown['tables'] as $table)
                        <tr class="storage-usage-table">
                            <td>@if(isset($table['label'])){{ $table['label'] }} @endif<code>{{ $table['name'] }}</code></td>
                            <td class="text-right">{{ number_format($table['rows']) }}</td>
                            <td class="text-right" style="white-space: nowrap;">{{ bytesToHuman($table['bytes']) }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
                <p class="help-block">{{ exmtrans('storage_usage.tables_help') }}</p>
            @endif
            </div>
        </div>
    </div>
    <div class="col-md-6">
        <div class="box box-default" id="storage-usage-folders">
            <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('storage_usage.folders_header', ['count' => \Exceedone\Exment\Services\StorageUsage::TOP]) }}</h3></div>
            <div class="box-body">
            @if(count($breakdown['folders']) === 0)
                <p class="text-muted">{{ exmtrans('storage_usage.no_folders') }}</p>
            @else
                <table class="table table-condensed table-hover">
                    <thead><tr>
                        <th>{{ exmtrans('storage_usage.column.folder') }}</th>
                        <th class="text-right">{{ exmtrans('storage_usage.column.size') }}</th>
                    </tr></thead>
                    <tbody>
                    @foreach($breakdown['folders'] as $folder)
                        <tr class="storage-usage-folder">
                            <td><code>{{ $folder['path'] }}</code></td>
                            <td class="text-right" style="white-space: nowrap;">{{ bytesToHuman($folder['bytes']) }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
                <p class="help-block">{{ exmtrans('storage_usage.folders_help') }}</p>
            @endif
            </div>
        </div>
    </div>
</div>

<div class="box box-default" id="storage-usage-temps">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('storage_usage.temp_header') }}</h3></div>
    <div class="box-body">
        <p class="help-block">{{ exmtrans('storage_usage.temp_description', ['minutes' => $minAgeMinutes]) }}</p>
        @if($breakdown['busy'])
        <p class="text-warning storage-usage-busy"><i class="fa fa-exclamation-triangle"></i> {{ exmtrans('storage_usage.message.busy') }}</p>
        @endif
        <table class="table table-condensed storage-usage-temp-list">
            <thead><tr>
                <th>{{ exmtrans('storage_usage.column.location') }}</th>
                <th class="text-right">{{ exmtrans('storage_usage.column.files') }}</th>
                <th class="text-right">{{ exmtrans('storage_usage.column.size') }}</th>
                <th class="text-right">{{ exmtrans('storage_usage.column.oldest') }}</th>
                <th class="text-right">{{ exmtrans('storage_usage.column.deletable') }}</th>
            </tr></thead>
            <tbody>
            @foreach($breakdown['temps'] as $key => $temp)
                <tr class="storage-usage-temp" data-key="{{ $key }}">
                    <td>{{ exmtrans('storage_usage.temps.' . $key) }}<br><small class="text-muted"><code>{{ $temp['path'] }}</code></small></td>
                    <td class="text-right">{{ number_format($temp['files']) }}</td>
                    <td class="text-right" style="white-space: nowrap;">{{ bytesToHuman($temp['bytes']) }}</td>
                    <td class="text-right" style="white-space: nowrap;">{{ $ago($temp['oldest']) }}</td>
                    <td class="text-right storage-usage-deletable" style="white-space: nowrap;">{{ bytesToHuman($temp['deletable_bytes']) }}</td>
                </tr>
                @if(count($temp['entries']) > 0)
                <tr class="storage-usage-temp-entries"><td colspan="5" style="border-top: none; padding-left: 24px;">
                    <details>
                        <summary class="text-muted" style="cursor: pointer;">{{ exmtrans('storage_usage.entries', ['count' => $temp['entry_count'], 'shown' => count($temp['entries'])]) }}</summary>
                        <table class="table table-condensed" style="margin: 4px 0 0; max-width: 760px;">
                            <thead><tr>
                                <th>{{ exmtrans('storage_usage.column.name') }}</th>
                                <th class="text-right">{{ exmtrans('storage_usage.column.files') }}</th>
                                <th class="text-right">{{ exmtrans('storage_usage.column.size') }}</th>
                                <th class="text-right">{{ exmtrans('storage_usage.column.changed') }}</th>
                                <th class="text-right">{{ exmtrans('storage_usage.column.deletable') }}</th>
                            </tr></thead>
                            <tbody>
                            @foreach($temp['entries'] as $entry)
                                <tr>
                                    <td><code>{{ $entry['name'] }}</code></td>
                                    <td class="text-right">{{ number_format($entry['files']) }}</td>
                                    <td class="text-right" style="white-space: nowrap;">{{ bytesToHuman($entry['bytes']) }}</td>
                                    <td class="text-right" style="white-space: nowrap;">{{ $ago($entry['changed']) }}</td>
                                    <td class="text-right" style="white-space: nowrap;">{{ bytesToHuman($entry['deletable_bytes']) }}</td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </details>
                </td></tr>
                @endif
            @endforeach
            </tbody>
        </table>
        @if($deletable > 0)
        <form method="post" action="{{ $url }}/clean" id="storage-usage-clean" style="display: inline;"
            data-exment-confirm="{{ exmtrans('storage_usage.clean_confirm', ['minutes' => $minAgeMinutes, 'size' => bytesToHuman($deletable)]) }}" data-exment-confirm-danger="1">
            <input type="hidden" name="_token" value="{{ csrf_token() }}">
            <button type="submit" class="btn btn-sm btn-danger"><i class="fa fa-trash"></i> {{ exmtrans('storage_usage.clean_button', ['size' => bytesToHuman($deletable)]) }}</button>
        </form>
        @else
        <p class="text-muted storage-usage-nothing">{{ exmtrans('storage_usage.nothing_to_delete') }}</p>
        @endif
    </div>
</div>
</div>
