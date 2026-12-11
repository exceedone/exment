{{-- SQL Server without online index builds: the indexes of the typed columns are not created after the cutover
     (mode "refused", the default) or are built offline and lock the table (mode "offline"). Nothing is shown for
     "online" or on another driver (mode null). --}}
@if(in_array($mode ?? null, ['refused', 'offline'], true))
<div class="alert alert-warning">{{ exmtrans('storage_conversion.cutover_sqlsrv_index_' . $mode) }}</div>
@endif
