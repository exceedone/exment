{{-- Admin setting → Feature management. Data from FeatureController::index. --}}
<style>
.exm-feature table { width: 100%; table-layout: fixed; }
/* the name column takes what the fixed columns leave, and its long help text wraps
   instead of pushing the other columns out of sight */
.exm-feature th, .exm-feature td { white-space: normal !important; overflow-wrap: anywhere; }
.exm-feature th, .exm-feature td { vertical-align: top !important; }
.exm-feature .exm-feature-help { font-size: .85em; opacity: .75; margin: 2px 0 0; }
.exm-feature .exm-feature-groups { max-height: 140px; overflow: auto; margin-top: 4px; }
.exm-feature .exm-feature-groups label { display: block; font-weight: normal; margin: 0; }
.exm-feature .exm-feature-badge { font-size: .75em; padding: 0 6px; border-radius: 8px; border: 1px solid currentColor; opacity: .8; margin-left: 4px; white-space: nowrap; }
.exm-feature .exm-feature-new { color: #00a65a; opacity: 1; }
.exm-feature .exm-feature-child td:first-child { padding-left: 28px; }
.exm-feature .exm-feature-muted { opacity: .5; }
.exm-feature .help-block { margin: 2px 0 0; }
/* the rows kept low: the text of a feature in two lines (a click shows it all), the manual by the name */
.exm-feature .exm-feature-desc { display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; cursor: pointer; }
.exm-feature .exm-feature-desc.exm-feature-open { display: block; -webkit-line-clamp: unset; }
/* the menu column: the note and the link to the menu screen each on its own line, wrapped as text
   (inline, the link went past the cell and its first letter was cut, as a "x" over the note) */
.exm-feature .exm-feature-menu-note, .exm-feature .exm-feature-menu-link { display: block; max-width: 100%; white-space: normal; overflow-wrap: break-word; word-break: normal; line-break: auto; }
.exm-feature .exm-feature-menu-link { margin-top: 2px; opacity: 1; }
.exm-feature .exm-feature-manual { font-size: .85em; margin-left: 6px; white-space: nowrap; }
.exm-feature .exm-feature-who { max-width: 260px; }
.exm-feature th .exm-feature-help { font-weight: normal; }
/* the search and the filter above the tables */
.exm-feature .exm-feature-tools { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-bottom: 10px; }
.exm-feature .exm-feature-tools input[type=search] { max-width: 280px; }
.exm-feature .exm-feature-tools .exm-feature-shown { opacity: .7; font-size: .9em; }
.exm-feature .exm-feature-tools .exm-feature-top-save { margin-left: auto; }
.exm-feature tr[hidden] { display: none !important; }
/* the categories as tabs of one form: the settings of every tab are saved together */
.exm-feature .exm-feature-tabs { display: flex; flex-wrap: wrap; gap: 4px; border-bottom: 1px solid rgba(0, 0, 0, .125); margin: 0 0 12px; padding: 0; list-style: none; }
.exm-feature .exm-feature-tabs button { font: inherit; background: transparent; border: 1px solid transparent; border-bottom: 0; border-radius: 6px 6px 0 0; padding: 8px 14px; margin-bottom: -1px; cursor: pointer; color: inherit; opacity: .75; }
.exm-feature .exm-feature-tabs button[aria-selected="true"] { opacity: 1; font-weight: 600; background: var(--exm-ui-bg, #fff); border-color: rgba(0, 0, 0, .125); }
.exm-feature .exm-feature-tabs button:focus-visible { outline: 2px solid var(--exm-ui-accent, #3c8dbc); outline-offset: 2px; }
.exm-feature .exm-feature-tab-count { font-size: .8em; opacity: .7; margin-left: 4px; }
/* while searching: a tab where nothing is found is dimmed (it can still be chosen) */
.exm-feature .exm-feature-tabs button.exm-feature-tab-none { opacity: .4; }
.exm-feature .exm-feature-tabs button.exm-feature-tab-none[aria-selected="true"] { opacity: .6; }
/* a tab with a change not saved yet */
.exm-feature .exm-feature-tab-changed::after { content: ""; display: inline-block; width: 7px; height: 7px; border-radius: 50%; background: #c77700; margin-left: 6px; vertical-align: middle; }
.exm-feature [data-feature-pane][hidden] { display: none; }
/* the headings of the groups in a tab: a click folds the group (not while searching: what is found is shown) */
.exm-feature .exm-feature-group-head > th { padding: 10px 4px 4px !important; border-top: 0 !important; }
.exm-feature .exm-feature-group-toggle { font: inherit; font-weight: 600; background: transparent; border: 0; padding: 2px 4px; color: inherit; cursor: pointer; }
.exm-feature .exm-feature-group-toggle:focus-visible { outline: 2px solid var(--exm-ui-accent, #3c8dbc); outline-offset: 2px; }
.exm-feature .exm-feature-group-toggle .fa { width: 1em; transition: transform .15s; }
.exm-feature tbody[data-feature-collapsed] .exm-feature-group-toggle .fa { transform: rotate(-90deg); }
.exm-feature .exm-feature-group-count { font-size: .8em; font-weight: normal; opacity: .7; margin-left: 6px; }
.exm-feature:not(.exm-feature-searching) tbody[data-feature-collapsed] > tr[data-feature-row] { display: none; }
/* a folded group with a change not saved yet */
.exm-feature .exm-feature-group-changed .exm-feature-group-toggle::after { content: ""; display: inline-block; width: 7px; height: 7px; border-radius: 50%; background: #c77700; margin-left: 6px; vertical-align: middle; }
/* a feature not used: its name and its text dimmed (the switch and the buttons stay as they are) */
.exm-feature tr.exm-feature-off > td:first-child > strong, .exm-feature tr.exm-feature-off .exm-feature-desc { opacity: .55; }
/* the save button stays in sight on a long page (as at the bottom of a form) */
.exm-feature .exm-feature-save { position: sticky; bottom: 0; z-index: 5; margin-bottom: 0; }
.exm-feature .exm-feature-save .box-footer { display: flex; justify-content: flex-end; gap: 8px; align-items: center; }
/* a row with a change not saved yet: a line at its left; the count by the save buttons */
.exm-feature tr.exm-feature-changed > td:first-child { box-shadow: inset 4px 0 0 #c77700; }
.exm-feature .exm-feature-changes { color: #9a5b00; font-weight: 600; margin-right: 8px; }
/* with changes not saved: a save button that stays at the bottom right while the bar of the page
   is out of sight (the bar cannot stick: the page scrolls in the body, not in the wrapper) */
.exm-feature .exm-feature-float { position: fixed; right: 16px; bottom: 16px; z-index: 1030; display: flex; align-items: center; gap: 8px; padding: 8px 10px; background: #fff; border: 1px solid rgba(0, 0, 0, .15); border-radius: 8px; box-shadow: 0 4px 16px rgba(0, 0, 0, .15); max-width: calc(100vw - 32px); }
.exm-feature .exm-feature-float[hidden] { display: none; }
.exm-feature .exm-feature-float .exm-feature-changes { margin-right: 0; }
/* a phone: each row is a card, its cells one under the other with their header above them
   (the columns were too narrow: the text broke after each letter) */
@media (max-width: 767px) {
    .exm-feature table, .exm-feature tbody, .exm-feature tr, .exm-feature td { display: block; width: 100% !important; }
    .exm-feature thead { display: none; }
    .exm-feature tbody tr { border: 1px solid rgba(0, 0, 0, .125); border-radius: 6px; margin-bottom: 10px; padding: 8px 10px; }
    .exm-feature tbody td { border: 0 !important; padding: 4px 0 !important; overflow-wrap: break-word; }
    .exm-feature td[data-label]::before { content: attr(data-label); display: block; font-size: .8em; font-weight: 600; opacity: .7; margin-bottom: 2px; }
    .exm-feature .exm-feature-child { margin-left: 12px; width: calc(100% - 12px) !important; }
    .exm-feature .exm-feature-child td:first-child { padding-left: 0 !important; }
    .exm-feature .exm-feature-groups { max-height: none; }
    .exm-feature .table-responsive { overflow-x: visible; }
    .exm-feature tbody tr.exm-feature-group-head { border: 0; padding: 4px 0; margin-bottom: 4px; }
    .exm-feature tr.exm-feature-group-head > th { display: block; padding: 4px 0 !important; }
}
</style>
<form method="post" action="{{ $action }}" class="exm-feature" id="exm-feature-form">
    {{ csrf_field() }}
    <div class="callout callout-info">
        <p>{{ exmtrans('feature.help') }} <a href="{{ getManualUrl('feature') }}" target="_blank" rel="noopener">{{ exmtrans('feature.manual_link') }} <i class="fa fa-external-link"></i></a></p>
        <p>{{ exmtrans('feature.other_settings') }} <a href="{{ $system_url }}">{{ exmtrans('feature.system_link') }}</a></p>
    </div>
    @if ($read_only)
        <div class="alert alert-warning">{{ exmtrans('feature.read_only') }}</div>
    @endif
    {{-- the page grew with the features: find one by its name, or show only those used, not used or new --}}
    <div class="exm-feature-tools">
        <input type="search" class="form-control input-sm" data-feature-search placeholder="{{ exmtrans('feature.search') }}" aria-label="{{ exmtrans('feature.search') }}">
        <div class="btn-group btn-group-sm" role="group" aria-label="{{ exmtrans('feature.filter') }}">
            @foreach (['all', 'on', 'off', 'new'] as $filter)
                <button type="button" class="btn btn-default {{ $filter === 'all' ? 'active' : '' }}" data-feature-filter="{{ $filter }}" aria-pressed="{{ $filter === 'all' ? 'true' : 'false' }}">{{ exmtrans('feature.filter_' . $filter) }}</button>
            @endforeach
        </div>
        <span class="exm-feature-shown" data-feature-shown aria-live="polite"></span>
        @if (!$read_only)
            {{-- a save button at the top too: the page is long, and the one at the bottom may not stay in sight --}}
            <span class="exm-feature-top-save">
                <span class="exm-feature-changes" aria-live="polite" hidden></span>
                <button type="submit" class="btn btn-primary">{{ exmtrans('common.save') }}</button>
            </span>
        @endif
    </div>

    {{-- the categories (Features::CATEGORIES) as tabs; a category with no feature has no tab (the plugins always).
         data-feature-count: the full count, shown again when the search is cleared (the script counts the rows found) --}}
    @php
        $exmFeatureTabs = [];
        foreach ($categories as $exmCategory => $exmRows) {
            if (count($exmRows) > 0) {
                $exmFeatureTabs[$exmCategory] = count($exmRows);
            }
        }
        $plugins_not_found = $plugins_not_found ?? [];
        $exmFeatureTabs[\Exceedone\Exment\Services\Features::CATEGORY_PLUGIN] = count($plugins) + count($plugins_not_found);
    @endphp
    <div class="exm-feature-tabs" role="tablist" aria-label="{{ exmtrans('feature.categories_label') }}">
        @foreach ($exmFeatureTabs as $exmCategory => $exmCount)
            <button type="button" role="tab" id="exm-feature-tab-{{ $exmCategory }}" aria-controls="exm-feature-pane-{{ $exmCategory }}" aria-selected="{{ $loop->first ? 'true' : 'false' }}" data-feature-tab="{{ $exmCategory }}">{{ exmtrans('feature.categories.' . $exmCategory) }}<span class="exm-feature-tab-count" data-feature-count="{{ $exmCount }}">{{ $exmCount }}</span></button>
        @endforeach
    </div>

    @foreach ($categories as $exmCategory => $exmRows)
        @if (count($exmRows) > 0)
        <div class="box card" role="tabpanel" id="exm-feature-pane-{{ $exmCategory }}" aria-labelledby="exm-feature-tab-{{ $exmCategory }}" data-feature-pane="{{ $exmCategory }}" @if (array_key_first($exmFeatureTabs) !== $exmCategory) hidden @endif>
            <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('feature.categories.' . $exmCategory) }}</h3></div>
            <div class="box-body table-responsive">
                <p class="help-block">{{ exmtrans('feature.categories_help.' . $exmCategory) }} {{ exmtrans('feature.categories_note') }}</p>
                {{-- the tables AI can see: one setting for every AI, so above the features --}}
                @if ($exmCategory === \Exceedone\Exment\Services\Features::CATEGORY_AI && isset($ai_tables))
                    @include('exment::ai_tables._styles')
                    <div class="exm-aic">@include('exment::ai_tables._summary', ['summary' => $ai_tables])</div>
                @endif
                <table class="table table-condensed">
                    <thead><tr>
                        <th>{{ exmtrans('feature.name') }}</th><th class="exm-feature-col" style="width:130px">{{ exmtrans('feature.status') }}</th>
                        <th class="exm-feature-col" style="width:300px">{{ exmtrans('feature.who') }}<div class="exm-feature-help">{{ exmtrans('feature.who_admin_help') }}</div></th><th class="exm-feature-col" style="width:170px">{{ exmtrans('feature.menu') }}</th>
                    </tr></thead>
                    {{-- the rows by their group (Features::GROUPS), each group a tbody under its heading, which
                         folds it (kept for this browser). A tab where no feature has a group: no headings --}}
                    @php
                        $exmGrouped = [];
                        foreach ($exmRows as $f) {
                            $exmGrouped[$f['group'] ?? \Exceedone\Exment\Services\Features::GROUP_OTHER][] = $f;
                        }
                        $exmGrouped = array_filter(array_replace(array_fill_keys(\Exceedone\Exment\Services\Features::GROUPS, []), $exmGrouped));
                        $exmHeadings = count(array_diff(array_keys($exmGrouped), [\Exceedone\Exment\Services\Features::GROUP_OTHER])) > 0;
                    @endphp
                    @foreach ($exmGrouped as $exmGroup => $exmGroupRows)
                        <tbody @if ($exmHeadings) data-feature-group="{{ $exmCategory }}.{{ $exmGroup }}" @endif>
                            @if ($exmHeadings)
                                <tr class="exm-feature-group-head" data-feature-group-head>
                                    <th colspan="4"><button type="button" class="exm-feature-group-toggle" data-feature-group-toggle aria-expanded="true">
                                        <i class="fa fa-chevron-down" aria-hidden="true"></i> {{ exmtrans('feature.groups.' . $exmGroup) }}<span class="exm-feature-group-count" data-feature-group-count="{{ count($exmGroupRows) }}">{{ count($exmGroupRows) }}</span>
                                    </button></th>
                                </tr>
                            @endif
                            @foreach ($exmGroupRows as $f)
                                @include('exment::feature._row', ['f' => $f, 'role_groups' => $role_groups, 'menu_url' => $menu_url, 'child' => false, 'muted' => false])
                            @endforeach
                        </tbody>
                    @endforeach
                </table>
            </div>
        </div>
        @endif
    @endforeach

    <div role="tabpanel" id="exm-feature-pane-plugin" aria-labelledby="exm-feature-tab-plugin" data-feature-pane="plugin" @if (array_key_first($exmFeatureTabs) !== 'plugin') hidden @endif>
    @include('exment::feature._bundled')

    <div class="box card" data-feature-plugins-box>
        <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('feature.plugin_header') }}</h3></div>
        <div class="box-body table-responsive">
            <p class="help-block">{{ exmtrans('feature.plugin_help') }} <a href="{{ $role_group_url }}">{{ exmtrans('feature.role_group_link') }}</a></p>
            <table class="table table-condensed">
                <thead><tr>
                    <th>{{ exmtrans('feature.name') }}</th><th class="exm-feature-col" style="width:130px">{{ exmtrans('feature.status') }}</th>
                    <th class="exm-feature-col" style="width:300px">{{ exmtrans('feature.who') }}<div class="exm-feature-help">{{ exmtrans('feature.who_child_help') }}</div></th><th class="exm-feature-col" style="width:170px">{{ exmtrans('feature.menu') }}</th>
                </tr></thead>
                <tbody>
                    @foreach ($plugins as $p)
                        <tr class="{{ $p['enabled'] ? '' : 'exm-feature-muted' }}" data-feature-plugin data-feature-text="{{ mb_strtolower($p['label'] . ' ' . $p['name']) }}">
                            <td><strong>{{ $p['label'] }}</strong> <span class="exm-feature-help">{{ $p['name'] }} {{ $p['version'] }}</span>
                                <input type="hidden" name="plugins[{{ $p['name'] }}][present]" value="1">
                                <input type="hidden" name="plugins[{{ $p['name'] }}][shown]" value="{{ json_encode($p['role_groups']) }}"></td>
                            <td data-label="{{ exmtrans('feature.status') }}">{{ $p['enabled'] ? exmtrans('feature.state_on') : exmtrans('feature.state_plugin_off') }}
                                <p class="exm-feature-help"><a href="{{ $p['edit_url'] }}">{{ exmtrans('feature.plugin_setting_link') }}</a></p></td>
                            <td data-label="{{ exmtrans('feature.who') }}">
                                @if ($p['everyone'])
                                    {{ exmtrans('feature.who_all') }}<p class="exm-feature-help">{{ $p['everyone_reason'] }}</p>
                                @else
                                    <div class="exm-feature-groups">
                                        @forelse ($role_groups as $g)
                                            <label><input type="checkbox" name="plugins[{{ $p['name'] }}][role_groups][]" value="{{ $g['id'] }}" data-feature-stop="{{ $p['label'] }} / {{ $g['name'] }}" @checked(in_array($g['id'], $p['role_groups'], true))> {{ $g['name'] }}</label>
                                        @empty
                                            <span class="exm-feature-help">{{ exmtrans('feature.no_role_groups') }}</span>
                                        @endforelse
                                    </div>
                                @endif
                            </td>
                            <td data-label="{{ exmtrans('feature.menu') }}"><label style="font-weight:normal"><input type="checkbox" name="plugins[{{ $p['name'] }}][menu]" value="1" @checked($p['menu'])> {{ exmtrans('feature.show') }}</label></td>
                        </tr>
                        @foreach ($p['features'] as $f)
                            @include('exment::feature._row', ['f' => $f, 'role_groups' => $role_groups, 'menu_url' => $menu_url, 'child' => true, 'muted' => !$p['enabled']])
                        @endforeach
                    @endforeach
                    {{-- the features of a plugin that is not found by the name they give: under that name --}}
                    @foreach ($plugins_not_found as $p)
                        <tr class="exm-feature-muted" data-feature-plugin data-feature-plugin-not-found data-feature-text="{{ mb_strtolower($p['name']) }}">
                            <td colspan="4"><strong>{{ $p['name'] }}</strong> <span class="exm-feature-help">{{ exmtrans('feature.plugin_not_found') }}</span></td>
                        </tr>
                        @foreach ($p['features'] as $f)
                            @include('exment::feature._row', ['f' => $f, 'role_groups' => $role_groups, 'menu_url' => $menu_url, 'child' => true, 'muted' => true])
                        @endforeach
                    @endforeach
                    @if (count($plugins) + count($plugins_not_found) === 0)
                        <tr><td colspan="4" class="exm-feature-help">{{ exmtrans('feature.no_plugins') }}</td></tr>
                    @endif
                </tbody>
            </table>
        </div>
    </div>
    </div>

    @if (!$read_only)
        <div class="exm-feature-float" hidden>
            <span class="exm-feature-changes" aria-live="polite" hidden></span>
            <button type="submit" class="btn btn-primary">{{ exmtrans('common.save') }}</button>
        </div>
    @endif
    @if (!$read_only)
        <div class="box card exm-feature-save">
            <div class="box-footer">
                {{-- how many settings are changed and not saved yet (the script below) --}}
                <span class="exm-feature-changes" aria-live="polite" hidden></span>
                <button type="submit" class="btn btn-primary">{{ exmtrans('common.save') }}</button>
            </div>
        </div>
    @endif
    {{-- the last field: a form cut on the way (max_input_vars) is not saved --}}
    <input type="hidden" name="complete" value="1">
</form>
<script>
(function () {
    var form = document.getElementById('exm-feature-form');
    if (!form || form.dataset.ready) { return; }
    form.dataset.ready = '1';
    // "use": the switch of the other forms of the admin pages (the checkbox stays the field)
    if (window.jQuery && window.jQuery.fn && window.jQuery.fn.bootstrapSwitch) {
        window.jQuery(form).find('[data-feature-switch]').bootstrapSwitch({
            size: 'small', onText: 'ON', offText: 'OFF', onColor: 'primary', offColor: 'default'
        });
        window.jQuery(form).find('[data-feature-use-text]').attr('hidden', 'hidden');
    }
    form.addEventListener('change', function (e) {
        if (!e.target.matches('[data-feature-all]')) { return; }
        var row = e.target.closest('[data-feature-row]');
        var groups = row ? row.querySelector('[data-feature-groups]') : null;
        if (groups) { groups.hidden = e.target.value === '1'; }
    });
    // the changes not saved yet: the rows marked, their count by the save buttons
    var counters = form.querySelectorAll('.exm-feature-changes');
    var countText = @json(exmtrans('feature.changes'));
    function showChanges() {
        var count = 0;
        form.querySelectorAll('tbody > tr').forEach(function (row) {
            var changed = Array.prototype.some.call(row.querySelectorAll('input[type=checkbox], input[type=radio]'), function (el) {
                return el.checked !== el.defaultChecked;
            }) || Array.prototype.some.call(row.querySelectorAll('select'), function (el) {
                return Array.prototype.some.call(el.options, function (o) { return o.selected !== o.defaultSelected; });
            });
            row.classList.toggle('exm-feature-changed', changed);
            if (changed) { count++; }
        });
        counters.forEach(function (el) {
            el.textContent = countText.replace(':count', String(count));
            el.hidden = count === 0;
        });
        changes = count;
        showFloat();
    }
    // the floating save button: with changes, while the bar at the bottom is out of sight
    var changes = 0;
    var barInSight = false;
    var floating = form.querySelector('.exm-feature-float');
    var bar = form.querySelector('.exm-feature-save');
    function showFloat() {
        if (floating) { floating.hidden = changes === 0 || barInSight; }
    }
    if (bar && floating && 'IntersectionObserver' in window) {
        new IntersectionObserver(function (entries) {
            barInSight = entries[0].isIntersecting;
            showFloat();
        }).observe(bar);
    }
    // the tabs: one shown; the one chosen is kept for this browser (the page comes back after a save)
    var tabs = form.querySelectorAll('[data-feature-tab]');
    var tabKey = 'exment.feature.tab';
    function showTab(name, focus) {
        var found = false;
        tabs.forEach(function (tab) {
            var on = tab.getAttribute('data-feature-tab') === name;
            found = found || on;
            tab.setAttribute('aria-selected', on ? 'true' : 'false');
            tab.tabIndex = on ? 0 : -1;
            if (on && focus) { tab.focus(); }
        });
        if (!found) { return false; }
        form.querySelectorAll('[data-feature-pane]').forEach(function (pane) {
            pane.hidden = pane.getAttribute('data-feature-pane') !== name;
        });
        try { sessionStorage.setItem(tabKey, name); } catch (e) {}
        return true;
    }
    tabs.forEach(function (tab, i) {
        tab.addEventListener('click', function () { showTab(tab.getAttribute('data-feature-tab'), false); });
        tab.addEventListener('keydown', function (e) {
            if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft') { return; }
            e.preventDefault();
            var next = tabs[(i + (e.key === 'ArrowRight' ? 1 : tabs.length - 1)) % tabs.length];
            showTab(next.getAttribute('data-feature-tab'), true);
        });
    });
    (function () {
        var wanted = (location.hash || '').replace('#', '');
        if (wanted && showTab(wanted, false)) { return; }
        try { wanted = sessionStorage.getItem(tabKey); } catch (e) { wanted = null; }
        if (wanted) { showTab(wanted, false); } else if (tabs.length > 0) { showTab(tabs[0].getAttribute('data-feature-tab'), false); }
    })();
    // a tab with a change not saved yet gets a dot (and so does the heading of its group)
    function markTabs() {
        tabs.forEach(function (tab) {
            var pane = form.querySelector('[data-feature-pane="' + tab.getAttribute('data-feature-tab') + '"]');
            tab.classList.toggle('exm-feature-tab-changed', !!(pane && pane.querySelector('tr.exm-feature-changed')));
        });
        form.querySelectorAll('tbody[data-feature-group]').forEach(function (body) {
            var head = body.querySelector('[data-feature-group-head]');
            if (head) { head.classList.toggle('exm-feature-group-changed', !!body.querySelector('tr.exm-feature-changed')); }
        });
        markOff();
    }
    // a feature not used: dimmed, following its switch
    function markOff() {
        form.querySelectorAll('tr[data-feature-row]').forEach(function (row) {
            var sw = row.querySelector('[data-feature-switch]');
            if (sw) { row.classList.toggle('exm-feature-off', !sw.checked); }
        });
    }

    // the groups of a tab: a heading folds its group; the groups folded are kept for this browser
    // exm-feature-groups:begin
    function readFolded(text) {
        var list;
        try { list = JSON.parse(text || '[]'); } catch (e) { return []; }
        return Array.isArray(list) ? list.filter(function (id) { return typeof id === 'string' && id !== ''; }) : [];
    }
    function toggleFolded(list, id) {
        var rest = list.filter(function (other) { return other !== id; });
        if (rest.length === list.length) { rest.push(id); }
        return rest;
    }
    // the count of a group: while searching, its rows found (the heading hidden with none); else all of them
    function groupCount(total, rows, searching) {
        if (!searching) { return { count: total, hide: false }; }
        var count = 0;
        for (var i = 0; i < rows.length; i++) {
            if (!rows[i].hidden) { count++; }
        }
        return { count: count, hide: count === 0 };
    }
    // exm-feature-groups:end
    var foldKey = 'exment.feature.folded';
    var folded = [];
    try { folded = readFolded(localStorage.getItem(foldKey)); } catch (e) { folded = []; }
    function showFolded() {
        form.querySelectorAll('tbody[data-feature-group]').forEach(function (body) {
            var on = folded.indexOf(body.getAttribute('data-feature-group')) >= 0;
            body.toggleAttribute('data-feature-collapsed', on);
            var button = body.querySelector('[data-feature-group-toggle]');
            if (button) { button.setAttribute('aria-expanded', on ? 'false' : 'true'); }
        });
    }
    form.addEventListener('click', function (e) {
        var button = e.target.closest('[data-feature-group-toggle]');
        if (!button) { return; }
        var body = button.closest('tbody[data-feature-group]');
        if (!body) { return; }
        folded = toggleFolded(folded, body.getAttribute('data-feature-group'));
        try { localStorage.setItem(foldKey, JSON.stringify(folded)); } catch (err) {}
        showFolded();
    });
    showFolded();
    function countGroups(searching) {
        form.querySelectorAll('tbody[data-feature-group]').forEach(function (body) {
            var badge = body.querySelector('[data-feature-group-count]');
            var head = body.querySelector('[data-feature-group-head]');
            var total = badge ? parseInt(badge.getAttribute('data-feature-group-count'), 10) || 0 : 0;
            var result = groupCount(total, body.querySelectorAll('tr[data-feature-row]'), searching);
            if (badge) { badge.textContent = String(result.count); }
            if (head) { head.hidden = result.hide; }
        });
    }
    form.addEventListener('change', function () { setTimeout(markTabs, 0); });
    if (window.jQuery) { window.jQuery(form).on('switchChange.bootstrapSwitch', function () { setTimeout(markTabs, 10); }); }
    form.addEventListener('change', showChanges);

    // the text of a feature: a click shows all of it (it is cut at two lines)
    form.addEventListener('click', function (e) {
        var desc = e.target.closest('[data-feature-desc]');
        if (desc) { desc.classList.toggle('exm-feature-open'); }
    });

    // the search and the filter: rows that do not match are hidden (still in the form: what is sent
    // does not change). A plugin's row stays while one of its features is shown.
    var search = form.querySelector('[data-feature-search]');
    var shownText = @json(exmtrans('feature.shown'));
    var filter = 'all';
    function used(row) {
        var sw = row.querySelector('[data-feature-switch]');
        return sw ? sw.checked : row.hasAttribute('data-feature-locked');
    }
    function applyFilter() {
        var words = (search ? search.value : '').toLowerCase().split(/\s+/).filter(function (w) { return w !== ''; });
        var total = 0, shown = 0;
        form.querySelectorAll('tbody').forEach(function (body) {
            var plugin = null, pluginMatch = false, pluginShown = false;
            function closePlugin() { if (plugin) { plugin.hidden = !(pluginShown || (pluginMatch && filter === 'all')); } }
            Array.prototype.forEach.call(body.children, function (row) {
                if (row.hasAttribute('data-feature-plugin')) {
                    closePlugin();
                    plugin = row;
                    pluginShown = false;
                    var t = row.getAttribute('data-feature-text') || '';
                    pluginMatch = words.every(function (w) { return t.indexOf(w) >= 0; });
                    return;
                }
                if (!row.hasAttribute('data-feature-row')) { return; }
                total++;
                var text = row.getAttribute('data-feature-text') || '';
                var ok = words.every(function (w) { return text.indexOf(w) >= 0; })
                    || (row.classList.contains('exm-feature-child') && pluginMatch);
                if (ok && filter === 'on') { ok = used(row); }
                if (ok && filter === 'off') { ok = !used(row); }
                if (ok && filter === 'new') { ok = row.hasAttribute('data-feature-new'); }
                row.hidden = !ok;
                if (ok) {
                    shown++;
                    if (row.classList.contains('exm-feature-child')) { pluginShown = true; }
                }
            });
            closePlugin();
        });
        var label = form.querySelector('[data-feature-shown]');
        if (label) {
            label.textContent = (filter === 'all' && words.length === 0) ? '' : shownText.replace(':shown', String(shown)).replace(':total', String(total));
        }
        // a search or a filter looks in every tab; without them, the tab chosen only
        var searching = filter !== 'all' || words.length > 0;
        // the official plugins to install (not features, not counted): while searching, those that
        // match the words only; their box and the upload go away when none does, so the rows found
        // in the plugins are not pushed far down the page under a long list that did not match
        var bundledShown = 0;
        form.querySelectorAll('tr[data-feature-bundled]').forEach(function (row) {
            var text = row.getAttribute('data-feature-text') || '';
            row.hidden = searching && !(filter === 'all' && words.every(function (w) { return text.indexOf(w) >= 0; }));
            if (!row.hidden) { bundledShown++; }
        });
        form.querySelectorAll('[data-feature-bundled-box]').forEach(function (box) { box.hidden = searching && bundledShown === 0; });
        form.querySelectorAll('[data-feature-bundled-upload]').forEach(function (box) { box.hidden = searching; });
        form.querySelectorAll('[data-feature-plugins-box]').forEach(function (box) {
            box.hidden = searching && !box.querySelector('tr[data-feature-plugin]:not([hidden]), tr[data-feature-row]:not([hidden])');
        });
        var current = form.querySelector('[data-feature-tab][aria-selected="true"]');
        form.querySelectorAll('[data-feature-pane]').forEach(function (pane) {
            if (searching) {
                // a tab with nothing found is not shown: what was found is all in sight, one under the other
                pane.hidden = !pane.querySelector('tr[data-feature-row]:not([hidden]), tr[data-feature-plugin]:not([hidden]), tr[data-feature-bundled]:not([hidden])');
                return;
            }
            pane.hidden = !!current && pane.getAttribute('data-feature-pane') !== current.getAttribute('data-feature-tab');
        });
        // while searching, the groups folded are open (what is found is in sight)
        form.classList.toggle('exm-feature-searching', searching);
        countGroups(searching);
        countTabs(searching);
    }
    // the count of a tab: while searching, the rows found in it; without a search, the full count again.
    // The tab of the plugins counts its plugins, the others their features (as the server counts them).
    // exm-feature-tab-count:begin
    function tabCount(total, rows, searching) {
        if (!searching) { return { count: total, none: false }; }
        var count = 0;
        for (var i = 0; i < rows.length; i++) {
            if (!rows[i].hidden) { count++; }
        }
        return { count: count, none: count === 0 };
    }
    // exm-feature-tab-count:end
    var pluginTab = @json(\Exceedone\Exment\Services\Features::CATEGORY_PLUGIN);
    function countTabs(searching) {
        tabs.forEach(function (tab) {
            var name = tab.getAttribute('data-feature-tab');
            var badge = tab.querySelector('[data-feature-count]');
            var pane = form.querySelector('[data-feature-pane="' + name + '"]');
            if (!badge || !pane) { return; }
            var rows = pane.querySelectorAll(name === pluginTab ? 'tr[data-feature-plugin]' : 'tr[data-feature-row]');
            var result = tabCount(parseInt(badge.getAttribute('data-feature-count'), 10) || 0, rows, searching);
            badge.textContent = String(result.count);
            tab.classList.toggle('exm-feature-tab-none', result.none);
        });
    }
    if (search) {
        search.addEventListener('input', applyFilter);
        // Enter in the search does not send the form
        search.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); } });
    }
    // the filter chosen ("used", "not used") is kept for this browser: the page opens with it again
    var filterKey = 'exment.feature.filter';
    function chooseFilter(button, keep) {
        filter = button.getAttribute('data-feature-filter');
        form.querySelectorAll('[data-feature-filter]').forEach(function (b) {
            b.classList.toggle('active', b === button);
            b.setAttribute('aria-pressed', b === button ? 'true' : 'false');
        });
        if (keep) {
            try { localStorage.setItem(filterKey, keptFilter(filter)); } catch (e) {}
        }
        applyFilter();
    }
    // exm-feature-filter-kept:begin
    // "new" is not kept: it is for the visit after an update
    function keptFilter(name) {
        return name === 'on' || name === 'off' ? name : 'all';
    }
    // exm-feature-filter-kept:end
    form.querySelectorAll('[data-feature-filter]').forEach(function (button) {
        button.addEventListener('click', function () { chooseFilter(button, true); });
    });
    (function () {
        var kept = null;
        try { kept = keptFilter(localStorage.getItem(filterKey)); } catch (e) { kept = null; }
        var button = kept && kept !== 'all' ? form.querySelector('[data-feature-filter="' + kept + '"]') : null;
        if (button) { chooseFilter(button, false); }
    })();
    // the switches tell their change on their own (jQuery)
    if (window.jQuery) { window.jQuery(form).on('switchChange.bootstrapSwitch', function () { setTimeout(showChanges, 0); }); }

    // before saving: what stops (a feature turned off, a role group taken off)
    form.addEventListener('submit', function (e) {
        // a button of a bundled plugin: its own question only
        var button = e.submitter;
        if (button && button.getAttribute('data-feature-confirm')) {
            if (!confirm(button.getAttribute('data-feature-confirm'))) { e.preventDefault(); }
            return;
        }
        var stops = [];
        form.querySelectorAll('[data-feature-stop]').forEach(function (el) {
            if (el.defaultChecked && !el.checked) { stops.push(el.getAttribute('data-feature-stop')); }
        });
        form.querySelectorAll('[data-feature-all]').forEach(function (el) {
            if (el.value !== '0') { return; }
            // only the role groups chosen, and none chosen: the system administrators only (as it is saved)
            var box = el.parentNode ? el.parentNode.querySelector('[data-feature-groups]') : null;
            var boxes = box ? Array.prototype.slice.call(box.querySelectorAll('input[type="checkbox"]')) : [];
            var chosen = boxes.filter(function (c) { return c.checked; }).length;
            var groupsOnly = el.querySelector('option[value="0"]');
            var fromAll = !!groupsOnly && !groupsOnly.defaultSelected;
            var changed = fromAll || boxes.some(function (c) { return c.defaultChecked !== c.checked; });
            if (chosen === 0) {
                if (changed) { stops.push(el.getAttribute('data-feature-label') + ' / ' + @json(exmtrans('feature.who_none_confirm'))); }
                return;
            }
            // everyone -> only the role groups chosen
            if (fromAll) { stops.push(el.getAttribute('data-feature-label') + ' / ' + @json(exmtrans('feature.who_groups'))); }
        });
        if (stops.length > 0 && !confirm(@json(exmtrans('feature.confirm_stop')) + '\n\n- ' + stops.join('\n- '))) {
            e.preventDefault();
        }
    });
    // sent once: a second press while it is sent is not sent again (two saves at once installed a
    // pack twice). The buttons are turned off after the browser took the pressed one's value.
    form.addEventListener('submit', function (e) {
        if (e.defaultPrevented) { return; }
        if (form.dataset.sending) { e.preventDefault(); return; }
        form.dataset.sending = '1';
        setTimeout(function () {
            form.querySelectorAll('button[type="submit"], input[type="submit"], button:not([type])').forEach(function (b) { b.disabled = true; });
        }, 0);
    });
})();
</script>
