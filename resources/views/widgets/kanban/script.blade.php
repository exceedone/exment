{{--
    Kanban board behaviour.
    The board is drawn here from the json payload built by KanbanGrid, the same
    way the design mockup does it. Drawing client side is what lets re-grouping,
    swimlane switching, filtering, multi select and the drawer work instantly.
--}}
<script type="application/json" id="{{ $boardId }}-data">{!! json_encode($board, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) !!}</script>
<script>
$(function () {
    var root = document.getElementById('{{ $boardId }}');
    // pjax can run this twice for the same node
    if (!root || root.dataset.kbBound === '1') {
        return;
    }
    root.dataset.kbBound = '1';

    // Handlers this board puts on the page itself rather than on its own
    // node - the window, the shared modal. Named after the board, so a
    // second board on the same page does not take the first one's off.
    var NS = '.kb-' + root.id;

    var D = JSON.parse(document.getElementById('{{ $boardId }}-data').textContent);
    // embedded board: every ajax call has to stay inside the same parent record
    var EMB = D.embed ? { embed_ptype: D.embed.type, embed_pid: D.embed.id } : {};
    var L = @json($lang);

    var NOW = new Date(String(D.now).replace(' ', 'T')).getTime();
    var EMPTY = D.empty_key;

    // Settings added after a board was first drawn. Filled in once here so
    // every reader below can treat them as always present, instead of each
    // one guarding against a payload built by an older release.
    D.me = D.me || [];
    // boards drawn before the setting existed read "mine" off the assignee
    D.mine_column = D.mine_column || D.assignee_column || '';
    D.blocked = D.blocked || [];
    D.expedite = D.expedite || [];
    D.policies = D.policies || {};
    D.wip_enforce = D.wip_enforce || 'off';
    // what may be changed on the card itself, and what the editor looks like
    D.inline = D.inline || {};
    // the state the view was saved with, if it was saved off a board
    D.preset = D.preset || null;

    /* ---------------------------------------------------------- state ---- */
    var groupBy = D.group_column;
    // one column cannot be both dimensions at once: see applyPreset()
    var swimBy = (D.swimlane_column && D.swimlane_column !== D.group_column) ? D.swimlane_column : '';
    var filters = {};
    var keyword = '';
    var onlyOver = false;
    var onlyUnassigned = false;
    var onlyMine = false;
    var onlyBlocked = false;
    var onlyExpedite = false;
    // board columns folded away, per grouping. Remembered per view and per
    // browser: which columns a person needs open is their business, not the
    // view's, and it must not follow them onto somebody else's screen.
    var collapsed = {};
    // One view can be drawn under many parents - the same board embedded in
    // every project. Remembered against the view alone, "only mine" follows
    // the user from a project where they have work to one where they have
    // none, and the board looks empty for no stated reason.
    var STORE_KEY = 'exment-kanban-' + (D.view_suuid || '') +
        (D.embed ? '|' + D.embed.type + ':' + D.embed.id : '');
    var sel = {};
    var aiMap = {};
    // How far each board column has been read, in order. Search results are
    // merged in out of order, so counting the cards on the page would make
    // "load more" skip whatever the search happened to bring along.
    var colSeq = {};
    // The same thing per cell, for a board split by the swimlane the view was
    // set up with. Kept alongside rather than instead of the column positions,
    // because the swimlane can be switched off on screen at any moment and the
    // two ways of reading cannot be converted into one another. Whichever is
    // behind only ever asks for records it has seen before, and those are
    // dropped by id - it can never step over one.
    var cellSeq = {};
    function cellKey(lane, colKey) { return lane + '\u0000' + colKey; }
    // a folded column belongs to the grouping it was folded under: regroup and
    // the same key names a different column, or none at all
    function foldKey(colKey) { return groupBy + '\u0000' + colKey; }
    function loadPrefs() {
        if (!D.view_suuid || !window.localStorage) { return; }
        try {
            var saved = JSON.parse(window.localStorage.getItem(STORE_KEY) || '{}') || {};
            $.each(saved.collapsed || [], function (i, k) { collapsed[k] = true; });
            // Only when this browser has an answer of its own. Reading a
            // missing key as "off" would switch off a view that was saved
            // with the filter on, the first time it is opened here.
            if (Object.prototype.hasOwnProperty.call(saved, 'mine')) {
                // the board may have lost its assignee column since: a filter
                // that can no longer match anything must not come back on
                onlyMine = !!saved.mine && D.me.length > 0 && !!D.mine_column;
            }
        } catch (ex) {
            // private mode, a full store, or a leftover from an older release
        }
    }
    // The board a saved view opens with. Each piece is checked against the
    // board as it stands now, the same way loadPrefs checks the remembered
    // one: a filter that can no longer match anything hides every card.
    function applyPreset() {
        var p = D.preset;
        if (!p) { return; }
        $.each(p.filters || {}, function (name, value) { filters[name] = String(value); });
        keyword = String(p.keyword || '');
        if (p.group) { groupBy = p.group; }
        if (p.swimlane) { swimBy = p.swimlane; }
        // One column cannot be both dimensions at once: a cell would then stand
        // for two different values of the same property, and a drop into it
        // would write one of them over the other.
        if (swimBy && swimBy === groupBy) { swimBy = ''; }
        var only = p.only || {};
        onlyOver = !!only.over && !!D.limit_column;
        onlyUnassigned = !!only.unassigned && !!D.assignee_column;
        onlyMine = !!only.mine && !!D.mine_column && D.me.length > 0;
        onlyBlocked = !!only.blocked && D.blocked.length > 0;
        onlyExpedite = !!only.expedite && D.expedite.length > 0;
    }
    // everything on screen, in the shape a view stores it
    function currentState() {
        var picked = {};
        $.each(filters, function (name, value) { if (value !== '') { picked[name] = value; } });
        var only = {};
        if (onlyOver) { only.over = 1; }
        if (onlyUnassigned) { only.unassigned = 1; }
        if (onlyMine) { only.mine = 1; }
        if (onlyBlocked) { only.blocked = 1; }
        if (onlyExpedite) { only.expedite = 1; }
        return {
            filters: picked,
            keyword: keyword,
            group: groupBy || '',
            swimlane: swimBy || '',
            // only the ones that are on: jQuery would send a false as the
            // string "false", which php reads back as true
            only: only
        };
    }

    function savePrefs() {
        if (!D.view_suuid || !window.localStorage) { return; }
        try {
            window.localStorage.setItem(STORE_KEY, JSON.stringify({
                collapsed: Object.keys(collapsed),
                mine: onlyMine
            }));
        } catch (ex) {}
    }


    // The filters the cards on the board were read with, as sent to the
    // server ('' for none). A board read per column holds the first slice of
    // every column only, so its filters are run on the server: every read
    // carries them, the counts come back for the filtered board, and "load
    // more" goes on from there (#2185).
    var loadedSig = '';
    var refilterTimer = null;
    var refilterXhr = null;
    function serverFilters() { return D.col_count > 0 && !!D.more_url; }
    function stateSig() {
        if (!filtersActive()) { return ''; }
        var st = currentState();
        return JSON.stringify({ filters: st.filters, keyword: st.keyword, only: st.only });
    }
    function stateParam() { return loadedSig ? { state: loadedSig } : {}; }
    // what is drawn is narrowed by a filter the server has not run yet: the
    // figures from the server then describe some other board
    function filteredHere() {
        return filtersActive() && !(serverFilters() && stateSig() === loadedSig);
    }
    // Draw the cards on hand at once, then read the board again under the new
    // filters. Typing waits a moment, so a word asks once rather than per key.
    function refilter(delay) {
        render();
        if (!serverFilters()) { return; }
        if (refilterTimer) { window.clearTimeout(refilterTimer); refilterTimer = null; }
        if (stateSig() === loadedSig) { return; }
        refilterTimer = window.setTimeout(function () {
            refilterTimer = null;
            var want = stateSig();
            if (want === loadedSig) { return; }
            if (refilterXhr) { refilterXhr.abort(); }
            var $box = $(root).find('.kb-search, .kb-f-keyword').addClass('kb-searching');
            refilterXhr = $.getJSON(D.more_url, $.extend({ view: D.view_suuid, reload: 1 },
                want ? { state: want } : {}, EMB))
                .done(function (res) {
                    // changed again while this was on its way: the next read is coming
                    if (want !== stateSig()) { return; }
                    D.cards = (res && res.cards) || [];
                    D.col_stats = (res && res.flat) || {};
                    D.col_stats_lane = (res && res.lanes) || {};
                    loadedSig = want;
                    initColSeq();
                    render();
                })
                .fail(function (xhr) {
                    if (xhr.statusText === 'abort') { return; }
                    toast(errorMessage(xhr), 'fa-exclamation-triangle', 'danger');
                })
                .always(function () {
                    refilterXhr = null;
                    $box.removeClass('kb-searching');
                });
        }, delay || 0);
    }
    var dragId = null;

    // a card field already showing the assignee makes the footer avatar a
    // duplicate. Fields with an empty value are dropped per card, so every
    // card has to be checked - the first one may simply have no assignee.
    var assigneeInFields = false;
    if (D.assignee_column) {
        $.each(D.cards, function (i, c) {
            $.each(c.fields, function (j, f) {
                if (f.name === D.assignee_column) { assigneeInFields = true; }
            });
        });
    }
    // Whether this one card already shows a column among its fields. Asked per
    // card, not per board: a field with no value is dropped from the card it
    // is empty on, so the board can carry the column while a given card shows
    // nothing of it - and an editor hung off the field would have nothing to
    // hang from there.
    function hasField(c, name) {
        var found = false;
        $.each(c.fields, function (i, f) { if (f.name === name) { found = true; } });
        return found;
    }

    /* --------------------------------------------------------- helpers --- */
    // The apostrophe is escaped too. Every attribute written below happens to
    // be double quoted today, but a single quoted one added later would other-
    // wise turn a stored column value into markup.
    // It is written as a hex reference on purpose: the admin's Pjax middleware
    // turns every decimal reference in a pjax response back into its character,
    // scripts included, so a decimal one would arrive here as a bare quote that
    // ends the string and stops the whole board from loading.
    function esc(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#x27;');
    }
    function fmt(text) {
        var args = Array.prototype.slice.call(arguments, 1);
        var i = 0;
        return String(text).replace(/%s/g, function () { return args[i++]; });
    }
    // A bare date is a local day, the same as the "Y-m-d H:i:s" the server
    // sends. new Date('Y-m-d') would read it as midnight UTC instead.
    function parseDt(s) {
        var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(s));
        if (m) { return new Date(+m[1], m[2] - 1, +m[3]); }
        return new Date(String(s).replace(' ', 'T'));
    }
    function metaOf(name) {
        var found = null;
        $.each(D.groupables, function (i, m) { if (m.name === name) { found = m; } });
        if (!found) {
            $.each(D.filters, function (i, m) { if (m.name === name) { found = m; } });
        }
        return found;
    }
    function colorOf(name, value) { return (D.colors[name] || {})[value] || ''; }
    function hexToRgba(hex, a) {
        var m = /^#?([0-9a-f]{6})$/i.exec(hex || '');
        if (!m) { return 'rgba(120,130,140,' + a + ')'; }
        var n = parseInt(m[1], 16);
        return 'rgba(' + ((n >> 16) & 255) + ',' + ((n >> 8) & 255) + ',' + (n & 255) + ',' + a + ')';
    }
    function avatarColor(text) {
        var s = String(text || ''), n = 0;
        for (var i = 0; i < s.length; i++) { n = (n * 31 + s.charCodeAt(i)) % 100000; }
        var palette = ['#16a085', '#3c8dbc', '#e67e22', '#8e44ad', '#2980b9', '#c0392b', '#27ae60', '#d35400', '#7f8c8d', '#1abc9c'];
        return palette[n % palette.length];
    }
    function avatarHTML(text) {
        if (!text) { return ''; }
        return '<span class="kb-assignee"><span class="kb-av" style="background:' + avatarColor(text) + '">' +
            esc(String(text).charAt(0)) + '</span>' + esc(text) + '</span>';
    }
    // a number with its unit: a one-letter or CJK unit sticks to the number (2d, 3h, 2日),
    // a unit that is a word gets a space (2 ngày, 3 giờ, 3 Std.)
    function withUnit(n, unit) {
        unit = String(unit || '');
        return n + (/^[A-Za-zÀ-ɏḀ-ỿ]{2,}/.test(unit) ? ' ' : '') + unit;
    }
    function fmtH(h) {
        h = Math.round(h);
        if (h >= 24) {
            var d = Math.floor(h / 24), r = h % 24;
            var dt = withUnit(d, L.day), ht = r ? withUnit(r, L.hour) : '';
            var spaced = dt !== d + String(L.day) || (ht && ht !== r + String(L.hour));
            return dt + (ht ? (spaced ? ' ' : '') + ht : '');
        }
        return withUnit(h, L.hour);
    }
    // one number printed the way its own column is printed on the data list:
    // same currency mark, same digits, same thousand separators
    function fmtNum(value, spec) {
        var n = Number(value);
        if (isNaN(n)) { return ''; }
        var txt = n.toFixed((spec && spec.digits) ? spec.digits : 0);
        if (spec && spec.group) {
            var parts = txt.split('.');
            parts[0] = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, ',');
            txt = parts.join('.');
        }
        return ((spec && spec.prefix) || '') + txt + ((spec && spec.suffix) || '');
    }
    // plain counts still deserve their thousand separators once a lane
    // holds four figures
    var GROUPED = { group: true, digits: 0 };
    // whether anything on screen is narrowing the board down. While it is, a
    // figure measured in sql no longer describes what the user is looking at.
    function filtersActive() {
        if (keyword || onlyOver || onlyUnassigned || onlyMine || onlyBlocked || onlyExpedite) { return true; }
        var active = false;
        $.each(filters, function (name, value) { if (value !== '') { active = true; } });
        return active;
    }
    // running total of one number column over the cards of a board column
    function sumOf(items, name) {
        if (!name) { return null; }
        var total = 0, found = false;
        $.each(items, function (i, c) {
            var raw = parseFloat(c.values[name]);
            if (!isNaN(raw)) { total += raw; found = true; }
        });
        return found ? total : null;
    }
    // average days the cards of a board column have been sitting in it: the
    // number that says where the work piles up
    function avgAge(items) {
        var total = 0, n = 0;
        $.each(items, function (i, c) {
            if (!c.entered) { return; }
            var t = parseDt(c.entered).getTime();
            if (isNaN(t)) { return; }
            total += (NOW - t) / 86400000;
            n++;
        });
        return n ? Math.round((total / n) * 10) / 10 : null;
    }

    /* -------------------------------------------------- derived values --- */
    function isDone(c) {
        if (!D.done_keys.length) { return false; }
        return D.done_keys.indexOf(c.values[D.group_column] || '') >= 0;
    }
    // A card can be blocked, or be an interruption, because of a column the
    // board is not grouped by - so each configured value carries the column it
    // came from rather than being read against the board columns.
    function matchesAny(c, list) {
        var hit = false;
        $.each(list, function (i, m) {
            if (hit || !m.column) { return; }
            $.each(keysOf(c, m.column), function (j, one) {
                if (String(one) === String(m.key)) { hit = true; }
            });
        });
        return hit;
    }
    function isBlocked(c) { return D.blocked.length ? matchesAny(c, D.blocked) : false; }
    function isExpedite(c) { return D.expedite.length ? matchesAny(c, D.expedite) : false; }
    // Every key a card holds in one column. A board key is a single value, so
    // c.values keeps the first one only; a column that can hold several people
    // or several tags sends the whole list alongside it.
    function keysOf(c, name) {
        if (!name) { return []; }
        var many = (c.multi || {})[name];
        if (many && many.length) { return many; }
        var v = c.values[name];
        if (v === null || v === undefined || v === '') { return []; }
        return $.isArray(v) ? v : [v];
    }
    // the field holds one person, or several
    function isMine(c) {
        if (!D.mine_column || !D.me.length) { return false; }
        var hit = false;
        $.each(keysOf(c, D.mine_column), function (i, one) {
            if (D.me.indexOf(String(one)) >= 0) { hit = true; }
        });
        return hit;
    }
    function slaOf(c) {
        if (!D.limit_column) { return null; }
        if (isDone(c)) { return { cls: 'done', txt: L.sla_done, breach: false }; }
        var raw = c.values[D.limit_column];
        if (!raw) { return null; }
        var remain = (parseDt(raw).getTime() - NOW) / 3600000;
        if (remain <= 0) { return { cls: 'breach', txt: fmt(L.sla_over, fmtH(Math.abs(remain))), breach: true }; }
        // hours in a support ticket, days on a delivery date: it is a setting
        if (remain <= D.limit_warn) { return { cls: 'warn', txt: fmt(L.sla_soon, fmtH(remain)), breach: false }; }
        return { cls: 'ok', txt: fmt(L.sla_left, fmtH(remain)), breach: false };
    }
    // how much of the WIP limit one card uses: one card, or its own amount
    function amountOf(c) {
        if (!D.wip_column) { return 1; }
        var raw = parseFloat(c.values[D.wip_column]);
        return isNaN(raw) ? 0 : raw;
    }
    function amountSum(items) {
        var total = 0;
        $.each(items, function (i, c) { total += amountOf(c); });
        return Math.round(total * 100) / 100;
    }
    function ageDays(c) {
        if (!D.age_column) { return null; }
        var raw = c.values[D.age_column];
        if (!raw) { return null; }
        return Math.floor((NOW - parseDt(raw).getTime()) / 86400000);
    }
    function assigneeText(key) {
        var text = '';
        $.each(D.assignees, function (i, o) { if (o.key === key) { text = o.label; } });
        if (text) { return text; }
        $.each(D.cards, function (i, c) {
            if (!text && c.values[D.assignee_column] === key) { text = textOf(c, D.assignee_column); }
        });
        return text || key;
    }

    // "AI" recommendation: for each unassigned card, the person who most often
    // handles the same value of the reference column, and how dominant they are.
    function buildAi() {
        aiMap = {};
        if (!D.features.ai) { return; }
        var stat = {};
        $.each(D.cards, function (i, c) {
            var ref = c.values[D.ai_column] || '';
            var who = c.values[D.assignee_column] || '';
            if (!ref || !who) { return; }
            if (!stat[ref]) { stat[ref] = { total: 0, map: {} }; }
            stat[ref].total++;
            stat[ref].map[who] = (stat[ref].map[who] || 0) + 1;
        });
        $.each(D.cards, function (i, c) {
            if (c.values[D.assignee_column]) { return; }
            // nobody can be given a card whose form keeps the assignee out of
            // reach, so there is nobody to recommend either
            if (isLocked(c, D.assignee_column)) { return; }
            var s = stat[c.values[D.ai_column] || ''];
            if (!s) { return; }
            var best = null, bestN = 0;
            $.each(s.map, function (k, n) { if (n > bestN) { bestN = n; best = k; } });
            if (!best) { return; }
            aiMap[c.id] = { key: best, text: assigneeText(best), conf: bestN / s.total };
        });
    }

    /* ---------------------------------------------------------- chips ---- */

    // A card column painted the way the data list paints it, from the cell
    // style the view or the column picked. The shape is drawn by
    // cellstyle_preset.js - the same code behind the preset dropdown and the
    // column setting preview - so one preset cannot mean two things.
    //
    // Cached by what it is drawn from: a board of three hundred cards holds a
    // handful of distinct values per column, and this runs again on every
    // filter keystroke.
    var cellStyles = D.card_styles || {};
    var cellCache = {};
    var separateWord = String(D.separate_word || '');
    function cellHTML(f, options) {
        var parts = $.isArray(f.parts) ? f.parts : null;
        var key = f.key + '\u0000' + f.value + '\u0000' + f.text + '\u0000' + f.icon
            + (parts ? '\u0000' + JSON.stringify(parts) : '');
        if (cellCache[key] !== undefined) { return cellCache[key]; }

        // The card's icon setting may name one icon per value, which a preset
        // shared by every column cannot - so where it is set, it wins.
        if (f.icon) { options = $.extend({}, options, { grid_icon: f.icon }); }

        // The palette colours arrive already written out per value, so the
        // renderer never needs the option order this board does not carry.
        var $box = $('<span>');
        if (parts) {
            // A multi-value field drawn as shapes: one shape per value, in the
            // color of its own value, as the data list draws it (#2159). The
            // separator stays for the text of the card, hidden by css.
            $.each(parts, function (i, part) {
                if (i > 0 && separateWord !== '') {
                    $box.append($('<span>', { 'class': 'exm-cell-sep', text: separateWord }));
                }
                $box.append(Exment.CellStylePresetEvent.sample(options, part.value, part.text, null));
            });
        } else {
            $box.append(Exment.CellStylePresetEvent.sample(options, f.value, f.text, null));
        }
        var html = $box.html();

        cellCache[key] = html;
        return html;
    }

    function chipHTML(f) {
        var cell = cellStyles[f.key];
        if (cell && window.Exment && Exment.CellStylePresetEvent) { return cellHTML(f, cell); }

        // Nothing was picked for this column, here or on the column itself.
        // A card has no header row to say what a bare value is a value of,
        // so the column name is printed in front of it.
        return '<div class="kb-auto"><span class="kb-auto-label">' + esc(f.label) + '</span>' + f.html + '</div>';
    }
    function fieldsAt(c, pos) {
        var html = '';
        $.each(c.fields, function (i, f) {
            // the label strip, the corner badge and the due chip already show
            // these columns, so their chip would repeat the same information
            if ((D.labels_column && f.name === D.labels_column) ||
                (D.limit_column && f.name === D.limit_column) ||
                (D.badge_column && f.name === D.badge_column)) { return; }
            if (f.pos !== pos) { return; }
            // a column shown as a card field is edited where it is shown,
            // instead of being repeated somewhere else on the card
            if (canEditAssignee(c) && f.name === D.assignee_column) {
                html += editable(chipHTML(f), 'assignee', D.inline.assignee.label);
            } else {
                html += chipHTML(f);
            }
        });
        return html;
    }
    // one clickable wrapper, so every inline editor is opened the same way and
    // the card click that opens the drawer can tell them apart from the rest
    function editable(html, kind, label) {
        return '<span class="kb-inline kb-inline-' + kind + '" title="' + esc(fmt(L.inline_edit, label)) +
            '">' + html + '</span>';
    }

    /* --------------------------------------------- cover, labels, badge -- */
    function coverHTML(c) {
        if (!D.cover_column || !c.cover) { return ''; }
        return '<div class="kb-cover' + (D.cover_fit === 'contain' ? ' contain' : '') + '">' +
            '<img src="' + esc(c.cover) + '" alt="" loading="lazy"></div>';
    }
    function labelsHTML(c) {
        if (!D.labels_column || !c.labels || !c.labels.length) { return ''; }
        var html = '';
        $.each(c.labels, function (i, l) {
            var color = colorOf(D.labels_column, l.key) || '#95a5a6';
            if (D.labels_style === 'bar') {
                html += '<span class="kb-label-bar" style="background:' + color + '" title="' + esc(l.label) + '"></span>';
            } else {
                html += '<span class="kb-label" style="color:' + color + ';background:' + hexToRgba(color, .12) +
                    ';border-color:' + hexToRgba(color, .4) + '">' + esc(l.label) + '</span>';
            }
        });
        return '<div class="kb-labels">' + html + '</div>';
    }
    function progressHTML(c) {
        if (!D.progress_column) { return ''; }
        var raw = parseFloat(c.values[D.progress_column]);
        if (isNaN(raw)) { return ''; }
        var max = D.progress_max > 0 ? D.progress_max : 100;
        var pct = Math.max(0, Math.min(100, (raw / max) * 100));
        return '<div class="kb-progress' + (pct >= 100 ? ' full' : (pct >= 50 ? ' half' : '')) +
            '" title="' + esc(D.progress_label + ': ' + Math.round(pct) + '%') + '">' +
            '<span class="kb-progress-bar" style="width:' + pct.toFixed(1) + '%"></span>' +
            '<span class="kb-progress-txt">' + Math.round(pct) + '%</span></div>';
    }
    function badgeHTML(c) {
        var text = D.badge_column ? textOf(c, D.badge_column) : '';
        if (!text) { return ''; }
        return '<span class="kb-badge" title="' + esc(D.badge_label) + '">' + esc(text) + '</span>';
    }

    /* ----------------------------------------------------------- card ---- */
    function cardHTML(c) {
        var sla = slaOf(c);
        var age = ageDays(c);
        var cls = '';
        if (age !== null && !isDone(c)) {
            var step = D.age_steps;
            cls = age >= step[2] ? 'kb-age-3' : (age >= step[1] ? 'kb-age-2' : (age >= step[0] ? 'kb-age-1' : ''));
        }
        var unassigned = !!(D.assignee_column && !c.values[D.assignee_column]);
        var blocked = isBlocked(c);
        var expedite = isExpedite(c);

        var h = '<div class="kb-card ' + cls + (unassigned ? ' unassigned' : '') +
            (expedite ? ' kb-expedite' : '') + (blocked ? ' kb-blocked' : '') + (sel[c.id] ? ' sel' : '') +
            '" draggable="' + (D.editable ? 'true' : 'false') + '"' +
            // the card is its own handle now, so the hint moves onto the card.
            // As a role description rather than a title: a tooltip on the whole
            // card would follow the pointer around the board.
            (D.editable ? ' aria-roledescription="' + esc(L.drag_hint) + '"' : '') +
            ' data-id="' + c.id + '">';

        // The click opens the form now, so the panel needs a way in of its
        // own. Only when both are on: with no form to open, the click is
        // still the way to the panel, and the card needs nothing added.
        if (D.features.drawer && canOpenEditor()) {
            h += '<button type="button" class="kb-detail-btn" title="' + esc(L.detail) +
                '" aria-label="' + esc(L.detail) + '"><i class="fa fa-info-circle"></i></button>';
        }

        h += coverHTML(c);
        h += labelsHTML(c);

        // Above everything else on the card. Work that has stopped, and work
        // that jumped the queue, are the two things a stand-up has to see
        // before it reads a single title.
        if (expedite || blocked) {
            h += '<div class="kb-card-flags">';
            if (expedite) {
                h += '<span class="kb-mark kb-mark-exp"><i class="fa fa-bolt"></i>' + esc(L.expedite) + '</span>';
            }
            if (blocked) {
                h += '<span class="kb-mark kb-mark-blk"><i class="fa fa-hand-paper-o"></i>' + esc(L.blocked) + '</span>';
            }
            h += '</div>';
        }

        var header = fieldsAt(c, 'header');
        var badge = badgeHTML(c);
        var title = D.title_column ? (c.title || c.label) : c.label;
        // The name of the record is the line right underneath. Where the title
        // column is the name, the top line said it twice - a whole line of the
        // card spent on nothing. The drag handle goes the same way: the card
        // itself is the handle.
        var num = (D.title_column && c.label !== title) ? c.label : '';
        if (num || header || badge) {
            h += '<div class="kb-card-top">';
            if (num) { h += '<a href="' + esc(c.url) + '" class="kb-num">' + esc(num) + '</a>'; }
            if (header || badge) { h += '<span class="kb-chip-wrap">' + header + badge + '</span>'; }
            h += '</div>';
        }

        h += '<div class="kb-card-title">' + esc(title) + '</div>';
        h += progressHTML(c);

        var meta = fieldsAt(c, 'meta');
        if (meta) { h += '<div class="kb-card-meta">' + meta + '</div>'; }

        var meta2 = fieldsAt(c, 'meta2');
        var due = '';
        if (sla) {
            // the date is what is read at a glance; how far past it is, is why
            // the chip is red. Both on the card is one line more than it needs
            // seconds on a deadline are never read, and on a card they cost a
            // whole line once the assignee is beside them
            var dueText = ((D.limit_column && textOf(c, D.limit_column)) || '')
                .replace(/(\d{1,2}:\d{2}):\d{2}(\D*)$/, '$1$2');
            due = '<span class="kb-sla ' + sla.cls + '" title="' + esc(sla.txt) + '">' +
                '<i class="fa fa-clock-o"></i>' + esc(dueText || sla.txt) + '</span>';
        }
        // every card gets a way in, including the ones with no date yet -
        // giving them one is the whole point
        if (canEditLimit(c)) {
            due = editable(due || '<span class="kb-due-add"><i class="fa fa-calendar-o"></i></span>',
                'due', D.inline.limit.label);
        }
        if (meta2) {
            h += '<div class="kb-card-meta2">' + meta2 + '</div>';
        }

        var foot = fieldsAt(c, 'foot');
        var who = '';
        if (D.assignee_column && !assigneeInFields) {
            if (c.values[D.assignee_column]) {
                who = avatarHTML(textOf(c, D.assignee_column));
            } else {
                who = '<span class="kb-unassigned"><i class="fa fa-user-plus"></i>' + esc(L.unassigned) + '</span>';
                var ai = aiMap[c.id];
                if (ai) {
                    who += '<span class="kb-ai' + (ai.conf < 0.85 ? ' suggested' : '') + '" title="' + esc(L.ai_recommend) + '">' +
                        '<i class="fa fa-magic"></i>' + esc(ai.text) + ' ' + Math.round(ai.conf * 100) + '%</span>';
                }
            }
        }
        // the column is shown as a card field, but not on this card: with no
        // value there is no chip, and so nowhere to assign anybody from
        if (!who && canEditAssignee(c) && !hasField(c, D.assignee_column)) {
            who = '<span class="kb-unassigned"><i class="fa fa-user-plus"></i>' + esc(L.unassigned) + '</span>';
        }
        if (who && canEditAssignee(c)) { who = editable(who, 'assignee', D.inline.assignee.label); }
        // the date joins the assignee on the bottom row instead of taking a row
        // of its own - the two answer "whose, and by when" together
        if (foot || who || due) { h += '<div class="kb-card-foot">' + foot + who + due + '</div>'; }

        h += '</div>';
        return h;
    }

    /* --------------------------------------------------------- board ----- */
    function onWorkflow() { return D.source === 'workflow' && groupBy === D.group_column; }

    function boardColumns() {
        var meta = metaOf(groupBy);
        // the hidden values belong to the column the view was built on: after a
        // re-group they name nothing, so nothing is hidden
        var hidden = (groupBy === D.group_column) ? (D.hide_keys || []) : [];
        var cols = [];
        $.each(meta ? meta.options : [], function (i, o) {
            if (hidden.indexOf(o.key) >= 0) { return; }
            // the limit and the policy were both written against the column
            // the view groups by: after a re-group they name nothing
            var own = (groupBy === D.group_column);
            cols.push({
                key: o.key,
                label: o.label,
                wip: own ? (D.wip[o.key] || 0) : 0,
                policy: own ? (D.policies[o.key] || '') : ''
            });
        });
        // every record always sits on one workflow status, so there is nothing
        // an "unset" column could ever hold
        if (!onWorkflow()) {
            cols.push({ key: EMPTY, label: D.empty_label, wip: 0, policy: '' });
        }
        return cols;
    }
    function colKeyOf(c, keys) {
        var v = c.values[groupBy] || '';
        return (v !== '' && keys[v]) ? v : EMPTY;
    }
    // Which column a card is drawn in on the board as it stands right now.
    // A stored value that is no longer one of the column's options lands in
    // the unset column, so only this answer - not the raw value - can tell
    // whether a drop actually changed column.
    function cardColKey(c) {
        var keys = {};
        $.each(boardColumns(), function (i, col) {
            if (col.key !== EMPTY) { keys[col.key] = true; }
        });
        return colKeyOf(c, keys);
    }
    function laneKeyOf(c) { return swimBy ? (c.values[swimBy] || EMPTY) : ''; }
    // which cell a list on the page belongs to, so it can be found again after
    // the board has been rebuilt
    function listKey(el) {
        return cellKey($(el).closest('.kb-swimlane').attr('data-lane') || '', el.dataset.col);
    }
    // Lanes are collected from the cards and from the sql figures, so they
    // arrive in no particular order. Show them the way the column itself is
    // defined - the order the filter box lists, and the order the board
    // columns already use. Anything unknown, then "unset", go last.
    // when the board is split by the very column that marks an interruption,
    // that lane belongs at the top: an expedite nobody looks at first is not
    // being treated as an expedite
    function isExpediteLane(key) {
        if (!swimBy || !D.expedite.length) { return false; }
        var hit = false;
        $.each(D.expedite, function (i, m) {
            if (m.column === swimBy && String(m.key) === String(key)) { hit = true; }
        });
        return hit;
    }
    function sortLanes(list) {
        var meta = metaOf(swimBy);
        var order = {};
        $.each(meta ? meta.options : [], function (i, o) { order[o.key] = i; });
        function rank(k) {
            if (isExpediteLane(k)) { return -1; }
            if (k === EMPTY) { return 2e9; }
            return (order[k] === undefined) ? 1e9 : order[k];
        }
        return list.sort(function (a, b) {
            var d = rank(a) - rank(b);
            if (d !== 0) { return d; }
            return a < b ? -1 : (a > b ? 1 : 0);
        });
    }
    function laneLabelOf(key) {
        if (key === EMPTY) { return D.empty_label; }
        var label = key;
        var meta = metaOf(swimBy);
        $.each(meta ? meta.options : [], function (i, o) { if (o.key === key) { label = o.label; } });
        return label;
    }

    function visible(c) {
        if (keyword) {
            var q = keyword.toLowerCase();
            var hay = (c.label + ' ' + c.title);
            // every column of the card, its text or the label put back from its value,
            // and every value of a column of several
            $.each(c.values, function (k) { hay += ' ' + textOf(c, k); });
            $.each(c.multi || {}, function (k, list) {
                if (c.texts[k] === undefined) {
                    $.each(list || [], function (i, v) { hay += ' ' + labelOfValue(k, v); });
                }
            });
            if (hay.toLowerCase().indexOf(q) < 0) { return false; }
        }
        var ok = true;
        $.each(filters, function (name, value) {
            if (value === '') { return; }
            // the label strip carries its values ready drawn, so it is read
            // from there rather than from the card values
            if (D.labels_column && name === D.labels_column) {
                var hit = false;
                $.each(c.labels || [], function (i, l) { if (l.key === value) { hit = true; } });
                if (!hit) { ok = false; }
                return;
            }
            // any of the values a card holds in that column is a match: a
            // person second on the assignee list is still on it
            if ($.inArray(String(value), $.map(keysOf(c, name), String)) < 0) { ok = false; }
        });
        if (!ok) { return false; }
        if (onlyOver) {
            var s = slaOf(c);
            if (!s || !s.breach) { return false; }
        }
        if (onlyUnassigned) {
            if (!D.assignee_column || c.values[D.assignee_column]) { return false; }
        }
        if (onlyMine && !isMine(c)) { return false; }
        if (onlyBlocked && !isBlocked(c)) { return false; }
        if (onlyExpedite && !isExpedite(c)) { return false; }
        return true;
    }

    function render() {
        buildAi();
        var shown = [];
        $.each(D.cards, function (i, c) { if (visible(c)) { shown.push(c); } });

        var cols = boardColumns();
        var keys = {};
        $.each(cols, function (i, col) { if (col.key !== EMPTY) { keys[col.key] = true; } });

        var stats = D.col_stats || {};
        var laneStats = D.col_stats_lane || {};
        var colMode = colModeNow();
        var fromDb = colMode && !filteredHere();
        // How full each board column is, straight from the table. Unlike the
        // paging and the per-cell figures, this survives a lane switch: the sql
        // figures follow the board columns of the configured grouping, and a
        // swimlane only rearranges the same records inside them. Set aside
        // while a filter is on - the badge would then contradict the cards
        // drawn under it.
        var loadDb = D.col_count > 0 && groupBy === D.group_column && !filteredHere();

        var lanes = [];
        if (!swimBy) {
            lanes = [''];
        } else {
            // a lane whose cards all sit past the first slice would otherwise
            // vanish from the board, even though its count is known
            if (fromDb) {
                $.each(laneStats, function (k) { lanes.push(k); });
            }
            $.each(shown, function (i, c) {
                var k = laneKeyOf(c);
                if (lanes.indexOf(k) < 0) { lanes.push(k); }
            });
            sortLanes(lanes);
        }

        // Lanes are collected from the cards and from the figures standing
        // behind them, so a board holding nothing collects none at all - a
        // project whose first issue has not been written yet, or a filter
        // that matched none of them. No lane means no row, and no row means
        // no column: what is left is a toolbar over an empty box, which
        // reads as broken rather than as empty, and says nothing about the
        // filter that emptied it. Draw the unsplit board instead. The
        // columns are still there, each one saying it holds nothing, which
        // is the true answer and the one the user can act on.
        var split = !!swimBy;
        if (!lanes.length) {
            split = false;
            lanes = [''];
        }

        // The WIP limit is set per board column, so it has to be measured over
        // the whole column even when the board is split: one lane of a column
        // that is over budget looks comfortable on its own, and the limit stops
        // saying anything.
        var colLoad = {};
        if (swimBy) {
            $.each(cols, function (ci, col) {
                var cs = loadDb ? stats[col.key] : null;
                if (cs) { colLoad[col.key] = cs.load; return; }
                var own = $.grep(shown, function (c) { return colKeyOf(c, keys) === col.key; });
                colLoad[col.key] = D.wip_column ? amountSum(own) : own.length;
            });
        }

        var html = '';
        $.each(lanes, function (li, lane) {
            var laneItems = swimBy ? $.grep(shown, function (c) { return laneKeyOf(c) === lane; }) : shown;
            // per cell figures when the board is split, per column when it is not
            var laneStat = swimBy ? (laneStats[lane] || {}) : stats;
            html += '<div class="kb-swimlane' + (isExpediteLane(lane) ? ' kb-expedite-lane' : '') +
                '" data-lane="' + esc(lane) + '">';
            if (split) {
                html += '<div class="kb-lane-head"><i class="fa fa-bars"></i>' + esc(laneLabelOf(lane)) +
                    '<span class="kb-lane-count">' + laneItems.length + '</span></div>';
            }
            html += '<div class="kb-row">';
            $.each(cols, function (ci, col) {
                var items = $.grep(laneItems, function (c) { return colKeyOf(c, keys) === col.key; })
                    .sort(function (a, b) { return (a.rank || 0) - (b.rank || 0); });
                var st = colMode ? laneStat[col.key] : null;
                var load = swimBy ? colLoad[col.key]
                    : ((loadDb && stats[col.key]) ? stats[col.key].load
                        : (D.wip_column ? amountSum(items) : items.length));
                var over = col.wip > 0 && load > col.wip;
                var loadTxt = fmtNum(load, D.wip_column ? D.wip_format : GROUPED);
                // the limit in the format of the total (#2184)
                var wipTxt = fmtNum(col.wip, D.wip_column ? D.wip_format : GROUPED);
                // The limit is set per board column, so the figure beside it
                // counts the whole column. Split into lanes that is not the
                // number of cards in this cell, and a head reading "0" next to
                // a load of 16.5 looks broken unless the badge says which is
                // which.
                var wipTitle = fmt(swimBy ? L.col_wip_all : L.col_wip, loadTxt, wipTxt);
                var sum = (fromDb && st) ? st.sum : sumOf(items, D.sum_column);
                var age = (fromDb && st) ? st.age : (D.col_age ? avgAge(items) : null);
                var total = (fromDb && st) ? st.total : items.length;

                var folded = !!collapsed[foldKey(col.key)];
                var stuck = 0;
                if (D.blocked.length) {
                    $.each(items, function (i, c) { if (isBlocked(c)) { stuck++; } });
                }

                // The count is what was drawn. Where the board reads a column
                // at a time and more of it is still on the server, it is drawn
                // against the column's own total instead - two figures in the
                // one badge, rather than a second row under every head.
                var drawn = fmtNum(items.length, GROUPED);
                var countTxt = (fromDb && total > items.length)
                    ? drawn + '/' + fmtNum(total, GROUPED) : drawn;
                var countTitle = fromDb ? fmt(L.col_total, fmtNum(total, GROUPED)) : '';

                html += '<div class="kb-col' + (folded ? ' kb-folded' : '') + '" data-col="' + esc(col.key) + '">';
                html += '<div class="kb-col-head' + (over ? ' over-wip' : '') + '">' +
                    '<button type="button" class="kb-fold" title="' +
                        esc(folded ? L.expand : L.collapse) + '"><i class="fa fa-chevron-' +
                        (folded ? 'right' : 'left') + '"></i></button>' +
                    '<span class="kb-col-title">' + esc(col.label) + '</span>' +
                    // the rule of the column, written where the work is done
                    // rather than in a wiki nobody opens twice
                    (col.policy ? '<span class="kb-col-policy" title="' +
                        esc(L.policy_title + ': ' + col.policy) + '"><i class="fa fa-info-circle"></i></span>' : '') +
                    '<span class="kb-col-count"' + (countTitle ? ' title="' + esc(countTitle) + '"' : '') +
                        '>' + esc(countTxt) + '</span>' +
                    (stuck ? '<span class="kb-col-blocked" title="' + esc(L.blocked) + '">' +
                        '<i class="fa fa-hand-paper-o"></i>' + stuck + '</span>' : '') +
                    (col.wip > 0 ? '<span class="kb-col-wip' + (swimBy ? ' kb-col-wip-all' : '') +
                        '" title="' + esc(wipTitle) + '">' + esc(loadTxt) + '/' + esc(wipTxt) + '</span>' : '') +
                    // both are switched on one at a time in the view settings,
                    // and neither is worth a row of its own on every column.
                    // An empty column is left with its nought alone: a sum of
                    // zero and a dash for an average say the same thing twice.
                    (D.sum_column && items.length ? '<span class="kb-col-sum" title="' + esc(D.sum_label) + '">' +
                        esc(fmtNum(sum === null ? 0 : sum, D.sum_format)) + '</span>' : '') +
                    (D.col_age && items.length ? '<span class="kb-col-age" title="' + esc(L.col_age) + '">' +
                        '<i class="fa fa-hourglass-half"></i>' +
                        (age === null ? '-' : withUnit(age.toFixed(1), L.day)) + '</span>' : '') +
                    '</div>';
                html += '<div class="kb-list" data-col="' + esc(col.key) + '">';
                if (!items.length) {
                    html += '<div class="kb-empty">' + esc(L.no_card) + '</div>';
                } else {
                    $.each(items, function (i, c) { html += cardHTML(c); });
                }
                html += '</div>';

                // Split by the swimlane the server groups by, each cell is
                // read on its own, so the button belongs to the cell and the
                // cards it fetches land right under it. Unsplit there is one
                // lane and one button per column, as before.
                var here = swimBy ? (cellSeq[cellKey(lane, col.key)] || 0) : (colSeq[col.key] || 0);
                var whole = st ? st.total : 0;
                // What is still unread, counted against the cards on the page
                // rather than against the reading position: a search, or paging
                // the board the other way round, can have brought some of them
                // in already, and a remainder that ignored them would not add up
                // with the badge beside it.
                var left = Math.max(0, whole - items.length);
                if (colMode && D.more_url && (swimBy || li === lanes.length - 1) && whole && here < whole && (!fromDb || left > 0)) {
                    // The remainder counts every record behind the button, so it
                    // says nothing about a board that has been narrowed down -
                    // the same reason the total chip above steps aside. The
                    // button stays: it is the only way to reach what is further
                    // down.
                    var moreTxt = fromDb ? fmt(L.more, fmtNum(left, GROUPED)) : L.more_plain;
                    html += '<div class="kb-more"><button type="button" class="kb-more-btn" data-col="' +
                        esc(col.key) + '" data-lane="' + esc(swimBy ? lane : '') +
                        '" data-offset="' + here + '">' +
                        '<i class="fa fa-angle-double-down"></i>&nbsp;' +
                        esc(moreTxt) + '</button></div>';
                }

                // on a workflow board a new record can only appear on the start status
                var canQuickAdd = D.features.quickadd && D.label_column && groupBy === D.group_column &&
                    col.key !== EMPTY && (!onWorkflow() || col.key === D.workflow_start);
                if (canQuickAdd) {
                    html += '<div class="kb-quickadd"><input type="text" class="kb-quick" data-col="' + esc(col.key) +
                        '" data-lane="' + esc(swimBy ? lane : '') +
                        '" placeholder="' + esc(L.quickadd) + '"></div>';
                }
                html += '</div>';
            });
            html += '</div></div>';
        });

        // Redrawing replaces every list, and a fresh element starts at the
        // top. Loading one column would otherwise send every other column back
        // to the beginning - including the one the user had just scrolled
        // through to get to the button.
        var scrolled = {};
        $(root).find('.kb-list').each(function () {
            if (this.scrollTop > 0) { scrolled[listKey(this)] = this.scrollTop; }
        });

        $(root).find('.kb-board').html(html);

        $(root).find('.kb-list').each(function () {
            var top = scrolled[listKey(this)];
            if (top) { this.scrollTop = top; }
        });

        renderPartial();
        renderBlank(shown.length);
        renderKpi(shown);
        renderBulk();
    }

    // The sql figures follow the board columns of the configured grouping. A
    // swimlane keeps them only when it is the one the server grouped by as
    // well - any other lane cuts the same records a different way, and the
    // server has no figures for it.
    function colModeNow() {
        return D.col_count > 0 && groupBy === D.group_column &&
            (!swimBy || swimBy === D.swimlane_column);
    }

    // A board loaded per column holds the first slice of each column of the
    // grouping the server used - and only that grouping can be paged or
    // totalled. Regroup in the browser and the column totals and the load-more
    // buttons both go, leaving the same slice looking like the whole table:
    // the head counted 1,385 open a moment ago and now counts 150, with
    // nothing on screen to say which one is the truth.
    function renderPartial() {
        var $box = $(root).find('.kb-partial');
        if (!$box.length) { return; }

        var msgs = [];
        if (D.col_count > 0 && !colModeNow()) {
            // the sql figures of the configured grouping still say how big the
            // table is, even when they no longer line up with the columns drawn
            var whole = 0;
            $.each(D.col_stats || {}, function (key, st) { whole += st.total || 0; });
            if (whole > D.cards.length) {
                msgs.push(fmt(L.partial, fmtNum(D.cards.length, GROUPED), fmtNum(whole, GROUPED)));
            }
        }

        if (!msgs.length) {
            $box.empty().hide();
            return;
        }
        var html = '';
        $.each(msgs, function (i, m) {
            html += '<div class="alert alert-warning mb-0' + (i ? ' mt-1' : '') + '">' + esc(m) + '</div>';
        });
        $box.html('<div class="box-body pb-0">' + html + '</div>').show();
    }

    // A board narrowed down to nothing looks broken, and the filter doing it
    // may have been remembered from another day or come with the view. Say so,
    // and put the way out next to the sentence.
    function renderBlank(count) {
        var $box = $(root).find('.kb-blank');
        if (!$box.length) { return; }
        if (count > 0 || (!D.cards.length && !loadedSig) || !filtersActive()) {
            $box.empty().hide();
            return;
        }
        $box.html('<div class="box-body pb-0"><div class="alert alert-info mb-0 kb-blank-msg">' +
            '<i class="fa fa-filter"></i><span>' + esc(L.blank_filtered) + '</span>' +
            '<a href="javascript:void(0);" class="btn btn-sm btn-default kb-reset"><i class="fa fa-undo"></i>&nbsp;' +
            esc(L.reset) + '</a></div></div>').show();
    }

    /* ----------------------------------------------------------- KPI ----- */
    // counted over the cards on screen: a filtered board whose header still
    // totalled the whole table would contradict its own columns
    function renderKpi(cards) {
        if (!D.features.kpi) { return; }
        var open = 0, done = 0, unassigned = 0, breach = 0, ageSum = 0, ageCnt = 0;

        // Loaded per column, nothing filtered: the page holds a slice of every
        // lane, so counting the cards would understate all five numbers. The
        // same sql pass that fed the column heads answers this too. A swimlane
        // makes no difference here - it rearranges the same records, and these
        // are totals over all of them.
        var fromDb = D.col_count > 0 && groupBy === D.group_column && !filteredHere();
        if (fromDb) {
            $.each(D.col_stats || {}, function (key, st) {
                if (D.done_keys.indexOf(key) >= 0) {
                    done += st.total;
                } else {
                    open += st.total;
                    breach += st.breach || 0;
                    ageSum += st.agesum || 0;
                    ageCnt += st.agen || 0;
                }
                unassigned += st.unassigned || 0;
            });
            ageSum = ageSum / 86400;
        } else {
        $.each(cards || D.cards, function (i, c) {
            if (isDone(c)) { done++; } else { open++; }
            if (D.assignee_column && !c.values[D.assignee_column]) { unassigned++; }
            var s = slaOf(c);
            if (s && s.breach) { breach++; }
            if (!isDone(c)) {
                var a = ageDays(c);
                // same rule as the server's figure: a date still ahead has not
                // started to age, so it is left out rather than averaged in
                if (a !== null && a >= 0) { ageSum += a; ageCnt++; }
            }
        });
        }
        var $k = $(root).find('.kb-kpis');
        $k.find('[data-kpi=open] .kb-kpi-num').text(fmtNum(open, GROUPED));
        $k.find('[data-kpi=unassigned] .kb-kpi-num').text(fmtNum(unassigned, GROUPED));
        $k.find('[data-kpi=breach] .kb-kpi-num').text(fmtNum(breach, GROUPED));
        $k.find('[data-kpi=age] .kb-kpi-num').text(ageCnt ? (ageSum / ageCnt).toFixed(1) : '0.0');
        $k.find('[data-kpi=done] .kb-kpi-num').text(fmtNum(done, GROUPED));

        // Counted over the cards drawn, even where the other five come from
        // sql: a blocked value may live in any column the view fancies, and
        // the figures the server sends follow the board columns only. On a
        // board loaded per column that makes this a floor rather than a total,
        // so it is shown as one instead of quietly reading low.
        if (D.blocked.length) {
            var stuck = 0;
            $.each(cards || D.cards, function (i, c) { if (isBlocked(c)) { stuck++; } });
            var whole = 0;
            $.each(D.col_stats || {}, function (key, st) { whole += st.total || 0; });
            var floorOnly = D.col_count > 0 && whole > D.cards.length;
            var $stuckKpi = $k.find('[data-kpi=blocked]');
            $stuckKpi.find('.kb-kpi-num').text((floorOnly ? '\u2265' : '') + fmtNum(stuck, GROUPED));
            if (floorOnly) { $stuckKpi.attr('title', L.blocked_partial); } else { $stuckKpi.removeAttr('title'); }
        }
    }

    // Where the first slice of each column ended. Counted against the
    // grouping the server used, which is the only one it can page by.
    function initColSeq() {
        var meta = metaOf(D.group_column);
        var keys = {};
        $.each(meta ? meta.options : [], function (i, o) { keys[o.key] = true; });
        colSeq = {};
        cellSeq = {};
        $.each(D.cards, function (i, c) {
            var v = c.values[D.group_column] || '';
            var k = (v !== '' && keys[v]) ? v : EMPTY;
            colSeq[k] = (colSeq[k] || 0) + 1;
            // the first slice of a column, cut by lane, is the first slice of
            // each of its cells - the order is the same, only shorter
            if (D.swimlane_column) {
                var ck = cellKey(c.values[D.swimlane_column] || EMPTY, k);
                cellSeq[ck] = (cellSeq[ck] || 0) + 1;
            }
        });
    }

    /* ---------------------------------------------------------- bulk ----- */
    function selCount() { return Object.keys(sel).length; }
    function renderBulk() {
        if (!D.features.bulk) { return; }
        var n = selCount();
        $(root).find('.kb-bulkbar').css('display', n > 0 ? 'flex' : 'none');
        $(root).find('.kb-sel-count').text(n);

        // The board can be re-grouped by any column. Rebuild the choices from
        // the one it shows, so a bulk change lands where a drag would - not on
        // the column the view was set up with.
        var $move = $(root).find('.kb-bulk-move');
        if ($move.length && $move.data('kbFor') !== groupBy) {
            var meta = metaOf(groupBy);
            var options = '<option value="">' + esc(L.bulk_move) + '</option>';
            $.each(meta ? meta.options : [], function (i, o) {
                options += '<option value="' + esc(o.key) + '">' + esc(o.label) + '</option>';
            });
            $move.html(options).data('kbFor', groupBy);
        }
    }

    /* --------------------------------------------------------- saving ---- */
    // A bulk change is one write per record. $.when gives up on the first
    // refusal and does not wait for the rest, so reloading there reads the
    // board back while the other writes are still in the air and paints the
    // cards they had not reached yet as though nothing had happened to them.
    // Every call is watched to the end instead, and the board is only re-read
    // once they have all landed.
    //
    // `icon` is the mark on the toast when they all went through, and `ids`
    // the records written, which are read back so the cards stop showing what
    // they said before.
    function afterAll(calls, message, icon, ids) {
        var settled = $.map(calls, function (call) {
            var done = $.Deferred();
            call.always(function () { done.resolve(); });
            return done.promise();
        });
        var failure = null;
        $.each(calls, function (i, call) {
            call.fail(function (xhr) { if (!failure) { failure = xhr; } });
        });
        $.when.apply($, settled).done(function () {
            if (!failure) {
                toast(message, icon || 'fa-exchange', 'success');
                // A card draws its chips from markup the server built, and
                // nothing here can rebuild it: a colour or a label can depend
                // on more of the record than the one column that was written,
                // and the edit can push the record out of the view's own
                // filter altogether. So the records written are read back, the
                // same as after a single edit.
                if (ids && ids.length) { refreshCards(ids); }
                return;
            }
            toast(errorMessage(failure), 'fa-exclamation-triangle', 'danger');
            reloadBoard();
        });
    }

    // Every board-side write to a record is stamped. A callback that comes
    // back late - a refusal the server took its time over, an undo link the
    // reader left on screen - can then ask whether the card has been written
    // again since it left, and stand down if it has. Comparing the stored
    // value instead would miss a card moved away and straight back again,
    // and would read whichever column happens to be grouping the board at
    // the moment the callback runs rather than the one that was moved.
    var writeSeq = {};
    function stampWrite(id) {
        var k = String(id);
        writeSeq[k] = (writeSeq[k] || 0) + 1;
        return writeSeq[k];
    }
    function writeCurrent(id, stamp) {
        return (writeSeq[String(id)] || 0) === stamp;
    }

    // The edit lock. A write from the board carries the record's updated_at
    // as the board last saw it, the same as the edit form and the list editor
    // do, so a record somebody else saved in the meantime is refused instead
    // of overwritten without a word. The card brings it from the server, and
    // a write that went through moves it on to the updated_at it answered
    // with. It only ever moves forward: a read of the card asked for before a
    // write can land after it.
    var writeLock = {};
    function noteLock(id, value) {
        if (!value) { return; }
        var k = String(id), v = String(value);
        // 'Y-m-d H:i:s' sorts the same way as the times it stands for
        if (!writeLock[k] || writeLock[k] < v) { writeLock[k] = v; }
    }
    function lockOf(id) {
        var card = cardById(id);
        noteLock(id, card && card.updated_at);
        return writeLock[String(id)] || '';
    }
    // Refused because of the lock: the record holds something this board has
    // not seen. Every later write of the card would be refused the same way
    // until it is read again.
    function lockRefused(xhr) {
        var json = xhr && xhr.responseJSON, found = false;
        (function look(v) {
            if (found || !v || typeof v !== 'object') { return; }
            if (!$.isArray(v) && Object.prototype.hasOwnProperty.call(v, 'updated_at')) { found = true; return; }
            $.each(v, function (k, x) { look(x); });
        })(json && json.errors);
        return found;
    }

    // Writes of one record go out one after the other. Sent side by side, the
    // second would carry the lock from before the first and be refused as
    // stale - a card dragged twice in a row, a move and its undo. A refused
    // write does not hold up the ones behind it.
    var writeChain = {};
    function saveValues(id, values) {
        var stamp = stampWrite(id);
        var k = String(id);
        var result = $.Deferred();
        function send() {
            // The key tells the server this write stands in for the record's edit
            // page, so it is held to that page's rules - the form's locked columns
            // and the "cannot change from display" setting - the same as every
            // other list screen. See GridInlineEditor::SCREEN_WRITE_KEY.
            var payload = { _method: 'PUT', value: values };
            payload[@json(\Exceedone\Exment\Grid\Tools\GridInlineEditor::SCREEN_WRITE_KEY)] = 1;
            // read when the write leaves, not when it was asked for: one that
            // waited behind another write has to send the lock that one left
            var lock = lockOf(id);
            if (lock) { payload.updated_at = lock; }
            $.ajax({
                url: D.update_url + '/' + id,
                type: 'POST',
                data: payload,
                headers: { 'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content') }
            }).done(function (res) {
                // the answer is the saved record: one, or a list of one
                var saved = $.isArray(res) ? res[0] : res;
                noteLock(id, saved && saved.updated_at);
                // The kept form is a picture of the record as it was fetched. This
                // write moved on from it, so opening the card again would paint
                // the old value into the field - and saving that form would post
                // it back over what was just saved here.
                forgetForm(id);
                refreshStats();
            }).fail(function (xhr) {
                if (lockRefused(xhr)) { refreshCards([id]); }
            }).done(function () {
                result.resolveWith(this, arguments);
            }).fail(function () {
                result.rejectWith(this, arguments);
            });
        }
        var previous = writeChain[k];
        var req = result.promise();
        writeChain[k] = req;
        req.always(function () {
            if (writeChain[k] === req) { delete writeChain[k]; }
        });
        if (previous) { previous.always(send); } else { send(); }
        // carried on the request so a caller can recognise its own write
        // without having to stamp separately and risk counting twice
        req.writeStamp = stamp;
        return req;
    }

    // The column figures were measured in sql when the page was built, so the
    // first card the user moves makes every one of them wrong - the totals, the
    // KPI row, the remainder on the button. Read them again rather than adjust
    // them here: the breach count and the average age depend on the column a
    // record sits in, and cannot be corrected card by card.
    var statsTimer = null;
    // Which read of the board is the current one. Answers stamped with an
    // older number are thrown away rather than drawn: see refreshCards() and
    // refreshStats().
    var statsGen = 0;
    var refreshGen = 0;
    var refreshClaim = {};
    function refreshStats() {
        if (!(D.col_count > 0) || !D.more_url) { return; }
        // a bulk change saves one record per call: ask once, after the last one
        if (statsTimer) { window.clearTimeout(statsTimer); }
        statsTimer = window.setTimeout(function () {
            statsTimer = null;
            // the wait above only keeps one request per burst; two bursts far
            // enough apart can still be in the air together, and the older
            // totals must not land on top of the newer ones
            var gen = ++statsGen;
            var sig = loadedSig;
            $.getJSON(D.more_url, $.extend({ view: D.view_suuid, stats: 1 }, stateParam(), EMB))
                .done(function (res) {
                    // figures of a board filtered another way than the one on screen
                    if (!res || gen !== statsGen || sig !== loadedSig) { return; }
                    D.col_stats = res.flat || {};
                    D.col_stats_lane = res.lanes || {};
                    render();
                });
        }, 400);
    }
    // A rejected save answers with "errors" - rows of {column: "message"} or
    // plain strings - and an Exment error with {code, message}; both are
    // translated. Anything else (an expired session, a server error) carries
    // the framework's untranslated text, so the board's own message is shown.
    function errorMessage(xhr) {
        var json = xhr.responseJSON;
        if (!json) { return L.save_error; }
        var messages = [];
        (function collect(v) {
            if (typeof v === 'string') { messages.push(v); return; }
            if (v && typeof v === 'object') { $.each(v, function (k, x) { collect(x); }); }
        })(json.errors);
        if (messages.length) { return messages.join(' '); }
        // also of a form that is too large (413, Exment::inputCutResponse)
        if ((json.code != null || xhr.status === 413) && json.message) { return json.message; }
        return L.save_error;
    }
    function cardById(id) {
        var found = null;
        $.each(D.cards, function (i, c) { if (String(c.id) === String(id)) { found = c; } });
        return found;
    }
    function reloadBoard() {
        if ($.pjax && $('#pjax-container').length) {
            $.pjax.reload({ container: '#pjax-container' });
        } else {
            location.reload();
        }
    }

    /* ---------------------------------------------------------- toast ---- */
    var toastTimer = null;
    function toast(msg, icon, kind, undoFn, undoLabel) {
        var $t = $('#kb-toast');
        if (!$t.length) { $t = $('<div id="kb-toast"></div>').appendTo(document.body); }
        $t.attr('class', 'kb-toast ' + (kind || ''));
        $t.html('<i class="fa ' + (icon || 'fa-info-circle') + '"></i><span class="kb-toast-msg">' + esc(msg) + '</span>' +
            (undoFn ? '<span class="kb-undo">' + esc(undoLabel || L.undo) + '</span>' : ''));
        $t.show();
        if (undoFn) {
            $t.find('.kb-undo').on('click', function () { $t.hide(); undoFn(); });
        }
        if (toastTimer) { clearTimeout(toastTimer); }
        toastTimer = setTimeout(function () { $t.hide(); }, 6000);
    }

    /* ------------------------------------------------------- popover ---- */
    // Attached to <body> rather than to the card: a card sits inside two
    // scrolling boxes and is redrawn on every render, either of which would
    // cut the list off or take it away mid-click.
    var $pop = null;
    function closePop() {
        if ($pop) { $pop.remove(); $pop = null; }
        $(document).off('mousedown.kbpop keydown.kbpop');
    }
    function openPop($anchor, html, cls) {
        closePop();
        $pop = $('<div class="kb-pop"></div>').addClass(cls || '').html(html).appendTo(document.body);

        var rect = $anchor[0].getBoundingClientRect();
        var width = $pop.outerWidth();
        var height = $pop.outerHeight();
        var left = rect.left + window.pageXOffset;
        var right = window.pageXOffset + $(window).width() - width - 8;
        if (left > right) { left = Math.max(window.pageXOffset + 8, right); }
        // below the thing that opened it, unless there is no room down there
        var top = rect.bottom + window.pageYOffset + 6;
        if (rect.bottom + height + 12 > $(window).height()) {
            top = Math.max(window.pageYOffset + 4, rect.top + window.pageYOffset - height - 6);
        }
        $pop.css({ top: top + 'px', left: left + 'px' });

        // bound on the next tick: the click that opened it is still travelling
        window.setTimeout(function () {
            $(document).on('mousedown.kbpop', function (e) {
                if ($pop && !$pop[0].contains(e.target)) { closePop(); }
            });
            $(document).on('keydown.kbpop', function (e) {
                if (e.key === 'Escape' || e.keyCode === 27) { closePop(); }
            });
        }, 0);

        return $pop;
    }

    /* --------------------------------------------------- inline edit ----- */
    // Whether the card's own form keeps a column out of the reader's hands -
    // not offered, view only, read only, hidden or internal, or read by a calc
    // formula the board cannot recalculate. The server refuses such a write
    // anyway; asking first keeps a card from moving and springing back. One
    // answer for every card, or the card's own when the form can differ from
    // record to record.
    function isLocked(c, name) {
        if (!name) { return false; }
        if ((D.locked_columns || []).indexOf(name) >= 0) { return true; }
        return !!(c && c.locked && c.locked.indexOf(name) >= 0);
    }
    function canEditAssignee(c) {
        return !!(D.editable && D.assignee_column && D.inline.assignee) && !isLocked(c, D.assignee_column);
    }
    function canEditLimit(c) {
        return !!(D.editable && D.limit_column && D.inline.limit) && !isLocked(c, D.limit_column);
    }

    // A card is read back from the server after it has been edited. The chip,
    // the colour, the label strip and the text all come from there, and an
    // edit can also push the record out of the view's own filter - in which
    // case it comes back missing and the card goes.
    function refreshCards(ids) {
        if (!D.more_url) { reloadBoard(); return; }
        var wanted = $.map(ids, String);
        // read again because somebody wrote them - a workflow action, the
        // admin's own form window - so whatever was kept for them is old
        $.each(wanted, forgetFormAt);

        // The server answers for a hundred records at a time. Asking for more
        // would leave the ones it left out showing what they said before, with
        // nothing on the card to say so, so the whole board is read instead.
        if (wanted.length > 100) { reloadBoard(); return; }

        // Two reads for the same card can be in the air at once - a second
        // edit sent while the first read is still out - and they can come back
        // in either order. The older one was asked before the second write, so
        // letting it land would put the card back to the value it held before
        // that write, with nothing on screen to say the board is behind. Each
        // read claims the ids it asked for; an answer only speaks for the ids
        // still claimed by it.
        var gen = ++refreshGen;
        $.each(wanted, function (i, id) { refreshClaim[id] = gen; });
        function release() {
            $.each(wanted, function (i, id) {
                if (refreshClaim[id] === gen) { delete refreshClaim[id]; }
            });
        }

        $.getJSON(D.more_url, $.extend({ view: D.view_suuid, cards: wanted.join(',') }, EMB))
            .done(function (res) {
                var fresh = {};
                $.each((res && res.cards) || [], function (i, c) { fresh[String(c.id)] = c; });
                var kept = [];
                $.each(D.cards, function (i, c) {
                    var id = String(c.id);
                    if ($.inArray(id, wanted) < 0) { kept.push(c); return; }
                    // a newer read owns this card now, and it will redraw it
                    if (refreshClaim[id] !== gen) { kept.push(c); return; }
                    if (!fresh[id]) { recountCard(c, null); return; }
                    // its place in the column is the browser's own, and the
                    // server neither knows nor sends it
                    fresh[id].rank = c.rank;
                    recountCard(c, fresh[id]);
                    kept.push(fresh[id]);
                });
                release();
                D.cards = kept;
                render();
            })
            .fail(function () { release(); reloadBoard(); });
    }

    function saveInline(card, column, value, message) {
        closePop();
        // a board grouped by the very column being written moves the card, and
        // the per-column positions have to move with it
        var shifted = (typeof value === 'string' && (column === D.group_column || column === groupBy));
        var before = card.values[column];
        var beforeText = card.texts[column];
        var seqToken = null;
        if (shifted) {
            seqToken = shiftColSeq(before, value, card);
            // the counters have moved, so the card moves with them - the same
            // order bulkSave uses. recountCard() reads card.values to work out
            // which column a refreshed card is leaving, and a value left
            // behind here would have it counted out of the wrong one
            card.values[column] = value;
            card.texts[column] = labelOfValue(column, value);
        }
        var req = saveValues(card.id, buildValue(column, value));
        var stamp = req.writeStamp;
        req
            .done(function () {
                toast(message, 'fa-check-circle', 'success');
                refreshCards([card.id]);
            })
            .fail(function (xhr) {
                // the card never moved, so put the counters back the way
                // moveCard does - refreshCards() only redraws, it does not
                // rebuild them, and a stale counter skips a card on load more
                //
                // Only while this is still the last thing sent for the card.
                // A refusal the server took its time over can arrive after the
                // reader has written the card again, and `before` is older than
                // that write: putting it back would throw the newer value away
                // and replay a token the later write has already shifted past.
                if (shifted && writeCurrent(card.id, stamp)) {
                    card.values[column] = before;
                    card.texts[column] = beforeText;
                    replaySeq(seqToken, true);
                }
                toast(errorMessage(xhr), 'fa-exclamation-triangle', 'danger');
                refreshCards([card.id]);
            });
    }
    // an empty list has to be sent as an empty string: jQuery leaves an empty
    // array out of the request altogether, and the column would keep its value
    function buildValue(column, value) {
        var values = {};
        values[column] = ($.isArray(value) && !value.length) ? '' : value;
        return values;
    }

    function openAssignPop($anchor, card) {
        var meta = D.inline.assignee;
        var multiple = !!meta.multiple;
        var current = $.map(keysOf(card, D.assignee_column), String);

        var html = '<div class="kb-pop-head">' + esc(meta.label) + '</div>';
        html += '<div class="kb-pop-search"><input type="text" class="form-control input-sm kb-pop-q" placeholder="' +
            esc(L.keyword) + '"></div><div class="kb-pop-list">';
        if (!multiple) {
            html += '<a href="javascript:void(0);" class="kb-pop-item' + (current.length ? '' : ' on') +
                '" data-key=""><i class="fa fa-user-times"></i>&nbsp;' + esc(L.unassigned) + '</a>';
        }
        $.each(D.assignees, function (i, o) {
            var on = $.inArray(String(o.key), current) >= 0;
            if (multiple) {
                html += '<label class="kb-pop-item"><input type="checkbox" value="' + esc(o.key) + '"' +
                    (on ? ' checked' : '') + '>&nbsp;' + esc(o.label) + '</label>';
            } else {
                html += '<a href="javascript:void(0);" class="kb-pop-item' + (on ? ' on' : '') +
                    '" data-key="' + esc(o.key) + '">' + esc(o.label) + '</a>';
            }
        });
        html += '</div>';
        if (multiple) {
            html += '<div class="kb-pop-foot"><button type="button" class="btn btn-sm btn-primary kb-pop-ok">' +
                esc(L.save) + '</button></div>';
        }

        var $p = openPop($anchor, html, 'kb-pop-list-box');
        $p.on('input', '.kb-pop-q', function () {
            var q = $(this).val().toLowerCase();
            $p.find('.kb-pop-item').each(function () {
                $(this).toggle(!q || $(this).text().toLowerCase().indexOf(q) >= 0);
            });
        });
        if (multiple) {
            $p.on('click', '.kb-pop-ok', function () {
                var picked = [];
                $p.find('input[type=checkbox]:checked').each(function () { picked.push(this.value); });
                saveInline(card, D.assignee_column, picked, fmt(L.inline_saved, meta.label));
            });
        } else {
            $p.on('click', '.kb-pop-item', function () {
                saveInline(card, D.assignee_column, String($(this).data('key')), fmt(L.inline_saved, meta.label));
            });
        }
        $p.find('.kb-pop-q').focus();
    }

    function openDuePop($anchor, card) {
        var meta = D.inline.limit;
        var raw = String(card.values[D.limit_column] || '');
        var value = meta.time ? raw.replace(' ', 'T').substring(0, 16) : raw.substring(0, 10);

        var html = '<div class="kb-pop-head">' + esc(meta.label) + '</div>' +
            '<div class="kb-pop-body"><input type="' + (meta.time ? 'datetime-local' : 'date') +
            '" class="form-control input-sm kb-pop-date" value="' + esc(value) + '"></div>' +
            '<div class="kb-pop-foot"><button type="button" class="btn btn-sm btn-default kb-pop-clear">' +
            esc(L.inline_clear) + '</button><button type="button" class="btn btn-sm btn-primary kb-pop-ok">' +
            esc(L.save) + '</button></div>';

        var $p = openPop($anchor, html, 'kb-pop-date-box');
        $p.on('click', '.kb-pop-clear', function () {
            saveInline(card, D.limit_column, '', fmt(L.inline_saved, meta.label));
        });
        $p.on('click', '.kb-pop-ok', function () {
            var picked = String($p.find('.kb-pop-date').val() || '');
            // the browser writes a datetime without its seconds; the column
            // wants the whole stamp
            if (picked && meta.time) { picked = picked.replace('T', ' ') + (picked.length <= 16 ? ':00' : ''); }
            saveInline(card, D.limit_column, picked, fmt(L.inline_saved, meta.label));
        });
        $p.find('.kb-pop-date').focus();
    }

    /* --------------------------------------------------- save as view ---- */
    // The board narrows itself in the browser, so this writes no filter
    // conditions: it copies the view the board was drawn from and remembers
    // what is on screen as the state the new view opens with.
    function openSaveViewPop($anchor) {
        var html = '<div class="kb-pop-head">' + esc(L.save_view) + '</div>' +
            '<div class="kb-pop-body"><input type="text" maxlength="40" class="form-control input-sm kb-pop-name" placeholder="' +
            esc(L.save_view_name) + '"></div>' +
            '<div class="kb-pop-foot"><button type="button" class="btn btn-sm btn-primary kb-pop-ok">' +
            esc(L.save) + '</button></div>';

        var $p = openPop($anchor, html, 'kb-pop-name-box');
        function submit() {
            var name = $.trim(String($p.find('.kb-pop-name').val() || ''));
            if (!name) { $p.find('.kb-pop-name').focus(); return; }
            var $ok = $p.find('.kb-pop-ok').prop('disabled', true);
            $.ajax({
                url: D.save_view_url,
                type: 'POST',
                // The view to copy is the one this board was drawn from. Left
                // out, the server would take whichever view this user opened
                // last - in another tab, it may be a different board, or not a
                // board at all.
                data: { view: D.view_suuid, name: name, state: currentState() },
                headers: { 'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content') }
            }).done(function (res) {
                closePop();
                // the server says what it made: a user view or a system view (#2151)
                toast(res.message || fmt(L.view_saved, name), 'fa-bookmark', 'success', function () {
                    location.href = res.url;
                }, L.view_open);
            }).fail(function (xhr) {
                $ok.prop('disabled', false);
                toast(errorMessage(xhr), 'fa-exclamation-triangle', 'danger');
            });
        }
        $p.on('click', '.kb-pop-ok', submit);
        $p.on('keydown', '.kb-pop-name', function (e) {
            if (e.key === 'Enter' || e.keyCode === 13) { e.preventDefault(); submit(); }
        });
        $p.find('.kb-pop-name').focus();
    }

    /* ----------------------------------------------------------- move ---- */
    function reorderInColumn(card, colKey, index) {
        var keys = {};
        $.each(boardColumns(), function (i, col) { if (col.key !== EMPTY) { keys[col.key] = true; } });
        var items = $.grep(D.cards, function (c) { return c !== card && colKeyOf(c, keys) === colKey; })
            .sort(function (a, b) { return (a.rank || 0) - (b.rank || 0); });

        // On a split board the drop reads a position out of the cards it can
        // see, which is one lane's worth, while rank orders the whole column.
        // Turning that lane-local position into a column-wide one is what puts
        // the card where it was dropped instead of somewhere inside another
        // lane. Every caller has already written the destination lane onto the
        // card, so laneKeyOf() answers for the lane it is landing in.
        if (swimBy) {
            var lane = laneKeyOf(card);
            var laneItems = $.grep(items, function (c) { return laneKeyOf(c) === lane; });
            if (index < 0) { index = 0; }
            if (index >= laneItems.length) {
                // past the last card of the lane, or a lane that has none yet:
                // straight after that lane's last card, else at the very end
                index = laneItems.length
                    ? ($.inArray(laneItems[laneItems.length - 1], items) + 1)
                    : items.length;
            } else {
                index = $.inArray(laneItems[index], items);
            }
        }

        if (index < 0 || index > items.length) { index = items.length; }
        items.splice(index, 0, card);
        $.each(items, function (i, c) { c.rank = i; });
    }

    // "load more" asks for what the server has not handed over yet, counted
    // per board column. A card that leaves one column for another is one fewer
    // read out of the first and one more out of the second.
    //
    // Returns a record of the counters it actually moved, or null when it
    // counted nothing. Hand that record to replaySeq() to put them back: the
    // reverse must not be worked out a second time from the controls, because
    // the reader may have regrouped the board in between, and this function
    // would then decline to touch counters it had already moved.
    function shiftColSeq(fromValue, toValue, card) {
        if (groupBy !== D.group_column) { return null; }
        var keys = {};
        $.each(boardColumns(), function (i, col) { if (col.key !== EMPTY) { keys[col.key] = true; } });
        function keyOf(v) { return (v != null && v !== '' && keys[v]) ? v : EMPTY; }
        var from = keyOf(fromValue), to = keyOf(toValue);
        if (from === to) { return null; }
        // Only a card the pager actually handed over is counted. A zero source
        // means it arrived some other way - server search appends cards without
        // touching the cursors - and counting it into the destination would
        // push that column's next page past a record, which is then never
        // drawn at all. Leaving both alone risks re-reading a card that is
        // already on screen, and cards are keyed by id, so that costs nothing.
        var steps = [];
        var colStep = seqStep(colSeq, from, to);
        if (colStep) { steps.push(colStep); }
        var cellStep = shiftCardCellSeq(card, from, to);
        if (cellStep) { steps.push(cellStep); }
        return steps.length ? steps : null;
    }

    // One counter moving one step, and the note that says it happened. The
    // "never read from" rule lives here so every pager shares it.
    function seqStep(map, from, to) {
        if (!map[from]) { return null; }
        map[from]--;
        map[to] = (map[to] || 0) + 1;
        return { map: map, from: from, to: to };
    }

    // Walks a record from shiftColSeq()/shiftCellSeq() forwards again, or
    // backwards with `back`. It asks nothing of the board's current state:
    // the counters were moved when the board was grouped its own way, so they
    // have to come back even if the reader has regrouped since. Floored at
    // zero because a page read in the meantime can have lowered them.
    function replaySeq(steps, back) {
        if (!steps) { return; }
        $.each(steps, function (i, s) {
            if (!s) { return; }
            var from = back ? s.to : s.from;
            var to = back ? s.from : s.to;
            s.map[from] = Math.max(0, (s.map[from] || 0) - 1);
            s.map[to] = (s.map[to] || 0) + 1;
        });
    }

    // The cell half of shiftColSeq, counted on its own: a card can be handed
    // over by the cell pager without the column pager having seen it.
    function shiftCardCellSeq(card, from, to) {
        if (!D.swimlane_column || !card) { return null; }
        var lane = card.values[D.swimlane_column] || EMPTY;
        return seqStep(cellSeq, cellKey(lane, from), cellKey(lane, to));
    }

    // The lane half of the same bookkeeping. colSeq counts a board column
    // across every lane and does not move when a card only changes row, but
    // cellSeq counts one lane's share of that column, and that does.
    function shiftCellSeq(fromLane, toLane, colValue) {
        // the counts belong to the board the server handed over; once the user
        // regroups the rows by another column they describe something else
        // entirely and must be left alone
        if (groupBy !== D.group_column || swimBy !== D.swimlane_column) { return null; }
        if (!D.swimlane_column || fromLane === toLane) { return null; }
        var keys = {};
        $.each(boardColumns(), function (i, col) { if (col.key !== EMPTY) { keys[col.key] = true; } });
        var key = (colValue != null && colValue !== '' && keys[colValue]) ? colValue : EMPTY;
        // see shiftColSeq(): a cell the pager never read from is not counted
        var step = seqStep(cellSeq, cellKey(fromLane, key), cellKey(toLane, key));
        return step ? [step] : null;
    }

    // A card read back from the server can come back in a different column or
    // lane than it left in - somebody else moved it while it sat on screen -
    // or not come back at all, because the edit pushed it out of the view's
    // filter. "Load more" asks for what has already been handed over, counted
    // per column and per cell, so those counts have to follow it either way:
    // one left too high makes the next page start past a record, and that
    // record is then never drawn at all.
    //
    // `after` is null when the card is gone.
    function recountCard(before, after) {
        if (groupBy !== D.group_column) { return; }
        var keys = {};
        $.each(boardColumns(), function (i, col) { if (col.key !== EMPTY) { keys[col.key] = true; } });
        function keyOf(c) {
            var v = c.values[D.group_column] || '';
            return (v !== '' && keys[v]) ? v : EMPTY;
        }
        function laneOf(c) { return c.values[D.swimlane_column] || EMPTY; }

        var from = keyOf(before);
        var to = after ? keyOf(after) : null;
        if (to !== null && from === to &&
            (!D.swimlane_column || laneOf(before) === laneOf(after))) { return; }

        if (colSeq[from]) {
            colSeq[from]--;
            if (to !== null) { colSeq[to] = (colSeq[to] || 0) + 1; }
        }
        if (!D.swimlane_column) { return; }

        var a = cellKey(laneOf(before), from);
        if (cellSeq[a]) {
            cellSeq[a]--;
            if (to !== null) {
                var b = cellKey(laneOf(after), to);
                cellSeq[b] = (cellSeq[b] || 0) + 1;
            }
        }
    }

    /* -------------------------------------------------------- workflow --- */
    // A workflow board never writes a column. It runs the workflow action that
    // leads to the target status, through the same modal the record screen uses,
    // so authority, conditions, comment, next assignee and notify all behave the
    // same. A status with no action from here is simply not a valid drop.
    // Which action would carry this card to that column, if any. Asked on its
    // own because a drop can mean two edits at once - the status and the row -
    // and the row must not be written for a drop the flow is going to refuse.
    function wfActionFor(card, toKey) {
        if (!card || !card.wf) { return null; }
        if (toKey === card.wf.status || toKey === EMPTY) { return null; }
        return card.wf.moves[toKey] || null;
    }

    function moveCardWorkflow(id, toKey) {
        var card = cardById(id);
        if (!card || !card.wf) { return; }
        if (toKey === card.wf.status || toKey === EMPTY) { return; }

        var actionId = wfActionFor(card, toKey);
        if (!actionId) {
            toast(fmt(L.wf_no_action, card.label, labelOfValue(D.group_column, toKey)), 'fa-ban', 'danger');
            return;
        }
        openWfModal(card, actionId);
    }

    function openWfModal(card, actionId) {
        var url = D.data_url + '/' + card.id + '/actionModal';
        if (window.Exment && Exment.ModalEvent && Exment.ModalEvent.ShowModal) {
            destroyDrawer();
            Exment.ModalEvent.ShowModal($('<a></a>'), url, { action_id: actionId });
            return;
        }
        // no Exment js on the page: fall back to the record screen
        location.href = card.url;
    }

    /* ------------------------------------------------ edit in a window --- */
    // What "open this card" means is not the board's to decide - the screen
    // that drew it says so. A screen with an editor of its own names a
    // function and keeps the reader inside itself; everywhere else it is the
    // admin's own edit form, shown in a frame over the board, so the board is
    // still there behind it and the card can be redrawn the moment it saves.
    function canOpenEditor() {
        return !!(D.features.editform && D.editor && (D.editor.hook || D.editor.url));
    }

    function openEditor(id) {
        var card = cardById(id);
        if (!card) { return; }

        var hook = (D.editor && D.editor.hook) ? window[D.editor.hook] : null;
        if (typeof hook === 'function') {
            destroyDrawer();
            hook(D.table, card.id, card);
            return;
        }
        openEditForm(card);
    }

    // The form is the admin's own, fetched on its own: no header, no menu,
    // no second copy of the hundred and forty stylesheets and scripts this
    // page is already holding. Drawing it in a frame meant building all of
    // them again, which was the greater part of the two seconds a card took
    // to open.
    //
    // id of the record whose form is in the window, while it is there
    var formOpen = null;
    // Forms already fetched. Opening a card, closing it and opening it again
    // is the ordinary way a board is read, and the second open is then a
    // paint rather than a wait. Dropped as soon as the record is written.
    var formCache = {};
    var formPending = {};
    // records the server would not hand over - locked by a workflow, not this
    // reader's to edit. Asked for again on a click, never again on a hover.
    var formDenied = {};
    // records the server said this reader may not edit (a "noedit" answer or a
    // 403): a click opens the drawer at once, with no window that flashes and
    // closes (#2187). The cards the board knows of carry card.noedit already.
    var formNoEdit = {};
    // how many times each record has been written since the page was opened,
    // so an answer can be matched against the state it was asked for
    var formEpoch = {};

    // Every way the board writes a record ends here. Kept as one call rather
    // than a delete at each write, so a path added later cannot forget.
    function forgetForm(id) {
        var k = String(id);
        delete formCache[k];
        // A fetch already in the air was asked for the record as it stood
        // before this write. It cannot be called back, and it answers into
        // this same cache, so its answer has to be recognisable as old when
        // it arrives. Dropping it from the pending list as well means the
        // next reader to ask gets a fresh request rather than being handed
        // the one that is already out of date.
        delete formPending[k];
        delete formNoEdit[k];
        formEpoch[k] = (formEpoch[k] || 0) + 1;
    }
    // $.each hands over (index, value); named so the argument order is plain
    function forgetFormAt(i, id) { forgetForm(id); }

    function editUrl(id) {
        return D.editor.url.replace('{id}', encodeURIComponent(id));
    }

    function fetchForm(id) {
        if (formCache[id]) {
            return $.Deferred().resolve(formCache[id]).promise();
        }
        if (formPending[id]) { return formPending[id]; }

        var era = formEpoch[String(id)] || 0;
        var req = $.ajax({ url: editUrl(id), dataType: 'json' })
            .done(function (res) {
                if (res && res.noedit) { formNoEdit[id] = true; return; }
                if (!res || !res.body) { return; }
                // written while this was out: what came back shows the record
                // as it was before that write, and keeping it would undo the
                // forgetting the write asked for
                if ((formEpoch[String(id)] || 0) !== era) { return; }
                // each of these is the better part of fifty kilobytes
                var kept = Object.keys(formCache);
                while (kept.length >= 8) { delete formCache[kept.shift()]; }
                formCache[id] = res;
            })
            .fail(function (xhr) {
                // not this reader's to edit; anything else is asked again on a click
                if (xhr && xhr.status === 403) { formNoEdit[id] = true; } else { formDenied[id] = true; }
            })
            .always(function () {
                // a newer request owns the slot now - see forgetForm
                if ((formEpoch[String(id)] || 0) !== era) { return; }
                delete formPending[id];
            });
        formPending[id] = req;

        return req;
    }

    // Reading a card and reaching for it takes about as long as the form
    // takes to come back. Started when the pointer arrives, it is usually
    // here by the time the click is.
    var warmTimer = null;
    function warmForm(id) {
        if (!canOpenEditor() || D.editor.hook) { return; }
        if (formCache[id] || formPending[id] || formDenied[id] || formNoEdit[id]) { return; }
        var warmCard = cardById(id);
        if (warmCard && warmCard.noedit) { return; }
        if (warmTimer) { window.clearTimeout(warmTimer); }
        // a pointer crossing the column on its way somewhere else is not a
        // reader, and should not cost a request per card it passed over
        warmTimer = window.setTimeout(function () { fetchForm(id); }, 150);
    }
    function stopWarming() {
        if (warmTimer) { window.clearTimeout(warmTimer); warmTimer = null; }
    }

    // A field may want a script or a stylesheet this page has not got - a
    // rich text box, a colour picker. Everything else it needs is already
    // here, so only what is missing is fetched.
    function assetKey(url) { return String(url).split('?')[0]; }
    function loadAssets(assets) {
        if (!assets) { return; }
        var haveJs = {};
        $('script[src]').each(function () { haveJs[assetKey(this.src)] = true; });
        $.each(assets.js || [], function (i, src) {
            if (haveJs[assetKey(src)]) { return; }
            // before the form's own script runs, so it finds what it calls
            $.ajax({ url: src, dataType: 'script', cache: true, async: false });
        });
        var haveCss = {};
        $('link[rel="stylesheet"]').each(function () { haveCss[assetKey(this.href)] = true; });
        $.each(assets.css || [], function (i, href) {
            if (haveCss[assetKey(href)]) { return; }
            $('<link rel="stylesheet">').attr('href', href).appendTo('head');
        });
    }

    // A window of the board's own, and not the admin's shared one. The form
    // has buttons that open that shared window themselves - every "search"
    // beside a related record - and they fill it by replacing what is in it,
    // which was this very form, with everything typed into it.
    var $ovl = null;
    function formOverlay() {
        if ($ovl) { return $ovl; }
        $ovl = $('<div class="kb-form-ovl" id="' + root.id + '-form" style="display:none">' +
            '<div class="kb-form-box" role="dialog" aria-modal="true">' +
            '<div class="kb-form-head"><span class="kb-form-title"></span>' +
            '<button type="button" class="kb-form-close" aria-label="' + esc(L.close) + '"' +
            ' title="' + esc(L.close) + '">&times;</button></div>' +
            '<div class="kb-form-body"></div></div></div>').appendTo(document.body);

        $ovl.on('click', '.kb-form-close', closeForm);
        // The form is on this page now, so its own submit would take the
        // whole board with it. Sent from here instead, and the answer is one
        // of two things: the record went in, or it did not and here is why.
        $ovl.on('submit', 'form', function (e) {
            if (!formOpen) { return; }
            e.preventDefault();
            saveForm(this, formOpen);
        });

        return $ovl;
    }

    function closeForm() {
        formOpen = null;
        if ($ovl) { $ovl.hide().find('.kb-form-body').empty(); }
        $('body').removeClass('kb-form-open');
    }

    function windowShell(title, body, spinning) {
        var $o = formOverlay();
        $o.find('.kb-form-title').text(title || '');
        // jQuery runs the scripts that come with it, which is what starts the
        // select boxes, the date pickers and the uploads
        $o.find('.kb-form-body').html(body);
        // and this is the step the admin takes after filling its own window:
        // the filters between one field and another, number formats, the
        // buttons that open a window of their own
        if (!spinning && window.Exment && Exment.CommonEvent && Exment.CommonEvent.AddEvent) {
            try { Exment.CommonEvent.AddEvent(); } catch (err) { /* none of it is fatal */ }
        }
        $o.toggleClass('kb-form-waiting', !!spinning);
        $o.show();
        $('body').addClass('kb-form-open');
    }

    // Escape closes the form - unless the admin's own window is open over it,
    // which is then the one being closed. With no form open it takes down the
    // card drawer, the same as its × and the backdrop.
    $(document).off('keydown' + NS).on('keydown' + NS, function (e) {
        if (e.key !== 'Escape' && e.keyCode !== 27) { return; }
        if (formOpen) {
            if ($('#modal-showmodal').hasClass('show')) { return; }
            closeForm();
            return;
        }
        if ($('#kb-drawer').hasClass('show')) { closeDrawer(); }
    });

    function openEditForm(card) {
        // nowhere to put a form: the record screen is the same form, whole
        if (!D.editor || !D.editor.url || !window.Exment || !Exment.ModalEvent) {
            location.href = card.url;
            return;
        }
        stopWarming();
        var id = String(card.id);
        // a card the reader may not edit: the drawer, without a window first (#2187)
        if (card.noedit || formNoEdit[id]) { noEditFallback(card); return; }
        destroyDrawer();

        formOpen = id;
        // cached, and this paints before the browser has drawn anything else
        if (!formCache[id]) {
            windowShell(card.title || card.label,
                '<div class="kb-form-wait"><i class="fa fa-spinner fa-spin"></i></div>', true);
        }

        fetchForm(id)
            .done(function (res) {
                // closed again while it was on its way, or another card opened
                if (formOpen !== id) { return; }
                // read it, yes; write it, no. Not a form this reader gets.
                if (res && res.noedit) { noEditFallback(card); return; }
                loadAssets(res.assets);
                windowShell(res.title || card.title || card.label, res.body, false);
            })
            .fail(function (xhr) {
                if (formOpen !== id) { return; }
                // not this reader's to edit: as a "noedit" answer, no error
                if (xhr && xhr.status === 403) { noEditFallback(card); return; }
                // locked by a workflow, deleted by somebody else. Said where
                // the reader is, rather than by taking them off the board and
                // onto a screen saying it.
                closeForm();
                toast(errorMessage(xhr), 'fa-exclamation-triangle', 'danger');
                if (D.features.drawer) { openDrawer(card.id); }
            });
    }

    function noEditFallback(card) {
        closeForm();
        if (D.features.drawer) { openDrawer(card.id); return; }
        location.href = card.url;
    }

    /* ------------------------------------------------------ saving it --- */
    function fieldOf($form, key) {
        var parts = String(key).split('.');
        var name = parts.shift();
        $.each(parts, function (i, part) { name += '[' + part + ']'; });
        var $el = $();
        try {
            $el = $form.find('[name="' + name + '"], [name="' + name + '[]"]');
            if (!$el.length) { $el = $form.find('.' + String(key).replace(/\./g, '_')); }
        } catch (err) { /* a name that is not a selector: say it on the form */ }

        return $el;
    }

    function clearFormErrors($form) {
        $form.find('.has-error').removeClass('has-error');
        $form.find('.kb-form-err').remove();
    }

    function showFormErrors($form, errors) {
        clearFormErrors($form);
        var $first = null;
        $.each(errors, function (key, text) {
            var $group = fieldOf($form, key).closest('.form-group');
            if (!$group.length) { $group = $form.find('.box-body').first(); }
            if (!$group.length) { $group = $form; }
            $group.addClass('has-error');
            var $where = $group.children('div').first();
            $('<label class="control-label kb-form-err"></label>')
                .append('<i class="fa fa-times-circle-o"></i> ')
                .append(document.createTextNode(text))
                .prependTo($where.length ? $where : $group);
            if (!$first) { $first = $group; }
        });
        if ($first && $first[0].scrollIntoView) {
            $first[0].scrollIntoView({ block: 'center' });
        }
    }

    // The admin's own reader, which writes the rich text boxes back into
    // the form before reading it. Falls back to a plain read of the form:
    // a page with no editor on it has nothing to write back.
    function formPayload(form) {
        try {
            if (window.getFormData) { return getFormData(form); }
        } catch (err) { /* no tinymce on this page */ }

        return new FormData(form);
    }

    function saveForm(form, id) {
        var $form = $(form);
        var $btn = $form.find('#admin-submit');
        if ($btn.prop('disabled')) { return; }
        $btn.prop('disabled', true).addClass('disabled');
        clearFormErrors($form);

        $.ajax({
            url: form.action,
            type: 'POST',
            data: formPayload(form),
            processData: false,
            contentType: false
        }).done(function (res) {
            // what it says now is not what it said when it was fetched
            delete formCache[id];
            if (!res || !res.saved) {
                location.href = D.data_url + '/' + id;
                return;
            }
            // Said out loud rather than done here: a board is not always the
            // only thing on the page, and this is the same word the admin's
            // own form window sends when it saves from a frame.
            window.postMessage({
                exmentFormFrame: 'saved',
                id: String(res.id),
                table: String(res.table)
            }, window.location.origin);
        }).fail(function (xhr, textStatus) {
            $btn.prop('disabled', false).removeClass('disabled');
            if (window.exmentTellNoAnswer && window.exmentTellNoAnswer(xhr, textStatus, form)) { return; }
            var errors = xhr.responseJSON && xhr.responseJSON.errors;
            // none of a field: the whole form was refused (too large ...), and the message says why
            if (errors && Object.keys(errors).length > 0) {
                showFormErrors($form, errors);
                return;
            }
            toast(errorMessage(xhr), 'fa-exclamation-triangle', 'danger');
        });
    }

    // The form in the frame is a page of this same site, so it says when it
    // has saved rather than leaving the board to guess by watching the url.
    $(window).off('message' + NS).on('message' + NS, function (e) {
        var ev = e.originalEvent || e;
        if (!ev || ev.origin !== window.location.origin) { return; }
        var msg = ev.data;
        if (!msg || !msg.exmentFormFrame) { return; }
        // another board of another table may be listening on the same page
        if (String(msg.table) !== String(D.table)) { return; }

        // This reader may read that record but not write it. The window came
        // back empty rather than with a whole record screen squeezed into it,
        // so the board shows what a reader without edit rights gets anyway.
        if (msg.exmentFormFrame === 'noedit') {
            if (!formOpen) { return; }
            closeForm();
            if (D.features.drawer) { openDrawer(msg.id); return; }
            var readonly = cardById(msg.id);
            if (readonly) { location.href = readonly.url; }
            return;
        }
        if (msg.exmentFormFrame !== 'saved') { return; }

        // the window belongs to the board that opened it, and only that
        // board closes it; the record, though, may be drawn on more than one
        if (formOpen) { closeForm(); }
        // An editor of the screen's own - the project portal - answers with
        // this too, and then the toast is the only word the reader gets that
        // the save went through.
        var saved = cardById(msg.id);
        if (saved) {
            toast(fmt(L.inline_saved, saved.title || saved.label));
            refreshCards([msg.id]);
        }
    });

    // grey out the statuses this card may not reach, while it is being dragged
    // Would putting this card in that column break its WIP limit? Returns the
    // column label and limit when it would, null when it would not.
    //
    // A limit nobody has to obey is decoration: the board coloured the head red
    // and took the card anyway, which is how a "limit" ends up meaning nothing.
    function wipStop(card, toKey) { return wipStopMany(card ? [card] : [], toKey); }

    function wipStopMany(cards, toKey) {
        if (D.wip_enforce === 'off' || !cards.length || !toKey || toKey === EMPTY) { return null; }

        var cols = boardColumns();
        var keys = {}, target = null;
        $.each(cols, function (i, col) {
            if (col.key !== EMPTY) { keys[col.key] = true; }
            if (col.key === toKey) { target = col; }
        });
        if (!target || target.wip <= 0) { return null; }

        // How much is actually arriving. An interruption is allowed past the
        // limit - that is the whole point of marking one, and it is still
        // counted, so the column stays visibly over. A card already sitting in
        // that column is not an arrival at all.
        var adding = 0;
        $.each(cards, function (i, c) {
            if (isExpedite(c) || colKeyOf(c, keys) === toKey) { return; }
            adding += amountOf(c);
        });
        if (adding <= 0) { return null; }

        // How full the column really is - the same source the badge on its
        // head reads, and read the same way: by the board columns of the
        // configured grouping rather than through colModeNow(), because a
        // swimlane cuts the same records a different way and changes nothing
        // about how full a column is.
        //
        // The one thing the badge steps aside for, a filter, is deliberately
        // ignored here: a limit that a word typed in the search box could talk
        // its way past would not be a limit.
        var st = (D.col_count > 0 && groupBy === D.group_column) ? (D.col_stats || {})[toKey] : null;
        var load = 0;
        if (st) {
            load = st.load;
        } else {
            $.each(D.cards, function (i, c) {
                if (colKeyOf(c, keys) === toKey) { load += amountOf(c); }
            });
        }
        if (load + adding <= target.wip) { return null; }

        return { label: target.label, limit: fmtNum(target.wip, D.wip_column ? D.wip_format : GROUPED) };
    }

    function markDropTargets(id) {
        var card = cardById(id);
        var wfMode = onWorkflow();
        var wipMode = D.wip_enforce === 'block';
        // a card whose form keeps the board column out of reach stays in the
        // column it is in, see lockedMove()
        var colLocked = !!card && !wfMode && isLocked(card, groupBy);
        if (!wfMode && !wipMode && !colLocked) { return; }
        $(root).find('.kb-col').each(function () {
            var key = this.dataset.col;
            var ok = true;
            if (wfMode) {
                ok = !card || !card.wf || key === card.wf.status || !!card.wf.moves[key];
            }
            if (ok && colLocked && key !== cardColKey(card)) { ok = false; }
            if (ok && wipMode && card && wipStop(card, key)) { ok = false; }
            $(this).toggleClass('kb-nodrop', !ok);
        });
    }
    function clearDropTargets() { $(root).find('.kb-col').removeClass('kb-nodrop'); }

    // The column a move would write that the card's own form keeps out of
    // reach, or '' when the move may go ahead. A move writes the board column,
    // and a drop into another lane the lane column as well; a workflow status
    // is never written by a move, only by an action, so a lane of workflow
    // statuses is never left by a drop.
    function lockedMove(card, toKey, toLane) {
        if (!onWorkflow() && cardColKey(card) !== toKey && isLocked(card, groupBy)) { return groupBy; }
        if (swimBy && toLane && String(toLane) !== laneKeyOf(card) &&
            (swimBy === D.workflow_key || isLocked(card, swimBy))) { return swimBy; }
        return '';
    }

    function moveCard(id, toKey, index, toLane) {
        var card = cardById(id);
        if (!card) { return; }

        // Refused before the WIP question below: asking whether to overfill a
        // column the card cannot be moved into at all would be asking for
        // nothing. The server refuses the same write; saying so here keeps
        // the card from moving and springing back.
        var locked = lockedMove(card, toKey, toLane);
        if (locked === D.workflow_key) {
            toast(fmt(L.wf_no_action, card.label, laneLabelOf(String(toLane))), 'fa-ban', 'danger');
            render();
            return;
        }
        if (locked) {
            toast(fmt(L.column_locked, labelOfColumn(locked)), 'fa-lock', 'danger');
            render();
            return;
        }

        // The drop is the last moment a WIP limit can still mean anything, and
        // it has to mean the same on both kinds of board - so this sits above
        // the workflow branch rather than inside the column path. Checked here
        // rather than only while dragging, because this is also the call a
        // keyboard or a touch gesture would make.
        var full = wipStop(card, toKey);
        if (full) {
            if (D.wip_enforce === 'block') {
                toast(fmt(L.wip_blocked, full.label, full.limit), 'fa-ban', 'danger');
                render();
                return;
            }
            if (!window.confirm(fmt(L.wip_full, full.label, full.limit))) {
                render();
                return;
            }
        }

        // A split board puts a list in every cell and lights up whichever one
        // the pointer is over, so a drop can mean "change lane" every bit as
        // much as "change column". The lane is an ordinary column of the
        // record, so it is written the same way. Without this the card springs
        // back to the row it was dragged out of and nothing is saved, after a
        // gesture the board itself invited.
        //
        // An empty data-lane is the unsplit board, not a lane: there is no
        // lane to move to, so the drop is about the column alone.
        var laneNow = swimBy ? laneKeyOf(card) : '';
        // Held from here on. Which column groups the board and which one
        // splits it are both the reader's to change, and they can change
        // while this move's own callbacks are still to come. Everything
        // below has to go on meaning the columns the card was dragged
        // across, not whichever pair is selected when the callback runs.
        var laneName = swimBy;
        var laneTo = (swimBy && toLane) ? String(toLane) : laneNow;
        var laneMoved = !!swimBy && laneTo !== laneNow;
        var laneNext = (laneTo === EMPTY) ? '' : laneTo;
        var laneBack = (laneNow === EMPTY) ? '' : laneNow;
        var laneBackText = card.texts[swimBy];

        if (onWorkflow()) {
            // the column is a workflow status and only an action may write it,
            // but the lane is still just a column and moves on its own
            //
            // Two things let the row be written. Either the flow has an
            // action that carries the card to the column it was dropped in -
            // without that, a drop the flow is about to refuse in a toast
            // would still change the row, which is the board contradicting
            // itself over a single gesture. Or the card was dropped in the
            // column it was already in, where there is no status to change
            // and moveCardWorkflow() returns without a word: there the row is
            // the whole of what was asked for, and leaving it unwritten makes
            // a gesture the board itself invited do nothing at all.
            var sameCol = (cardColKey(card) === toKey);
            var laneMove = null;
            if (laneMoved && D.editable && (sameCol || wfActionFor(card, toKey))) {
                laneMove = moveCardLane(card, laneNow, laneTo);
                // where in the lane it was let go of. A status change draws
                // its own position from the reading that follows it.
                reorderInColumn(card, toKey, index);
            }
            // Only when the status is really changing: a drop inside the same
            // column opens no window, so there would be nothing to wait for
            // and the handler would be left armed for the next dialog the
            // reader happened to close.
            if (!sameCol) { revertLaneIfCancelled(laneMove); }
            moveCardWorkflow(id, toKey);
            render();
            return;
        }

        var prev = card.values[groupBy] || '';
        var colName = groupBy;
        var next = (toKey === EMPTY) ? '' : toKey;
        // Asked in board keys, not in stored values: a record whose value is
        // not one of the current options is drawn in the unset column, and
        // dragging it around inside that column must stay a reorder. Comparing
        // prev to next would call it a move and write the value away.
        var colMoved = (cardColKey(card) !== toKey);
        if (!colMoved && !laneMoved) {
            reorderInColumn(card, toKey, index);
            render();
            return;
        }
        if (!D.editable) { render(); return; }
        if (!colMoved) {
            moveCardLane(card, laneNow, laneTo);
            reorderInColumn(card, toKey, index);
            render();
            return;
        }

        // move first so the board feels instant, roll back if the save fails
        card.values[groupBy] = next;
        card.texts[groupBy] = labelOfValue(groupBy, next);
        var colToken = shiftColSeq(prev, next, card);
        var laneToken = null;
        if (laneMoved) {
            // after shiftColSeq, which reads the lane off the card to work out
            // which cell the card is leaving - so it has to run while the card
            // still says the old one
            laneToken = shiftCellSeq(laneNow, laneTo, next);
            card.values[swimBy] = laneNext;
            card.texts[swimBy] = labelOfValue(swimBy, laneNext);
        }
        reorderInColumn(card, toKey, index);
        render();

        // Has this card been written again since? The undo link lives for as
        // long as the toast does, and a failed save answers whenever the
        // server gets round to it - long enough for the reader to drag the
        // same card somewhere else first. Both paths below write `prev` back,
        // which would throw that later write away and leave the board
        // disagreeing with the record. So neither runs unless this move is
        // still the last thing to have been sent for this card. Standing down
        // is also right for the counters: the later move already shifted them
        // on from `next`, so the board's arithmetic matches the record
        // without a reverse shift here.
        //
        // Asked of the write stamp rather than of the card's current value,
        // because a card moved away and straight back again reads as though
        // it had never left.
        var stamp = 0;
        function movedOn() {
            return !writeCurrent(id, stamp);
        }

        function undoMove() {
            if (laneMoved) {
                replaySeq(laneToken, true);
                card.values[laneName] = laneBack;
                card.texts[laneName] = laneBackText;
            }
            card.values[colName] = prev;
            card.texts[colName] = labelOfValue(colName, prev);
            replaySeq(colToken, true);
            render();
        }

        function redoMove() {
            card.values[colName] = next;
            card.texts[colName] = labelOfValue(colName, next);
            replaySeq(colToken, false);
            if (laneMoved) {
                replaySeq(laneToken, false);
                card.values[laneName] = laneNext;
                card.texts[laneName] = labelOfValue(laneName, laneNext);
            }
            render();
        }

        var values = {};
        values[colName] = next;
        if (laneMoved) { values[laneName] = laneNext; }
        var req = saveValues(id, values);
        stamp = req.writeStamp;
        req.done(function () {
            toast(fmt(L.moved, card.label, labelOfValue(colName, next) || D.empty_label), 'fa-arrow-circle-right', '', function () {
                if (movedOn()) { return; }
                var back = {};
                back[colName] = prev;
                if (laneMoved) { back[laneName] = laneBack; }
                undoMove();
                // Same rule as the move itself: this take-back is now the last
                // write sent for the card, and only stays that way until the
                // reader touches it again. If it does not, a refusal here must
                // not redo a move the newer write has already moved on from.
                var backReq = saveValues(id, back);
                var backStamp = backReq.writeStamp;
                backReq.fail(function (xhr) {
                    if (writeCurrent(id, backStamp)) { redoMove(); }
                    toast(errorMessage(xhr), 'fa-exclamation-triangle', 'danger');
                });
            });
        }).fail(function (xhr) {
            if (!movedOn()) { undoMove(); }
            toast(errorMessage(xhr), 'fa-exclamation-triangle', 'danger');
        });
    }

    // A drop that changed only the row. Same shape as a column move with one
    // value instead of the other, and no undo offer: a lane is a property of
    // the record, not a step in a flow, so the toast would be noise.
    function moveCardLane(card, fromLane, toLane) {
        if (!swimBy || fromLane === toLane) { return null; }
        // see the note in moveCard: the reader can change which column splits
        // the board while this request is still out
        var laneName = swimBy;
        var colValue = card.values[groupBy] || '';
        var before = card.values[laneName];
        var beforeText = card.texts[laneName];
        var next = (toLane === EMPTY) ? '' : toLane;

        var laneToken = shiftCellSeq(fromLane, toLane, colValue);
        card.values[laneName] = next;
        card.texts[laneName] = labelOfValue(laneName, next);

        var values = {};
        values[laneName] = next;
        var req = saveValues(card.id, values);
        var stamp = req.writeStamp;

        // Put the card back in the row it came from, in the model and on the
        // board. Left alone when the record has been written again since this
        // move was sent: that later write is the newer word, and restoring
        // `before` over it would leave the board showing a row the record no
        // longer holds.
        //
        // Once only. Two callers can reach it for the same move - the refusal
        // of the lane write, and the reader closing the action window - and
        // the write stamp cannot tell them apart, because neither of them
        // writes anything. A second pass would replay the same token again and
        // leave both cell counters off by one, which skips a card on load more.
        var restored = false;
        function restore() {
            if (restored || !writeCurrent(card.id, stamp)) { return false; }
            restored = true;
            replaySeq(laneToken, true);
            card.values[laneName] = before;
            card.texts[laneName] = beforeText;
            render();
            return true;
        }

        req.fail(function (xhr) {
            restore();
            toast(errorMessage(xhr), 'fa-exclamation-triangle', 'danger');
        });

        // Taking back a move the server did accept, so the row has to be
        // written as well as redrawn. One shot: the caller arms it on a
        // dialog that can only be answered once, and a second pass would
        // write the old row back over whatever came after it.
        var reverted = false;
        function revert() {
            if (reverted) { return; }
            reverted = true;
            if (!restore()) { return; }
            var back = {};
            back[laneName] = before;
            saveValues(card.id, back);
        }

        return { revert: revert };
    }

    // A drop that changes the status as well as the row ends at the action
    // window, and the reader can still close it without acting. The row is
    // written by then, so the gesture would have half happened: the card back
    // in its old column, but in the new row.
    //
    // Acting on that window ends in a pjax reload of the page, and on the way
    // there Exment clears every hidden.bs.modal handler on the dialog before
    // binding its own - so a handler bound here is still there only when
    // nothing was done, which is exactly when the row has to be taken back.
    function revertLaneIfCancelled(laneMove) {
        if (!laneMove) { return; }
        if (!(window.Exment && Exment.ModalEvent && Exment.ModalEvent.ShowModal)) { return; }
        var $modal = $('#modal-showmodal');
        if (!$modal.length) { $modal = $('.modal').first(); }
        $modal.one('hidden.bs.modal', function () {
            // Belt and braces for the one case the handler could outlive the
            // action: a pjax navigation means the action did go through and
            // the board is about to be read again from the server, so nothing
            // here may write after it.
            if (navigating) { return; }
            laneMove.revert();
        });
    }
    // Own namespace so re-running this script does not stack the handler, and
    // so it is not swept away with the drawer's own pjax binding.
    var navigating = false;
    $(document).off('pjax:send.kblane').on('pjax:send.kblane', function () { navigating = true; });

    // the text of a column of a card: sent only when it differs from the value and
    // the board cannot put the label back from its lists (KanbanGrid::buildCards)
    function textOf(c, name) {
        if (!name || !c) { return ''; }
        if (c.texts && c.texts[name] !== undefined) { return c.texts[name]; }
        return labelOfValue(name, (c.values || {})[name]);
    }
    function labelOfValue(name, value) {
        if (value === '' || value == null) { return ''; }
        var label = value;
        var meta = metaOf(name);
        $.each(meta ? meta.options : [], function (i, o) { if (o.key === value) { label = o.label; } });
        return label;
    }

    /* -------------------------------------------------------- history ---- */
    // asked for one card at a time: a board holds up to a few hundred, and
    // their whole approval trail would double the page for something only the
    // opened card ever shows
    var histCache = {};
    function historyHTML(rows) {
        if (!rows || !rows.length) { return '<div class="kb-hist-none">' + esc(L.history_none) + '</div>'; }
        var html = '<ul class="kb-hist-list">';
        $.each(rows, function (i, r) {
            html += '<li>' +
                '<div class="kb-hist-line"><span class="kb-hist-act">' + esc(r.action || '-') + '</span>' +
                '<span class="kb-hist-at">' + esc(r.at) + '</span></div>' +
                '<div class="kb-hist-flow">' + esc(r.from) + ' <i class="fa fa-long-arrow-right"></i> ' +
                '<b>' + esc(r.to) + '</b>' +
                (r.user ? '<span class="kb-hist-who"><i class="fa fa-user"></i>' + esc(r.user) + '</span>' : '') +
                '</div>' +
                (r.comment ? '<div class="kb-hist-cmt">' + esc(r.comment) + '</div>' : '') +
                '</li>';
        });
        return html + '</ul>';
    }
    function loadHistory(id, $box) {
        if (histCache[id]) { $box.html(historyHTML(histCache[id])); return; }
        $.getJSON(D.data_url + '/' + id + '/kanbanHistory')
            .done(function (res) {
                histCache[id] = (res && res.rows) || [];
                $box.html(historyHTML(histCache[id]));
            })
            .fail(function () { $box.html('<div class="kb-hist-none">' + esc(L.history_none) + '</div>'); });
    }

    /* --------------------------------------------------------- drawer ---- */
    function openDrawer(id) {
        var card = cardById(id);
        if (!card) { return; }

        var $drawer = $('#kb-drawer');
        if (!$drawer.length) {
            $('<div id="kb-backdrop" class="kb-backdrop"></div>').appendTo(document.body);
            $drawer = $('<div id="kb-drawer" class="kb-drawer">' +
                '<div class="kb-drawer-head"><a href="#" class="kb-num kb-drawer-num"></a>' +
                '<button type="button" class="kb-drawer-close">&times;</button></div>' +
                '<div class="kb-drawer-body"></div>' +
                '<div class="kb-drawer-foot"><a href="#" class="btn btn-sm btn-primary kb-drawer-open">' +
                '<i class="fa fa-external-link"></i>&nbsp;' + esc(L.open_record) + '</a></div>' +
                '</div>').appendTo(document.body);
            $('#kb-backdrop, .kb-drawer-close').on('click', closeDrawer);
            // the drawer lives on <body>, so leaving the page would leave it
            // hanging over the next screen unless it is closed here
            $drawer.on('click', 'a[href]', closeDrawer);
        }

        $drawer.find('.kb-drawer-num').text(card.label).attr('href', card.url);
        $drawer.find('.kb-drawer-open').attr('href', card.url);

        var b = '';
        if (D.cover_column && card.cover) {
            b += '<div class="kb-drawer-cover"><img src="' + esc(card.cover) + '" alt=""></div>';
        }
        // the head of the drawer already carries the name of the record
        if (D.title_column && card.title && card.title !== card.label) {
            b += '<div class="kb-drawer-title">' + esc(card.title) + '</div>';
        }
        b += progressHTML(card);
        var tags = labelsHTML(card) + badgeHTML(card);
        if (tags) { b += '<div class="kb-drawer-tags">' + tags + '</div>'; }
        b += '<dl class="kb-fields">';
        b += '<dt>' + esc(labelOfColumn(D.group_column)) + '</dt><dd>' +
            esc(textOf(card, D.group_column) || D.empty_label) + '</dd>';
        $.each(card.fields, function (i, f) {
            // the drawer already prints the column name next to the value, so
            // an unstyled field shows the value alone rather than the
            // label-and-value chip the card uses
            var bare = !cellStyles[f.key];
            b += '<dt>' + esc(f.label) + '</dt><dd>' + (bare ? f.html : chipHTML(f)) + '</dd>';
        });
        b += '</dl>';

        // every action the record screen would offer, including the ones a drag
        // cannot express: a reject, or an approval that still needs other people
        if (card.wf) {
            b += '<div class="kb-wf"><div class="kb-wf-head"><i class="fa fa-code-fork"></i>' + esc(L.wf_action) + '</div>';
            if (card.wf.actions.length) {
                $.each(card.wf.actions, function (i, a) {
                    b += '<button type="button" class="btn btn-sm btn-success kb-wf-btn" data-action="' + esc(a.id) + '"' +
                        // where it lands, so the limit can be read before the modal opens
                        (a.changes ? ' data-to="' + esc(a.to) + '"' : '') + '>' +
                        '<i class="fa fa-check-square"></i>&nbsp;' + esc(a.name) +
                        (a.changes ? '<span class="kb-wf-to">&rarr; ' + esc(labelOfValue(D.group_column, a.to)) + '</span>' : '') +
                        '</button>';
                });
            } else {
                b += '<div class="kb-wf-none">' + esc(card.wf.locked ? L.wf_locked : L.wf_none) + '</div>';
            }
            b += '</div>';
        }

        // A column board has no action buttons, and a touch screen fires no
        // drag events at all - without this the card could not be moved from a
        // phone, a tablet or the keyboard.
        if (!card.wf && D.editable && !isLocked(card, groupBy)) {
            var moveMeta = metaOf(groupBy);
            if (moveMeta && moveMeta.options.length) {
                var current = card.values[groupBy] || '';
                b += '<div class="kb-move"><label>' + esc(L.move_to) + '</label>' +
                    '<select class="kb-move-sel">';
                $.each(moveMeta.options, function (i, o) {
                    b += '<option value="' + esc(o.key) + '"' + (o.key === current ? ' selected' : '') +
                        '>' + esc(o.label) + '</option>';
                });
                b += '<option value="' + esc(EMPTY) + '"' + (current === '' ? ' selected' : '') +
                    '>' + esc(D.empty_label) + '</option></select></div>';
            }
        }

        if (D.features.history) {
            b += '<div class="kb-hist"><div class="kb-hist-head"><i class="fa fa-history"></i>' +
                esc(L.history) + '</div><div class="kb-hist-body">' +
                '<i class="fa fa-spinner fa-spin"></i></div></div>';
        }

        var ai = aiMap[card.id];
        if (ai) {
            var pct = Math.round(ai.conf * 100);
            b += '<div class="kb-ai-rec">' +
                '<div class="kb-ai-rec-head"><i class="fa fa-magic"></i>' + esc(L.ai_recommend) + '</div>' +
                '<div class="kb-ai-rec-who"><span class="kb-av" style="background:' + avatarColor(ai.text) + '">' +
                esc(String(ai.text).charAt(0)) + '</span><b>' + esc(ai.text) + '</b>' +
                '<span class="kb-ai" style="margin-left:auto">' + pct + '%</span></div>' +
                '<div class="kb-ai-meter"><span style="width:' + pct + '%"></span></div>' +
                '<div class="kb-ai-hint">' + esc(ai.conf >= 0.85 ? L.ai_auto : L.ai_suggest) + '</div>' +
                (D.editable ? '<button type="button" class="btn btn-primary btn-sm kb-ai-apply" data-id="' + card.id +
                    '"><i class="fa fa-check"></i>&nbsp;' + esc(L.ai_apply) + '</button>' : '') +
                '</div>';
        }

        $drawer.find('.kb-drawer-body').html(b);
        if (D.features.history) { loadHistory(card.id, $drawer.find('.kb-hist-body')); }
        $drawer.find('.kb-ai-apply').on('click', function () {
            applyAi([card.id]);
            closeDrawer();
        });
        $drawer.find('.kb-wf-btn').on('click', function () {
            // An action that moves the card is the same arrival as a drop, so
            // it meets the same limit. An action that leaves the status alone
            // carries no target and is never in its way.
            var to = this.dataset.to || '';
            var full = to ? wipStop(card, to) : null;
            if (full) {
                if (D.wip_enforce === 'block') {
                    toast(fmt(L.wip_blocked, full.label, full.limit), 'fa-ban', 'danger');
                    return;
                }
                if (!window.confirm(fmt(L.wip_full, full.label, full.limit))) { return; }
            }
            openWfModal(card, this.dataset.action);
        });
        $drawer.find('.kb-move-sel').on('change', function () {
            var to = $(this).val();
            closeDrawer();
            // last position of the target column, the same place a drop at the
            // bottom of the list would put it
            moveCard(card.id, to, 999999);
        });

        $('#kb-backdrop').show();
        setTimeout(function () { $('#kb-backdrop').addClass('show'); $drawer.addClass('show'); }, 10);
    }
    function closeDrawer() {
        $('#kb-drawer').removeClass('show');
        $('#kb-backdrop').removeClass('show');
        setTimeout(function () { $('#kb-backdrop').hide(); }, 200);
    }
    // The drawer, the backdrop and the toast are attached to <body>, which pjax
    // never replaces. Without this they survive a move to the record screen and
    // sit on top of it.
    function destroyDrawer() {
        $('#kb-drawer').remove();
        $('#kb-backdrop').remove();
        $('#kb-toast').remove();
        closePop();
    }
    $(document).off('pjax:send' + NS).on('pjax:send' + NS, destroyDrawer);
    $(window).off('beforeunload' + NS).on('beforeunload' + NS, destroyDrawer);
    function labelOfColumn(name) {
        var meta = metaOf(name);
        return meta ? meta.label : name;
    }

    /* ------------------------------------------------------------- AI ---- */
    function applyAi(ids, message) {
        var targets = [];
        $.each(ids, function (i, id) {
            var ai = aiMap[id];
            // a card whose form keeps the assignee out of reach is not given
            // one here either - the server would refuse it
            if (ai && !isLocked(cardById(id), D.assignee_column)) { targets.push({ id: id, ai: ai }); }
        });
        if (!targets.length) { return; }

        var calls = [];
        $.each(targets, function (i, t) {
            var values = {};
            values[D.assignee_column] = t.ai.key;
            var card = cardById(t.id);
            card.values[D.assignee_column] = t.ai.key;
            card.texts[D.assignee_column] = t.ai.text;
            calls.push(saveValues(t.id, values));
        });
        render();

        afterAll(calls, message || fmt(L.assigned, targets.length), 'fa-user-plus', $.map(targets, function (t) { return t.id; }));
    }
    function autoAssign() {
        // only act on the confident ones; the rest stay as a visible suggestion
        //
        // And only on what the reader is looking at: a card the filter or the
        // keyword hides is not one they asked to staff, and neither is one
        // that already sits in a finished column.
        var auto = [], suggest = 0;
        $.each(D.cards, function (i, c) {
            var ai = aiMap[c.id];
            if (!ai || !visible(c) || isDone(c)) { return; }
            if (ai.conf >= 0.85) { auto.push(c.id); } else { suggest++; }
        });
        if (!auto.length) {
            toast(fmt(L.ai_result, 0, suggest), 'fa-magic', '');
            return;
        }
        applyAi(auto, fmt(L.ai_result, auto.length, suggest));
    }

    /* ------------------------------------------------------- quick add --- */
    function quickAdd(colKey, text, $input, laneKey) {
        var values = {};
        values[D.label_column] = text;
        // a workflow status is not a column: a new record starts at the start
        // status on its own, there is nothing to send
        if (colKey !== EMPTY && D.source !== 'workflow') { values[D.group_column] = colKey; }
        // The box belongs to one cell, not to the column: a card typed into a
        // lane has to come back in that lane after the reload. The unset lane
        // sends an empty value rather than nothing at all - an absent column
        // is filled in with whatever default the column setting carries, so
        // saying nothing would drop the new card into a lane the reader did
        // not type into.
        if (swimBy && laneKey) { values[swimBy] = (laneKey === EMPTY) ? '' : laneKey; }

        // A new card is one more card arriving in that column, so the limit has
        // to hold here as well - a full column that can still be typed into is
        // not being limited at all. Asked with the values actually being sent,
        // so that a card typed into a lane that marks an interruption is read
        // as one, the same as a card dragged into it.
        var full = wipStop({ values: values, texts: {} }, colKey);
        if (full) {
            var stop = (D.wip_enforce === 'block');
            if (stop) {
                toast(fmt(L.wip_blocked, full.label, full.limit), 'fa-ban', 'danger');
            }
            if (stop || !window.confirm(fmt(L.wip_full, full.label, full.limit))) {
                // the box was disabled on Enter: give it back, text and all
                if ($input) { $input.prop('disabled', false).focus(); }
                return;
            }
        }

        // The key says this record is being typed in from a screen, so the
        // server holds it to the create page's rules - the "cannot create
        // from display" setting and the form's locked and required columns -
        // the same as saveValues() does for a change. See
        // GridInlineEditor::SCREEN_WRITE_KEY.
        var payload = $.extend({ value: values }, D.embed ? { parent_type: D.embed.type, parent_id: D.embed.id } : {});
        payload[@json(\Exceedone\Exment\Grid\Tools\GridInlineEditor::SCREEN_WRITE_KEY)] = 1;
        $.ajax({
            url: D.create_url,
            type: 'POST',
            data: payload,
            headers: { 'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content') }
        }).done(function () {
            toast(fmt(L.created, text), 'fa-plus-circle', 'success');
            reloadBoard();
        }).fail(function (xhr) {
            toast(errorMessage(xhr), 'fa-exclamation-triangle', 'danger');
            // give the box back, text included, so it can be fixed and resent
            if ($input) { $input.prop('disabled', false).focus(); }
        });
    }

    /* -------------------------------------------------------- controls --- */
    function syncMineBtn() {
        $(root).find('.kb-mine-btn').toggleClass('active', onlyMine);
        $(root).find('.kb-f-mine').prop('checked', onlyMine);
    }
    function setMine(on) {
        onlyMine = !!on;
        syncMineBtn();
        savePrefs();
        refilter();
    }

    function buildFilterPanel() {
        var html = '';
        html += '<div class="kb-f"><label>' + esc(L.keyword) + '</label>' +
            '<input type="text" class="kb-f-keyword" value="' + esc(keyword) + '" placeholder="' + esc(L.search) + '"></div>';
        $.each(D.filters, function (i, m) {
            // drawn from the state, not blank: the panel is rebuilt after a
            // reset and when a view opens with a filter already applied
            var picked = filters[m.name] || '';
            html += '<div class="kb-f"><label>' + esc(m.label) + '</label><select class="kb-f-select" data-name="' + esc(m.name) + '">' +
                '<option value="">' + esc(L.all) + '</option>';
            $.each(m.options, function (j, o) {
                html += '<option value="' + esc(o.key) + '"' + (String(o.key) === String(picked) ? ' selected' : '') +
                    '>' + esc(o.label) + '</option>';
            });
            html += '</select></div>';
        });
        html += '<div class="kb-f"><label>' + esc(L.groupby) + '</label><select class="kb-f-groupby">';
        $.each(D.groupables, function (i, m) {
            // the swimlane column is left out: see applyPreset()
            if (swimBy && m.name === swimBy && m.name !== groupBy) { return; }
            html += '<option value="' + esc(m.name) + '"' + (m.name === groupBy ? ' selected' : '') + '>' + esc(m.label) + '</option>';
        });
        html += '</select></div>';
        html += '<div class="kb-f"><label>' + esc(L.swimlane) + '</label><select class="kb-f-swim">' +
            '<option value="">' + esc(L.none) + '</option>';
        $.each(D.groupables, function (i, m) {
            if (m.name === groupBy) { return; }
            html += '<option value="' + esc(m.name) + '"' + (m.name === swimBy ? ' selected' : '') + '>' + esc(m.label) + '</option>';
        });
        html += '</select></div>';

        html += '<div class="kb-filter-checks">';
        if (D.limit_column) {
            html += '<label><input type="checkbox" class="kb-f-over"' +
                (onlyOver ? ' checked' : '') + '>' + esc(L.only_over) + '</label>';
        }
        if (D.assignee_column) {
            html += '<label><input type="checkbox" class="kb-f-unassigned"' +
                (onlyUnassigned ? ' checked' : '') + '>' + esc(L.only_unassigned) + '</label>';
        }
        // left out rather than shown dead when the board cannot tell who is
        // looking: a column holding words has no "me" to match
        if (D.mine_column && D.me.length) {
            html += '<label><input type="checkbox" class="kb-f-mine"' +
                (onlyMine ? ' checked' : '') + '>' + esc(L.only_mine) + '</label>';
        }
        if (D.blocked.length) {
            html += '<label><input type="checkbox" class="kb-f-blocked"' +
                (onlyBlocked ? ' checked' : '') + '>' + esc(L.only_blocked) + '</label>';
        }
        if (D.expedite.length) {
            html += '<label><input type="checkbox" class="kb-f-expedite"' +
                (onlyExpedite ? ' checked' : '') + '>' + esc(L.only_expedite) + '</label>';
        }
        html += '<a href="javascript:void(0);" class="btn btn-sm btn-default kb-reset"><i class="fa fa-undo"></i>&nbsp;' +
            esc(L.reset) + '</a></div>';

        $(root).find('.kb-filterbox').html(html);
    }

    function bindControls() {
        var $root = $(root);

        $root.on('click', '.kb-filter-toggle', function () { $root.find('.kb-filterbox').toggle(); });

        $root.on('input', '.kb-search, .kb-f-keyword', function () {
            keyword = $(this).val().trim();
            $root.find('.kb-search, .kb-f-keyword').not(this).val(keyword);
            refilter(400);
        });
        $root.on('change', '.kb-f-select', function () {
            filters[$(this).data('name')] = $(this).val();
            refilter();
        });
        $root.on('change', '.kb-f-groupby', function () {
            groupBy = $(this).val();
            // picking the swimlane column as the column drops the swimlane:
            // see applyPreset()
            if (swimBy && swimBy === groupBy) { swimBy = ''; }
            // Each list leaves the other's column out, so changing one makes
            // the other's options wrong: the column just released is missing
            // from it and the one just taken is still offered. Picking that
            // one would then be silently dropped by the line above, leaving a
            // select showing a choice the board is not obeying.
            buildFilterPanel();
            render();
        });
        $root.on('change', '.kb-f-swim', function () {
            swimBy = $(this).val();
            if (swimBy && swimBy === groupBy) { swimBy = ''; }
            buildFilterPanel();
            render();
        });
        $root.on('change', '.kb-f-over', function () { onlyOver = this.checked; refilter(); });
        $root.on('change', '.kb-f-unassigned', function () { onlyUnassigned = this.checked; refilter(); });
        $root.on('change', '.kb-f-blocked', function () { onlyBlocked = this.checked; refilter(); });
        $root.on('change', '.kb-f-expedite', function () { onlyExpedite = this.checked; refilter(); });

        // The one filter worth a button of its own: on a shared board it is
        // the first thing anyone does. Kept in step with the checkbox in the
        // panel so the two can never show different states.
        $root.on('change', '.kb-f-mine', function () { setMine(this.checked); });
        $root.on('click', '.kb-mine-btn', function () { setMine(!onlyMine); });

        $root.on('click', '.kb-reset', function () {
            keyword = ''; filters = {}; onlyOver = false; onlyUnassigned = false;
            onlyMine = false; onlyBlocked = false; onlyExpedite = false;
            groupBy = D.group_column;
            swimBy = (D.swimlane_column && D.swimlane_column !== D.group_column) ? D.swimlane_column : '';
            if (refilterTimer) { window.clearTimeout(refilterTimer); refilterTimer = null; }
            savePrefs();
            buildFilterPanel();
            syncMineBtn();
            $root.find('.kb-search').val('');
            refilter();
        });

        // Folding is layout, not a filter: reset leaves it alone, and it
        // survives a reload. Nothing about it reaches the saved view.
        $root.on('click', '.kb-fold', function (e) {
            e.stopPropagation();
            var key = foldKey(String($(this).closest('.kb-col').attr('data-col')));
            if (collapsed[key]) { delete collapsed[key]; } else { collapsed[key] = true; }
            savePrefs();
            render();
        });
        $root.on('click', '.kb-ai-btn', autoAssign);

        // one column at a time: the lane that holds thousands of finished
        // records never has to arrive with the rest of the board
        $root.on('click', '.kb-more-btn', function () {
            var $btn = $(this);
            if ($btn.prop('disabled')) { return; }
            var key = String($btn.attr('data-col'));
            var lane = String($btn.attr('data-lane') || '');
            var offset = parseInt($btn.attr('data-offset'), 10) || 0;
            $btn.prop('disabled', true).html('<i class="fa fa-spinner fa-spin"></i>');

            var sig = loadedSig;
            $.getJSON(D.more_url, $.extend({ view: D.view_suuid, key: key, offset: offset, lane: lane }, stateParam(), EMB))
                .done(function (res) {
                    // the board was read again under other filters meanwhile:
                    // this slice belongs to a board that is no longer there
                    if (sig !== loadedSig) { return; }
                    var cards = (res && res.cards) || [];
                    var seen = {};
                    $.each(D.cards, function (i, c) { seen[c.id] = true; });
                    $.each(cards, function (i, c) {
                        if (!seen[c.id]) { D.cards.push(c); }
                    });
                    // count what the server read past, not what was new here:
                    // a card the search already brought in must not shift it
                    if (lane !== '') {
                        cellSeq[cellKey(lane, key)] = offset + cards.length;
                    } else {
                        colSeq[key] = offset + cards.length;
                        // a slice of a column arrives in column order, so per
                        // lane it is a slice too: every cell it touched has now
                        // been read that much further
                        if (D.swimlane_column) {
                            $.each(cards, function (i, c) {
                                var ck = cellKey(c.values[D.swimlane_column] || EMPTY, key);
                                cellSeq[ck] = (cellSeq[ck] || 0) + 1;
                            });
                        }
                    }
                    render();
                })
                .fail(function (xhr) {
                    $btn.prop('disabled', false);
                    toast(errorMessage(xhr), 'fa-exclamation-triangle', 'danger');
                });
        });

        // ---- inline edit
        $root.on('click', '.kb-inline-assignee', function (e) {
            e.preventDefault();
            e.stopPropagation();
            var card = cardById($(this).closest('.kb-card').attr('data-id'));
            if (card && canEditAssignee(card)) { openAssignPop($(this), card); }
        });
        $root.on('click', '.kb-inline-due', function (e) {
            e.preventDefault();
            e.stopPropagation();
            var card = cardById($(this).closest('.kb-card').attr('data-id'));
            if (card && canEditLimit(card)) { openDuePop($(this), card); }
        });
        $root.on('click', '.kb-saveview-btn', function () { openSaveViewPop($(this)); });
        // The board scrolls under a popover placed against the page. Caught on
        // the way down rather than delegated: a scroll event does not bubble,
        // and the lists it comes from are replaced on every render.
        root.addEventListener('scroll', closePop, true);

        // ---- the form of the card under the pointer, before it is asked for
        $root.on('mouseenter', '.kb-card', function () { warmForm(this.dataset.id); });
        $root.on('mouseleave', '.kb-card', stopWarming);

        // ---- card click / selection
        $root.on('click', '.kb-card', function (e) {
            if ($(this).hasClass('dragging')) { return; }
            if (e.target.tagName === 'A') { return; }
            // an editor on the card is not a way into the record screen
            if ($(e.target).closest('.kb-inline').length) { return; }
            var id = this.dataset.id;
            if ($(e.target).closest('.kb-detail-btn').length) { openDrawer(id); return; }
            if (D.features.bulk && (e.shiftKey || e.ctrlKey)) {
                e.preventDefault();
                if (sel[id]) { delete sel[id]; } else { sel[id] = true; }
                render();
                return;
            }
            if (canOpenEditor()) { openEditor(id); }
            else if (D.features.drawer) { openDrawer(id); }
            else {
                var card = cardById(id);
                if (card && !(window.ppNavigate && window.ppNavigate(card.url))) { location.href = card.url; }
            }
        });

        // ---- bulk bar
        $root.on('change', '.kb-bulk-move', function () {
            var value = $(this).val();
            if (value === '') { return; }
            $(this).val('');
            bulkSave(groupBy, value === EMPTY ? '' : value, function (n) {
                return fmt(L.bulk_moved, n, labelOfValue(groupBy, value) || D.empty_label);
            });
        });
        $root.on('change', '.kb-bulk-assign', function () {
            var value = $(this).val();
            if (value === '') { return; }
            $(this).val('');
            bulkSave(D.assignee_column, value, function (n) { return fmt(L.assigned, n); });
        });
        $root.on('click', '.kb-sel-clear', function () { sel = {}; render(); });

        // ---- quick add
        $root.on('keydown', '.kb-quick', function (e) {
            if (e.key !== 'Enter' && e.keyCode !== 13) { return; }
            var text = $(this).val().trim();
            if (!text) { return; }
            // keep the text: on success the board reloads anyway, on failure
            // the user gets it back to fix instead of typing it again
            $(this).prop('disabled', true);
            quickAdd(this.dataset.col, text, $(this), this.dataset.lane);
        });

        // ---- drag & drop
        $root.on('dragstart', '.kb-card', function (e) {
            dragId = this.dataset.id;
            $(this).addClass('dragging');
            var dt = e.originalEvent.dataTransfer;
            dt.effectAllowed = 'move';
            try { dt.setData('text/plain', dragId); } catch (ex) {}
            markDropTargets(dragId);
        });
        $root.on('dragend', '.kb-card', function () {
            var card = this;
            clearDropTargets();
            // the click handler runs after dragend, so drop the flag a tick later
            setTimeout(function () { $(card).removeClass('dragging'); }, 0);
        });
        $root.on('dragover', '.kb-list', function (e) {
            e.preventDefault();
            e.originalEvent.dataTransfer.dropEffect = 'move';
            $(this).addClass('drag-over');
        });
        $root.on('dragleave', '.kb-list', function () { $(this).removeClass('drag-over'); });
        $root.on('drop', '.kb-list', function (e) {
            e.preventDefault();
            $(this).removeClass('drag-over');
            if (!dragId) { return; }
            clearDropTargets();
            // the row it landed in counts as well as the column: on a split
            // board every cell has a list of its own
            moveCard(dragId, this.dataset.col, insertionIndex(this, e.originalEvent.clientY), laneOfElement(this));
            dragId = null;
        });

        // A folded column is 44px of head with its list hidden, so there is no
        // list left for a drop to land on. The column itself takes it instead:
        // folding one away is about screen room, not about refusing work.
        $root.on('dragover', '.kb-col.kb-folded', function (e) {
            e.preventDefault();
            e.originalEvent.dataTransfer.dropEffect = 'move';
            $(this).addClass('drag-over');
        });
        $root.on('dragleave', '.kb-col.kb-folded', function () { $(this).removeClass('drag-over'); });
        $root.on('drop', '.kb-col.kb-folded', function (e) {
            e.preventDefault();
            $(this).removeClass('drag-over');
            if (!dragId) { return; }
            clearDropTargets();
            // its cards are hidden, so there is no gap to read a position from:
            // the card goes to the end, the way a drop below the last one would
            moveCard(dragId, String(this.dataset.col), 999999, laneOfElement(this));
            dragId = null;
        });
    }

    // The lane a piece of the board belongs to. An unsplit board draws one
    // row with an empty name, which is not a lane and must not read as one.
    function laneOfElement(el) {
        return $(el).closest('.kb-swimlane').attr('data-lane') || '';
    }

    function insertionIndex(list, y) {
        var cards = $(list).find('.kb-card').not('.dragging').toArray();
        for (var i = 0; i < cards.length; i++) {
            var r = cards[i].getBoundingClientRect();
            if (y < r.top + r.height / 2) { return i; }
        }
        return cards.length;
    }

    // messageOf(n) words the result for the n records actually written
    function bulkSave(column, value, messageOf) {
        var picked = Object.keys(sel);
        if (!picked.length || !column) { return; }

        // A card whose own form keeps the column out of reach is left out:
        // the server would refuse it, and one refusal in the batch would read
        // as though the whole change had failed.
        var ids = $.grep(picked, function (id) { return !isLocked(cardById(id), column); });
        var skipped = picked.length - ids.length;
        if (!ids.length) {
            toast(fmt(L.locked_skipped, skipped), 'fa-lock', 'danger');
            return;
        }
        var message = messageOf(ids.length) + (skipped ? ' ' + fmt(L.locked_skipped, skipped) : '');

        // twenty cards through a select box is still twenty cards arriving
        if (column === groupBy) {
            var moving = [];
            $.each(ids, function (i, id) {
                var one = cardById(id);
                if (one) { moving.push(one); }
            });
            var full = wipStopMany(moving, value === '' ? EMPTY : value);
            if (full) {
                if (D.wip_enforce === 'block') {
                    toast(fmt(L.wip_blocked, full.label, full.limit), 'fa-ban', 'danger');
                    return;
                }
                if (!window.confirm(fmt(L.wip_full, full.label, full.limit))) { return; }
            }
        }

        // A column that holds several people gains the one picked. Writing the
        // picked one alone would take everybody else off every selected card.
        var adds = (column === D.assignee_column && D.inline.assignee && D.inline.assignee.multiple);

        var calls = [];
        $.each(ids, function (i, id) {
            var card = cardById(id);
            if (!card) { return; }
            var values = {};
            if (adds) {
                var keys = $.map(keysOf(card, column), String);
                if ($.inArray(String(value), keys) < 0) { keys.push(String(value)); }
                values[column] = keys;
                // the card shows its first person; the read-back after the
                // save brings the rest
                if (!card.values[column]) {
                    card.values[column] = value;
                    card.texts[column] = labelOfValue(column, value);
                }
                calls.push(saveValues(id, values));
                return;
            }
            // a bulk change of the board column moves cards the same way a drag does
            if (column === groupBy) { shiftColSeq(card.values[column], value, card); }
            card.values[column] = value;
            card.texts[column] = labelOfValue(column, value);
            values[column] = value;
            calls.push(saveValues(id, values));
        });
        sel = {};
        render();

        // $.when gives up on the first refusal and does not wait for the rest.
        // Reloading there would read the board back while the other writes are
        // still in the air, and paint the cards they had not reached yet as
        // though nothing had happened to them. So every call is watched to the
        // end, and the board is only re-read once they have all landed.
        afterAll(calls, message, '', ids);
    }

    /* ------------------------------------------------------------ init --- */
    initColSeq();
    // the view first, then this browser: a person who switched the filter off
    // here means it to stay off, whatever the view was saved with
    applyPreset();
    // before the panel is built, so a remembered "only mine" comes back with
    // its checkbox already ticked instead of filtering behind the user's back
    loadPrefs();
    buildFilterPanel();
    bindControls();
    syncMineBtn();
    // the toolbar box is not part of the panel, so it is filled in here
    $(root).find('.kb-search').val(keyword);
    refilter();
});
</script>
