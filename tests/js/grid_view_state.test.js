// The pinned columns and the grouping column of the data list (public/vendor/exment/js/grid_tools.js),
// without a browser: node --test tests/js
// Both are kept per view in localStorage (#3022): set on one view, they do not throw away what was set on
// another view of the table, and they are still there when the browser is opened again. The parts that
// read and write them are read from the file (between their markers) and run here with a fake storage.
'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const file = path.join(__dirname, '..', '..', 'public', 'vendor', 'exment', 'js', 'grid_tools.js');
const source = fs.readFileSync(file, 'utf8');

function part(name) {
    const match = source.match(new RegExp('// exm-' + name + ':begin([\\s\\S]*?)// exm-' + name + ':end'));
    assert.ok(match, 'grid_tools.js has the part ' + name);
    return match[1];
}

function fakeStorage() {
    const data = new Map();
    return {
        data,
        getItem: (k) => (data.has(k) ? data.get(k) : null),
        setItem: (k, v) => data.set(k, String(v)),
        removeItem: (k) => data.delete(k),
    };
}

// a toolbar box: its attributes and the columns of its menu
function box(attrs, itemSelector, cols) {
    return {
        getAttribute: (name) => (name in attrs ? attrs[name] : null),
        querySelectorAll: (sel) => (sel === itemSelector
            ? cols.map((c) => ({ getAttribute: (n) => (n === 'data-col' ? c : null) }))
            : []),
    };
}

function load() {
    const pinPrefix = source.match(/var PIN_PREFIX = '([^']+)';/);
    assert.ok(pinPrefix, 'grid_tools.js has PIN_PREFIX');
    const context = { window: { localStorage: fakeStorage(), sessionStorage: fakeStorage() } };
    vm.createContext(context);
    vm.runInContext(
        "var PIN_PREFIX = '" + pinPrefix[1] + "';\n"
        + part('grid-store') + part('grid-pins') + part('grid-view-state')
        + '\nthis.api = { storedPins, storedGroup, readViewPins, writeViewPins, readGroup, writeGroup, writePins,'
        + ' PIN_PREFIX, GROUP_VIEW_PREFIX };',
        context,
        { filename: file }
    );
    return { api: context.api, local: context.window.localStorage, session: context.window.sessionStorage };
}

const plain = (v) => (v === null ? null : JSON.parse(JSON.stringify(v)));

test('grid_tools.js can be read', () => {
    assert.doesNotThrow(() => new vm.Script(source, { filename: file }));
});

test('the grouping column is kept per view, in localStorage', () => {
    const { api, local, session } = load();
    const a = box({ 'data-key': 't.u1', 'data-view-key': 't.u1.vA' }, '.exm-group-item', ['', 'state', 'owner']);
    const b = box({ 'data-key': 't.u1', 'data-view-key': 't.u1.vB' }, '.exm-group-item', ['', 'state', 'owner']);

    api.writeGroup(a, 'state');
    api.writeGroup(b, 'owner');

    assert.equal(api.readGroup(a), 'state', 'setting view B does not clear view A');
    assert.equal(api.readGroup(b), 'owner');
    assert.equal(local.getItem(api.GROUP_VIEW_PREFIX + 't.u1.vA'), 'state', 'localStorage survives closing the browser');
    assert.equal(session.data.size, 0, 'nothing in sessionStorage');

    api.writeGroup(a, '');
    assert.equal(api.readGroup(a), '', 'no grouping');
    assert.equal(local.getItem(api.GROUP_VIEW_PREFIX + 't.u1.vA'), null, 'no grouping removes the entry');
    assert.equal(api.readGroup(b), 'owner');
});

test('a stored grouping column the view does not have any more is not used', () => {
    const { api } = load();
    const before = box({ 'data-key': 't.u1', 'data-view-key': 't.u1.vA' }, '.exm-group-item', ['', 'state']);
    api.writeGroup(before, 'state');
    const after = box({ 'data-key': 't.u1', 'data-view-key': 't.u1.vA' }, '.exm-group-item', ['', 'owner']);
    assert.equal(api.readGroup(after), '');
    assert.equal(api.storedGroup('state', []), '');
    assert.equal(api.storedGroup(null, ['state']), '');
});

test('the pinned columns are kept per view', () => {
    const { api } = load();
    const a = box({ 'data-key': 't.u1', 'data-view-key': 't.u1.vA' }, '.exm-pin-item', ['c1', 'c2', 'c3']);
    const b = box({ 'data-key': 't.u1', 'data-view-key': 't.u1.vB' }, '.exm-pin-item', ['c1', 'c2', 'c3']);

    assert.equal(api.readViewPins(a), null, 'never chosen: the default pins');
    api.writeViewPins(a, ['c1', 'c2']);
    api.writeViewPins(b, ['c3']);
    assert.deepEqual(plain(api.readViewPins(a)), ['c1', 'c2'], 'setting view B does not clear view A');
    assert.deepEqual(plain(api.readViewPins(b)), ['c3']);

    api.writeViewPins(a, []);
    assert.deepEqual(plain(api.readViewPins(a)), [], 'unpinned everything stays unpinned');
});

test('a view without its own pins takes the per-table pins stored before', () => {
    const { api } = load();
    // what earlier versions wrote: one set per table
    api.writePins('t.u1', ['c1', 'gone']);
    const a = box({ 'data-key': 't.u1', 'data-view-key': 't.u1.vA' }, '.exm-pin-item', ['c1', 'c2']);
    assert.deepEqual(plain(api.readViewPins(a)), ['c1'], 'the old set, without the columns this view does not have');

    // the view's own set wins once there is one
    api.writeViewPins(a, ['c2']);
    assert.deepEqual(plain(api.readViewPins(a)), ['c2']);

    // an old set made for columns this view does not have: as if never chosen
    const other = box({ 'data-key': 't.u1', 'data-view-key': 't.u1.vB' }, '.exm-pin-item', ['x1', 'x2']);
    assert.equal(api.readViewPins(other), null);

    // an old "unpinned everything" stays unpinned
    api.writePins('t.u2', []);
    const c = box({ 'data-key': 't.u2', 'data-view-key': 't.u2.vA' }, '.exm-pin-item', ['c1', 'c2']);
    assert.deepEqual(plain(api.readViewPins(c)), []);
});

test('a box without a view key keeps using the per-table key', () => {
    const { api, local } = load();
    const old = box({ 'data-key': 't.u1' }, '.exm-pin-item', ['c1', 'c2']);
    api.writeViewPins(old, ['c2']);
    assert.equal(local.getItem(api.PIN_PREFIX + 't.u1'), '["c2"]');
    assert.deepEqual(plain(api.readViewPins(old)), ['c2']);
});

test('a broken stored entry does not take the grid down', () => {
    const { api, local } = load();
    local.setItem(api.PIN_PREFIX + 't.u1.vA', '{not json');
    const a = box({ 'data-key': 't.u1', 'data-view-key': 't.u1.vA' }, '.exm-pin-item', ['c1']);
    assert.deepEqual(plain(api.readViewPins(a)), []);
});
