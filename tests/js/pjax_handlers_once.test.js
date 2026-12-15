// Page changes by PJAX and the handlers on the document (public/vendor/exment/js/numberformat.js,
// common_all.js, common.js), without a browser:
// node --test tests/js
// After every page change CommonEvent.AddEvent() runs again and calls $.numberformat(). It used to run
// twice per page change (common_all.js and common.js both called it on 'pjax:complete'), and each
// $.numberformat() added its four handlers to the document once more: 8 more per page, and a change
// of a number input ran the formatting once per handler. The scripts run here with a small stand-in
// of the page and of jQuery (events on the document with a selector, like jQuery's delegated ones).
'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const dir = path.join(__dirname, '..', '..', 'public', 'vendor', 'exment', 'js');
const read = (name) => fs.readFileSync(path.join(dir, name), 'utf8');

// the selector AddEvent() gives to $.numberformat(), taken from common.js itself
const SELECTOR = (/\$\.numberformat\('([^']+)'\)/.exec(read('common.js')) || [])[1];

// ---- a stand-in of the page -------------------------------------------------------------------
class El {
    constructor(tagName, attrs = {}) {
        this.nodeType = 1;
        this.tagName = tagName.toUpperCase();
        this.attrs = attrs;
        this.value = attrs.value === undefined ? '' : attrs.value;
        this.style = {};
        this.children = [];
        this.parentNode = null;
    }
    append(el) { el.parentNode = this; this.children.push(el); return el; }
    empty() { this.children.forEach((c) => { c.parentNode = null; }); this.children = []; }
    all(found = []) { this.children.forEach((c) => { found.push(c); c.all(found); }); return found; }
}

// the selectors of numberformat.js: a tag, [attribute], .class and :not(.class) / :not(".class")
function matches(el, selector) {
    const m = /^([a-z]*)((?:\[[a-z_]+\])*)((?:\.[\w-]+)*)(?::not\("?\.([\w-]+)"?\))?$/i.exec(selector);
    assert.ok(m, 'a selector the stand-in knows: ' + selector);
    const classes = String(el.attrs.class || '').split(/\s+/);
    return (!m[1] || el.tagName === m[1].toUpperCase())
        && (m[2].match(/[a-z_]+/gi) || []).every((a) => el.attrs[a] !== undefined)
        && (m[3].match(/[\w-]+/g) || []).every((c) => classes.includes(c))
        && (!m[4] || !classes.includes(m[4]));
}

// ---- a stand-in of jQuery: what numberformat.js uses -----------------------------------------
function page() {
    const document = new El('#document');
    document.nodeType = 9;
    const events = {};   // the handlers on the document, per event type (jQuery._data(document, 'events'))
    const calls = { css: 0, find: 0 };
    // a handler with a selector for 'focus' / 'blur' is kept as 'focusin' / 'focusout' (they bubble), like jQuery does
    const typeOf = (type, selector) => (selector ? ({ focus: 'focusin', blur: 'focusout' })[type] || type : type);

    class Q {
        constructor(els) { this.els = els; this.length = els.length; }
        on(type, selector, data, fn) {
            assert.deepEqual(this.els, [document], 'the handlers of numberformat.js are on the document');
            (events[typeOf(type, selector)] = events[typeOf(type, selector)] || []).push({ selector, fn });
            return this;
        }
        trigger(type) {
            this.els.forEach((target) => {
                // from the element up to the document: the handlers whose selector matches, in the order they were set
                for (let cur = target; cur && cur !== document; cur = cur.parentNode) {
                    (events[type] || []).slice().forEach((h) => {
                        if (h.selector && matches(cur, h.selector)) {
                            h.fn.call(cur, { type, target });
                        }
                    });
                }
                (events[type] || []).slice().forEach((h) => { if (!h.selector) { h.fn.call(document, { type, target }); } });
            });
            return this;
        }
        change() { return this.trigger('change'); }
        each(fn) { this.els.forEach((el, i) => fn.call(el, i, el)); return this; }
        find(selector) { calls.find++; return new Q(this.els.flatMap((el) => el.all().filter((c) => matches(c, selector)))); }
        filter(selector) { return new Q(this.els.filter((el) => matches(el, selector))); }
        prop(name) { return this.els[0] ? !!this.els[0].attrs[name] : undefined; }
        val(value) {
            if (value === undefined) {
                return this.els[0] ? this.els[0].value : undefined;
            }
            this.els.forEach((el) => { el.value = value === null ? '' : String(value); });
            return this;
        }
        css(style) { calls.css++; this.els.forEach((el) => Object.assign(el.style, style)); return this; }
    }
    const $ = (target) => new Q(typeof target === 'string' ? document.all().filter((el) => matches(el, target)) : [target]);
    $.extend = Object.assign;

    const context = { $, jQuery: $, document, console };
    context.window = context;
    vm.createContext(context);
    vm.runInContext(read('numberformat.js'), context, { filename: path.join(dir, 'numberformat.js') });

    const container = document.append(new El('div', { id: 'pjax-container' }));
    // PJAX: the content of the container is replaced, then AddEvent() runs ('pjax:complete') and calls $.numberformat()
    const open = (value = '1234567') => {
        container.empty();
        const form = container.append(new El('form'));
        const fields = {
            form,
            number: form.append(new El('input', { number_format: '1', value })),
            off: form.append(new El('input', { number_format: '1', class: 'form-control disableNumberFormat', value })),
            text: form.append(new El('input', { value })),
        };
        $.numberformat(SELECTOR);
        return fields;
    };
    const count = () => Object.fromEntries(Object.keys(events).sort().map((type) => [type, events[type].length]));
    return { $, open, count, calls };
}

test('AddEvent() gives $.numberformat() the selector of the number inputs', () => {
    assert.equal(SELECTOR, '[number_format]:not(".disableNumberFormat")');
});

test('the handlers on the document stay the same however many pages are opened', () => {
    const p = page();
    p.open();
    const first = p.count();
    assert.deepEqual(first, { change: 1, focusin: 1, focusout: 1, submit: 1 });
    let fields;
    for (let i = 0; i < 50; i++) {
        fields = p.open();
    }
    // before: 4 more per call (8 per page change, as AddEvent() ran twice): 101 each after 50 pages
    assert.deepEqual(p.count(), first);
    // every new page is still set up: the value of a number input gets its commas, the others stay
    assert.equal(fields.number.value, '1,234,567');
    assert.equal(fields.off.value, '1234567');
    assert.equal(fields.text.value, '1234567');
});

test('a number input is formatted once per change, also after many pages', () => {
    const p = page();
    let fields;
    for (let i = 0; i < 51; i++) {
        fields = p.open('');
    }
    const $number = p.$(fields.number);

    $number.val('7654321.5');
    p.calls.css = 0;
    $number.trigger('change');
    assert.equal(p.calls.css, 1, 'the change handler ran once');
    assert.equal(fields.number.value, '7,654,321.5');
    assert.equal(fields.number.style.textAlign, 'left');

    // focus: the commas leave; blur: they come back
    $number.trigger('focusin');
    assert.equal(fields.number.value, '7654321.5');
    $number.trigger('focusout');
    assert.equal(fields.number.value, '7,654,321.5');

    // submit: the value is sent without commas; the inputs of the form are looked through once
    p.calls.find = 0;
    p.$(fields.form).trigger('submit');
    assert.equal(p.calls.find, 1, 'the submit handler ran once');
    assert.equal(fields.number.value, '7654321.5');

    // an input that is not a number input, or is switched off, is left alone
    p.$(fields.off).val('1000').trigger('change');
    p.$(fields.text).val('1000').trigger('change');
    assert.equal(fields.off.value, '1000');
    assert.equal(fields.text.value, '1000');
    // a readonly number input is not reformatted by a change
    fields.number.attrs.readonly = true;
    $number.val('2000').trigger('change');
    assert.equal(fields.number.value, '2000');
});

test('another selector, or other options, get their own handlers, once', () => {
    const p = page();
    p.open();
    p.$.numberformat('.amount');
    p.$.numberformat('.amount');
    assert.deepEqual(p.count(), { change: 2, focusin: 2, focusout: 2, submit: 2 });
    p.$.numberformat('.amount', { separator: ' ' });
    p.$.numberformat('.amount', { separator: ' ' });
    assert.deepEqual(p.count(), { change: 3, focusin: 3, focusout: 3, submit: 3 });
});

// ---- 'pjax:complete' -> CommonEvent.AddEvent(), once -------------------------------------------
// common_all.js and common.js with a jQuery that answers itself and keeps the handlers given to on()
function scripts(names) {
    const handlers = {};
    const chain = new Proxy(function () {}, {
        get: (target, name) => {
            if (name === 'on') {
                return (event, ...rest) => {
                    const fn = rest[rest.length - 1];
                    if (typeof fn === 'function') {
                        String(event).split(/\s+/).forEach((type) => (handlers[type] = handlers[type] || []).push(fn));
                    }
                    return chain;
                };
            }
            if (name === 'length') {
                return 0;
            }
            return name === Symbol.toPrimitive ? () => '' : chain;
        },
        apply: () => chain,
    });
    const $ = () => chain;
    $.data = () => undefined;
    const context = { $, jQuery: $, console, setTimeout: () => 0, clearTimeout: () => {}, document: { addEventListener: () => {} } };
    context.window = context;
    vm.createContext(context);
    names.forEach((name) => vm.runInContext(read(name), context, { filename: path.join(dir, name) }));
    // the last statement of a script is its value (a "var" of the script is not on the context in every node)
    const Exment = vm.runInContext('Exment;', context);
    return { Exment, handlers };
}

test('a page change by PJAX runs CommonEvent.AddEvent() once', () => {
    // the order of the admin pages (Middleware\Bootstrap): common_all.js, then common.js
    const p = scripts(['common_all.js', 'common.js']);
    let calls = 0;
    p.Exment.CommonEvent.AddEvent = () => { calls++; };
    p.Exment.CommonAllEvent.AddEventOnce();
    p.Exment.CommonEvent.AddEventOnce();

    for (let i = 1; i <= 50; i++) {
        (p.handlers['pjax:complete'] || []).forEach((fn) => fn({ target: {} }));
        assert.equal(calls, i);
    }
});

test('the pages with common_all.js only (login, install) have no handler that needs common.js', () => {
    const p = scripts(['common_all.js']);
    p.Exment.CommonAllEvent.AddEventOnce();
    assert.equal(p.Exment.CommonEvent, undefined);
    assert.equal((p.handlers['pjax:complete'] || []).length, 0);
});
