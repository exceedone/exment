// The date pickers that are made on first use (public/vendor/exment/js/datepicker_lazy.js):
// node --test tests/js
//
// Part 1 runs everywhere, with a small stand-in of the page and of flatpickr.
//
// Part 2 runs the file with the real flatpickr and the real jQuery of exment-admin-core, in jsdom, and
// compares a page with the file against a page without it (the pickers made at once, as before).
// The page also loads Exment's own scripts (common.js: its AddEvent() gives the date inputs it knows a
// picker of its own when they have none - that is how a waiting date column once lost its week numbers).
// flatpickr is not in this repository (it comes with exment-admin-core), so part 2 is skipped unless
// exment-admin-core is found: the folder next to this repository, or
//   EXMENT_TEST_ADMIN_CORE=<a checkout of exceedone/exment-admin-core>
// and jsdom is installed (cd tests/js && npm ci). CI gives both (.github/workflows/ts-js.yml, with
// EXMENT_LAZY_PICKER_REAL=1: there a skip fails).
// jsdom has no layout. Layout reads are counted, not timed, and the sizes the calendar asks for are given by
// a small stand-in of the layout (the sizes a browser gives with admin-core's stylesheet), so that the width
// flatpickr works out for the calendar and the place it puts it are part of what is compared.
'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const file = path.join(__dirname, '..', '..', 'public', 'vendor', 'exment', 'js', 'datepicker_lazy.js');
const source = fs.readFileSync(file, 'utf8');
const ATTRIBUTE = 'data-exment-lazy-picker';

// ---------------------------------------------------------------------------------------------
// Part 1: a stand-in
// ---------------------------------------------------------------------------------------------

function standIn({ flatpickr = true, userAgent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)' } = {}) {
    const listeners = {};
    const document = {
        activeElement: null,
        addEventListener: (type, fn) => { (listeners[type] = listeners[type] || []).push(fn); },
    };
    const made = [];
    const context = { document, navigator: { userAgent }, WeakMap, Object, String, isNaN, console };
    context.window = context;
    if (flatpickr) {
        // what the file needs of flatpickr: the function, its settings, a parser and a formatter (Y-m-d only)
        const fp = function (target, config) {
            // a selector: flatpickr looks the inputs up itself
            const input = typeof target === 'string' ? {} : target;
            const picker = { input, config, opened: 0, open() { picker.opened++; } };
            input._flatpickr = picker;
            made.push(picker);
            return picker;
        };
        fp.defaultConfig = {};
        fp.l10ns = { en: {}, default: {}, ja: {} };
        fp.setDefaults = (config) => { fp.defaultConfig = Object.assign({}, fp.defaultConfig, config); };
        fp.parseDate = (text) => {
            const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(text).trim());
            return m ? new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3])) : undefined;
        };
        fp.formatDate = (d) => d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
        context.flatpickr = fp;
    }
    const original = context.flatpickr;
    vm.createContext(context);
    const LazyDatePicker = vm.runInContext(source + '\n;Exment.LazyDatePicker;', context, { filename: file });
    const input = (attributes = {}, value = '') => {
        const attrs = Object.assign({ type: 'text', [ATTRIBUTE]: '1' }, attributes);
        const classes = new Set();
        return {
            nodeType: 1, tagName: 'INPUT', value, placeholder: '', dataset: {},
            classList: { add: (name) => classes.add(name), contains: (name) => classes.has(name) },
            hasAttribute: (name) => attrs[name] !== undefined && attrs[name] !== null,
            getAttribute: (name) => (attrs[name] === undefined ? null : attrs[name]),
        };
    };
    const fire = (type, target) => (listeners[type] || []).forEach((fn) => fn({ target }));
    return { context, LazyDatePicker, listeners, made, input, fire, original };
}

const DATE = { weekNumbers: true, time_24hr: true, enableTime: false, allowInput: true, noCalendar: false, dateFormat: 'Y-m-d', locale: 'ja' };

test('without flatpickr on the page the file does nothing', () => {
    const page = standIn({ flatpickr: false });
    assert.equal(page.context.flatpickr, undefined);
    assert.deepEqual(page.listeners, {});
    assert.equal(page.LazyDatePicker.install(), false);
});

test('a marked input waits: no picker until its first focus, mouse button, key or touch', () => {
    for (const type of ['focus', 'mousedown', 'keydown', 'touchstart']) {
        const page = standIn();
        assert.notEqual(page.context.flatpickr, page.original);
        // once: a second install changes nothing
        assert.equal(page.LazyDatePicker.install(), false);
        assert.deepEqual(Object.keys(page.listeners).sort(), ['focus', 'keydown', 'mousedown', 'touchstart']);
        Object.values(page.listeners).forEach((list) => assert.equal(list.length, 1));

        const a = page.input({}, '2026-12-16');
        const b = page.input();
        assert.equal(page.context.flatpickr(a, DATE), undefined);
        assert.equal(page.context.flatpickr(b, DATE), undefined);
        assert.equal(page.made.length, 0);
        assert.equal(a._flatpickr, undefined);
        assert.ok(page.LazyDatePicker.isWaiting(a) && page.LazyDatePicker.isWaiting(b));
        // the class flatpickr gives an input
        assert.ok(a.classList.contains('flatpickr-input'));

        // asked again for the same input (a row was added; Exment's addFlatpickrs with its own plain options):
        // still one, still waiting, with the options of the first call
        page.context.flatpickr(a, DATE);
        assert.equal(page.context.flatpickr(a, { dateFormat: 'Y-m-d', allowInput: true }), undefined);
        assert.equal(page.context.flatpickr(a, { dateFormat: 'Y-m-d', allowInput: true, onChange: () => {} }), undefined);
        assert.equal(page.made.length, 0);

        // another element: nothing
        page.fire(type, page.input());
        page.fire(type, null);
        assert.equal(page.made.length, 0);

        page.fire(type, a);
        assert.equal(page.made.length, 1);
        assert.equal(page.made[0].input, a);
        // the options of the call, a copy
        assert.deepEqual(Object.assign({}, page.made[0].config), DATE);
        assert.equal(a._flatpickr, page.made[0]);
        assert.equal(page.LazyDatePicker.isWaiting(a), false);
        // once
        page.fire(type, a);
        page.fire('focus', a);
        assert.equal(page.made.length, 1);
        assert.ok(page.LazyDatePicker.isWaiting(b));
    }
});

test('get() gives the picker of a waiting input, made now', () => {
    const page = standIn();
    const a = page.input();
    page.context.flatpickr(a, DATE);
    const picker = page.LazyDatePicker.get(a);
    assert.equal(picker, page.made[0]);
    assert.equal(page.LazyDatePicker.get(a), picker);
    assert.equal(page.made.length, 1);
    // an input without a picker and none waiting
    assert.equal(page.LazyDatePicker.get(page.input()), undefined);
    assert.equal(page.LazyDatePicker.get(null), undefined);
});

test('every other call goes to flatpickr unchanged, and its settings are the ones of flatpickr', () => {
    const page = standIn();
    const reason = (input, config) => page.LazyDatePicker.whyNot(input, config);
    assert.equal(reason(page.input(), DATE), null);
    assert.equal(reason(page.input({}, '2026-12-16'), DATE), null);

    const cases = [
        ['not marked', page.input({ [ATTRIBUTE]: null }), DATE],
        ['not a text input', page.input({ type: 'hidden' }), DATE],
        ['omitted', page.input({ 'data-fp-omit': '' }), DATE],
        ['option onChange', page.input(), Object.assign({ onChange: () => {} }, DATE)],
        ['option minDate', page.input(), Object.assign({ minDate: '2026-01-01' }, DATE)],
        ['option defaultDate', page.input(), Object.assign({ defaultDate: 'today' }, DATE)],
        ['option altInput', page.input(), Object.assign({ altInput: true }, DATE)],
        ['option inline', page.input(), Object.assign({ inline: true }, DATE)],
        ['option plugins', page.input(), Object.assign({ plugins: [] }, DATE)],
        ['option somethingNew', page.input(), Object.assign({ somethingNew: 1 }, DATE)],
        ['option allowInput', page.input(), Object.assign({}, DATE, { allowInput: false })],
        ['option mode', page.input(), Object.assign({ mode: 'range' }, DATE)],
        ['option dateFormat', page.input(), Object.assign({}, DATE, { dateFormat: 'F j, Y' })],
        ['option dateFormat', page.input(), { allowInput: true }],
        ['option locale', page.input(), Object.assign({}, DATE, { locale: 'xx' })],
        ['option locale', page.input(), Object.assign({}, DATE, { locale: {} })],
        // flatpickr rewrites these when the picker is made: made at once, as before
        ['value', page.input({}, '2026-12-16 00:00:00'), DATE],
        ['value', page.input({}, 'today'), DATE],
        ['value', page.input({}, '2026-02-31'), DATE],
        ['value', page.input({}, 'abc'), DATE],
    ];
    for (const [expected, input, config] of cases) {
        assert.equal(reason(input, config), expected);
        const picker = page.context.flatpickr(input, config);
        assert.equal(picker, page.made[page.made.length - 1], expected);
        assert.equal(input._flatpickr, picker);
        assert.equal(picker.config, config);
        assert.equal(page.LazyDatePicker.isWaiting(input), false);
    }
    // an option flatpickr reads from a data-* attribute counts; an attribute of Exment does not
    const data = page.input();
    data.dataset = { calc: '[]', exmentLazyPicker: '1' };
    assert.equal(reason(data, DATE), null);
    data.dataset = { minDate: '2026-01-01' };
    assert.equal(reason(data, DATE), 'option minDate');
    // the input being typed in, and one that has a picker
    const active = page.input();
    page.context.document.activeElement = active;
    assert.equal(reason(active, DATE), 'in use');
    const has = page.input();
    has._flatpickr = {};
    assert.equal(reason(has, DATE), 'has a picker');
    // a selector or a list: flatpickr's
    const before = page.made.length;
    page.context.flatpickr('.date', DATE);
    assert.equal(page.made.length, before + 1);

    // the settings: read and written through to flatpickr
    assert.equal(page.context.flatpickr.l10ns, page.original.l10ns);
    assert.equal(page.context.flatpickr.parseDate, page.original.parseDate);
    page.context.flatpickr.setDefaults({ minDate: '2026-01-01' });
    assert.deepEqual(Object.assign({}, page.original.defaultConfig), { minDate: '2026-01-01' });
    assert.equal(page.context.flatpickr.defaultConfig, page.original.defaultConfig);
    // a default for every picker that is not a simple option: nothing waits any more
    assert.equal(reason(page.input(), DATE), 'option minDate');
    page.context.flatpickr.defaultConfig = {};
    assert.deepEqual(Object.assign({}, page.original.defaultConfig), {});
    assert.equal(reason(page.input(), DATE), null);
});

test('a phone: flatpickr shows the date input of the browser there (without week numbers), so nothing waits', () => {
    const page = standIn({ userAgent: 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X)' });
    const noWeeks = Object.assign({}, DATE, { weekNumbers: false });
    assert.equal(page.LazyDatePicker.whyNot(page.input(), noWeeks), 'mobile');
    assert.equal(page.LazyDatePicker.whyNot(page.input(), Object.assign({ disableMobile: true }, noWeeks)), null);
    // with week numbers (admin-core's date fields) flatpickr keeps its own calendar on a phone too
    assert.equal(page.LazyDatePicker.whyNot(page.input(), DATE), null);
});

// ---------------------------------------------------------------------------------------------
// Part 2: the real flatpickr and jQuery
// ---------------------------------------------------------------------------------------------

const exmentJs = path.dirname(file);
const adminCore = [process.env.EXMENT_TEST_ADMIN_CORE, path.join(__dirname, '..', '..', '..', 'exment-admin-core')]
    .filter(Boolean).find((dir) => fs.existsSync(path.join(dir, 'resources', 'assets', 'flatpickr', 'flatpickr.min.js'))) || '';
const assets = adminCore ? path.join(adminCore, 'resources', 'assets') : '';
let JSDOM = null;
try {
    JSDOM = require('jsdom').JSDOM;
}
catch (e) {
}
const real = JSDOM && assets
    ? {}
    : { skip: 'needs exment-admin-core (EXMENT_TEST_ADMIN_CORE) and jsdom (cd tests/js && npm ci)' };
// CI: part 2 has to run there (a skip would pass unseen)
test('real: flatpickr and jsdom are given where they are asked for (EXMENT_LAZY_PICKER_REAL=1)', () => {
    if (process.env.EXMENT_LAZY_PICKER_REAL === '1') {
        assert.equal(real.skip, undefined);
    }
});
const asset = (...names) => fs.readFileSync(path.join(assets, ...names), 'utf8');

// the options admin-core's DatePicker::options() gives the Date, Datetime and Time fields (3.0.2)
const KINDS = {
    date: { config: { weekNumbers: true, time_24hr: true, enableTime: false, allowInput: true, noCalendar: false, dateFormat: 'Y-m-d' }, value: '2026-11-05' },
    datetime: { config: { weekNumbers: true, time_24hr: true, enableSeconds: true, enableTime: true, allowInput: true, noCalendar: false, dateFormat: 'Y-m-d H:i:S' }, value: '2026-11-05 10:20:30' },
    time: { config: { weekNumbers: true, time_24hr: true, enableSeconds: true, enableTime: true, allowInput: true, noCalendar: true, dateFormat: 'H:i:S', defaultHour: 0, defaultMinute: 0 }, value: '10:20:30' },
};

// the script DatePicker::body() writes for the inputs of a selector (admin-core 3.0.2)
function fieldScript(selector, config, variable = '') {
    return (variable ? 'var ' + variable + ' = null;' : '')
        + 'if (typeof window.flatpickr !== "function") { return; }'
        + 'var c = ' + JSON.stringify(config) + ', l = "ja", L = window.flatpickr.l10ns || {};'
        + 'if (L[l]) { c.locale = l; } else if (L[l.split("-")[0]]) { c.locale = l.split("-")[0]; }'
        + 'document.querySelectorAll(' + JSON.stringify(selector) + ').forEach(function (el) {'
        + 'if (!el._flatpickr) { window.flatpickr(el, c); }'
        + (variable ? variable + ' = el._flatpickr;' : '')
        + '});';
}

/**
 * A page. lazy: with datepicker_lazy.js (loaded after flatpickr, before the scripts of the page, as
 * Middleware\Bootstrap lists it); without: as before.
 */
function open({ lazy, userAgent, inputLeft = 40, lazySource = source } = {}) {
    const dom = new JSDOM('<!DOCTYPE html><html lang="ja"><body><div id="pjax-container"></div></body></html>', {
        runScripts: 'dangerously', url: 'http://localhost/admin',
    });
    const w = dom.window;
    // a script of the page, as a <script> element (its top-level names are those of the page)
    const run = (code) => {
        const el = w.document.createElement('script');
        el.textContent = code;
        w.document.head.appendChild(el);
        w.document.head.removeChild(el);
    };
    if (userAgent) {
        Object.defineProperty(w.navigator, 'userAgent', { configurable: true, get: () => userAgent });
    }
    const count = { reads: 0, created: 0, document: 0, window: 0 };
    // The getters that make the browser lay the page out: counted. What they answer is a stand-in of the layout,
    // with the sizes Chrome gives with admin-core's stylesheet (flatpicker-custom.css): the days are 308px wide,
    // the column of the week numbers 41px, and a calendar is 308px wide until flatpickr writes its width
    // (with week numbers: 308 + 1 + 41 = 350px). A window of 1200 x 800, the page 1178px wide; the date input is
    // 177 x 30 at (inputLeft, 40).
    const has = (el, name) => el.classList && el.classList.contains(name);
    const sizes = {
        offsetWidth(el) {
            if (has(el, 'dayContainer')) { return 308; }
            if (has(el, 'flatpickr-weekwrapper')) { return 41; }
            if (has(el, 'flatpickr-calendar')) { return el.style.width ? parseInt(el.style.width, 10) : 308; }
            if (el === w.document.body) { return 1178; }
            return 100;
        },
        offsetHeight(el) { return el.tagName === 'INPUT' ? 30 : 40; },
    };
    for (const name of ['offsetWidth', 'offsetHeight', 'offsetTop', 'offsetLeft', 'clientWidth', 'clientHeight', 'scrollWidth', 'scrollHeight']) {
        const proto = name.startsWith('offset') ? w.HTMLElement.prototype : w.Element.prototype;
        const d = Object.getOwnPropertyDescriptor(proto, name);
        Object.defineProperty(proto, name, { configurable: true, get() { count.reads++; return sizes[name] ? sizes[name](this) : d.get.call(this); } });
    }
    const rect = w.Element.prototype.getBoundingClientRect;
    w.Element.prototype.getBoundingClientRect = function () {
        count.reads++;
        if (this.tagName === 'INPUT') {
            return { left: inputLeft, right: inputLeft + 177, top: 40, bottom: 70, width: 177, height: 30 };
        }
        return rect.call(this);
    };
    Object.defineProperty(w, 'innerWidth', { configurable: true, get: () => 1200 });
    Object.defineProperty(w, 'innerHeight', { configurable: true, get: () => 800 });
    const create = w.Document.prototype.createElement;
    w.Document.prototype.createElement = function (...args) { count.created++; return create.apply(this, args); };
    // listeners on the document and the window (added minus removed)
    for (const [name, target, proto] of [['document', w.document, w.Document.prototype], ['window', w, w]]) {
        const add = target.addEventListener;
        const remove = target.removeEventListener;
        target.addEventListener = function (...args) { count[name]++; return add.apply(this, args); };
        target.removeEventListener = function (...args) { count[name]--; return remove.apply(this, args); };
        void proto;
    }
    // frames: run by frame()
    let frames = [];
    const requestFrame = w.requestAnimationFrame = (fn) => { frames.push(fn); return frames.length; };
    const frame = () => { while (frames.length) { const run = frames; frames = []; run.forEach((fn) => fn(0)); } };

    run(asset('AdminLTE', 'plugins', 'jQuery', 'jQuery-3.7.1.min.js'));
    run(asset('flatpickr', 'flatpickr.min.js'));
    run(asset('flatpickr', 'l10n', 'ja.js'));
    const base = { document: count.document, window: count.window };
    if (lazy) {
        run(lazySource);
    }
    const lazyListeners = count.document - base.document;
    // Exment's own scripts, in the order of Middleware\Bootstrap (after datepicker_lazy.js)
    run('function LA() {} LA.token = "x";');
    for (const name of ['numberformat.js', 'common_all.js', 'common.js']) {
        run(fs.readFileSync(path.join(exmentJs, name), 'utf8'));
    }
    const container = w.document.getElementById('pjax-container');
    const page = {
        w, $: w.jQuery, count, frame, container, base, lazyListeners,
        // frames asked for and not run yet; and is requestAnimationFrame still the one of the page?
        framesWaiting: () => frames.length,
        requestFrameUntouched: () => w.requestAnimationFrame === requestFrame,
        elements: () => w.document.querySelectorAll('*').length,
        // the elements of the calendars (in <body>)
        calendarElements: () => w.document.querySelectorAll('.flatpickr-calendar, .flatpickr-calendar *').length,
        calendars: () => w.document.querySelectorAll('.flatpickr-calendar').length,
        // n fields of a kind, as the form of a custom table draws them (data-column_type is on every input of a
        // column), then the script of the field, then Exment's AddEvent() for the date inputs (addFieldEvent:
        // at document ready and after every PJAX page change), and the next frame
        fields(kind, n, { value = KINDS[kind].value, attributes = ATTRIBUTE + '="1"', config = KINDS[kind].config, append = false } = {}) {
            let html = '';
            for (let i = 0; i < n; i++) {
                html += '<div class="input-group"><span class="input-group-text"><i class="fa ' + (kind === 'time' ? 'fa-clock-o' : 'fa-calendar') + ' fa-fw"></i></span>'
                    + '<input type="text" name="value[' + kind + '][' + i + ']" value="' + value + '" class="form-control ' + kind + '" autocomplete="off" data-column_type="' + kind + '" ' + attributes + '></div>';
            }
            if (append) {
                container.insertAdjacentHTML('beforeend', html);
            }
            else {
                container.innerHTML = html;
            }
            w.eval('(function () {' + fieldScript('.' + kind, config) + '})();');
            w.Exment.CommonEvent.addFieldEvent();
            frame();
            return Array.from(container.querySelectorAll('input.' + kind));
        },
        // what the user does
        focus(input) { input.focus(); frame(); },
        blur(input) { input.blur(); frame(); },
        type(input, text) {
            page.focus(input);
            input.value = text;
            input.dispatchEvent(new w.Event('input', { bubbles: true }));
            page.blur(input);
        },
        // what the user sees and what is sent: the page as HTML (the calendars in <body>, their classes and their
        // width and place included), and the values
        html: () => w.document.body.innerHTML,
        values: () => Array.from(container.querySelectorAll('input')).map((el) => el.value),
    };
    return page;
}
const both = (options = {}) => [open(Object.assign({}, options, { lazy: false })), open(Object.assign({}, options, { lazy: true }))];

test('real: 150 and 600 date inputs - no calendar, no layout read, no listener until a field is used', real, () => {
    for (const [kind, elementsEach] of [['date', 93], ['datetime', 108]]) {
        for (const n of [150, 600]) {
            const [eager, lazy] = both();
            for (const page of [eager, lazy]) {
                page.before = { document: page.count.document, window: page.count.window };
                page.count.reads = 0;
                page.count.created = 0;
                page.fields(kind, n);
            }
            // before: a calendar an input, two layout reads an input (the width, with week numbers),
            // two listeners on the document and one on the window an input
            assert.equal(eager.calendars(), n);
            assert.equal(eager.count.reads, 2 * n);
            assert.equal(eager.calendarElements(), elementsEach * n);
            assert.equal(eager.count.document - eager.before.document, 2 * n);
            assert.equal(eager.count.window - eager.before.window, n);
            // now: nothing
            assert.equal(lazy.calendars(), 0);
            assert.equal(lazy.count.reads, 0);
            assert.equal(lazy.count.created, 0);
            assert.equal(lazy.calendarElements(), 0);
            assert.equal(lazy.count.document - lazy.before.document, 0);
            assert.equal(lazy.count.window - lazy.before.window, 0);
            // and the form is the same, attribute for attribute
            assert.equal(lazy.container.innerHTML, eager.container.innerHTML);
            assert.deepEqual(lazy.values(), eager.values());

            // one field used: one calendar
            lazy.count.reads = 0;
            lazy.focus(lazy.container.querySelectorAll('input')[n - 1]);
            assert.equal(lazy.calendars(), 1);
            assert.equal(lazy.calendarElements(), elementsEach);
            assert.equal(lazy.count.document - lazy.before.document, 2);
            assert.equal(lazy.count.window - lazy.before.window, 1);
        }
    }
    // the file itself listens four times on the document, once a page load
    assert.equal(open({ lazy: true }).lazyListeners, 4);
});

test('real: before a field is used, the form shows and sends what it did (date, datetime, time; values of all kinds)', real, () => {
    const values = {
        date: ['', '2026-11-05', '2026-11-05 00:00:00', '2026/11/05', 'today', '2026-02-31', 'abc', ' 2026-11-05', '2026-11-5', '0000-00-00'],
        datetime: ['', '2026-11-05 10:20:30', '2026-11-05', '2026-11-05 10:20', '2026-11-05T10:20:30', '2026-11-05 10:20:30.000000', 'abc'],
        time: ['', '10:20:30', '10:20', '00:00:00', '2026-11-05 10:20:30', '25:00:00', 'abc'],
    };
    let waited = 0;
    for (const kind of Object.keys(values)) {
        for (const value of values[kind]) {
            const [eager, lazy] = both();
            const [a] = eager.fields(kind, 1, { value });
            const [b] = lazy.fields(kind, 1, { value });
            const label = kind + ' "' + value + '"';
            // the value flatpickr leaves in the input when it makes the picker (it rewrites some)
            assert.equal(b.value, a.value, label);
            assert.equal(lazy.container.innerHTML, eager.container.innerHTML, label);
            // the picker waits only when flatpickr would have left the value as it is
            if (lazy.w.Exment.LazyDatePicker.isWaiting(b)) {
                waited++;
                assert.equal(a.value, value, label);
                assert.equal(lazy.calendars(), 0, label);
            }
            else {
                assert.equal(lazy.html(), eager.html(), label);
            }
        }
    }
    // empty and well-formed values wait (2 a kind)
    assert.equal(waited, 7);
});

test('real: the first focus opens the calendar a picker made at page load would open (month, day, time, place)', real, () => {
    for (const kind of Object.keys(KINDS)) {
        for (const value of [KINDS[kind].value, '']) {
            for (const use of ['focus', 'click', 'key']) {
                const [eager, lazy] = both();
                const [a] = eager.fields(kind, 1, { value });
                const [b] = lazy.fields(kind, 1, { value });
                assert.ok(lazy.w.Exment.LazyDatePicker.isWaiting(b));
                [[eager, a], [lazy, b]].forEach(([page, input]) => {
                    if (use === 'click') {
                        // a mouse click: mousedown, focus, click
                        input.dispatchEvent(new page.w.MouseEvent('mousedown', { bubbles: true }));
                        input.focus();
                        input.dispatchEvent(new page.w.MouseEvent('click', { bubbles: true }));
                    }
                    else if (use === 'key') {
                        // came by Tab: focus, then a key
                        input.focus();
                        input.dispatchEvent(new page.w.KeyboardEvent('keydown', { bubbles: true, key: 'ArrowDown', keyCode: 40 }));
                    }
                    else {
                        input.focus();
                    }
                    page.frame();
                });
                const label = kind + ' "' + value + '" ' + use;
                assert.ok(b._flatpickr && b._flatpickr.isOpen, label);
                assert.equal(lazy.calendars(), 1, label);
                // the whole page, the open calendar in <body> included: the same HTML
                assert.equal(lazy.html(), eager.html(), label);
                if (kind !== 'time' && value) {
                    assert.equal(b._flatpickr.currentYear, 2026, label);
                    assert.equal(b._flatpickr.currentMonth, 10, label);
                    const selected = lazy.w.document.querySelectorAll('.flatpickr-day.selected');
                    assert.equal(selected.length, 1, label);
                    assert.equal(selected[0].textContent, '5', label);
                }
                assert.equal(b.value, value, label);
            }
        }
    }
});

// What a picker shows is decided by its options and by the sizes it measures. Both, field by field.
function look(page, input) {
    const picker = input._flatpickr;
    const calendar = picker.calendarContainer;
    const config = {};
    for (const key of ['weekNumbers', 'locale', 'dateFormat', 'allowInput', 'time_24hr', 'enableTime', 'enableSeconds', 'noCalendar', 'showMonths',
        'monthSelectorType', 'prevArrow', 'nextArrow', 'mode', 'animate', 'position', 'static', 'inline', 'altInput', 'clickOpens', 'defaultHour',
        'defaultMinute', 'defaultSeconds', 'minuteIncrement', 'hourIncrement', 'disableMobile', 'closeOnSelect', 'shorthandCurrentMonth']) {
        config[key] = picker.config[key];
    }
    const html = (selector) => Array.from(calendar.querySelectorAll(selector)).map((el) => el.outerHTML);
    return {
        config,
        isOpen: picker.isOpen,
        className: calendar.className,
        width: calendar.style.width,
        daysWidth: picker.daysContainer ? picker.daysContainer.style.width : null,
        place: [calendar.style.top, calendar.style.left, calendar.style.right],
        weekWrapper: html('.flatpickr-weekwrapper'),
        weeks: calendar.querySelectorAll('.flatpickr-weekwrapper .flatpickr-weeks .flatpickr-day').length,
        time: html('.flatpickr-time'),
        arrows: html('.flatpickr-prev-month, .flatpickr-next-month'),
        month: html('.flatpickr-current-month'),
        inputClass: input.className,
    };
}

test('real: a date column keeps the options of its field script (week numbers) though Exment asks again with its own', real, () => {
    for (const kind of Object.keys(KINDS)) {
        const [eager, lazy] = both();
        const [a] = eager.fields(kind, 1);
        const [b] = lazy.fields(kind, 1);
        // AddEvent() once more, as after a PJAX page change (pjax:complete)
        eager.w.Exment.CommonEvent.AddEvent();
        lazy.w.Exment.CommonEvent.AddEvent();
        assert.ok(lazy.w.Exment.LazyDatePicker.isWaiting(b), kind);
        // not given a picker by AddEvent(), and not marked as if it had been (it is not, before, either)
        assert.equal(b.className, a.className, kind);
        assert.equal(lazy.calendars(), 0, kind);
        eager.focus(a);
        lazy.focus(b);
        const [before, now] = [look(eager, a), look(lazy, b)];
        // the options of admin-core's field script, each of them
        for (const key of Object.keys(KINDS[kind].config)) {
            assert.equal(now.config[key], KINDS[kind].config[key], kind + ' ' + key);
        }
        assert.equal(now.config.locale, 'ja', kind);
        assert.equal(now.config.weekNumbers, true, kind);
        // and everything the picker would have had, field by field
        for (const key of Object.keys(before.config)) {
            assert.deepEqual(now.config[key], before.config[key], kind + ' ' + key);
        }
        assert.deepEqual(now, before, kind);
        if (kind !== 'time') {
            assert.match(now.className, /\bhasWeeks\b/, kind);
            assert.equal(now.weekWrapper.length, 1, kind);
            // six weeks, a number each
            assert.equal(now.weeks, 6, kind);
            // 308 (days) + 1 + 41 (week numbers)
            assert.equal(now.width, '350px', kind);
            assert.equal(now.daysWidth, '309px', kind);
        }
        assert.equal(now.time.length, kind === 'date' ? 0 : 1, kind);
        assert.equal(lazy.html(), eager.html(), kind);
    }
});

test('real: the calendar has its width when it opens, and is placed by it (also at the right edge of the window)', real, () => {
    // the input at the left, where a calendar of 350px no longer fits but one of 308px would, and at the far right
    const classes = {};
    for (const inputLeft of [40, 850, 961]) {
        for (const kind of ['date', 'datetime']) {
            const [eager, lazy] = both({ inputLeft });
            const [a] = eager.fields(kind, 1);
            const [b] = lazy.fields(kind, 1);
            // the first use: no frame in between - the picker is made and opened by the same focus
            a.focus();
            b.focus();
            const label = kind + ' at ' + inputLeft;
            assert.deepEqual(look(lazy, b), look(eager, a), label);
            assert.equal(look(lazy, b).width, '350px', label);
            assert.equal(lazy.html(), eager.html(), label);
            // flatpickr's frame was run when the picker was made: none is left, and the page has its
            // requestAnimationFrame back
            assert.equal(lazy.framesWaiting(), 0, label);
            assert.ok(lazy.requestFrameUntouched(), label);
            // later frames change nothing
            eager.frame();
            lazy.frame();
            assert.deepEqual(look(lazy, b), look(eager, a), label);
            classes[inputLeft] = look(lazy, b).className;
        }
    }
    assert.doesNotMatch(classes[40], /rightMost/);
    // 850 + 350 > 1178: placed from the right edge. (By the width without week numbers, 850 + 308, it was not.)
    assert.match(classes[850], /rightMost/);
    assert.match(classes[961], /rightMost/);

    // a picker that fails while it is made leaves requestAnimationFrame as it was
    const lazy = open({ lazy: true });
    const [input] = lazy.fields('date', 1);
    const original = lazy.w.HTMLElement.prototype.appendChild;
    lazy.w.Node.prototype.appendChild = function () { throw new Error('no room'); };
    const errors = lazy.w.console.error;
    lazy.w.console.error = () => {};
    input.focus();
    lazy.w.Node.prototype.appendChild = original;
    lazy.w.console.error = errors;
    assert.ok(lazy.requestFrameUntouched());
});

test('real: a date typed and left by Tab, cleared, or picked gives the value and the change events it gave', real, () => {
    const steps = {
        'type a date': (page, input) => page.type(input, '2027-01-09'),
        'type a date the other way': (page, input) => page.type(input, '2027/01/09'),
        'type a date and time into a date': (page, input) => page.type(input, '2027-01-09 08:07:06'),
        'type nonsense': (page, input) => page.type(input, 'abc'),
        'clear': (page, input) => page.type(input, ''),
        'type, then Enter': (page, input) => {
            page.focus(input);
            input.value = '2027-01-09';
            input.dispatchEvent(new page.w.KeyboardEvent('keydown', { bubbles: true, key: 'Enter', keyCode: 13 }));
            page.blur(input);
        },
        'pick a day': (page, input) => {
            page.focus(input);
            const day = Array.from(page.w.document.querySelectorAll('.flatpickr-day:not(.prevMonthDay):not(.nextMonthDay)')).find((el) => el.textContent === '17');
            day.dispatchEvent(new page.w.MouseEvent('mousedown', { bubbles: true }));
            day.dispatchEvent(new page.w.MouseEvent('click', { bubbles: true }));
            page.frame();
        },
    };
    for (const kind of ['date', 'datetime']) {
        for (const value of [KINDS[kind].value, '']) {
            for (const name of Object.keys(steps)) {
                const result = both().map((page) => {
                    const [input] = page.fields(kind, 1, { value });
                    const events = [];
                    page.$(page.w.document).on('change', 'input', (e) => events.push(e.target.value));
                    steps[name](page, input);
                    return { value: input.value, events, html: page.html() };
                });
                const label = kind + ' "' + value + '" ' + name;
                assert.equal(result[1].value, result[0].value, label);
                assert.deepEqual(result[1].events, result[0].events, label);
                assert.equal(result[1].html, result[0].html, label);
            }
        }
    }
    // a time: typed and left
    const result = both().map((page) => {
        const [input] = page.fields('time', 1, { value: '' });
        page.type(input, '08:07:06');
        return input.value;
    });
    assert.deepEqual(result, ['08:07:06', '08:07:06']);
});

test('real: a value set by script (calc, changedata, a copied row) is the value sent, and the calendar opens on it', real, () => {
    const lazy = open({ lazy: true });
    const [input, other] = lazy.fields('date', 2);
    // Exment sets values with val(): no picker is needed, and none is made
    lazy.$(input).val('2027-03-04').trigger('change');
    assert.equal(input.value, '2027-03-04');
    assert.equal(lazy.calendars(), 0);
    lazy.focus(input);
    assert.equal(input.value, '2027-03-04');
    assert.equal(input._flatpickr.currentYear, 2027);
    assert.equal(input._flatpickr.currentMonth, 2);
    assert.equal(lazy.w.document.querySelector('.flatpickr-day.selected').textContent, '4');

    // code that wants the picker itself
    const picker = lazy.w.Exment.LazyDatePicker.get(other);
    assert.equal(picker, other._flatpickr);
    picker.setDate('2027-05-06', true);
    assert.equal(other.value, '2027-05-06');
    assert.equal(lazy.calendars(), 2);
});

test('real: a row added later - the rows before keep waiting (or keep their picker), the new row works', real, () => {
    const lazy = open({ lazy: true });
    const first = lazy.fields('date', 10);
    lazy.focus(first[3]);
    const picker = first[3]._flatpickr;
    lazy.blur(first[3]);
    picker.close();
    lazy.count.reads = 0;
    // HasMany: one more row, then the script of the field again, over all the rows
    const all = lazy.fields('date', 1, { value: '', append: true });
    assert.equal(all.length, 11);
    assert.equal(lazy.calendars(), 1);
    assert.equal(lazy.count.reads, 0);
    assert.equal(first[3]._flatpickr, picker);
    assert.equal(all.filter((el) => lazy.w.Exment.LazyDatePicker.isWaiting(el)).length, 10);
    lazy.type(all[10], '2027-01-09');
    assert.equal(all[10].value, '2027-01-09');
    assert.equal(lazy.calendars(), 2);
});

test('real: page changes (PJAX) - nothing of a waiting picker is left, with and without the cleanup of common.js', real, () => {
    // the cleanup of common.js on pjax:beforeReplace, as its handler calls it: releaseWidgets, then
    // destroyFlatpickrs (the pickers that were made). A waiting picker has no _flatpickr: it is not made to be
    // destroyed, and it has nothing outside the page (the options are kept in a WeakMap, by the input).
    const destroy = (page) => {
        page.w.Exment.CommonEvent.releaseWidgets(page.container);
        return page.w.Exment.CommonEvent.destroyFlatpickrs(page.container);
    };
    const K = 30;
    const M = 20;
    for (const cleanup of [true, false]) {
        const lazy = open({ lazy: true });
        const start = { document: lazy.count.document, window: lazy.count.window, elements: lazy.elements() };
        for (let i = 0; i < M; i++) {
            const inputs = lazy.fields('date', K);
            // two of the thirty are used on every page
            lazy.focus(inputs[1]);
            lazy.type(inputs[7], '2027-01-09');
            assert.equal(lazy.calendars(), cleanup ? 2 : 2 * (i + 1));
            if (cleanup) {
                // only the two that were made are there to destroy; a waiting one has nothing
                assert.equal(destroy(lazy), 2);
                assert.equal(lazy.calendars(), 0);
                assert.equal(inputs.filter((el) => lazy.w.Exment.LazyDatePicker.isWaiting(el)).length, K - 2);
            }
            lazy.$(lazy.container).html('');
            if (cleanup) {
                assert.equal(lazy.calendars(), 0);
                assert.equal(lazy.count.document, start.document);
                assert.equal(lazy.count.window, start.window);
                assert.equal(lazy.elements(), start.elements);
            }
        }
        if (!cleanup) {
            // without the cleanup the made pickers stay as they always did (2 a page, not 30 a page)
            assert.equal(lazy.calendars(), 2 * M);
            assert.equal(lazy.count.document - start.document, 2 * 2 * M);
        }
    }
    // before, without the cleanup: 30 a page
    const eager = open({ lazy: false });
    for (let i = 0; i < M; i++) {
        eager.fields('date', K);
        eager.$(eager.container).html('');
    }
    assert.equal(eager.calendars(), K * M);
});

test('real: the pickers that are made at once, as before - not marked, a start and an end, limits, hooks, a second input', real, () => {
    const [eager, lazy] = both();
    // not marked (a list filter, a settings page, a plugin): the same page
    [eager, lazy].forEach((page) => page.fields('date', 3, { attributes: '' }));
    assert.equal(lazy.calendars(), 3);
    assert.equal(lazy.html(), eager.html());

    // a start and an end (DatePicker::rangeScript): the script reads el._flatpickr at once
    const range = both().map((page) => {
        page.container.innerHTML = '<input type="text" class="s" value="2026-11-05"><input type="text" class="e" value="2026-11-20">';
        page.w.eval('(function () {' + fieldScript('.s', KINDS.date.config, 'start') + fieldScript('.e', KINDS.date.config, 'end')
            + 'if (!start || !end) { return; }'
            + 'if (start.selectedDates.length) { end.set("minDate", start.selectedDates[0]); }'
            + 'if (end.selectedDates.length) { start.set("maxDate", end.selectedDates[0]); }'
            + 'start.config.onChange.push(function (dates, text) { end.set("minDate", text || null); });'
            + 'end.config.onChange.push(function (dates, text) { start.set("maxDate", text || null); });'
            + '})();');
        page.frame();
        const end = page.container.querySelector('.e')._flatpickr;
        page.container.querySelector('.s')._flatpickr.setDate('2026-11-10', true);
        return { html: page.html(), min: end.config.minDate.getDate() };
    });
    assert.equal(range[1].min, 10);
    assert.equal(range[1].html, range[0].html);

    // marked, but with an option that does something when the picker is made
    const options = [
        { minDate: '2026-01-01' }, { maxDate: '2026-12-31' }, { defaultDate: '2026-11-06' }, { altInput: true, altFormat: 'Y/m/d' },
        { inline: true }, { static: true }, { allowInput: false }, { mode: 'range' }, { dateFormat: 'Y年m月d日' }, { dateFormat: 'F j, Y' },
        { weekNumbers: false, showMonths: 2 }, { clickOpens: false },
    ];
    for (const option of options) {
        const pages = both();
        pages.forEach((page) => page.fields('date', 2, { config: Object.assign({}, KINDS.date.config, option) }));
        const label = JSON.stringify(option);
        assert.equal(pages[1].calendars(), 2, label);
        assert.equal(pages[1].html(), pages[0].html(), label);
    }
    // a hook: called when the picker is made, as before
    for (const page of both()) {
        page.w.ready = 0;
        page.container.innerHTML = '<input type="text" class="h" ' + ATTRIBUTE + '="1">';
        const picker = page.w.eval('window.flatpickr(document.querySelector(".h"), { dateFormat: "Y-m-d", allowInput: true, onReady: function () { window.ready++; } })');
        assert.equal(page.w.ready, 1);
        assert.equal(picker, page.container.querySelector('.h')._flatpickr);
    }
    // an option in a data-* attribute of the input (flatpickr reads those)
    const data = both();
    data.forEach((page) => page.fields('date', 1, { attributes: ATTRIBUTE + '="1" data-min-date="2026-01-01"' }));
    assert.equal(data[1].calendars(), 1);
    assert.equal(data[1].html(), data[0].html());
    // a default set for every picker
    const defaults = both();
    defaults.forEach((page) => {
        page.w.flatpickr.setDefaults({ minDate: '2026-01-01' });
        page.fields('date', 1);
    });
    assert.equal(defaults[1].calendars(), 1);
    assert.equal(defaults[1].html(), defaults[0].html());
});

test('real: window.flatpickr still is flatpickr for everything else', real, () => {
    const [eager, lazy] = both();
    assert.deepEqual(Object.keys(lazy.w.flatpickr).sort(), Object.keys(eager.w.flatpickr).concat('exmentLazyDatePicker').sort());
    assert.ok(lazy.w.flatpickr.l10ns.ja);
    assert.equal(lazy.w.flatpickr.formatDate(lazy.w.flatpickr.parseDate('2026-11-05', 'Y-m-d'), 'Y/m/d'), '2026/11/05');
    // a selector, a list, jQuery: flatpickr's own, also for marked inputs
    lazy.container.innerHTML = '<input class="a" ' + ATTRIBUTE + '="1"><input class="b" ' + ATTRIBUTE + '="1"><input class="c" ' + ATTRIBUTE + '="1"><input class="c" ' + ATTRIBUTE + '="1">';
    const one = lazy.w.flatpickr('.a', { dateFormat: 'Y-m-d', allowInput: true });
    assert.equal(one, lazy.container.querySelector('.a')._flatpickr);
    assert.equal(lazy.$('.b').flatpickr({ dateFormat: 'Y-m-d' }), lazy.container.querySelector('.b')._flatpickr);
    assert.equal(lazy.w.flatpickr(lazy.container.querySelectorAll('.c'), {}).length, 2);
    assert.equal(lazy.calendars(), 4);
    // a waiting input that gets a picker another way: that picker stays, a focus makes no second one
    lazy.container.innerHTML = '';
    const [input] = lazy.fields('date', 1);
    assert.ok(lazy.w.Exment.LazyDatePicker.isWaiting(input));
    const own = lazy.$(input).flatpickr({ dateFormat: 'Y-m-d', allowInput: true });
    lazy.focus(input);
    assert.equal(input._flatpickr, own);
    assert.equal(lazy.w.document.querySelectorAll('.flatpickr-calendar').length, 1 + 4);
});

test('real: read-only and disabled fields, and a phone', real, () => {
    // read-only: flatpickr opens its calendar on a read-only input too - the same now
    const readonly = both().map((page) => {
        const [input] = page.fields('date', 1, { attributes: ATTRIBUTE + '="1" readonly' });
        page.focus(input);
        return page.html();
    });
    assert.equal(readonly[1], readonly[0]);
    // disabled: never opened; no picker is made at all now
    const disabled = both().map((page) => {
        const [input] = page.fields('date', 1, { attributes: ATTRIBUTE + '="1" disabled' });
        return [page.container.innerHTML, input.value, page.calendars()];
    });
    assert.deepEqual(disabled[1].slice(0, 2), disabled[0].slice(0, 2));
    assert.equal(disabled[1][2], 0);

    // a phone. With week numbers (admin-core's fields) flatpickr keeps its own calendar: the picker waits.
    const phone = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148';
    const weeks = [false, true].map((lazy) => {
        const page = open({ lazy, userAgent: phone });
        const [input] = page.fields('date', 1);
        const before = page.container.innerHTML;
        input.dispatchEvent(new page.w.Event('touchstart', { bubbles: true }));
        input.focus();
        page.frame();
        return [before, page.html(), page.w.document.querySelectorAll('.flatpickr-mobile').length];
    });
    assert.deepEqual(weeks[1], weeks[0]);
    assert.equal(weeks[1][2], 0);
    // Without week numbers flatpickr swaps the input for the date input of the browser when the picker is
    // made: made at once, as before.
    const native = [false, true].map((lazy) => {
        const page = open({ lazy, userAgent: phone });
        page.fields('date', 1, { config: Object.assign({}, KINDS.date.config, { weekNumbers: false }) });
        return [page.html(), page.w.document.querySelectorAll('.flatpickr-mobile').length];
    });
    assert.deepEqual(native[1], native[0]);
    assert.equal(native[1][1], 1);
});
