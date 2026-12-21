{{-- Execution boundary: shown on every page, so the screen never suggests an action can run when it cannot. --}}
@if(!$execution['available'])
<div class="alert alert-warning">
    <strong>{{ exmtrans('storage_conversion.execution_unavailable') }}</strong>
    <div>{{ exmtrans('storage_conversion.execution_unavailable_help') }}</div>
    <div>{{ exmtrans('storage_conversion.execution_unavailable_back_help') }}</div>
    <ul class="mb-0">
        @foreach($execution['missing'] as $code)
            {{-- a switch that is off: the server stopped it, the database, or the feature (where to turn it on) --}}
            <li>{{ in_array($code, [\Exceedone\Exment\Services\Storage\ConversionSwitch::MISSING_SERVER, \Exceedone\Exment\Services\Storage\ConversionSwitch::MISSING_FEATURE], true) ? \Exceedone\Exment\Services\Storage\ConversionSwitch::noteOf($code) : exmtrans('storage_conversion.missing_' . $code) }}</li>
        @endforeach
    </ul>
</div>
@endif
@if(!$execution['installed'])
<div class="alert alert-info">{{ exmtrans('storage_conversion.not_installed') }}</div>
@endif
<p class="text-muted">{{ exmtrans('storage_conversion.driver') }}: {{ $execution['driver'] }}</p>
{{-- a queue worker keeps the .env it was started with --}}
@if(empty($execution['queue_inline']))
{{-- the conversion jobs have their own queue: a worker must listen to it --}}
<p class="text-muted sc-worker-queue"><small>{{ exmtrans('storage_conversion.worker_queue_note', ['queues' => $execution['worker_queues'] ?? 'exment-storage,default']) }}</small></p>
<p class="text-muted"><small>{{ exmtrans('storage_conversion.worker_restart_note') }}</small></p>
@endif
@if(!empty($execution['queue_inline']))
<div class="alert alert-warning">
    <div>{{ exmtrans('storage_conversion.execution_queue_inline', ['queues' => $execution['worker_queues'] ?? 'exment-storage,default']) }}</div>
</div>
@endif
