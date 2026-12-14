// The copy of a row of a child table (public/vendor/exment/js/hasmany-copy.js), without a browser:
// node --test tests/js
// While the values are put into the new row and 'change' is fired on them, the row is marked as being
// copied, so the form linkage (changedata, linkage) leaves the copied values alone (#3043). The script
// runs here with a small stand-in of the page and of jQuery.
'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const COPYING = 'data-exment-row-copying';

// ---------------------------------------------------------------- a small page

class El {
    constructor(tagName, attrs = {}) {
        this.tagName = tagName.toUpperCase();
        this.attrs = Object.assign({}, attrs);
        this.children = [];
        this.parent = null;
        this.value = attrs.value || '';
        this.checked = false;
        this.multiple = false;
        this.handlers = {};
    }
    getAttribute(name) { return name in this.attrs ? this.attrs[name] : null; }
    setAttribute(name, value) { this.attrs[name] = String(value); }
    removeAttribute(name) { delete this.attrs[name]; }
    append(...els) { els.forEach((el) => { el.parent = this; this.children.push(el); }); return this; }
    appendChild(el) { return this.append(el); }
    get options() { return this.children.filter((c) => c.tagName === 'OPTION'); }
    descendants() { return this.children.flatMap((c) => [c, ...c.descendants()]); }
}

class Option extends El {
    constructor(text, value, defaultSelected, selected) {
        super('option', { value });
        this.text = text;
        this.value = value;
        this.selected = !!selected;
    }
}

function select(name, options) {
    const el = new El('select', { name });
    options.forEach(([value, text, selected]) => el.append(new Option(text, value, false, selected)));
    return el;
}

function matches(el, sel) {
    if (sel.startsWith('.')) {
        return String(el.getAttribute('class') || '').split(/\s+/).includes(sel.slice(1));
    }
    const m = sel.match(/^\[([^\]=]+)\]$/);
    if (m) {
        return el.getAttribute(m[1]) !== null;
    }
    return false; // other selectors are not used for the elements of this page
}

function make$() {
    const wrap = (els) => {
        const w = {
            els,
            get length() { return els.length; },
            0: els[0],
            find: (sel) => wrap(els.flatMap((e) => e.descendants()).filter((e) => matches(e, sel))),
            each(fn) {
                for (let i = 0; i < els.length; i++) {
                    if (fn.call(els[i], i, els[i]) === false) break;
                }
                return w;
            },
            toArray: () => els.slice(),
            filter: (fn) => wrap(els.filter((e, i) => fn.call(e, i, e))),
            first: () => wrap(els.slice(0, 1)),
            last: () => wrap(els.slice(-1)),
            is: (sel) => els.some((e) => matches(e, sel)),
            attr(name, value) {
                if (value === undefined) return els.length ? els[0].getAttribute(name) : undefined;
                els.forEach((e) => e.setAttribute(name, value));
                return w;
            },
            removeAttr(name) { els.forEach((e) => e.removeAttribute(name)); return w; },
            closest(sel) {
                const found = [];
                els.forEach((e) => {
                    for (let c = e; c; c = c.parent) {
                        if (matches(c, sel)) { found.push(c); break; }
                    }
                });
                return wrap(found);
            },
            prev: () => wrap([]),
            prevAll: () => wrap([]),
            insertAfter(target) {
                const t = target.els[0];
                els.forEach((e) => {
                    const from = e.parent.children;
                    from.splice(from.indexOf(e), 1);
                    const to = t.parent.children;
                    to.splice(to.indexOf(t) + 1, 0, e);
                    e.parent = t.parent;
                });
                return w;
            },
            val(v) {
                if (v === undefined) return els.length ? els[0].value : undefined;
                els.forEach((e) => {
                    if (e.tagName === 'SELECT') {
                        const values = Array.isArray(v) ? v : [v];
                        e.options.forEach((o) => { o.selected = values.includes(o.value); });
                        const on = e.options.find((o) => o.selected);
                        e.value = on ? on.value : '';
                    } else {
                        e.value = v;
                    }
                });
                return w;
            },
            // an event goes up from the element, like a delegated jQuery event
            trigger(type) {
                els.forEach((target) => {
                    for (let c = target; c; c = c.parent) {
                        (c.handlers[type] || []).forEach((fn) => fn({ type, target }));
                    }
                });
                return w;
            },
            on(type, fn) { els.forEach((e) => (e.handlers[type] = e.handlers[type] || []).push(fn)); return w; },
            stop: () => w,
            css: () => w,
            animate: () => w,
        };
        return w;
    };
    const $ = (x) => (x && x.els ? x : wrap(Array.isArray(x) ? x : (x ? [x] : [])));
    $.each = (obj, fn) => {
        if (Array.isArray(obj)) {
            for (let i = 0; i < obj.length; i++) {
                if (fn.call(obj[i], i, obj[i]) === false) break;
            }
        } else {
            for (const k of Object.keys(obj || {})) {
                if (fn.call(obj[k], k, obj[k]) === false) break;
            }
        }
    };
    $.grep = (arr, fn) => arr.filter((v, i) => fn(v, i));
    return $;
}

function load($) {
    const context = { jQuery: $, Option, String, Object, Array, Math };
    context.window = context;
    vm.createContext(context);
    const file = path.join(__dirname, '..', '..', 'public', 'vendor', 'exment', 'js', 'hasmany-copy.js');
    vm.runInContext(fs.readFileSync(file, 'utf8'), context, { filename: file });
    return context.ExmentHasManyCopy;
}

// a row of the child table "rel": a product (a select that loads its choices as it is searched,
// so the row has only the chosen one), a tax (select), a price and the record id
function row(key, values) {
    const r = new El('tr', { class: 'rel-row' });
    r.append(
        new El('input', { type: 'hidden', name: `rel[${key}][id]`, value: values.id || '' }),
        new El('input', { type: 'hidden', name: `rel[${key}][value][product]`, value: '' }),
        select(`rel[${key}][value][product]`, values.product ? [['', '', false], [values.product[0], values.product[1], true]] : [['', '', false]]),
        select(`rel[${key}][value][tax]`, [['', '', !values.tax], ['8', '8%', values.tax === '8'], ['10', '10%', values.tax === '10']]),
        new El('input', { type: 'text', name: `rel[${key}][value][price]`, value: values.price || '' }),
    );
    r.children.forEach((c) => { if (c.tagName === 'SELECT') { const on = c.options.find((o) => o.selected); c.value = on ? on.value : ''; } });
    return r;
}

function page() {
    const $ = make$();
    const api = load($);
    const container = new El('div', { id: 'has-many-table-rel' });
    const table = new El('table');
    const src = row('1', { id: '31', product: ['5', 'Apple'], tax: '10', price: '100' });
    const add = new El('div', { class: 'add btn' });
    table.append(src);
    container.append(table, add);

    const seen = { addWhileCopying: null, changes: [] };
    let n = 0;
    // the "new" button adds an empty row, like the script of the child table
    add.handlers.click = [() => {
        seen.addWhileCopying = $(container).is(`[${COPYING}]`);
        table.append(row(`new_${++n}`, {}));
    }];
    // the form linkage: a changed product or tax empties the others of the row, as a linkage that
    // finds the values of the product would overwrite them - unless the row is being copied
    container.handlers.change = [(ev) => {
        const copying = $(ev.target).closest(`[${COPYING}]`).length > 0;
        seen.changes.push({ name: ev.target.getAttribute('name'), copying });
        if (copying || ev.target.tagName !== 'SELECT') {
            return;
        }
        const r = ev.target.parent;
        r.children.filter((c) => c !== ev.target && c.tagName === 'SELECT').forEach((c) => $(c).val(''));
        r.children.filter((c) => /\[price\]$/.test(c.getAttribute('name') || '')).forEach((c) => { c.value = ''; });
    }];
    return { $, api, container, table, src, add, seen };
}

const byName = (r, rest) => r.children.filter((c) => (c.getAttribute('name') || '').endsWith(rest));

// ---------------------------------------------------------------- the tests

test('the copied values are kept: the linkage does not run while the row is copied', () => {
    const { $, api, container, table, src, seen } = page();
    api.copyRow($(container), $(src), 'rel', '.rel-row');

    assert.equal(table.children.length, 2);
    const dst = table.children[1];
    assert.notEqual(dst, src);
    assert.equal(byName(dst, '[value][product]').find((c) => c.tagName === 'SELECT').value, '5');
    assert.equal(byName(dst, '[value][tax]')[0].value, '10');
    assert.equal(byName(dst, '[value][price]')[0].value, '100');
    // the copy is a new record
    assert.equal(byName(dst, '[id]')[0].value, '');

    assert.ok(seen.changes.length > 0, 'change is fired on the copied inputs (select2 and the calculations follow)');
    assert.ok(seen.changes.every((c) => c.copying), 'every change of the copy is marked as copying');
    assert.equal(seen.addWhileCopying, true, 'the row is added while the child table is marked');
});

test('a choice loaded by search is brought over with its text', () => {
    const { $, api, container, table, src } = page();
    api.copyRow($(container), $(src), 'rel', '.rel-row');
    const product = byName(table.children[1], '[value][product]').find((c) => c.tagName === 'SELECT');
    const chosen = product.options.filter((o) => o.selected);
    assert.equal(chosen.length, 1);
    assert.equal(chosen[0].value, '5');
    assert.equal(chosen[0].text, 'Apple');
});

test('after the copy the mark is gone, and an edit runs the linkage as usual', () => {
    const { $, api, container, table, src, seen } = page();
    api.copyRow($(container), $(src), 'rel', '.rel-row');
    const dst = table.children[1];
    assert.equal($(container).is(`[${COPYING}]`), false);
    assert.equal($(dst).is(`[${COPYING}]`), false);

    seen.changes.length = 0;
    const tax = byName(dst, '[value][tax]')[0];
    $(tax).val('8').trigger('change');
    assert.deepEqual(seen.changes.map((c) => c.copying), [false]);
    // the linkage ran: it emptied the others of the row
    assert.equal(byName(dst, '[value][price]')[0].value, '');
    // the row that was copied is not touched
    assert.equal(byName(src, '[value][price]')[0].value, '100');
});

test('the mark is taken off even when a handler throws', () => {
    const { $, api, container, src } = page();
    container.handlers.change = [() => { throw new Error('a handler failed'); }];
    assert.throws(() => api.copyRow($(container), $(src), 'rel', '.rel-row'), /a handler failed/);
    assert.equal($(container).is(`[${COPYING}]`), false);
    container.descendants().forEach((e) => assert.equal(e.getAttribute(COPYING), null));
});

// ---------------------------------------------------------------- the linkage skips a copied row

test('the form linkage of common.js skips a row that is being copied', () => {
    const file = path.join(__dirname, '..', '..', 'public', 'vendor', 'exment', 'js', 'common.js');
    const source = fs.readFileSync(file, 'utf8');
    assert.match(source, /static isRowCopying\(\$elem\) \{\s*return !!\$elem && \$elem\.closest\('\[data-exment-row-copying\]'\)\.length > 0;/);
    // changedata (on the document and per block, and when a row is added), the related linkage and the linkage
    const guards = source.match(/CommonEvent\.isRowCopying\(/g) || [];
    assert.ok(guards.length >= 5, 'the guard is in every linkage handler, found ' + guards.length);
});

// ---------------------------------------------------------------- the choices of a copied row

// WebApi.linkage of webapi.js with a stand-in jQuery: the select of the row, the answer of the server
function linkageRun(keepValue) {
    const sel = select('rel[new_1][value][product]', [['', '', false], ['A', 'Product A', true]]);
    sel.value = 'A';
    const fired = [];
    const wrapSel = {
        find: (s) => {
            assert.equal(s, 'option');
            const opts = sel.options;
            return {
                each(fn) { opts.forEach((o, i) => fn.call(o, i, o)); },
                remove() { sel.children = sel.children.filter((c) => c.tagName !== 'OPTION'); },
            };
        },
        next: () => ({ find: () => ({ text: () => '' }) }),
        select2(options) {
            options.data.forEach((d) => sel.append(new Option(d.text, String(d.id), false, false)));
            return wrapSel;
        },
        prop: (name) => (name === 'multiple' ? sel.multiple : undefined),
        val(v) {
            const values = Array.isArray(v) ? v : [v];
            sel.options.forEach((o) => { o.selected = values.includes(o.value); });
            sel.value = values[0];
            return wrapSel;
        },
        trigger(type) { fired.push(type); return wrapSel; },
    };
    const $ = {
        Deferred: () => ({ resolve() {}, promise() { return this; } }),
        param: (o) => Object.keys(o).map((k) => k + '=' + o[k]).join('&'),
        get: (url, fn) => {
            $.url = url;
            // the products of the category
            fn([{ id: 'A', text: 'Product A' }, { id: 'B', text: 'Product B' }]);
        },
        each: (arr, fn) => arr.forEach((v, i) => fn(i, v)),
    };
    const context = { $, jQuery: $, hasValue: (v) => v !== undefined && v !== null && v !== '' && !(Array.isArray(v) && !v.length), String, Object, Array };
    context.window = context;
    vm.createContext(context);
    const file = path.join(__dirname, '..', '..', 'public', 'vendor', 'exment', 'js', 'webapi.js');
    vm.runInContext(fs.readFileSync(file, 'utf8') + '\nthis.Exment = Exment;', context, { filename: file });
    class Api extends context.Exment.WebApi { getFullUrl(uri) { return uri; } }
    new Api().linkage(wrapSel, 'linkage/product', '1', {}, undefined, keepValue);
    return { sel, fired, url: $.url };
}

test('a copied row gets all the choices of its category, keeps the copied product, and fires no linkage', () => {
    const { sel, fired, url } = linkageRun(true);
    assert.equal(url, 'linkage/product?q=1');
    assert.deepEqual(sel.options.map((o) => o.value), ['', 'A', 'B']);
    assert.deepEqual(sel.options.filter((o) => o.selected).map((o) => o.value), ['A']);
    // only select2 is updated: no 'change', so no linkage or changedata runs
    assert.deepEqual(fired, ['change.select2']);
});

test('without the copy, the linkage loads the choices and fires change as before', () => {
    const { sel, fired } = linkageRun(false);
    assert.deepEqual(sel.options.map((o) => o.value), ['', 'A', 'B']);
    assert.deepEqual(fired, ['change']);
});

test('the related linkage and the linkage of common.js reload the choices of a copied row keeping its value', () => {
    const file = path.join(__dirname, '..', '..', 'public', 'vendor', 'exment', 'js', 'common.js');
    const source = fs.readFileSync(file, 'utf8');
    assert.match(source, /WebApi\.make\(\)\.linkage\(\$target, uri, \$base\.val\(\), expand, undefined, copying\);/);
    assert.match(source, /WebApi\.make\(\)\.linkage\(\$target, url, \$base\.val\(\), expand, linkage_text, copying\);/);
});
