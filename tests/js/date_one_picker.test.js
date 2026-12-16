// One date picker for an input (public/vendor/exment/js/common.js), without a browser:
// node --test tests/js
// The released exment-admin-core 2.1.x loads flatpickr and the old datetimepicker (eonasdan) on every
// page. Its Date field sets up the datetimepicker on the input-group of the field:
//   $('.<class of the field>').parent().datetimepicker({...})        (Form/Field/Date.php, v2.1.5)
// Exment put a flatpickr on the same input (it matched input[data-column_type="date"] with the
// calendar icon), so a click opened two calendars. Now flatpickr is only for the inputs Exment
// writes itself ([data-add-date]); the date fields of admin-core keep the picker of the field.
// The markup here is what v2.1.5 writes (resources/views/form/input.blade.php, Date::render()).
// The script runs with a small stand-in of the page, of jQuery, of flatpickr and of the datetimepicker.
'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const file = path.join(__dirname, '..', '..', 'public', 'vendor', 'exment', 'js', 'common.js');
const source = fs.readFileSync(file, 'utf8');

class El {
    constructor(tagName, attrs = {}) {
        this.nodeType = 1;
        this.tagName = tagName.toUpperCase();
        this.attrs = Object.assign({}, attrs);
        this.children = [];
        this.parentNode = null;
        this.store = {};
        this.style = {};
    }
    get classes() { return String(this.attrs.class || '').split(/\s+/).filter(Boolean); }
    append(...els) { els.forEach((el) => { el.parentNode = this; this.children.push(el); }); return this; }
    all(found = []) { this.children.forEach((c) => { found.push(c); c.all(found); }); return found; }
}

// tag, .class, [attr], [attr="value"], :not(...), and lists with ","
function matchesOne(el, selector) {
    let rest = selector.trim();
    const not = [];
    rest = rest.replace(/:not\(([^)]*)\)/g, (all, inner) => { not.push(inner); return ''; });
    if (not.some((inner) => matchesOne(el, inner))) {
        return false;
    }
    const tag = (rest.match(/^[a-zA-Z]+/) || [''])[0];
    if (tag && el.tagName !== tag.toUpperCase()) {
        return false;
    }
    rest = rest.slice(tag.length);
    const parts = rest.match(/\.[\w-]+|\[[^\]]+\]/g) || [];
    assert.equal(parts.join(''), rest, 'a selector the stand-in knows: ' + selector);
    return parts.every((part) => {
        if (part[0] === '.') {
            return el.classes.includes(part.slice(1));
        }
        const m = part.slice(1, -1).match(/^([\w-]+)(?:="?([^"]*)"?)?$/);
        return m[1] in el.attrs && (m[2] === undefined || String(el.attrs[m[1]]) === m[2]);
    });
}
const matches = (el, selector) => selector.split(',').some((one) => matchesOne(el, one));

function load({ datetimepicker = true, flatpickr = true } = {}) {
    const body = new El('body');
    const documentEl = { nodeType: 9, documentElement: { lang: 'ja', classList: { add() {}, remove() {} } }, addEventListener() {} };
    const handlers = [];
    const made = { flatpickr: 0, datetimepicker: 0 };

    class JQ {
        constructor(els) { this.els = els; this.length = els.length; els.forEach((el, i) => { this[i] = el; }); }
        each(fn) { this.els.forEach((el, i) => fn.call(el, i, el)); return this; }
        get(i) { return i === undefined ? this.els.slice() : this.els[i]; }
        first() { return new JQ(this.els.slice(0, 1)); }
        is(selector) { return this.els.some((el) => el.nodeType === 1 && matches(el, selector)); }
        find(selector) { return new JQ([...new Set(this.els.flatMap((el) => (el.all ? el.all() : []).filter((c) => matches(c, selector))))]); }
        closest(selector) {
            const found = [];
            this.els.forEach((el) => {
                for (let cur = el; cur && cur.nodeType === 1; cur = cur.parentNode) {
                    if (matches(cur, selector)) { found.push(cur); break; }
                }
            });
            return new JQ([...new Set(found)]);
        }
        parent() { return new JQ([...new Set(this.els.map((el) => el.parentNode).filter(Boolean))]); }
        filter(fn) { return new JQ(this.els.filter((el, i) => fn.call(el, i, el))); }
        map(fn) { return new JQ(this.els.map((el, i) => fn.call(el, i, el))); }
        not(selector) { return new JQ(this.els.filter((el) => !matches(el, selector))); }
        data(key, value) {
            if (value === undefined) { return this.els.length ? this.els[0].store[key] : undefined; }
            this.els.forEach((el) => { el.store[key] = value; });
            return this;
        }
        addClass(name) { this.els.forEach((el) => { if (!el.classes.includes(name)) { el.attrs.class = el.classes.concat(name).join(' '); } }); return this; }
        css(name, value) {
            if (value === undefined && typeof name === 'string') { return this.els.length ? (this.els[0].style[name] || 'static') : undefined; }
            this.els.forEach((el) => { el.style[name] = value; });
            return this;
        }
        off() { return this; }
        on(events, selector, fn) {
            if (typeof selector === 'function') { fn = selector; selector = null; }
            if (typeof fn === 'function') { handlers.push({ events, selector, fn }); }
            return this;
        }
    }
    const $ = (arg) => {
        if (typeof arg === 'string') { return new JQ(body.all().filter((el) => matches(el, arg))); }
        if (arg instanceof JQ) { return arg; }
        if (Array.isArray(arg)) { return new JQ(arg); }
        if (arg && (arg.nodeType === 1 || arg.nodeType === 9)) { return new JQ([arg]); }
        return new JQ([]);
    };
    $.fn = JQ.prototype;
    if (datetimepicker) {
        // bootstrap-datetimepicker 4.17: one instance for an element, kept in data('DateTimePicker')
        $.fn.datetimepicker = function (options) {
            this.els.forEach((el) => {
                if (!el.store.DateTimePicker) {
                    made.datetimepicker++;
                    el.store.DateTimePicker = { options, shown: 0, show() { this.shown++; } };
                }
            });
            return this;
        };
    }

    const context = { $, jQuery: $, console, document: documentEl, setTimeout: () => 0, clearTimeout: () => {} };
    context.window = context;
    if (flatpickr) {
        context.flatpickr = (input, config) => { made.flatpickr++; input._flatpickr = { config, destroy() {} }; return input._flatpickr; };
        context.flatpickr.l10ns = { ja: {} };
    }
    vm.createContext(context);
    const CommonEvent = vm.runInContext(source + '\n;Exment.CommonEvent;', context, { filename: file });

    // a date column of a form, as admin-core 2.1.5 writes it (form/input.blade.php; Date::render() puts
    // the calendar icon before the input; Exment adds data-column_type)
    const adminDateField = (name = 'value_day') => {
        const input = new El('input', { type: 'text', name, class: 'form-control ' + name, 'data-column_type': 'date', autocomplete: 'off' });
        const group = new El('div', { class: 'input-group' }).append(
            new El('span', { class: 'input-group-addon d-flex align-items-center justify-content-center' }).append(new El('i', { class: 'fa fa-calendar fa-fw' })),
            input
        );
        const field = new El('div', { class: 'form-group row' }).append(new El('div', { class: 'col-md-8' }).append(group));
        return { field, group, input };
    };
    // the script of the field: $('.value_day').parent().datetimepicker({...})
    const adminScript = (name = 'value_day') => $('.' + name).parent().datetimepicker({ format: 'YYYY-MM-DD', locale: 'ja', allowInputToggle: true, weekNumbers: true });
    // a click on a date input: the handlers Exment put on the document for it
    const click = (input) => handlers.filter((h) => /(^|\s)click/.test(h.events) && h.selector && matches(input, h.selector)).forEach((h) => h.fn.call(input, { type: 'click' }));
    // the pickers of an input: a flatpickr on it, a datetimepicker on it or on its input-group
    const pickers = (input) => {
        const group = input.parentNode && matches(input.parentNode, '.input-group') ? input.parentNode : null;
        return (input._flatpickr ? 1 : 0) + (input.store.DateTimePicker ? 1 : 0) + (group && group.store.DateTimePicker ? 1 : 0);
    };
    return { CommonEvent, body, made, adminDateField, adminScript, click, pickers, El };
}

test('a date field of admin-core 2.1.x keeps the picker of the field: no flatpickr from Exment', () => {
    const page = load();
    const date = page.adminDateField();
    page.body.append(date.field);
    page.adminScript();

    page.CommonEvent.addFieldEvent();
    page.CommonEvent.addFieldEvent();

    assert.equal(date.input._flatpickr, undefined);
    assert.equal(page.made.flatpickr, 0);
    assert.equal(page.pickers(date.input), 1);
    // the one of the field, with its options (week numbers), not one made by Exment
    assert.equal(page.made.datetimepicker, 1);
    assert.equal(date.group.store.DateTimePicker.options.weekNumbers, true);
});

test('Exment runs before the script of the field: still one picker, the one of the field', () => {
    const page = load();
    const date = page.adminDateField();
    page.body.append(date.field);

    page.CommonEvent.addFieldEvent();
    assert.equal(page.pickers(date.input), 0);
    page.adminScript();

    assert.equal(page.made.flatpickr, 0);
    assert.equal(page.made.datetimepicker, 1);
    assert.equal(page.pickers(date.input), 1);
    assert.equal(date.group.store.DateTimePicker.options.weekNumbers, true);
});

test('an input Exment writes itself ([data-add-date]) gets flatpickr, once', () => {
    const page = load();
    // resources/views/workflow/beginning.blade.php
    const input = new page.El('input', { type: 'text', 'data-add-date': '', name: 'active_start_date', class: 'form-control w-100' });
    page.body.append(new page.El('div', { class: 'col-sm-2' }).append(input));

    page.CommonEvent.addFieldEvent();
    page.CommonEvent.addFieldEvent();
    page.click(input);

    assert.equal(page.made.flatpickr, 1);
    assert.equal(input._flatpickr.config.dateFormat, 'Y-m-d');
    assert.equal(page.made.datetimepicker, 0);
    assert.equal(page.pickers(input), 1);
});

test('a page with both: each input has one picker', () => {
    const page = load();
    const own = new page.El('input', { type: 'text', 'data-add-date': '', class: 'form-control' });
    const a = page.adminDateField('value_from');
    const b = page.adminDateField('value_to');
    page.body.append(own, a.field, b.field);
    page.adminScript('value_from');
    page.adminScript('value_to');

    page.CommonEvent.addFieldEvent();
    [own, a.input, b.input].forEach((input) => page.click(input));

    assert.deepEqual([own, a.input, b.input].map(page.pickers), [1, 1, 1]);
    assert.deepEqual(page.made, { flatpickr: 1, datetimepicker: 2 });
});

test('a row added to a child table has the picker the rows already there have', () => {
    const page = load();
    const tbody = new page.El('tbody', { class: 'has-many-table-child-forms' });
    page.body.append(new page.El('div', { class: 'table-responsive' }).append(new page.El('table').append(tbody)));
    const row = () => {
        const date = page.adminDateField('child_value_day');
        tbody.append(new page.El('tr', { class: 'has-many-table-child-form' }).append(new page.El('td').append(date.field)));
        return date;
    };
    const first = row();
    page.adminScript('child_value_day');
    page.CommonEvent.addFieldEvent();

    // "New": the template is appended and its script runs again (HasMany::setupScriptForTableView())
    const added = row();
    page.adminScript('child_value_day');
    page.click(added.input);
    // a row whose script did not run (no picker yet): the click gives it the same kind of picker
    const late = row();
    page.click(late.input);

    assert.equal(page.made.flatpickr, 0);
    assert.deepEqual([first.input, added.input, late.input].map(page.pickers), [1, 1, 1]);
    [first, added, late].forEach((date) => assert.equal(date.input._flatpickr, undefined));
    assert.ok(first.group.store.DateTimePicker && added.group.store.DateTimePicker);
    assert.ok(late.input.store.DateTimePicker);
});

test('the "X days" number input of a date column is no date input', () => {
    const page = load();
    // a Number field that inherits data-column_type="date": no calendar icon
    const input = new page.El('input', { type: 'text', 'data-column_type': 'date', 'data-day-count': '1', class: 'form-control' });
    page.body.append(new page.El('div', { class: 'input-group' }).append(input));

    page.CommonEvent.addFieldEvent();
    page.click(input);

    assert.equal(page.pickers(input), 0);
    assert.deepEqual(page.made, { flatpickr: 0, datetimepicker: 0 });
});

test('an admin-core without the old datetimepicker: the date inputs get flatpickr, as before', () => {
    const page = load({ datetimepicker: false });
    const date = page.adminDateField();
    const own = new page.El('input', { type: 'text', 'data-add-date': '', class: 'form-control' });
    page.body.append(date.field, own);

    page.CommonEvent.addFieldEvent();
    page.CommonEvent.addFieldEvent();

    assert.equal(page.made.flatpickr, 2);
    assert.deepEqual([date.input, own].map(page.pickers), [1, 1]);
});

test('no flatpickr at all: the old datetimepicker for both kinds of input, as before', () => {
    const page = load({ flatpickr: false });
    const date = page.adminDateField();
    const own = new page.El('input', { type: 'text', 'data-add-date': '', class: 'form-control' });
    page.body.append(date.field, own);
    page.adminScript();

    page.CommonEvent.addFieldEvent();

    assert.deepEqual([date.input, own].map(page.pickers), [1, 1]);
    assert.ok(own.store.DateTimePicker);
});
