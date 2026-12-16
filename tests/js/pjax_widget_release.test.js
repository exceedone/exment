// Page change with the widgets that keep something outside the page (public/vendor/exment/js/common.js),
// without a browser:
// node --test tests/js
// Bootstrap 5 keeps every instance (tooltip, dropdown, ...) in a Map by element until dispose(); select2
// 4.0.13 keeps every instance in a cache of its own until destroy (and forgets the box it drew);
// bootstrap-fileinput listens on the window, the document and its preview dialog in <body> for every file
// input. Before PJAX replaces the page they are let go of, so the old pages do not stay in the memory.
// The script runs here with a small stand-in of the page, of jQuery and of the three libraries (they are
// not in this repository, they come with exment-admin-core). pjax_widget_release_real.test.js runs the
// same with the real libraries when they are found.
'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const file = path.join(__dirname, '..', '..', 'public', 'vendor', 'exment', 'js', 'common.js');
const source = fs.readFileSync(file, 'utf8');

class El {
    constructor(tagName = 'div', className = '', attributes = {}) {
        this.nodeType = 1;
        this.tagName = tagName.toUpperCase();
        this.className = className;
        this.attributes = Object.assign({}, attributes);
        this.children = [];
        this.parentNode = null;
        this.data = {};
        const el = this;
        this.classList = {
            contains: (name) => el.className.split(/\s+/).includes(name),
            remove: (name) => { el.className = el.className.split(/\s+/).filter((c) => c !== name).join(' '); },
        };
    }
    get id() { return this.attributes.id || ''; }
    appendChild(el) { el.parentNode = this; this.children.push(el); return el; }
    removeChild(el) { this.children = this.children.filter((c) => c !== el); el.parentNode = null; return el; }
    // PJAX: container.html(...) - the old elements leave, nothing else is told to anybody
    replaceChildren(...els) { this.children.forEach((c) => { c.parentNode = null; }); this.children = []; els.forEach((el) => this.appendChild(el)); }
    all(found = []) { this.children.forEach((c) => { found.push(c); c.all(found); }); return found; }
    contains(el) { for (let p = el; p; p = p.parentNode) { if (p === this) { return true; } } return false; }
    hasAttribute(name) { return name in this.attributes; }
    getAttribute(name) { return name in this.attributes ? this.attributes[name] : null; }
    removeAttribute(name) { delete this.attributes[name]; }
    // one simple selector: tag, .class, [attr], [attr="value"]
    matchesOne(selector) {
        const parts = selector.match(/^([a-z0-9]*)((?:\.[\w-]+|\[[\w-]+(?:="[^"]*")?\])*)$/i);
        assert.ok(parts, 'selector not known to the stand-in: ' + selector);
        if (parts[1] && parts[1].toUpperCase() !== this.tagName) {
            return false;
        }
        return (parts[2].match(/\.[\w-]+|\[[\w-]+(?:="[^"]*")?\]/g) || []).every((p) => {
            if (p[0] === '.') {
                return this.classList.contains(p.slice(1));
            }
            const m = p.match(/^\[([\w-]+)(?:="([^"]*)")?\]$/);
            return this.hasAttribute(m[1]) && (m[2] === undefined || this.attributes[m[1]] === m[2]);
        });
    }
    querySelectorAll(selector) {
        const list = selector.split(',').map((s) => s.trim());
        return this.all().filter((el) => list.some((s) => el.matchesOne(s)));
    }
}

function load() {
    const page = { handlers: {} };
    const body = page.body = new El('body');
    const documentStub = {
        addEventListener: () => {},
        getElementById: (id) => body.all().find((el) => el.id === id) || null,
        querySelectorAll: (selector) => body.querySelectorAll(selector),
    };
    // the handlers jQuery keeps for the window and the document: [{type, ns, who}]
    page.windowHandlers = [];
    page.documentHandlers = [];
    // off('.fileinput_<id>') of jQuery: the handlers of that namespace leave (other calls of off(): nothing kept here)
    const off = (list, ns) => {
        if (typeof ns === 'string' && /^\.fileinput_\w+$/.test(ns)) {
            for (let i = list.length - 1; i >= 0; i--) {
                if (list[i].ns === ns) {
                    list.splice(i, 1);
                }
            }
        }
        return chain;
    };

    // every other call of jQuery answers itself (nothing found, nothing done)
    const chain = new Proxy(function () {}, {
        get: (target, name) => {
            if (name === 'on') {
                return (event, fn) => { if (typeof fn === 'function') { (page.handlers[event] = page.handlers[event] || []).push(fn); } return chain; };
            }
            if (name === 'length') {
                return 0;
            }
            return name === Symbol.toPrimitive ? () => '' : chain;
        },
        apply: () => chain,
    });
    const context = { console, setTimeout: () => 0, clearTimeout: () => {}, document: documentStub };
    const $ = (target) => {
        if (target === documentStub) {
            return new Proxy(function () {}, { get: (t, name) => (name === 'off' ? (ns) => off(page.documentHandlers, ns) : chain[name]) });
        }
        // the window: inside the script it is the global object of the script, not the object given to vm
        if (target && !(target instanceof El) && target.document === documentStub) {
            return new Proxy(function () {}, { get: (t, name) => (name === 'off' ? (ns) => off(page.windowHandlers, ns) : chain[name]) });
        }
        if (target instanceof El) {
            return {
                length: 1,
                0: target,
                data: (name) => target.data[name],
                // remove() of jQuery: out of the page, the handlers and the data of the element with it
                remove: () => { if (target.parentNode) { target.parentNode.removeChild(target); } target.handlers = []; target.data = {}; },
                select2: (method) => { assert.equal(method, 'destroy'); target.data.select2.destroy(); },
            };
        }
        return chain;
    };
    $.data = (el, name) => (el && el.data ? el.data[name] : undefined);
    $.fn = {};
    context.$ = context.jQuery = $;
    context.window = context;
    vm.createContext(context);
    // the last statement of a script is its value: the class (a "var" of the script is not on the context in every node)
    page.CommonEvent = vm.runInContext(source + '\n;Exment.CommonEvent;', context, { filename: file });
    page.context = context;

    // ---- Bootstrap 5: the instances in a Map by element, taken out by dispose() only -----------------
    const instances = page.bootstrapInstances = new Map(); // element => {Tooltip: instance, ...}
    page.popperListeners = 0; // scroll and resize of the window, while a tip is shown
    page.touchListeners = 0;  // the empty mouseover listeners on the children of <body>, while a tip is shown
    page.log = [];
    const component = (name) => ({
        getInstance: (el) => (instances.get(el) || {})[name] || null,
        make(el, { shown = false, failing = false } = {}) {
            const instance = {
                name,
                _config: { animation: true },
                tip: null,
                _isShown: () => !!instance.tip,
                show() { instance.tip = body.appendChild(new El('div', name.toLowerCase() + ' fade show')); page.popperListeners += 2; page.touchListeners += 1; },
                hide() {
                    page.log.push('hide ' + name + ' animation=' + instance._config.animation + ' fade=' + instance.tip.classList.contains('fade'));
                    page.touchListeners -= 1;
                    // without animation hide() finishes at once: the tip is removed, the Popper destroyed
                    body.removeChild(instance.tip);
                    instance.tip = null;
                    page.popperListeners -= 2;
                },
                dispose() {
                    if (failing) { throw new Error('dispose failed'); }
                    page.log.push('dispose ' + name);
                    if (instance.tip) { body.removeChild(instance.tip); instance.tip = null; page.popperListeners -= 2; }
                    const of = instances.get(el);
                    delete of[name];
                    if (Object.keys(of).length === 0) { instances.delete(el); }
                },
            };
            const of = instances.get(el) || {};
            of[name] = instance;
            instances.set(el, of);
            if (shown) { instance.show(); }
            return instance;
        },
    });
    context.bootstrap = {};
    ['Tooltip', 'Popover', 'Dropdown', 'Collapse', 'Tab', 'Modal'].forEach((name) => { context.bootstrap[name] = component(name); });
    page.instancesOutOfThePage = () => Array.from(instances.keys()).filter((el) => !body.contains(el)).length;

    // ---- select2 4.0.13: the cache by data-select2-id, destroy() forgets the box ------------------
    const cache = page.select2Cache = {};
    let nextId = 0;
    const store = (el, name, value) => {
        if (!el.hasAttribute('data-select2-id')) { el.attributes['data-select2-id'] = String(++nextId); }
        const id = el.attributes['data-select2-id'];
        (cache[id] = cache[id] || {})[name] = value;
    };
    const utils = {
        __cache: cache,
        RemoveData(el) { delete cache[el.getAttribute('data-select2-id')]; el.removeAttribute('data-select2-id'); },
    };
    $.fn.select2 = { amd: { require: (name) => { assert.equal(name, 'select2/utils'); return utils; } } };
    page.observers = 0;
    page.select2 = (select) => {
        const option = select.appendChild(new El('option'));
        const box = select.parentNode.appendChild(new El('span', 'select2 select2-container'));
        const clear = box.appendChild(new El('span', 'select2-selection__clear'));
        const dropdown = new El('span', 'select2-dropdown');
        const instance = {
            $container: { 0: box, length: 1 },
            $dropdown: { 0: dropdown, length: 1 },
            destroyed: 0,
            destroy() {
                instance.destroyed++;
                box.parentNode.removeChild(box);
                page.observers--;
                select.className = select.className.replace('select2-hidden-accessible', '').trim();
                // as the library: the select and its options leave the cache, the box does not
                utils.RemoveData(select);
                utils.RemoveData(option);
                delete select.data.select2;
            },
        };
        select.className += ' select2-hidden-accessible';
        select.data.select2 = instance;
        page.observers++;
        store(select, 'select2', instance);
        store(option, 'data', { element: option });
        store(box, 'element', select);
        store(clear, 'data', { element: option });
        // an option drawn in the dropdown (it was opened once): not in the container
        store(dropdown.appendChild(new El('li', 'select2-results__option')), 'data', { element: option });
        // an option that was drawn and thrown away: no element is left, only the entry
        cache['thrown-' + (++nextId)] = { data: { element: option } };
        // the "x" of the box that was drawn before the value changed: a list of the chosen options
        cache['thrown-' + (++nextId)] = { data: [{ element: option }] };
        return instance;
    };

    // ---- bootstrap-fileinput: listeners by input on the window, the document and the dialog in <body> ----
    let inputNo = 0;
    page.fileinput = (input) => {
        const ns = '.fileinput_' + (input.id || 'kv_' + (++inputNo));
        const instance = { namespace: ns };
        input.data.fileinput = instance;
        page.windowHandlers.push({ type: 'resize', ns, who: instance });
        ['fullscreenchange', 'dragenter', 'dragover', 'drop'].forEach((type) => page.documentHandlers.push({ type, ns, who: instance }));
        let modal = documentStub.getElementById('kvFileinputModal');
        if (!modal) {
            modal = body.appendChild(new El('div', 'file-zoom-dialog modal fade', { id: 'kvFileinputModal' }));
            modal.handlers = [];
        }
        ['show', 'shown', 'hide', 'hidden', 'loaded'].forEach((type) => modal.handlers.push({ type, who: instance }));
        return instance;
    };
    page.modalHandlers = () => { const modal = documentStub.getElementById('kvFileinputModal'); return modal ? modal.handlers.length : 0; };

    // a page: K rows, each with a button with a tooltip, a select2 and a file input; a dropdown and a collapse
    page.fill = (container, k) => {
        const made = { tooltips: [], selects: [], files: [] };
        for (let i = 0; i < k; i++) {
            const row = container.appendChild(new El('tr'));
            const button = row.appendChild(new El('a', 'btn', { 'data-bs-toggle': 'tooltip', 'data-bs-original-title': 'remove' }));
            made.tooltips.push(context.bootstrap.Tooltip.make(button));
            made.selects.push(page.select2(row.appendChild(new El('select', 'form-control'))));
            const input = row.appendChild(new El('input', '', { type: 'file', id: 'file_' + i }));
            made.files.push(page.fileinput(input));
            made.input = input;
        }
        made.menu = context.bootstrap.Dropdown.make(container.appendChild(new El('button', 'dropdown-toggle', { 'data-bs-toggle': 'dropdown' })));
        made.filter = context.bootstrap.Collapse.make(container.appendChild(new El('div', 'collapse')));
        // the link that is clicked to leave the page: its tooltip is shown at that moment
        made.link = container.appendChild(new El('a', '', { 'data-bs-toggle': 'tooltip' }));
        return made;
    };
    page.counts = () => ({
        bootstrap: instances.size,
        outOfThePage: page.instancesOutOfThePage(),
        popper: page.popperListeners,
        touch: page.touchListeners,
        select2Cache: Object.keys(cache).length,
        observers: page.observers,
        window: page.windowHandlers.length,
        document: page.documentHandlers.length,
        dialog: page.modalHandlers(),
        body: body.children.length,
    });
    return page;
}

test('Bootstrap: the instances of the elements in the container are disposed; the others stay', () => {
    const page = load();
    const header = page.body.appendChild(new El('a', '', { 'data-bs-toggle': 'tooltip' }));
    const outside = page.context.bootstrap.Tooltip.make(header, { shown: true });
    const container = page.body.appendChild(new El());
    const button = container.appendChild(new El('a', '', { 'data-bs-toggle': 'tooltip' }));
    page.context.bootstrap.Tooltip.make(button, { shown: true });
    // a popover made by script: no data-bs-toggle, it has the title the popover took
    page.context.bootstrap.Popover.make(container.appendChild(new El('a', '', { 'data-bs-original-title': 'help' })));
    page.context.bootstrap.Dropdown.make(container.appendChild(new El('button', '', { 'data-bs-toggle': 'dropdown' })));
    page.context.bootstrap.Collapse.make(container.appendChild(new El('div', 'collapse')));
    page.context.bootstrap.Tab.make(container.appendChild(new El('a', '', { 'data-bs-toggle': 'tab' })));
    const closed = container.appendChild(new El('div', 'modal fade'));
    page.context.bootstrap.Modal.make(closed);
    const open = container.appendChild(new El('div', 'modal fade show'));
    page.context.bootstrap.Modal.make(open);
    // an element with nothing of Bootstrap, and one whose dispose() fails
    container.appendChild(new El('input', 'form-control'));
    page.context.bootstrap.Tooltip.make(container.appendChild(new El('i', '', { 'data-bs-toggle': 'tooltip' })), { failing: true });
    page.context.bootstrap.Dropdown.make(container.appendChild(new El('button', 'last', { 'data-bs-toggle': 'dropdown' })));

    // the one that fails does not stop the one after it; the modal that is open is left alone
    assert.equal(page.CommonEvent.disposeBootstrapInstances(container), 7);
    // the tooltip that was shown is hidden first, at once (no fade), then disposed
    assert.deepEqual(page.log.slice(0, 2), ['hide Tooltip animation=false fade=false', 'dispose Tooltip']);
    assert.equal(page.context.bootstrap.Modal.getInstance(closed), null);
    assert.ok(page.context.bootstrap.Modal.getInstance(open));
    // left: the tooltip of the header (shown, untouched), the modal that is open, the one that fails
    assert.equal(page.bootstrapInstances.size, 3);
    assert.equal(page.context.bootstrap.Tooltip.getInstance(header), outside);
    assert.ok(outside.tip);
    assert.equal(page.popperListeners, 2);
    assert.equal(page.touchListeners, 1);
    // a second call finds nothing more to dispose
    const logged = page.log.length;
    assert.equal(page.CommonEvent.disposeBootstrapInstances(container), 0);
    assert.equal(page.log.length, logged);
});

test('Bootstrap: nothing to look in, or no Bootstrap on the page', () => {
    const page = load();
    const container = page.body.appendChild(new El());
    page.context.bootstrap.Tooltip.make(container.appendChild(new El('a', '', { 'data-bs-toggle': 'tooltip' })));
    assert.equal(page.CommonEvent.disposeBootstrapInstances(null), 0);
    assert.equal(page.CommonEvent.disposeBootstrapInstances({ nodeType: 9 }), 0);
    const bootstrap = page.context.bootstrap;
    page.context.bootstrap = undefined;
    assert.equal(page.CommonEvent.disposeBootstrapInstances(container), 0);
    page.context.bootstrap = bootstrap;
    assert.equal(page.CommonEvent.disposeBootstrapInstances(container), 1);
});

test('select2: destroyed, and what the library forgets in its cache is taken out; the others stay', () => {
    const page = load();
    const header = page.body.appendChild(new El('div'));
    const outside = page.select2(header.appendChild(new El('select')));
    const container = page.body.appendChild(new El());
    const row = container.appendChild(new El('div'));
    const inside = [page.select2(row.appendChild(new El('select'))), page.select2(row.appendChild(new El('select')))];
    // a plain select, and an element select2 marked whose select2 is gone already
    row.appendChild(new El('select', 'form-control'));
    row.appendChild(new El('select', 'select2-hidden-accessible'));
    assert.equal(Object.keys(page.select2Cache).length, 21);

    assert.equal(page.CommonEvent.destroySelect2s(container), 2);
    inside.forEach((instance) => assert.equal(instance.destroyed, 1));
    assert.equal(outside.destroyed, 0);
    // only the seven entries of the select2 outside the container are left
    assert.equal(Object.keys(page.select2Cache).length, 7);
    assert.equal(page.observers, 1);
    assert.equal(page.CommonEvent.destroySelect2s(container), 0);
    inside.forEach((instance) => assert.equal(instance.destroyed, 1));
    assert.equal(page.CommonEvent.destroySelect2s(null), 0);
});

test('select2: a destroy that fails does not stop the next one', () => {
    const page = load();
    const container = page.body.appendChild(new El());
    const broken = page.select2(container.appendChild(new El('div')).appendChild(new El('select')));
    broken.destroy = () => { throw new Error('destroy failed'); };
    const good = page.select2(container.appendChild(new El('div')).appendChild(new El('select')));
    assert.equal(page.CommonEvent.destroySelect2s(container), 1);
    assert.equal(good.destroyed, 1);
});

test('file inputs: their handlers leave the window and the document; the dialog leaves when nobody else uses it', () => {
    const page = load();
    const container = page.body.appendChild(new El());
    const a = container.appendChild(new El('input', '', { type: 'file', id: 'a' }));
    const b = container.appendChild(new El('input', '', { type: 'file' }));
    container.appendChild(new El('input', '', { type: 'file' })); // a file input without the library
    container.appendChild(new El('input', '', { type: 'text' }));
    page.fileinput(a);
    page.fileinput(b);
    assert.deepEqual([page.windowHandlers.length, page.documentHandlers.length, page.modalHandlers()], [2, 8, 10]);

    assert.equal(page.CommonEvent.releaseFileInputs(container), 2);
    assert.deepEqual([page.windowHandlers.length, page.documentHandlers.length, page.modalHandlers()], [0, 0, 0]);
    assert.equal(page.context.document.getElementById('kvFileinputModal'), null);
    // the next file input makes the dialog again, as on the first page
    page.fileinput(a);
    assert.equal(page.modalHandlers(), 5);
    assert.equal(page.CommonEvent.releaseFileInputs(null), 0);
});

test('file inputs: the dialog stays while a file input outside the container uses it, or while it is open', () => {
    const page = load();
    const outside = page.body.appendChild(new El('input', '', { type: 'file', id: 'in_modal' }));
    const kept = page.fileinput(outside);
    const container = page.body.appendChild(new El());
    page.fileinput(container.appendChild(new El('input', '', { type: 'file', id: 'a' })));

    assert.equal(page.CommonEvent.releaseFileInputs(container), 1);
    // the handlers of the input outside are all there; the dialog is not removed
    assert.deepEqual(page.windowHandlers.map((h) => h.who), [kept]);
    assert.equal(page.documentHandlers.length, 4);
    assert.ok(page.context.document.getElementById('kvFileinputModal'));

    // no input outside any more, but the dialog is open (a preview is shown): left alone
    page.body.removeChild(outside);
    page.fileinput(container.appendChild(new El('input', '', { type: 'file', id: 'b' })));
    const modal = page.context.document.getElementById('kvFileinputModal');
    modal.className += ' show';
    assert.equal(page.CommonEvent.releaseFileInputs(container), 2);
    assert.ok(page.context.document.getElementById('kvFileinputModal'));
    modal.classList.remove('show');
    assert.equal(page.CommonEvent.releaseFileInputs(container), 2);
    assert.equal(page.context.document.getElementById('kvFileinputModal'), null);

    // a container without a file input never touches the dialog
    page.fileinput(page.body.appendChild(new El('input', '', { type: 'file', id: 'c' })));
    assert.equal(page.CommonEvent.releaseFileInputs(page.body.appendChild(new El())), 0);
    assert.ok(page.context.document.getElementById('kvFileinputModal'));
});

test('one step that fails does not stop the others', () => {
    const page = load();
    const container = page.body.appendChild(new El());
    page.fill(container, 2);
    page.CommonEvent.destroySelect2s = () => { throw new Error('select2 failed'); };
    assert.deepEqual(Object.assign({}, page.CommonEvent.releaseWidgets(container)), { bootstrap: 4, select2: 0, fileinput: 2 });
});

test('K rows, M page changes: what is kept outside the page is that of the page shown', () => {
    const K = 30;
    const M = 20;
    const page = load();
    page.CommonEvent.AddEventOnce();
    // outside the container: a tooltip in the header (shown), a select2 in the header
    const header = page.body.appendChild(new El('div'));
    const headerTip = page.context.bootstrap.Tooltip.make(header.appendChild(new El('a', '', { 'data-bs-toggle': 'tooltip' })), { shown: true });
    const headerSelect = page.select2(header.appendChild(new El('select')));
    const container = page.body.appendChild(new El());
    let made = page.fill(container, K);
    const first = page.counts();
    assert.equal(first.bootstrap, K + 3);
    assert.equal(first.select2Cache, 7 * (K + 1));
    assert.deepEqual([first.window, first.document, first.dialog], [K, 4 * K, 5 * K]);

    assert.equal((page.handlers['pjax:beforeReplace'] || []).length, 1);
    for (let i = 0; i < M; i++) {
        // the link with a tooltip is clicked: its tooltip is shown when the page leaves
        page.context.bootstrap.Tooltip.make(made.link, { shown: true });
        // as jquery.pjax does: 'pjax:beforeReplace' on the container, then the new content, then its widgets
        page.handlers['pjax:beforeReplace'].forEach((fn) => fn({ target: container }));
        // a second time changes nothing more
        const once = page.counts();
        page.handlers['pjax:beforeReplace'].forEach((fn) => fn({ target: container }));
        assert.deepEqual(page.counts(), once);
        container.replaceChildren();
        made = page.fill(container, K);
        // not K x (pages opened): without the cleanup it is K more with every page
        assert.deepEqual(page.counts(), first);
        assert.equal(page.instancesOutOfThePage(), 0);
    }

    // what is outside the container was never touched
    assert.equal(page.context.bootstrap.Tooltip.getInstance(header.children[0]), headerTip);
    assert.ok(headerTip.tip);
    assert.equal(headerSelect.destroyed, 0);
    // the widgets of the page shown now are alive
    assert.equal(page.context.bootstrap.Tooltip.getInstance(container.children[0].children[0]), made.tooltips[0]);
    made.selects.forEach((instance) => assert.equal(instance.destroyed, 0));
    assert.equal(made.input.data.fileinput, made.files[K - 1]);
});

test('without the cleanup the stand-in piles up like the page did (the test can fail)', () => {
    const K = 30;
    const M = 20;
    const page = load();
    const container = page.body.appendChild(new El());
    let made = page.fill(container, K);
    for (let i = 0; i < M; i++) {
        page.context.bootstrap.Tooltip.make(made.link, { shown: true });
        container.replaceChildren();
        made = page.fill(container, K);
    }
    const counts = page.counts();
    // every tooltip, dropdown and collapse of every page, with its element
    assert.equal(counts.bootstrap, (K + 2) * (M + 1) + M);
    assert.equal(counts.outOfThePage, (K + 2) * M + M);
    // the Popper of the tooltip that was shown when the page left, and the tip in <body>
    assert.equal(counts.popper, 2 * M);
    assert.equal(counts.touch, M);
    assert.equal(counts.select2Cache, 7 * K * (M + 1));
    assert.equal(counts.observers, K * (M + 1));
    // the file inputs have the same id on every page here, so the library replaces the handlers of the
    // window and the document itself; the ones on the dialog are never removed
    assert.equal(counts.dialog, 5 * K * (M + 1));
});
