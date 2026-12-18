@include('exment::storage-conversion.execution', ['execution' => $execution])

{{-- the tables of the page stay inside their box on a narrow screen: the cells wrap (the theme keeps them on one line) --}}
<style>
    .sc-wrap { width: 100%; }
    .sc-wrap th, .sc-wrap td { white-space: normal !important; overflow-wrap: anywhere; }
</style>
<div class="box card p-3">
    <div class="box-header with-border d-flex align-items-center border-bottom pb-2 mb-3">
        <h3 class="box-title fs-5 m-0"><i class="fa fa-table"></i> {{ exmtrans('storage_conversion.tables') }}</h3>
    </div>
    <div class="box-body table-responsive">
        <table class="table table-hover sc-wrap">
            <thead>
                <tr>
                    <th>{{ exmtrans('storage_conversion.col_table') }}</th>
                    <th>{{ exmtrans('storage_conversion.col_mode') }}</th>
                    <th>{{ exmtrans('storage_conversion.col_state') }}</th>
                    <th>{{ exmtrans('storage_conversion.col_generation') }}</th>
                    <th>{{ exmtrans('storage_conversion.col_out_of_range') }}</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                @foreach($tables as $row)
                <tr @if(!$row['system_table']) class="exm-storage-row" style="cursor: pointer;" tabindex="0" @endif>
                    <td>{{ $row['table_view_name'] }} <small class="text-muted">({{ $row['table_name'] }})</small>
                        @if(!empty($row['plugin_warning']))
                            <div class="text-warning exm-storage-plugin-warning"><small><i class="fa fa-exclamation-triangle"></i> {{ $row['plugin_warning'] }}</small></div>
                        @endif
                    </td>
                    @if($row['storage'])
                        <td>{{ $row['storage']['mode'] === 'physical' ? exmtrans('custom_table.storage_mode_physical') : ($row['storage']['mode'] === 'json' ? exmtrans('custom_table.storage_mode_json') : $row['storage']['mode']) }}</td>
                        <td>
                            @if(!empty($row['failure']))
                                {{-- a queued step failed and waits for "again": not "in progress" --}}
                                <span class="text-danger sc-list-failed">{{ exmtrans('storage_conversion.job_failed', [
                                    'step' => trans()->has('exment::exment.storage_conversion.job_step.' . $row['failure']['step']) ? exmtrans('storage_conversion.job_step.' . $row['failure']['step']) : $row['failure']['step'],
                                    'reason' => trans()->has('exment::exment.storage_conversion.job_reason.' . $row['failure']['reason']) ? exmtrans('storage_conversion.job_reason.' . $row['failure']['reason']) : $row['failure']['reason'],
                                ]) }}</span>
                            @else
                                {{ exmtrans('storage_conversion.state_' . $row['storage']['state']) }}
                            @endif
                        </td>
                        <td>{{ $row['storage']['generation'] }}</td>
                        <td class="sc-out-of-range">
                            @if(!empty($row['out_of_range']))
                                @if($row['out_of_range']['rows'] > 0)
                                    <span class="text-warning">{{ $row['out_of_range']['rows'] }}{{ $row['out_of_range']['complete'] ? '' : '+' }}</span>
                                @else
                                    0
                                @endif
                            @elseif(in_array($row['storage']['state'], ['dualwrite', 'backfilling', 'verifying', 'awaiting_confirmation', 'physical_read'], true))
                                {{-- not counted in this request (the list reads tables for a while only): the page of the table counts it --}}
                                <span class="text-muted">-</span>
                            @endif
                        </td>
                    @else
                        <td colspan="4" class="text-muted">{{ exmtrans('storage_conversion.not_installed') }}</td>
                    @endif
                    <td>
                        @if($row['system_table'])
                            <span class="text-muted">{{ exmtrans('storage_conversion.system_table') }}</span>
                        @else
                            <a href="{{ admin_url('storage_conversion/' . $row['id']) }}">{{ exmtrans('storage_conversion.detail') }}</a>
                        @endif
                    </td>
                </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>

<script>
// A row opens the detail of its table, like the Detail link (the link itself is clicked, so the admin's own
// navigation - PJAX - is used). Links and controls inside the row keep their own behaviour. Registered once.
(function () {
    if (window.exmStorageRowLink) {
        return;
    }
    window.exmStorageRowLink = true;
    var open = function (e) {
        var row = e.target.closest ? e.target.closest('tr.exm-storage-row') : null;
        if (!row || e.target.closest('a, button, input, select, textarea, label')) {
            return;
        }
        if (e.type === 'keydown' && e.key !== 'Enter') {
            return;
        }
        var link = row.querySelector('a[href]');
        if (link) {
            link.click();
        }
    };
    document.addEventListener('click', open);
    document.addEventListener('keydown', open);
})();
</script>
