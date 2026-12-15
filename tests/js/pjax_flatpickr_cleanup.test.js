// Page change with date pickers (public/vendor/exment/js/common.js), without a browser:
// node --test tests/js
// flatpickr puts the calendar of an input in <body> and listens on the document and the window for
// each input; only destroy() of the picker removes them. Before PJAX replaces the page, the pickers
// of the inputs in it are destroyed, so the calendars and listeners of the old pages do not pile up.
// The script runs here with a small stand-in of the page, of jQuery and of flatpickr (the calendar
// in <body>, three listeners, destroy() as in flatpickr 4.6.13: flatpickr itself is not in this
// repository, it comes with exment-admin-core).
'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const file = path.join(__dirname, '..', '..', 'public', 'vendor', 'exment', 'js', 'common.js');
const source = fs.readFileSync(file, 'utf8');

class El {
    constructor(tagName = 'div', className = '') {
        this.nodeType = 1;
        this.tagName = tagName.toUpperCase();
        this.className = className;
        this.children = [];
        this.parentNode = null;
    }
    appendChild(el) { el.parentNode = this; this.children.push(el); return el; }
    removeChild(el) { this.children = this.children.filter((c) => c !== el); el.parentNode = null; return el; }
    // PJAX: container.html(...) - the old elements leave, nothing else is told to anybody
    replaceChildren(...els) { this.children.forEach((c) => { c.parentNode = null; }); this.children = []; els.forEach((el) => this.appendChild(el)); }
    all(found = []) { this.children.forEach((c) => { found.push(c); c.all(found); }); return found; }
    querySelectorAll(selector) {
        if (selector === 'input') {
            return this.all().filter((c) => c.tagName === 'INPUT');
        }
        assert.equal(selector, '.ui-autocomplete-input');
        return [];
    }
    count(className) { return this.all().filter((c) => c.className.split(/\s+/).includes(className)).length; }
}

function load() {
    const handlers = {};
    // every other call of jQuery answers itself (nothing found, nothing done)
    const chain = new Proxy(function () {}, {
        get: (target, name) => {
            if (name === 'on') {
                return (event, fn) => { if (typeof fn === 'function') { (handlers[event] = handlers[event] || []).push(fn); } return chain; };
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
    // the last statement of a script is its value: the class (a "var" of the script is not on the context in every node)
    const CommonEvent = vm.runInContext(source + '\n;Exment.CommonEvent;', context, { filename: file });

    const body = new El('body');
    const listeners = { document: 0, window: 0 };
    // what flatpickr(input) leaves outside the input: a calendar in <body>, and listeners on the
    // document (mousedown, focus) and the window (resize); destroy() takes them away
    const flatpickr = (input) => {
        const calendar = body.appendChild(new El('div', 'flatpickr-calendar'));
        listeners.document += 2;
        listeners.window += 1;
        const picker = {
            destroyed: 0,
            // open() and a click on a day: the value of the input is set (a destroyed picker does nothing)
            pick(value) { if (calendar.parentNode) { input.value = value; } },
            destroy() {
                picker.destroyed++;
                if (calendar.parentNode) {
                    calendar.parentNode.removeChild(calendar);
                    listeners.document -= 2;
                    listeners.window -= 1;
                }
            },
        };
        input._flatpickr = picker;
        return picker;
    };
    // a page of K date inputs, in rows
    const fill = (container, k) => {
        const row = new El('div', 'has-many-form');
        const inputs = [];
        for (let i = 0; i < k; i++) {
            inputs.push((i % 2 ? row : container).appendChild(new El('input', 'form-control')));
        }
        container.appendChild(row);
        inputs.forEach((input) => flatpickr(input));
        return inputs;
    };
    return { CommonEvent, handlers, body, listeners, flatpickr, fill };
}

test('the pickers of the inputs in the container are destroyed; the others stay', () => {
    const page = load();
    const container = page.body.appendChild(new El());
    const inside = page.fill(container, 5).map((input) => input._flatpickr);
    const outside = page.body.appendChild(new El('input'));
    page.flatpickr(outside);
    assert.equal(page.body.count('flatpickr-calendar'), 6);

    assert.equal(page.CommonEvent.destroyFlatpickrs(container), 5);
    inside.forEach((picker) => assert.equal(picker.destroyed, 1));
    assert.equal(outside._flatpickr.destroyed, 0);
    assert.equal(page.body.count('flatpickr-calendar'), 1);
    assert.deepEqual(page.listeners, { document: 2, window: 1 });
    // the inputs have no picker any more: a second call finds nothing left to destroy
    container.querySelectorAll('input').forEach((input) => assert.equal(input._flatpickr, undefined));
    assert.equal(page.CommonEvent.destroyFlatpickrs(container), 0);
    inside.forEach((picker) => assert.equal(picker.destroyed, 1));
});

test('an input without a picker, a picker that fails, or nothing to look in', () => {
    const page = load();
    const container = page.body.appendChild(new El());
    container.appendChild(new El('input'));
    const odd = container.appendChild(new El('input'));
    odd._flatpickr = { something: 'else' };
    const broken = container.appendChild(new El('input'));
    broken._flatpickr = { destroy() { throw new Error('destroy failed'); } };
    const [good] = page.fill(container, 1);
    const picker = good._flatpickr;
    // not an input: left alone (flatpickr is put on inputs)
    const div = container.appendChild(new El('div'));
    div._flatpickr = { destroy() { throw new Error('not looked at'); } };

    // the one that fails does not stop the one after it
    assert.equal(page.CommonEvent.destroyFlatpickrs(container), 2);
    assert.equal(picker.destroyed, 1);
    assert.deepEqual(odd._flatpickr, { something: 'else' });
    assert.equal(page.CommonEvent.destroyFlatpickrs(null), 0);
    assert.equal(page.CommonEvent.destroyFlatpickrs({ nodeType: 9 }), 0);
});

test('K date inputs, M page changes: the calendars in <body> are those of the page shown', () => {
    const K = 30;
    const M = 20;
    const page = load();
    page.CommonEvent.AddEventOnce();
    const container = page.body.appendChild(new El());
    const outside = page.body.appendChild(new El('input'));
    page.flatpickr(outside);
    let inputs = page.fill(container, K);

    assert.equal((page.handlers['pjax:beforeReplace'] || []).length, 1);
    for (let i = 0; i < M; i++) {
        // as jquery.pjax does: 'pjax:beforeReplace' on the container, then the new content, then its pickers
        page.handlers['pjax:beforeReplace'].forEach((fn) => fn({ target: container }));
        container.replaceChildren();
        inputs = page.fill(container, K);
        // not K x (pages opened): without the cleanup it is K more with every page
        assert.equal(page.body.count('flatpickr-calendar'), K + 1);
        assert.deepEqual(page.listeners, { document: 2 * (K + 1), window: K + 1 });
    }

    // the picker outside the container was never touched, and still works
    assert.equal(outside._flatpickr.destroyed, 0);
    outside._flatpickr.pick('2026-12-16');
    assert.equal(outside.value, '2026-12-16');
    // the pickers of the page shown now are alive: a day picked sets the value
    inputs.forEach((input) => {
        assert.equal(input._flatpickr.destroyed, 0);
        input._flatpickr.pick('2026-12-17');
        assert.equal(input.value, '2026-12-17');
    });
});

test('without the cleanup the stand-in piles up like the page did (the test can fail)', () => {
    const K = 30;
    const M = 20;
    const page = load();
    const container = page.body.appendChild(new El());
    page.fill(container, K);
    for (let i = 0; i < M; i++) {
        container.replaceChildren();
        page.fill(container, K);
    }
    assert.equal(page.body.count('flatpickr-calendar'), K * (M + 1));
    assert.deepEqual(page.listeners, { document: 2 * K * (M + 1), window: K * (M + 1) });
});
