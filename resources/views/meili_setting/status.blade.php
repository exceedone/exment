{{-- The state of the full-text search (Meilisearch): MeiliSettingController@index (ISS02836) --}}
@php
    $icon = ['ok' => 'fa-check-circle text-success', 'warn' => 'fa-exclamation-triangle text-warning', 'ng' => 'fa-times-circle text-danger'];
    $overallClass = ['ok' => 'box-success', 'warn' => 'box-warning', 'ng' => 'box-danger'];
    $script = 'vendor/exceedone/exment/resources/meilisearch';
    $commands = [
        'linux' => "cd {$basePath}\nsudo sh {$script}/install-meilisearch.sh",
        'windows' => "cd {$basePath}\npowershell -ExecutionPolicy Bypass -File " . str_replace('/', '\\', $script) . "\\install-meilisearch.ps1",
        'docker' => "docker compose -f docker-compose.yml -f docker-compose.meilisearch.yml up -d\ndocker compose exec php php artisan exment:meili-setup",
    ];
@endphp
<div class="box {{ $overallClass[$overall] ?? 'box-default' }}" id="meili-status" data-state="{{ $overall }}">
    <div class="box-header with-border">
        <h3 class="box-title">{{ exmtrans('meili_status.title') }}</h3>
    </div>
    <div class="box-body">
        <p class="meili-status-overall"><strong>{{ exmtrans('meili_status.overall.' . $overall) }}</strong></p>
        <ul class="list-unstyled meili-status-checks" style="margin-bottom: 12px;">
            @foreach($checks as $check)
            @php $state = explode('_', $check['state'])[0]; @endphp
            <li class="meili-status-check" data-check="{{ $check['key'] }}" data-state="{{ $state }}" style="margin-bottom: 4px;">
                <i class="fa fa-fw {{ $icon[$state] ?? 'fa-circle' }}"></i> {{ $check['text'] }}
                @if($check['hint'] !== '')
                    <br><small class="text-muted" style="margin-left: 22px;">{{ $check['hint'] }}</small>
                @endif
            </li>
            @endforeach
        </ul>
        <form method="post" action="{{ admin_urls('meili_setting', 'test') }}" style="display: inline;">
            <input type="hidden" name="_token" value="{{ csrf_token() }}">
            <button type="submit" class="btn btn-sm btn-default meili-status-test"><i class="fa fa-plug"></i> {{ exmtrans('meili_status.button_test') }}</button>
        </form>
        <form method="post" action="{{ admin_urls('meili_setting', 'reindex') }}" style="display: inline; margin-left: 5px;"
            data-exment-confirm="{{ exmtrans('meili_status.confirm_reindex', ['count' => $tables]) }}" data-exment-confirm-cancel="{{ trans('admin.cancel') }}">
            <input type="hidden" name="_token" value="{{ csrf_token() }}">
            <button type="submit" class="btn btn-sm btn-default meili-status-reindex"><i class="fa fa-refresh"></i> {{ exmtrans('meili_status.button_reindex') }}</button>
        </form>

        <h4 style="margin-top: 20px;">{{ exmtrans('meili_status.install_title') }}</h4>
        <p class="text-muted">{{ exmtrans('meili_status.install_help') }}</p>
        <ul class="nav nav-tabs" role="tablist">
            @foreach(['linux', 'windows', 'docker', 'cloud'] as $kind)
            <li class="nav-item {{ $loop->first ? 'active' : '' }}"><a class="nav-link {{ $loop->first ? 'active' : '' }}" href="#meili-install-{{ $kind }}" data-toggle="tab" data-bs-toggle="tab" role="tab">{{ exmtrans('meili_status.install.' . $kind) }}</a></li>
            @endforeach
        </ul>
        <div class="tab-content" style="padding: 10px 0;">
            @foreach(['linux', 'windows', 'docker'] as $kind)
            <div class="tab-pane {{ $loop->first ? 'active show' : '' }}" id="meili-install-{{ $kind }}" role="tabpanel">
                <p>{{ exmtrans('meili_status.install_' . $kind . '_help') }}</p>
                <pre class="meili-install-command" style="white-space: pre-wrap;">{{ $commands[$kind] }}</pre>
            </div>
            @endforeach
            <div class="tab-pane" id="meili-install-cloud" role="tabpanel">
                <p>{{ exmtrans('meili_status.install_cloud_help', ['index' => $siteIndex ?? '']) }}</p>
            </div>
        </div>
    </div>
</div>
