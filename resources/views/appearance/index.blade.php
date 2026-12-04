{{-- Appearance (ISS03011): AppearanceController --}}
<div class="box box-default">
    <div class="box-header with-border">
        <h3 class="box-title">{{ exmtrans('appearance.theme.header') }}</h3>
    </div>
    <div class="box-body">
        <p>{{ exmtrans('appearance.theme.help') }}</p>
        @if(isset($forced))
        <div class="alert alert-info">{{ exmtrans('appearance.theme.forced', ['name' => $forced]) }}</div>
        @endif
        <table class="table table-hover exment-appearance-themes">
            <thead>
                <tr>
                    <th>{{ exmtrans('appearance.theme.name') }}</th>
                    <th>{{ exmtrans('appearance.theme.about') }}</th>
                    <th>{{ exmtrans('appearance.theme.parent') }}</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
            @foreach($themes as $theme)
                <tr data-theme="{{ $theme['name'] }}">
                    <td>
                        {{ $theme['label'] }}
                        <div class="small text-muted">{{ $theme['name'] }} · {{ exmtrans('appearance.theme.sources.' . $theme['source']) }}</div>
                    </td>
                    <td>
                        {{ $theme['description'] }}
                        @if(count($theme['problems']) > 0)
                        <div class="text-danger small">{{ exmtrans('appearance.theme.problems', ['views' => implode(', ', $theme['problems'])]) }}</div>
                        @endif
                        @if(count($theme['outdated'] ?? []) > 0)
                        <div class="text-warning small exm-theme-outdated"><i class="fa fa-exclamation-triangle"></i> {{ exmtrans('appearance.theme.outdated', ['views' => implode(', ', $theme['outdated'])]) }}</div>
                        @endif
                    </td>
                    <td>{{ $theme['parent'] ?? '-' }}</td>
                    <td class="text-right">
                        <a class="btn btn-sm btn-default" href="{{ admin_urls('appearance', 'child', $theme['name']) }}" title="{{ exmtrans('appearance.theme.child_help') }}"><i class="fa fa-download"></i> {{ exmtrans('appearance.theme.child') }}</a>
                        @if($theme['name'] === $active)
                            <span class="label label-success">{{ exmtrans('appearance.theme.in_use') }}</span>
                        @elseif(!isset($forced) && count($theme['problems']) === 0)
                            <form method="post" action="{{ $themeUrl }}" style="display:inline">
                                {{ csrf_field() }}
                                <input type="hidden" name="theme" value="{{ $theme['name'] }}">
                                <button type="submit" class="btn btn-sm btn-primary">{{ exmtrans('appearance.theme.use') }}</button>
                            </form>
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
</div>

@if(count($settingDefinitions ?? []) > 0)
{{-- the values the active theme lets the administrators set (ISS03027) --}}
<div class="box box-default exment-appearance-settings">
    <div class="box-header with-border">
        <h3 class="box-title">{{ exmtrans('appearance.settings.header') }}</h3>
    </div>
    <form method="post" action="{{ $settingsUrl }}" class="form-horizontal">
        {{ csrf_field() }}
        <div class="box-body">
            <p>{{ exmtrans('appearance.settings.help', ['name' => $themes[$active]['label'] ?? $active]) }}</p>
            @foreach($settingDefinitions as $key => $definition)
            @php($value = $settingValues[$key] ?? null)
            <div class="form-group">
                <label class="col-sm-2 control-label" for="theme-setting-{{ $key }}">{{ $definition['label'] }}</label>
                <div class="col-sm-8">
                    @if($definition['type'] === 'textarea')
                    <textarea class="form-control" rows="4" id="theme-setting-{{ $key }}" name="settings[{{ $key }}]">{{ $value }}</textarea>
                    @elseif($definition['type'] === 'links')
                    <textarea class="form-control" rows="4" id="theme-setting-{{ $key }}" name="settings[{{ $key }}]" placeholder="Exment | https://exment.net/">{{ \Exceedone\Exment\Services\Site\Theme::formatLinks($value) }}</textarea>
                    <span class="help-block">{{ exmtrans('appearance.settings.links_help', ['count' => \Exceedone\Exment\Services\Site\Theme::SETTING_TYPES['links']]) }}</span>
                    @elseif($definition['type'] === 'url')
                    <input type="text" class="form-control" id="theme-setting-{{ $key }}" name="settings[{{ $key }}]" value="{{ $value }}" placeholder="https://">
                    <span class="help-block">{{ exmtrans('appearance.settings.url_help') }}</span>
                    @else
                    <input type="text" class="form-control" id="theme-setting-{{ $key }}" name="settings[{{ $key }}]" value="{{ $value }}" maxlength="{{ \Exceedone\Exment\Services\Site\Theme::SETTING_TYPES['text'] }}">
                    @endif
                    @if($definition['help'] !== '')
                    <span class="help-block">{{ $definition['help'] }}</span>
                    @endif
                </div>
            </div>
            @endforeach
        </div>
        <div class="box-footer">
            <div class="col-sm-offset-2 col-sm-8">
                <button type="submit" class="btn btn-primary">{{ trans('admin.save') }}</button>
            </div>
        </div>
    </form>
</div>
@endif

<div class="box box-default">
    <div class="box-header with-border">
        <h3 class="box-title">{{ exmtrans('appearance.login.header') }}</h3>
    </div>
    <div class="box-body">
        <p>{{ exmtrans('appearance.login.help') }}</p>
        <a class="btn btn-default btn-sm" href="{{ $loginSettingUrl }}"><i class="fa fa-sign-in"></i> {{ exmtrans('appearance.login.open') }}</a>
    </div>
</div>
