{{-- The last backup, and whether its database dumps were written to the end (ISS03003): BackupController@index --}}
@if(isset($last))
@php
    $run = $last['run'];
    $ok = $last['checked'] && $last['incomplete'] === 0 && in_array($run->status, ['succeeded', 'warning'], true);
    $class = !$last['checked'] ? 'default' : ($ok ? 'success' : 'danger');
@endphp
<div class="box box-{{ $class }} backup-last" id="backup-last" data-state="{{ !$last['checked'] ? 'not_checked' : ($ok ? 'complete' : 'incomplete') }}">
    <div class="box-header with-border">
        <h3 class="box-title">{{ exmtrans('backup.run.screen.last.header') }}</h3>
    </div>
    <div class="box-body">
        <p>
            {{ exmtrans('backup.run.screen.last.at', ['at' => optional($run->finished_at ?? $run->started_at)->format('Y/m/d H:i:s') ?? '-']) }}
            &nbsp;<span class="label label-{{ in_array($run->status, ['succeeded'], true) ? 'success' : ($run->status === 'warning' ? 'warning' : 'danger') }}">{{ exmtrans('backup.run.statuses.' . $run->status) }}</span>
        </p>
        @if(!$last['checked'])
            <p class="text-muted">{{ exmtrans('backup.run.screen.last.not_checked') }}</p>
        @elseif($ok)
            <p class="text-success"><i class="fa fa-check"></i> {{ exmtrans('backup.run.screen.last.complete', ['count' => $last['completed']]) }}</p>
        @else
            <div class="alert alert-danger">{{ exmtrans('backup.run.screen.last.incomplete', ['count' => $last['incomplete']]) }}</div>
        @endif
        <a class="btn btn-default btn-sm" href="{{ admin_urls('backup', 'runs', $run->uuid) }}"><i class="fa fa-list"></i> {{ exmtrans('backup.run.screen.last.open_run') }}</a>
        <a class="btn btn-default btn-sm" href="{{ admin_urls('backup', 'runs', $run->uuid, 'log') }}"><i class="fa fa-download"></i> {{ exmtrans('backup.run.screen.last.download_log') }}</a>
    </div>
</div>
@endif
