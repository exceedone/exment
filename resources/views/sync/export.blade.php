<div class="box box-default" id="sync-export">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('sync.export.title', ['name' => $mapping->name]) }}</h3></div>
    <div class="box-body">
        <p>{{ $record->getLabel() }}</p>
        @if(isset($error))
            <div class="alert alert-danger">{{ $error }}</div>
        @else
            <p class="help-block">{{ isset($link) ? exmtrans('sync.export.help_again') : exmtrans('sync.export.help_new') }}</p>
            <p><span class="label label-info">{{ exmtrans('sync.export.kind.' . $result->kind) }}</span>
                @php($remoteUrl = isset($link) ? \Exceedone\Exment\Services\Sync\SyncUrls::safe($link->remote_url) : null)
                @if(isset($remoteUrl))
                    <a href="{{ $remoteUrl }}" target="_blank" rel="noopener noreferrer">{{ $link->remote_id }}</a>
                @endif
            </p>
            @if(count($result->changes) > 0)
                <table class="table table-condensed" id="sync-export-changes">
                    <thead>
                        <tr>
                            <th>{{ exmtrans('sync.export.field') }}</th>
                            <th>{{ exmtrans('sync.export.before') }}</th>
                            <th>{{ exmtrans('sync.export.after') }}</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                    @foreach($result->changes as $row)
                        <tr class="{{ $row['state'] === 'changed' ? 'warning' : '' }}" data-state="{{ $row['state'] }}">
                            <th>{{ $row['field'] }}@if($row['column'] !== '')<div class="small text-muted">{{ $row['column'] }}</div>@endif</th>
                            <td>{{ $row['before'] ?? '-' }}</td>
                            <td>{{ $row['after'] }}</td>
                            <td><span class="label label-{{ $row['state'] === 'changed' ? 'warning' : ($row['state'] === 'added' ? 'info' : 'default') }}">{{ exmtrans('sync.export.state.' . $row['state']) }}</span></td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            @elseif(count($result->summary) > 0)
                <table class="table table-condensed">
                    @foreach($result->summary as $label => $text)
                        <tr><th>{{ $label }}</th><td>{{ $text }}</td></tr>
                    @endforeach
                </table>
            @endif
            @foreach($result->notes as $note)
                <div class="alert alert-warning">{{ $note }}</div>
            @endforeach
        @endif
    </div>
    <div class="box-footer">
        <a class="btn btn-default" href="{{ $back }}">{{ trans('admin.back') }}</a>
        @if(!isset($error) && in_array($result->kind, ['created', 'updated'], true))
            <form method="post" action="{{ admin_urls('sync', 'mappings', $mapping->id, 'export', $record->id) }}" class="pull-right">
                <input type="hidden" name="_token" value="{{ csrf_token() }}">
                <button type="submit" class="btn btn-primary" data-sync-export-send>{{ exmtrans('sync.export.send') }}</button>
            </form>
        @endif
    </div>
</div>
