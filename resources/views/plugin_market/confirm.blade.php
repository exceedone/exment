{{-- The plugin market (ISS00420): the confirmation of a change --}}
<div class="box box-warning" id="plugin-market-confirm">
    <div class="box-header with-border">
        <h3 class="box-title">{{ exmtrans('plugin_market.confirm_header') }}</h3>
    </div>
    <form method="post" action="{{ $runUrl }}">
        <input type="hidden" name="_token" value="{{ csrf_token() }}">
        <div class="box-body">
            <p class="lead">
                {{ exmtrans('plugin_market.confirm_' . $action, ['name' => $row['name'], 'version' => $action === 'rollback' ? $row['previous'] : $row['version'], 'installed' => $row['installed']]) }}
            </p>
            @if($action !== 'rollback')
                <p class="text-muted">{{ exmtrans('plugin_market.confirm_check') }}</p>
            @endif
            <p class="small text-muted">{{ $row['uuid'] }}</p>
        </div>
        <div class="box-footer">
            <a class="btn btn-default" href="{{ $backUrl }}">{{ exmtrans('plugin_market.cancel') }}</a>
            <button type="submit" class="btn btn-warning pull-right">{{ exmtrans('plugin_market.run') }}</button>
        </div>
    </form>
</div>
