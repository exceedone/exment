// Many YES/NO switches on one page (public/vendor/exment/js/switch_init.js), without a browser:
//   cd tests/js && npm ci && cd ../.. && node --test tests/js/*.test.js
// The real jQuery and the real bootstrap-switch (fixtures/bootstrap-switch.min.js: the file admin-core
// ships, byte for byte) run in jsdom. jsdom has no layout, so a small stand-in gives every element a
// width (from its text, its size class and its inline width) and counts each read that makes a
// browser lay out the page. The same page is built twice, with the library alone and with
// switch_init.js, and the two are compared: the same HTML (elements, classes, inline widths and
// margin), the same numbers in the switch objects, and far fewer reads.
'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

let JSDOM;
try {
    ({ JSDOM } = require('jsdom'));
}
catch (e) {
    throw new Error('tests/js/switch_init.test.js needs jsdom and jquery: run "npm ci" in tests/js first');
}

const read = (...parts) => fs.readFileSync(path.join(__dirname, ...parts), 'utf8');
const jquerySource = fs.readFileSync(require.resolve('jquery/dist/jquery.js'), 'utf8');
const switchSource = read('fixtures', 'bootstrap-switch.min.js');
const initSource = read('..', '..', 'public', 'vendor', 'exment', 'js', 'switch_init.js');

// the rules of bootstrap-switch.min.css that make the size
const css = `
.bootstrap-switch{display:inline-block;border:1px solid #ccc}
.bootstrap-switch .bootstrap-switch-handle-off,.bootstrap-switch .bootstrap-switch-handle-on,.bootstrap-switch .bootstrap-switch-label{box-sizing:border-box;display:inline-block;padding-left:12px;padding-right:12px}
.bootstrap-switch.bootstrap-switch-mini .bootstrap-switch-handle-off,.bootstrap-switch.bootstrap-switch-mini .bootstrap-switch-handle-on,.bootstrap-switch.bootstrap-switch-mini .bootstrap-switch-label{padding-left:5px;padding-right:5px}
.bootstrap-switch.bootstrap-switch-small .bootstrap-switch-handle-off,.bootstrap-switch.bootstrap-switch-small .bootstrap-switch-handle-on,.bootstrap-switch.bootstrap-switch-small .bootstrap-switch-label{padding-left:10px;padding-right:10px}
.bootstrap-switch.bootstrap-switch-large .bootstrap-switch-handle-off,.bootstrap-switch.bootstrap-switch-large .bootstrap-switch-handle-on,.bootstrap-switch.bootstrap-switch-large .bootstrap-switch-label{padding-left:16px;padding-right:16px}
`;
const sizes = { mini: [5, 6.25], small: [10, 6.25], large: [16, 9.5], normal: [12, 7.25] };

/**
 * A page: jsdom, timers by hand, the stand-in of the layout, jQuery, the library and (patched) switch_init.js.
 */
function page(patched, order) {
    const dom = new JSDOM('<!DOCTYPE html><html><head><style>' + css + '</style></head><body><div id="pjax-container"></div></body></html>', { runScripts: 'outside-only' });
    const window = dom.window;
    const document = window.document;

    // timers by hand
    const timers = new Map();
    let now = 0;
    let nextId = 1;
    const add = (fn, delay, repeat) => {
        timers.set(nextId, { fn, delay: Math.max(1, delay || 0), repeat, at: now + Math.max(1, delay || 0) });
        return nextId++;
    };
    window.setTimeout = (fn, delay) => add(fn, delay, false);
    window.setInterval = (fn, delay) => add(fn, delay, true);
    window.clearTimeout = window.clearInterval = (id) => { timers.delete(id); };
    const tick = async (ms) => {
        const end = now + ms;
        for (;;) {
            let id = null;
            for (const [key, timer] of timers) {
                if (timer.at <= end && (id === null || timer.at < timers.get(id).at)) {
                    id = key;
                }
            }
            if (id === null) {
                break;
            }
            const timer = timers.get(id);
            now = timer.at;
            if (timer.repeat) {
                timer.at += timer.delay;
            }
            else {
                timers.delete(id);
            }
            timer.fn();
        }
        now = end;
        await Promise.resolve();
        await Promise.resolve();
    };
    const intervals = () => [...timers.values()].filter((timer) => timer.repeat).length;

    // the stand-in of the layout
    // layout: reads of a size or a position. forced: those of them that come after a change of the page, so the
    // browser has to lay out again before it can answer (a "Layout" in the profile). style: getComputedStyle calls.
    const reads = { layout: 0, forced: 0, style: 0 };
    const changes = new window.MutationObserver(() => {});
    changes.observe(document, { subtree: true, childList: true, attributes: true, characterData: true });
    const layoutRead = () => {
        reads.layout++;
        if (changes.takeRecords().length > 0) {
            reads.forced++;
        }
    };
    const rendered = (el) => {
        if (!document.documentElement.contains(el)) {
            return false;
        }
        for (let node = el; node && node.nodeType === 1; node = node.parentNode) {
            if (node.style.display === 'none') {
                return false;
            }
        }
        return true;
    };
    const widthOf = (el) => {
        const inline = el.style.width;
        if (/%$/.test(inline)) {
            return widthOf(el.parentNode) * parseFloat(inline) / 100;
        }
        if (inline !== '' && !isNaN(parseFloat(inline))) {
            return parseFloat(inline);
        }
        const wrapper = el.closest('.bootstrap-switch');
        if (wrapper && el.nodeName === 'SPAN') {
            const size = (/bootstrap-switch-(mini|small|large)/.exec(wrapper.className) || [null, 'normal'])[1];
            // the width of the text, and the padding (box-sizing: border-box)
            return el.textContent.length * sizes[size][1] + 2 * sizes[size][0];
        }
        return 100;
    };
    const proto = window.HTMLElement.prototype;
    Object.defineProperty(proto, 'offsetWidth', { get() { layoutRead(); return rendered(this) ? Math.round(widthOf(this)) : 0; } });
    Object.defineProperty(proto, 'offsetHeight', { get() { layoutRead(); return rendered(this) ? 20 : 0; } });
    const rect = (el) => ({ top: 0, left: 0, right: widthOf(el), bottom: 20, width: widthOf(el), height: 20 });
    proto.getClientRects = function () { layoutRead(); return rendered(this) ? [rect(this)] : []; };
    proto.getBoundingClientRect = function () { layoutRead(); return rendered(this) ? rect(this) : { top: 0, left: 0, right: 0, bottom: 0, width: 0, height: 0 }; };
    const realComputed = window.getComputedStyle.bind(window);
    const layoutProps = /^(width|height|top|left|right|bottom|margin.*)$/i;
    window.getComputedStyle = (el, pseudo) => {
        reads.style++;
        const real = realComputed(el, pseudo);
        const value = (name) => {
            if (layoutProps.test(name)) {
                layoutRead();
            }
            if (name === 'width') {
                return rendered(el) ? widthOf(el) + 'px' : 'auto';
            }
            return null;
        };
        return new Proxy(real, {
            get(target, name) {
                if (name === 'getPropertyValue') {
                    return (prop) => {
                        const own = value(String(prop));
                        return own === null ? target.getPropertyValue(prop) : own;
                    };
                }
                const own = typeof name === 'string' ? value(name) : null;
                if (own !== null) {
                    return own;
                }
                const result = target[name];
                return typeof result === 'function' ? result.bind(target) : result;
            },
        });
    };

    window.eval(jquerySource);
    const scripts = order || (patched ? ['switch', 'init'] : ['switch']);
    const load = (name) => window.eval(name === 'switch' ? switchSource : initSource);
    scripts.forEach(load);
    const $ = window.jQuery;
    const container = document.getElementById('pjax-container');

    // the script of a switch field, as src/Form/Field/SwitchField.php writes it
    const events = { switchChange: 0, hiddenChange: 0 };
    const init = (selector, options) => {
        $(selector).bootstrapSwitch(Object.assign({
            size: 'small',
            onText: 'YES',
            offText: 'NO',
            onColor: 'primary',
            offColor: 'default',
            onSwitchChange: function (event, state) {
                events.switchChange++;
                $(event.target).closest('.bootstrap-switch').next().val(state ? '1' : '0').trigger('change');
            },
        }, options || {}));
    };
    $(document).on('change', 'input[type="hidden"]', () => { events.hiddenChange++; });

    return { window, document, $, container, tick, intervals, reads, init, events, load, resetReads: () => { changes.takeRecords(); reads.layout = 0; reads.forced = 0; reads.style = 0; } };
}

// a cell of a switch column, as resources/views/form/field/switchfield.blade.php writes it
function cell(column, row, attrs = '') {
    return '<td><div class="form-group"><div class="col-md-12">'
        + `<input type="checkbox" class="${column} la_checkbox" data-onvalue="1" data-offvalue="0" ${attrs}/>`
        + `<input type="hidden" class="${column}" name="child[${row}][${column}]" value="${/checked/.test(attrs) ? 1 : 0}"/>`
        + '</div></div></td>';
}

// a child table: rows x columns of YES/NO
function table(rows, columns, attrsOf = () => '') {
    let html = '<form><table class="table has-many-table"><tbody>';
    for (let r = 0; r < rows; r++) {
        html += '<tr class="has-many-table-row">';
        for (let c = 0; c < columns; c++) {
            html += cell('col' + c, r, attrsOf(r, c));
        }
        html += '</tr>';
    }
    return html + '</tbody></table></form>';
}

function build(patched, html, run) {
    const p = page(patched);
    p.container.innerHTML = html;
    p.resetReads();
    if (run) {
        run(p);
    }
    return p;
}

// the two numbers the library keeps in every switch object (as text: the arrays of a page are of another realm)
const numbers = (p) => JSON.stringify(p.$('input.la_checkbox').get().map((el) => {
    const sw = p.$(el).data('bootstrap-switch');
    return [sw._handleWidth, sw._labelWidth];
}));

for (const [rows, columns] of [[30, 5], [120, 5]]) {
    const count = rows * columns;
    test(`${count} switches in one table: the same page as the library makes, with a handful of reads`, async () => {
        const run = (p) => { for (let c = 0; c < columns; c++) { p.init('.col' + c + '.la_checkbox'); } };
        const attrs = (r, c) => ((r + c) % 3 === 0 ? 'checked' : '');
        const before = build(false, table(rows, columns, attrs), run);
        const after = build(true, table(rows, columns, attrs), run);
        const readsBefore = Object.assign({}, before.reads);
        const readsAfter = Object.assign({}, after.reads);
        console.log(`    ${count} switches: forced layouts ${readsBefore.forced} -> ${readsAfter.forced}, layout reads ${readsBefore.layout} -> ${readsAfter.layout}, getComputedStyle calls ${readsBefore.style} -> ${readsAfter.style}`);

        // the library alone: several reads for every switch, and 3 or more of them after a change of the page
        assert.ok(readsBefore.layout >= 5 * count, 'library: ' + readsBefore.layout);
        assert.ok(readsBefore.forced >= 3 * count, 'library: ' + readsBefore.forced);
        // with switch_init.js: the reads of one switch (the first), whatever the number of switches
        const one = build(false, table(1, 1), (p) => p.init('.col0.la_checkbox'));
        assert.ok(readsAfter.layout <= one.reads.layout + 1, `one switch ${one.reads.layout}, ${count} switches ${readsAfter.layout}`);
        assert.ok(readsAfter.forced <= one.reads.forced + 1, `one switch ${one.reads.forced}, ${count} switches ${readsAfter.forced}`);
        assert.ok(readsAfter.style <= one.reads.style + 1, `one switch ${one.reads.style}, ${count} switches ${readsAfter.style}`);

        // the same elements, classes, inline widths and margin, and the same numbers in the objects
        assert.equal(after.$('.bootstrap-switch').length, count);
        assert.equal(after.container.innerHTML, before.container.innerHTML);
        assert.equal(numbers(after), numbers(before));
        assert.match(after.container.innerHTML, /bootstrap-switch-handle-on bootstrap-switch-primary" style="width: \d/);

        // 50 ms later the library adds the class of the animation: the same again, and no timer is left
        await before.tick(60);
        await after.tick(60);
        assert.equal(after.container.innerHTML, before.container.innerHTML);
        assert.equal(after.$('.bootstrap-switch-animate').length, count);
        assert.equal(after.intervals(), 0);
    });
}

test('switches of other texts, sizes and states get their own measurement, each the same as the library', async () => {
    const html = '<form><table class="has-many-table"><tbody>'
        + [0, 1, 2, 3].map((r) => '<tr>'
            + cell('yes', r, r % 2 ? 'checked' : '')
            + cell('long', r, r === 1 ? 'disabled' : '')
            + cell('mini', r, r === 2 ? 'readonly' : '')
            + cell('big', r, r === 3 ? 'data-indeterminate="true"' : 'checked')
            + '</tr>').join('')
        + '</tbody></table>'
        // not in the table: the same texts, measured for the form
        + '<div class="form-group"><div class="col-md-8"><input type="checkbox" class="yes la_checkbox" checked/><input type="hidden" class="yes" value="1"/></div></div>'
        + '</form>';
    const run = (p) => {
        p.init('.yes.la_checkbox');
        p.init('.long.la_checkbox', { onText: 'Enabled now', offText: 'Off' });
        p.init('.mini.la_checkbox', { size: 'mini', onText: 'ON', offText: 'OFF' });
        p.init('.big.la_checkbox', { size: 'large', labelText: 'state', handleWidth: 70 });
    };
    const before = build(false, html, run);
    const after = build(true, html, run);
    assert.equal(after.container.innerHTML, before.container.innerHTML);
    assert.equal(numbers(after), numbers(before));
    // not one width for all: the four columns differ
    const widths = (p, column) => p.$('.' + column + '.la_checkbox').first().closest('.bootstrap-switch')[0].style.width;
    assert.equal(new Set(['yes', 'long', 'mini', 'big'].map((c) => widths(after, c))).size, 4);
    // 5 kinds (4 in the table, 1 in the form) are measured, 12 switches copy
    const one = build(false, table(1, 1), (p) => p.init('.col0.la_checkbox'));
    assert.ok(after.reads.layout <= 5 * (one.reads.layout + 2), String(after.reads.layout));
    assert.ok(before.reads.layout > 2 * after.reads.layout, `${before.reads.layout} / ${after.reads.layout}`);
    await before.tick(60);
    await after.tick(60);
    assert.equal(after.container.innerHTML, before.container.innerHTML);
});

test('a switch works as before: click, keyboard, disabled, readonly, indeterminate, methods', async () => {
    const html = table(3, 2, (r, c) => (r === 1 && c === 0 ? 'disabled' : r === 2 && c === 0 ? 'readonly' : r === 2 && c === 1 ? 'data-indeterminate="true"' : r === 0 && c === 1 ? 'checked' : ''));
    const run = (p) => { p.init('.col0.la_checkbox'); p.init('.col1.la_checkbox'); };
    const steps = async (p) => {
        const log = [];
        const $ = p.$;
        const input = (r, c) => $('tr').eq(r).find('input.col' + c + '.la_checkbox');
        const state = (r, c) => [input(r, c).bootstrapSwitch('state'), input(r, c).prop('checked'), input(r, c).closest('.bootstrap-switch').next().val(), input(r, c).closest('.bootstrap-switch').attr('class')];
        const note = (what) => { log.push([what, p.events.switchChange, p.events.hiddenChange, state(0, 0), state(0, 1), state(1, 0), state(2, 0), state(2, 1)]); };
        await p.tick(60);
        note('start');
        // a click on the visible half turns it
        input(0, 0).closest('.bootstrap-switch').find('.bootstrap-switch-handle-off')[0].click();
        note('click off-handle');
        assert.deepEqual(state(0, 0).slice(0, 3), [true, true, '1']);
        assert.deepEqual([p.events.switchChange, p.events.hiddenChange], [1, 1]);
        input(0, 0).closest('.bootstrap-switch').find('.bootstrap-switch-handle-on')[0].click();
        note('click on-handle');
        assert.deepEqual(state(0, 0).slice(0, 3), [false, false, '0']);
        assert.deepEqual([p.events.switchChange, p.events.hiddenChange], [2, 2]);
        // the label (the knob): press and release
        const label = input(0, 1).closest('.bootstrap-switch').find('.bootstrap-switch-label');
        label.trigger($.Event('mousedown', { pageX: 10 })).trigger($.Event('mouseup', { pageX: 10 }));
        note('knob');
        assert.deepEqual(state(0, 1).slice(0, 3), [false, false, '0']);
        // the keyboard: right = on, left = off
        input(0, 0).trigger($.Event('keydown', { which: 39 }));
        note('key right');
        assert.equal(state(0, 0)[0], true);
        input(0, 0).trigger($.Event('keydown', { which: 37 }));
        note('key left');
        assert.equal(state(0, 0)[0], false);
        // disabled and readonly do not turn
        const changes = p.events.switchChange;
        input(1, 0).closest('.bootstrap-switch').find('.bootstrap-switch-handle-off')[0].click();
        input(2, 0).closest('.bootstrap-switch').find('.bootstrap-switch-handle-off')[0].click();
        input(2, 0).trigger($.Event('keydown', { which: 39 }));
        note('disabled, readonly');
        assert.equal(p.events.switchChange, changes);
        assert.deepEqual([state(1, 0)[0], state(2, 0)[0]], [false, false]);
        // indeterminate: in the middle, a click settles it
        assert.match(state(2, 1)[3], /bootstrap-switch-indeterminate/);
        input(2, 1).closest('.bootstrap-switch').find('.bootstrap-switch-handle-off')[0].click();
        note('indeterminate click');
        assert.doesNotMatch(state(2, 1)[3], /bootstrap-switch-indeterminate/);
        // the methods Exment calls (common.ts, hasmany-copy.js)
        input(2, 0).bootstrapSwitch('toggleReadonly').bootstrapSwitch('state', true).bootstrapSwitch('toggleReadonly');
        input(1, 0).bootstrapSwitch('disabled', false);
        input(0, 1).bootstrapSwitch('state', true, true);
        note('methods');
        assert.deepEqual([state(2, 0)[0], state(0, 1)[0]], [true, true]);
        // the methods of the library that measure again
        input(0, 0).bootstrapSwitch('size', 'large');
        input(0, 1).bootstrapSwitch('onText', 'A much longer text');
        note('size, onText');
        // destroy and make again
        input(1, 1).bootstrapSwitch('destroy');
        p.init('.col1.la_checkbox');
        note('destroy, again');
        await p.tick(60);
        log.push(p.container.innerHTML);
        return log;
    };
    const before = await steps(build(false, html, run));
    const after = await steps(build(true, html, run));
    assert.deepEqual(after, before);
});

test('a new row of the child table: its switches are sized with no read; a new kind is measured', async () => {
    const run = (p) => { for (let c = 0; c < 5; c++) { p.init('.col' + c + '.la_checkbox'); } };
    const row = '<tr class="has-many-table-row">' + [0, 1, 2, 3, 4].map((c) => cell('col' + c, 'new_1', c === 1 ? 'checked' : '')).join('') + '</tr>';
    const addRow = (p) => {
        p.resetReads();
        // HasManyTable: append the template, then run the scripts of the fields again
        p.$('tbody').append(row);
        run(p);
        return Object.assign({}, p.reads);
    };
    const before = build(false, table(120, 5), run);
    const after = build(true, table(120, 5), run);
    const readsBefore = addRow(before);
    const readsAfter = addRow(after);
    console.log(`    one more row (5 switches) on 120 rows: forced layouts ${readsBefore.forced} -> ${readsAfter.forced}, layout reads ${readsBefore.layout} -> ${readsAfter.layout}, getComputedStyle calls ${readsBefore.style} -> ${readsAfter.style}`);
    assert.ok(readsBefore.forced >= 15);
    assert.deepEqual(readsAfter, { layout: 0, forced: 0, style: 0 });
    assert.equal(after.$('.bootstrap-switch').length, 605);
    assert.equal(after.container.innerHTML, before.container.innerHTML);
    assert.equal(numbers(after), numbers(before));

    // a row with a switch of another kind
    const other = (p) => {
        p.$('tbody').append('<tr>' + cell('other', 'new_2') + '</tr>');
        p.init('.other.la_checkbox', { onText: 'Approved', offText: 'Rejected' });
    };
    other(before);
    other(after);
    assert.equal(after.container.innerHTML, before.container.innerHTML);
    await before.tick(60);
    await after.tick(60);
    assert.equal(after.container.innerHTML, before.container.innerHTML);
});

test('switches in a hidden tab: one timer in place of one per switch, the right size when the tab is shown', async () => {
    const html = '<div class="tab-pane" id="tab2" style="display: none;">' + table(30, 5) + '</div>';
    const run = (p) => { for (let c = 0; c < 5; c++) { p.init('.col' + c + '.la_checkbox'); } };
    const before = build(false, html, run);
    const after = build(true, html, run);
    // the library: one 50 ms timer for every hidden switch
    assert.equal(before.intervals(), 150);
    assert.equal(after.intervals(), 1);
    assert.equal(after.window.Exment.SwitchInit.waitingCount(), 150);
    await before.tick(120);
    await after.tick(120);
    // not sized while hidden, in both
    assert.equal(after.container.innerHTML, before.container.innerHTML);
    assert.equal(after.$('.bootstrap-switch')[0].style.width, '');

    // the tab is shown
    for (const p of [before, after]) {
        p.document.getElementById('tab2').style.display = '';
        p.resetReads();
        await p.tick(120);
    }
    console.log(`    150 switches of a hidden tab, shown: forced layouts ${before.reads.forced} -> ${after.reads.forced}, layout reads ${before.reads.layout} -> ${after.reads.layout}`);
    assert.equal(after.container.innerHTML, before.container.innerHTML);
    assert.equal(numbers(after), numbers(before));
    assert.notEqual(after.$('.bootstrap-switch')[0].style.width, '');
    assert.equal(after.$('.bootstrap-switch-animate').length, 150);
    // every waiting switch is looked at once (150 reads with no change between them: one layout), then one is measured
    assert.ok(after.reads.forced <= 8, String(after.reads.forced));
    assert.ok(before.reads.forced >= 3 * 150, String(before.reads.forced));
    // once sized, nothing polls any more
    assert.equal(before.intervals(), 0);
    assert.equal(after.intervals(), 0);
    assert.equal(after.window.Exment.SwitchInit.waitingCount(), 0);
});

test('a visible switch after a hidden one of its kind is sized right after the script, before a timer', async () => {
    const html = '<form><div style="display: none;"><div class="col-md-8"><input type="checkbox" class="a la_checkbox"/><input type="hidden" class="a"/></div></div>'
        + '<div><div class="col-md-8"><input type="checkbox" class="b la_checkbox" checked/><input type="hidden" class="b"/></div></div></form>';
    const run = (p) => { p.init('.a.la_checkbox'); p.init('.b.la_checkbox'); };
    const before = build(false, html, run);
    const after = build(true, html, run);
    await Promise.resolve();
    await Promise.resolve();
    assert.equal(after.container.innerHTML, before.container.innerHTML);
    assert.notEqual(after.$('.b.la_checkbox').closest('.bootstrap-switch')[0].style.width, '');
    assert.equal(after.window.Exment.SwitchInit.waitingCount(), 1);
    // the hidden one is shown later
    for (const p of [before, after]) {
        p.$('form > div').first().css('display', '');
        await p.tick(120);
    }
    assert.equal(after.container.innerHTML, before.container.innerHTML);
    assert.equal(after.intervals(), 0);
});

test('PJAX replaces the page: no timer of a hidden switch is left (the library alone leaves one per switch)', async () => {
    const html = '<div class="tab-pane" style="display: none;">' + table(4, 5) + '</div>';
    const run = (p) => { for (let c = 0; c < 5; c++) { p.init('.col' + c + '.la_checkbox'); } };
    const leave = async (p) => {
        // jquery.pjax: the event on the container, then container.html(...)
        p.$(p.container).trigger('pjax:beforeReplace', [[], {}]);
        p.$(p.container).html('<p>the next page</p>');
        await p.tick(500);
    };
    const before = build(false, html, run);
    const after = build(true, html, run);
    assert.equal(before.intervals(), 20);
    assert.equal(after.intervals(), 1);
    await leave(before);
    await leave(after);
    // the leak of the library: the switches are gone, their timers run on
    assert.equal(before.intervals(), 20);
    assert.equal(after.intervals(), 0);
    assert.equal(after.window.Exment.SwitchInit.waitingCount(), 0);

    // the next page: switches are made and sized as on a first page
    for (const p of [before, after]) {
        p.$(p.container).html(table(2, 5));
        run(p);
        await p.tick(60);
    }
    assert.equal(after.container.innerHTML, before.container.innerHTML);
    assert.equal(after.intervals(), 0);
});

test('a hidden switch taken out of the page in another way (a removed row, a closed dialog) stops waiting', async () => {
    const after = build(true, '<div id="box" style="display: none;">' + table(2, 2) + '</div>', (p) => { p.init('.col0.la_checkbox'); p.init('.col1.la_checkbox'); });
    assert.equal(after.intervals(), 1);
    await after.tick(120);
    assert.equal(after.intervals(), 1);
    after.$('#box').remove();
    await after.tick(60);
    assert.equal(after.intervals(), 0);
    assert.equal(after.window.Exment.SwitchInit.waitingCount(), 0);
});

test('a switch made out of the page and put in later is sized then, as with the library', async () => {
    const make = async (p) => {
        const $box = p.$('<form>' + table(1, 2) + '</form>');
        $box.find('.la_checkbox').bootstrapSwitch({ size: 'small', onText: 'YES', offText: 'NO' });
        await p.tick(120);
        p.$(p.container).append($box);
        await p.tick(120);
    };
    const before = build(false, '');
    const after = build(true, '');
    await make(before);
    await make(after);
    assert.equal(after.container.innerHTML, before.container.innerHTML);
    assert.notEqual(after.$('.bootstrap-switch')[0].style.width, '');
    assert.equal(after.intervals(), 0);
});

test('the kept widths are forgotten when the window is resized or the page is replaced', () => {
    const run = (p) => { p.init('.col0.la_checkbox'); };
    const after = build(true, table(3, 1), run);
    assert.ok(after.reads.forced > 0);
    const addRow = () => {
        after.resetReads();
        after.$('tbody').append('<tr>' + cell('col0', 'n') + '</tr>');
        run(after);
        return after.reads.layout;
    };
    assert.equal(addRow(), 0);
    after.$(after.window).trigger('resize');
    const measured = addRow();
    assert.ok(measured > 0);
    assert.equal(addRow(), 0);
    after.$(after.document.body).trigger('pjax:beforeReplace');
    assert.equal(addRow(), measured);
});

test('SwitchInit.enabled = false: the library runs as it is', () => {
    const run = (p) => { for (let c = 0; c < 5; c++) { p.init('.col' + c + '.la_checkbox'); } };
    const before = build(false, table(10, 5), run);
    const after = build(true, table(10, 5), (p) => { p.window.Exment.SwitchInit.enabled = false; run(p); });
    assert.deepEqual(after.reads, before.reads);
    assert.equal(after.container.innerHTML, before.container.innerHTML);
});

test('the library loaded after switch_init.js is wrapped before the scripts of the page run', () => {
    const p = page(true, ['init']);
    assert.equal(p.window.Exment.SwitchInit.install(), false);
    p.load('switch');
    const original = p.$.fn.bootstrapSwitch.Constructor.prototype._init;
    p.document.dispatchEvent(new p.window.Event('DOMContentLoaded', { bubbles: true }));
    assert.notEqual(p.$.fn.bootstrapSwitch.Constructor.prototype._init, original);
    // a second time changes nothing
    const wrapped = p.$.fn.bootstrapSwitch.Constructor.prototype._init;
    assert.equal(p.window.Exment.SwitchInit.install(), true);
    assert.equal(p.$.fn.bootstrapSwitch.Constructor.prototype._init, wrapped);
});

test('the fixture is the build that reads widths as described (so the counts mean something)', () => {
    assert.match(switchSource, /bootstrap-switch - v3\.3\.2/);
    assert.match(switchSource, /prototype\._width=function\(\)\{[^}]*this\.\$on\.width\(\),this\.\$off\.width\(\)/);
    assert.match(switchSource, /this\.\$wrapper\.is\(":visible"\)\?t\(\):e=i\.setInterval\(/);
});

test('a read-only switch: Space and a click on its checkbox (or on the label of the field) do not change it', async () => {
    const html = '<form><label for="ro">read-only</label>'
        + '<table class="table has-many-table"><tbody><tr>'
        + cell('col0', 0, 'checked readonly id="ro"')
        + cell('col1', 0, 'checked')
        + '</tr></tbody></table>'
        // a switch that is not made (a script stopped before it): the plain checkbox
        + '<input type="checkbox" class="plain la_checkbox" data-onvalue="1" data-offvalue="0" checked readonly/><input type="hidden" class="plain" name="plain" value="1"/>'
        + '</form>';
    const run = (p) => { p.init('.col0.la_checkbox'); p.init('.col1.la_checkbox'); };
    // Space on a checkbox: the browser checks it with a click when the key is not stopped
    const space = (p, el) => {
        const down = new p.window.KeyboardEvent('keydown', { key: ' ', keyCode: 32, bubbles: true, cancelable: true });
        el.dispatchEvent(down);
        const up = new p.window.KeyboardEvent('keyup', { key: ' ', keyCode: 32, bubbles: true, cancelable: true });
        el.dispatchEvent(up);
        if (!down.defaultPrevented && !up.defaultPrevented) {
            el.click();
        }
        return down.defaultPrevented;
    };
    const state = (p, selector) => {
        const $input = p.$(selector);
        const sw = $input.closest('.bootstrap-switch');
        return [$input.prop('checked'), (sw.length ? sw : $input).next().val(), sw.length ? $input.bootstrapSwitch('state') : null];
    };

    // the library alone: the read-only switch is turned off and NO is posted (what was seen)
    const before = build(false, html, run);
    await before.tick(60);
    before.$('#ro')[0].focus();
    space(before, before.$('#ro')[0]);
    assert.deepEqual(state(before, '#ro'), [false, '0', false]);

    // with switch_init.js
    const after = build(true, html, run);
    await after.tick(60);
    const ro = after.$('#ro')[0];
    ro.focus();
    assert.equal(space(after, ro), true, 'Space is stopped');
    assert.deepEqual(state(after, '#ro'), [true, '1', true]);
    ro.click();
    after.$('label[for="ro"]')[0].click();
    assert.deepEqual(state(after, '#ro'), [true, '1', true]);
    assert.equal(after.events.switchChange, 0);
    assert.equal(after.events.hiddenChange, 0);
    // the plain checkbox (no switch) that is read-only
    after.$('input.plain.la_checkbox')[0].click();
    assert.deepEqual(state(after, 'input.plain.la_checkbox'), [true, '1', null]);

    // a switch that is not read-only still turns with Space (a click on its checkbox)
    const rw = after.$('input.col1.la_checkbox')[0];
    assert.equal(space(after, rw), false);
    assert.deepEqual(state(after, 'input.col1.la_checkbox'), [false, '0', false]);

    // the data linkage still sets the value of a read-only switch
    after.$('#ro').bootstrapSwitch('toggleReadonly').bootstrapSwitch('state', false).bootstrapSwitch('toggleReadonly');
    assert.deepEqual(state(after, '#ro'), [false, '0', false]);
    assert.equal(after.$('#ro').attr('readonly') !== undefined, true);
});
