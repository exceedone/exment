{{-- Feature management: the row of a feature (of Exment, or of a plugin under its plugin). --}}
@php
    $key = $f['key'];
    $s = $f['setting'];
    $all = $s['role_groups'] === null;
    $disabled = $f['locked'];
@endphp
{{-- data-feature-text / -new / -locked: what the search and the filter above the tables look at --}}
{{-- exm-feature-off: not used (dimmed; the script follows the switch) --}}
<tr data-feature-row class="{{ $child ? 'exm-feature-child' : '' }} {{ $muted ? 'exm-feature-muted' : '' }} {{ ($disabled || !$s['enabled']) ? 'exm-feature-off' : '' }}"
    data-feature-text="{{ mb_strtolower($f['label'] . ' ' . $f['description'] . ' ' . $key) }}" @if ($f['new']) data-feature-new @endif @if ($disabled) data-feature-locked @endif>
    <td>@if ($child)<i class="fa fa-level-up fa-rotate-90" aria-hidden="true"></i> @endif<strong>{{ $f['label'] }}</strong>
        @if ($f['new'])<span class="exm-feature-badge exm-feature-new">{{ exmtrans('feature.new') }}</span>@endif
        {{-- the manual by the name, not on a line of its own --}}
        @if (!empty($f['manual_url']))<a class="exm-feature-manual" href="{{ $f['manual_url'] }}" target="_blank" rel="noopener noreferrer" data-feature-manual><i class="fa fa-book" aria-hidden="true"></i> {{ exmtrans('feature.manual') }}</a>@endif
        {{-- two lines at most; a click shows the whole text --}}
        @if ($f['description'] !== '')<p class="exm-feature-help exm-feature-desc" data-feature-desc title="{{ $f['description'] }}">{{ $f['description'] }}</p>@endif
        @if (!empty($f['note']))<p class="exm-feature-help">{{ $f['note'] }}</p>@endif
        @if (!empty($f['requires']))<p class="exm-feature-help">{{ exmtrans('feature.requires', ['name' => $f['requires']]) }}</p>@endif
        {{-- a pack: inside the form of the page, so the buttons post to their own address --}}
        @if (!empty($f['pack_update']) || !empty($f['pack_undo']))<p>
            @if (!empty($f['pack_update']))<button type="submit" class="btn btn-xs btn-primary" formaction="{{ admin_url('feature/pack/' . $key . '/update') }}" formmethod="post" formnovalidate onclick="return confirm(this.dataset.confirm);" data-confirm="{{ exmtrans('feature.pack_update_confirm', ['name' => $f['label']]) }}" data-feature-pack-update><i class="fa fa-refresh" aria-hidden="true"></i> {{ exmtrans('feature.pack_update') }}</button>@endif
            @if (!empty($f['pack_undo']))<button type="submit" class="btn btn-xs btn-default" formaction="{{ admin_url('feature/pack/' . $key . '/undo') }}" formmethod="post" formnovalidate onclick="return confirm(this.dataset.confirm);" data-confirm="{{ exmtrans('feature.pack_undo_confirm', ['name' => $f['label']]) }}" data-feature-pack-undo><i class="fa fa-undo" aria-hidden="true"></i> {{ exmtrans('feature.pack_undo') }}</button>@endif
        </p>@endif
        @if (!empty($f['mcp_undo']))<p><button type="submit" class="btn btn-xs btn-default" formaction="{{ admin_url('feature/mcp/undo') }}" formmethod="post" formnovalidate onclick="return confirm(this.dataset.confirm);" data-confirm="{{ exmtrans('feature.mcp_undo_confirm') }}" data-feature-mcp-undo><i class="fa fa-undo" aria-hidden="true"></i> {{ exmtrans('feature.mcp_undo') }}</button></p>@endif
        @if (!empty($f['action']))<p><a class="btn btn-xs btn-primary" href="{{ $f['action']['url'] }}" data-feature-action>{{ $f['action']['label'] }}</a></p>@endif
        <input type="hidden" name="features[{{ $key }}][present]" value="1">
    </td>
    <td data-label="{{ exmtrans('feature.status') }}">
        @if ($disabled)
            {{ exmtrans('feature.state_locked') }}
        @else
            {{-- not in a label: a label around bootstrap-switch takes the click of its knob --}}
            <input type="checkbox" id="exm-feature-use-{{ md5($key) }}" name="features[{{ $key }}][enabled]" value="1" data-feature-stop="{{ $f['label'] }}" data-feature-switch aria-label="{{ exmtrans('feature.use') }}" @checked($s['enabled'])>
            <label for="exm-feature-use-{{ md5($key) }}" style="font-weight:normal" data-feature-use-text>{{ exmtrans('feature.use') }}</label>
            @if (!empty($f['ai']))
                {{-- a feature of AI: the AI data policy, agreed to the first time it is turned on (ISS00136) --}}
                <p class="exm-feature-help" data-feature-ai>
                    <a href="{{ $f['ai_policy_url'] }}" target="_blank" rel="noopener noreferrer"><i class="fa fa-shield" aria-hidden="true"></i> {{ exmtrans('feature.ai_policy') }}</a>
                    @if (!empty($f['ai_sends']))
                        {{-- what is sent to the AI, feature by feature (the AI of exments.com) --}}
                        <br><span data-feature-ai-sends style="white-space:pre-line">{{ $f['ai_sends'] }}</span>
                    @endif
                    @if (!empty($f['ai_consent']))
                        <br>{{ exmtrans('feature.ai_consented', ['at' => $f['ai_consent']['at']]) }}
                    @else
                        <br><label style="font-weight:normal"><input type="checkbox" name="features[{{ $key }}][ai_consent]" value="1" data-feature-ai-consent> {{ exmtrans('feature.ai_consent') }}</label>
                    @endif
                </p>
            @endif
            @if ($f['reason'] === 'requires')<p class="exm-feature-help">{{ exmtrans('feature.state_requires') }}</p>@endif
            @if ($muted)<p class="exm-feature-help">{{ exmtrans('feature.state_plugin_off') }}</p>@endif
        @endif
    </td>
    <td data-label="{{ exmtrans('feature.who') }}">
        @if (!$f['who'])
            <span class="exm-feature-help">{{ $f['who_text'] ?? exmtrans('feature.who_plugin') }}</span>
            <input type="hidden" name="features[{{ $key }}][all]" value="1">
        @else
            {{-- one line: everyone, or the role groups chosen below --}}
            <select class="form-control input-sm exm-feature-who" name="features[{{ $key }}][all]" data-feature-all data-feature-label="{{ $f['label'] }}" aria-label="{{ exmtrans('feature.who') }}" @disabled($disabled)>
                <option value="1" @selected($all)>{{ exmtrans('feature.who_all') }}</option>
                <option value="0" @selected(!$all)>{{ exmtrans('feature.who_groups') }}</option>
            </select>
            <div class="exm-feature-groups" data-feature-groups @if ($all) hidden @endif>
                @forelse ($role_groups as $g)
                    <label><input type="checkbox" name="features[{{ $key }}][role_groups][]" value="{{ $g['id'] }}" data-feature-stop="{{ $f['label'] }} / {{ $g['name'] }}" @checked(!$all && in_array($g['id'], $s['role_groups'], true)) @disabled($disabled)> {{ $g['name'] }}</label>
                @empty
                    <span class="exm-feature-help">{{ exmtrans('feature.no_role_groups') }}</span>
                @endforelse
                <p class="exm-feature-help">{{ exmtrans('feature.who_none_help') }}</p>
            </div>
        @endif
    </td>
    <td data-label="{{ exmtrans('feature.menu') }}">
        @if ($f['has_menu'])
            <label style="font-weight:normal"><input type="checkbox" name="features[{{ $key }}][menu]" value="1" @checked($s['menu']) @disabled($disabled)> {{ exmtrans('feature.show') }}</label>
            @if (!$f['menu_exists'])<p class="exm-feature-help">{{ exmtrans('feature.menu_missing') }}</p>@endif
        @else
            <input type="hidden" name="features[{{ $key }}][menu]" value="1">
            @if (!empty($f['pack']))
                <span class="exm-feature-help exm-feature-menu-note">{{ exmtrans('feature.menu_pack') }}</span><a class="exm-feature-help exm-feature-menu-link" href="{{ $menu_url }}">{{ exmtrans('feature.menu_pack_link') }}</a>
            @else
                <span class="exm-feature-help exm-feature-menu-note">{{ exmtrans('feature.menu_none') }}</span><a class="exm-feature-help exm-feature-menu-link" href="{{ $menu_url }}">{{ exmtrans('feature.menu_link') }}</a>
            @endif
        @endif
    </td>
</tr>
