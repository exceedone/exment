{{-- The plugin market (ISS00420): PluginMarketController --}}
<div class="box box-default" id="plugin-market">
    <div class="box-header with-border">
        <h3 class="box-title">{{ exmtrans('plugin_market.header') }}</h3>
        <div class="box-tools">
            <form method="post" action="{{ $refreshUrl }}" style="display:inline">
                <input type="hidden" name="_token" value="{{ csrf_token() }}">
                <button type="submit" class="btn btn-sm btn-default"><i class="fa fa-refresh"></i> {{ exmtrans('plugin_market.refresh') }}</button>
            </form>
        </div>
    </div>
    <div class="box-body">
        <p class="text-muted">
            {{ exmtrans('plugin_market.sent_help', ['source' => $source]) }}<br>
            {{ exmtrans('plugin_market.checked_at', ['time' => $checkedAt]) }}
        </p>
        @if($uploadOff)
            <div class="alert alert-warning">{{ exmtrans('plugin_market.upload_off') }}</div>
        @endif
        @if(isset($error))
            <div class="alert alert-danger">{{ $error }}</div>
        @endif
        @if($unusable > 0)
            <p class="text-warning small">{{ exmtrans('plugin_market.unusable', ['count' => $unusable]) }}</p>
        @endif
        @if(count($rows) === 0)
            <p class="plugin-market-empty">{{ exmtrans('plugin_market.empty') }}</p>
        @else
        <div class="table-responsive">
        <table class="table table-hover plugin-market-table">
            <thead>
                <tr>
                    <th>{{ exmtrans('plugin_market.name') }}</th>
                    <th>{{ exmtrans('plugin_market.version') }}</th>
                    <th>{{ exmtrans('plugin_market.installed') }}</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
            @foreach($rows as $row)
                <tr data-uuid="{{ $row['uuid'] }}">
                    <td>{{ $row['name'] }}<div class="small text-muted">{{ $row['uuid'] }}</div></td>
                    <td>
                        {{ $row['version'] ?? '-' }}
                        @if($row['security'])
                            <span class="label label-danger"><i class="fa fa-shield"></i></span>
                        @endif
                    </td>
                    <td>
                        {{ $row['installed'] ?? '-' }}
                        <div class="small text-muted">{{ exmtrans('plugin_market.status.' . $row['status']) }}</div>
                        @foreach($row['advisories'] as $advisory)
                            <div class="small text-danger plugin-market-advisory"><i class="fa fa-exclamation-triangle"></i> {{ exmtrans('plugin_market.advisory_' . $advisory['kind'], ['id' => $advisory['id'], 'fixed' => $advisory['fixed'] ?? '-']) }}</div>
                        @endforeach
                    </td>
                    <td class="text-right">
                        @if(!$uploadOff)
                        @foreach($row['actions'] as $action)
                            <a class="btn btn-sm {{ $action === 'rollback' ? 'btn-default' : 'btn-primary' }}" href="{{ $row['confirmUrl']($action) }}">
                                {{ exmtrans('plugin_market.' . $action, ['version' => $row['previous']]) }}
                            </a>
                        @endforeach
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
        </div>
        @endif
    </div>
</div>
