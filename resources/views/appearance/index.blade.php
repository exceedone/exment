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
                    </td>
                    <td>{{ $theme['parent'] ?? '-' }}</td>
                    <td class="text-right">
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

<div class="box box-default">
    <div class="box-header with-border">
        <h3 class="box-title">{{ exmtrans('appearance.design.header') }}</h3>
    </div>
    <div class="box-body">
        <p>{{ exmtrans('appearance.design.help') }}</p>
        <dl class="dl-horizontal">
            <dt>{{ exmtrans('appearance.design.ui_design') }}</dt><dd>{{ $uiDesign }}</dd>
            <dt>{{ exmtrans('appearance.design.skin') }}</dt><dd>{{ $skin }}</dd>
        </dl>
        <a class="btn btn-default btn-sm" href="{{ $systemUrl }}"><i class="fa fa-cogs"></i> {{ exmtrans('appearance.design.open_system') }}</a>
    </div>
</div>
