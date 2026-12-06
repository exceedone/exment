{{-- The builder of an automation (AutomationController@form): choose the trigger and the actions
     from lists; it writes the JSON of the box "definition" (the flow is still kept as JSON). --}}
@php
    $builderWords = [
        'trigger' => exmtrans('automation.screen.trigger'),
        'actions' => exmtrans('automation.screen.actions'),
        'table' => exmtrans('automation.builder.table'),
        'events' => exmtrans('automation.builder.events'),
        'cron' => exmtrans('automation.builder.cron'),
        'cron_help' => exmtrans('automation.builder.cron_help'),
        'statuses' => exmtrans('automation.builder.statuses'),
        'statuses_help' => exmtrans('automation.builder.statuses_help'),
        'label' => exmtrans('automation.builder.label'),
        'add_action' => exmtrans('automation.builder.add_action'),
        'remove' => exmtrans('automation.builder.remove'),
        'up' => exmtrans('automation.builder.up'),
        'column' => exmtrans('automation.builder.column'),
        'value' => exmtrans('automation.builder.value'),
        'add_value' => exmtrans('automation.builder.add_value'),
        'destination' => exmtrans('automation.builder.destination'),
        'no_destination' => exmtrans('automation.builder.no_destination'),
        'key' => exmtrans('automation.builder.key'),
        'template' => exmtrans('automation.builder.template'),
        'channels' => exmtrans('automation.builder.channels'),
        'mail' => exmtrans('automation.builder.mail'),
        'navbar' => exmtrans('automation.builder.navbar'),
        'to' => exmtrans('automation.builder.to'),
        'user' => exmtrans('automation.builder.user'),
        'organization' => exmtrans('automation.builder.organization'),
        'on_error_continue' => exmtrans('automation.on_error_continue'),
        'json_error' => exmtrans('automation.screen.json_error'),
        'choose' => exmtrans('automation.builder.choose'),
        'trigger_names' => collect($builder['triggers'])->mapWithKeys(fn ($t) => [$t => exmtrans('automation.trigger.' . $t)])->all(),
        'action_names' => collect($builder['actions'])->mapWithKeys(fn ($a) => [$a => exmtrans('automation.action.' . $a)])->all(),
        'event_names' => collect($builder['events'])->mapWithKeys(fn ($e) => [$e => exmtrans('automation.event.' . $e)])->all(),
        'recipient_names' => ['created_user' => exmtrans('automation.recipient.created_user'), 'updated_user' => exmtrans('automation.recipient.updated_user')],
    ];
@endphp
<div class="box box-default" id="automation-builder-box">
    <div class="box-header with-border">
        <h3 class="box-title">{{ exmtrans('automation.builder.title') }}</h3>
    </div>
    <div class="box-body">
        <p class="text-muted">{{ exmtrans('automation.builder.help') }}</p>
        <div id="automation-builder"></div>
    </div>
</div>
<script type="application/json" id="automation-builder-data">@json(['data' => $builder, 'words' => $builderWords])</script>
<script>
window.exmAutomationBuilder = function () {
    'use strict';
    var root = document.getElementById('automation-builder');
    var box = document.getElementById('automation-definition');
    var holder = document.getElementById('automation-builder-data');
    if (!root || !box || !holder) {
        return;
    }
    var given = JSON.parse(holder.textContent);
    var D = given.data;
    var W = given.words;
    var flow = null;

    function el(tag, attrs, children) {
        var node = document.createElement(tag);
        Object.keys(attrs || {}).forEach(function (key) {
            if (key === 'text') {
                node.textContent = attrs[key];
            } else if (key.indexOf('on') === 0) {
                node.addEventListener(key.substring(2), attrs[key]);
            } else {
                node.setAttribute(key, attrs[key]);
            }
        });
        (children || []).forEach(function (child) {
            if (child) {
                node.appendChild(child);
            }
        });
        return node;
    }
    function select(options, value, onchange, withEmpty) {
        var node = el('select', {'class': 'form-control input-sm', onchange: function () { onchange(node.value); }});
        if (withEmpty) {
            node.appendChild(el('option', {value: '', text: W.choose}));
        }
        options.forEach(function (option) {
            var o = el('option', {value: option[0], text: option[1]});
            if (String(option[0]) === String(value)) {
                o.selected = true;
            }
            node.appendChild(o);
        });
        return node;
    }
    function input(value, onchange, placeholder) {
        var node = el('input', {type: 'text', 'class': 'form-control input-sm', placeholder: placeholder || ''});
        node.value = value === undefined || value === null ? '' : value;
        node.addEventListener('input', function () { onchange(node.value); });
        return node;
    }
    function row(label, control, help) {
        return el('div', {'class': 'form-group', style: 'margin-bottom: 8px;'}, [
            el('label', {'class': 'control-label', text: label}),
            control,
            help ? el('p', {'class': 'help-block', style: 'margin: 2px 0 0;', text: help}) : null
        ]);
    }
    function tableOf(name) {
        return D.tables.filter(function (t) { return t.name === name; })[0] || null;
    }
    function tableOptions() {
        return D.tables.map(function (t) { return [t.name, t.label + ' (' + t.name + ')']; });
    }
    function columnOptions(tableName, types) {
        var table = tableOf(tableName);
        return table ? table.columns.filter(function (c) { return !types || types.indexOf(c.type) >= 0; })
            .map(function (c) { return [c.name, c.label + ' (' + c.name + ')']; }) : [];
    }
    function write() {
        box.value = JSON.stringify(flow, null, 4);
    }
    function changed() {
        write();
        render();
    }

    // a list of name => template (values of update_value / create_record, body of webhook)
    function pairs(obj, keyControl, onchange) {
        var list = el('div', {}, []);
        Object.keys(obj).forEach(function (key) {
            list.appendChild(el('div', {'class': 'row', style: 'margin-bottom: 4px;'}, [
                el('div', {'class': 'col-xs-5'}, [keyControl(key, function (newKey) {
                    var copy = {};
                    Object.keys(obj).forEach(function (k) { copy[k === key ? newKey : k] = obj[k]; });
                    onchange(copy);
                })]),
                el('div', {'class': 'col-xs-6'}, [input(obj[key], function (v) { obj[key] = v; write(); }, W.value)]),
                el('div', {'class': 'col-xs-1'}, [el('button', {type: 'button', 'class': 'btn btn-xs btn-default', text: '×', title: W.remove, onclick: function () {
                    delete obj[key];
                    onchange(obj);
                }})])
            ]));
        });
        list.appendChild(el('button', {type: 'button', 'class': 'btn btn-xs btn-default', text: '+ ' + W.add_value, onclick: function () {
            var name = 'new_' + (Object.keys(obj).length + 1);
            obj[name] = '';
            onchange(obj);
        }}));
        return list;
    }
    function columnKey(tableName) {
        return function (key, onKey) {
            var options = columnOptions(tableName);
            if (options.length === 0) {
                return input(key, onKey, W.column);
            }
            if (!options.some(function (o) { return o[0] === key; })) {
                options = [[key, key]].concat(options);
            }
            return select(options, key, onKey, false);
        };
    }
    function textKey(key, onKey) {
        var node = input(key, function () {}, W.key);
        node.addEventListener('change', function () { onKey(node.value); });
        return node;
    }

    function triggerPart() {
        var t = flow.trigger = flow.trigger || {type: 'record_saved'};
        var parts = [row(W.trigger, select(Object.keys(W.trigger_names).map(function (k) { return [k, W.trigger_names[k]]; }), t.type, function (v) {
            flow.trigger = {type: v, table: t.table};
            if (v === 'record_saved') { flow.trigger.events = ['created', 'updated']; }
            if (v === 'schedule') { flow.trigger = {type: v, cron: '0 9 * * 1-5'}; }
            changed();
        }))];
        if (t.type !== 'schedule') {
            parts.push(row(W.table, select(tableOptions(), t.table, function (v) { t.table = v; changed(); }, true)));
        }
        if (t.type === 'record_saved') {
            var events = el('div', {}, Object.keys(W.event_names).map(function (e) {
                var box2 = el('input', {type: 'checkbox', onchange: function () {
                    var list = (t.events || []).filter(function (x) { return x !== e; });
                    if (box2.checked) { list.push(e); }
                    t.events = Object.keys(W.event_names).filter(function (x) { return list.indexOf(x) >= 0; });
                    write();
                }});
                box2.checked = (t.events || []).indexOf(e) >= 0;
                return el('label', {style: 'margin-right: 12px; font-weight: normal;'}, [box2, document.createTextNode(' ' + W.event_names[e])]);
            }));
            parts.push(row(W.events, events));
        }
        if (t.type === 'schedule') {
            parts.push(row(W.cron, input(t.cron, function (v) { t.cron = v; write(); }, '0 9 * * 1-5'), W.cron_help));
        }
        if (t.type === 'workflow') {
            var chosen = (t.statuses || []).map(String);
            var list = select([['start', 'start']].concat(D.statuses.map(function (s) { return [String(s.id), s.label]; })), null, function () {}, false);
            list.multiple = true;
            list.size = Math.min(6, D.statuses.length + 1);
            Array.prototype.forEach.call(list.options, function (o) { o.selected = chosen.indexOf(o.value) >= 0; });
            list.addEventListener('change', function () {
                var values = Array.prototype.filter.call(list.options, function (o) { return o.selected; }).map(function (o) { return o.value; });
                if (values.length === 0) { delete t.statuses; } else { t.statuses = values; }
                write();
            });
            parts.push(row(W.statuses, list, W.statuses_help));
        }
        if (t.type === 'button') {
            parts.push(row(W.label, input(t.label, function (v) { if (v === '') { delete t.label; } else { t.label = v; } write(); })));
        }
        return el('div', {'class': 'automation-builder-trigger', style: 'border-left: 3px solid #3c8dbc; padding-left: 10px; margin-bottom: 12px;'}, parts);
    }

    function actionPart(action, index) {
        var t = flow.trigger || {};
        var head = el('div', {style: 'margin-bottom: 6px;'}, [
            el('strong', {text: (index + 1) + '. ' + (W.action_names[action.type] || action.type)}),
            el('span', {style: 'float: right;'}, [
                index > 0 ? el('button', {type: 'button', 'class': 'btn btn-xs btn-default', text: '↑', title: W.up, onclick: function () {
                    flow.actions.splice(index - 1, 0, flow.actions.splice(index, 1)[0]);
                    changed();
                }}) : null,
                el('button', {type: 'button', 'class': 'btn btn-xs btn-default', style: 'margin-left: 4px;', text: W.remove, onclick: function () {
                    flow.actions.splice(index, 1);
                    changed();
                }})
            ])
        ]);
        var parts = [head];
        if (action.type === 'update_value') {
            action.values = action.values || {};
            parts.push(pairs(action.values, columnKey(t.table), function (v) { action.values = v; changed(); }));
        } else if (action.type === 'create_record') {
            parts.push(row(W.table, select(tableOptions(), action.table, function (v) { action.table = v; changed(); }, true)));
            action.values = action.values || {};
            parts.push(pairs(action.values, columnKey(action.table), function (v) { action.values = v; changed(); }));
        } else if (action.type === 'webhook') {
            parts.push(row(W.destination, D.destinations.length > 0
                ? select(D.destinations.map(function (d) { return [d, d]; }), action.target, function (v) { action.target = v; write(); }, true)
                : el('p', {'class': 'text-warning', text: W.no_destination})));
            action.body = action.body || {};
            parts.push(pairs(action.body, textKey, function (v) { action.body = v; changed(); }));
        } else if (action.type === 'notify') {
            parts.push(row(W.template, select(D.templates.map(function (m) { return [m.key, m.label]; }), action.template, function (v) { action.template = v; write(); }, true)));
            var channels = action.channels || ['mail', 'navbar'];
            parts.push(row(W.channels, el('div', {}, ['mail', 'navbar'].map(function (c) {
                var box2 = el('input', {type: 'checkbox', onchange: function () {
                    var list = (action.channels || ['mail', 'navbar']).filter(function (x) { return x !== c; });
                    if (box2.checked) { list.push(c); }
                    action.channels = ['mail', 'navbar'].filter(function (x) { return list.indexOf(x) >= 0; });
                    write();
                }});
                box2.checked = channels.indexOf(c) >= 0;
                return el('label', {style: 'margin-right: 12px; font-weight: normal;'}, [box2, document.createTextNode(' ' + W[c])]);
            }))));
            var options = [];
            Object.keys(W.recipient_names).forEach(function (k) { options.push([k, W.recipient_names[k]]); });
            columnOptions(t.table, ['user', 'organization']).forEach(function (o) { options.push(['column:' + o[0], W.column + ': ' + o[1]]); });
            D.users.forEach(function (u) { options.push(['user:' + u.id, W.user + ': ' + u.label]); });
            D.organizations.forEach(function (o) { options.push(['organization:' + o.id, W.organization + ': ' + o.label]); });
            var to = (action.to || []).map(String);
            to.forEach(function (v) { if (!options.some(function (o) { return o[0] === v; })) { options.push([v, v]); } });
            var list = select(options, null, function () {}, false);
            list.multiple = true;
            list.size = Math.min(8, options.length);
            Array.prototype.forEach.call(list.options, function (o) { o.selected = to.indexOf(o.value) >= 0; });
            list.addEventListener('change', function () {
                action.to = Array.prototype.filter.call(list.options, function (o) { return o.selected; }).map(function (o) { return o.value; });
                write();
            });
            parts.push(row(W.to, list));
        }
        var cont = el('input', {type: 'checkbox', onchange: function () {
            if (cont.checked) { action.on_error = 'continue'; } else { delete action.on_error; }
            write();
        }});
        cont.checked = action.on_error === 'continue';
        parts.push(el('label', {style: 'font-weight: normal;'}, [cont, document.createTextNode(' ' + W.on_error_continue)]));
        return el('div', {'class': 'automation-builder-action', style: 'border: 1px solid #ddd; border-radius: 3px; padding: 8px; margin-bottom: 8px;'}, parts);
    }

    function render() {
        root.innerHTML = '';
        if (flow === null) {
            root.appendChild(el('p', {'class': 'text-danger', text: W.json_error}));
            return;
        }
        root.appendChild(triggerPart());
        root.appendChild(el('p', {}, [el('strong', {text: W.actions})]));
        flow.actions = Array.isArray(flow.actions) ? flow.actions : [];
        flow.actions.forEach(function (action, index) {
            root.appendChild(actionPart(action, index));
        });
        root.appendChild(el('div', {'class': 'btn-group'}, Object.keys(W.action_names).map(function (type) {
            return el('button', {type: 'button', 'class': 'btn btn-sm btn-default automation-builder-add', 'data-type': type, text: '+ ' + W.action_names[type], onclick: function () {
                var action = {type: type};
                if (type === 'update_value') { action.target = 'trigger'; action.values = {}; }
                if (type === 'create_record') { action.values = {}; }
                if (type === 'webhook') { action.body = {}; }
                if (type === 'notify') { action.to = ['created_user']; }
                flow.actions.push(action);
                changed();
            }});
        })));
    }

    function load() {
        try {
            var parsed = JSON.parse(box.value);
            flow = parsed && typeof parsed === 'object' && !Array.isArray(parsed) ? parsed : null;
        } catch (e) {
            flow = null;
        }
        render();
    }
    // the JSON typed by hand is read again when the box is left
    box.addEventListener('change', load);
    load();
};
</script>
