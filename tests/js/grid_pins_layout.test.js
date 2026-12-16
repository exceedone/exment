// The pinned columns of the data list (applyPins in public/vendor/exment/js/grid_tools.js), without a
// browser: node --test tests/js
// Applying the pins laid the whole table out three times (the header lock, the widths, the shadows) and
// wrote every cell of every pinned column each time. Now the header lock is read before anything is
// written, the scroll position for the shadows is read together with the widths, and only the cells whose
// state changes are written. Checked here, with a stand-in of the page (widths are fixed numbers, every
// read of the layout and every write inside the table is recorded):
//   1. the result (classes, left / right, markers, shadows, toast) is the same as with the old applyPins,
//      which is kept below as a copy;
//   2. one layout of the table per pass, and neither a write nor a layout when the same pins are applied
//      again; only the cells that change are written;
//   3. applyPins runs once per page (first load, PJAX, resize, a click in the pin menu); two grids on one
//      page do not touch each other.
// The whole file is loaded as it is. For the old one, the part between the markers
// "exm-grid-pin-apply" is replaced by the copy.
'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const file = path.join(__dirname, '..', '..', 'public', 'vendor', 'exment', 'js', 'grid_tools.js');
const source = fs.readFileSync(file, 'utf8');

const MARK = /\/\/ exm-grid-pin-apply:begin[\s\S]*?\/\/ exm-grid-pin-apply:end/;
assert.ok(MARK.test(source), 'grid_tools.js has the part grid-pin-apply');

// applyPins as it was before the first change (develop/8.0.0 at 67a1d79f1, the same on develop/7.3.3):
// one column at a time, every cell reset and written again on every pass, the shadows read at the end
const OLD_APPLY_PINS = `
  function applyPins(box, notify) {
    var table = gridOf(box);
    if (!table) return;

    var key = box.getAttribute('data-key');
    var pinRight = readFlag(PIN_RIGHT_PREFIX + key, true);
    var actionsLeft = table.classList.contains(ACTIONS_LEFT)
      && !!table.querySelector('thead > tr > th.column-' + ACTION_COLUMN);

    applyHeadLock(box, table, key);

    var pinned = readViewPins(box);
    if (pinned === null) pinned = defaultPins(table);

    each(table.querySelectorAll('.exm-pin, .exm-pin-last, .exm-pin-right-first'), function (cell) {
      cell.classList.remove('exm-pin', 'exm-pin-last', 'exm-pin-right-first');
      cell.style.removeProperty('left');
      cell.style.removeProperty('right');
    });
    each(table.querySelectorAll('.exm-pin-flag'), function (flag) {
      flag.remove();
    });

    var group = [];
    each(table.querySelectorAll('thead > tr > th'), function (th) {
      var name = columnNameOf(th);
      if (!name || name === SELECTOR_COLUMN) return;
      if (pinned.indexOf(name) > -1) group.push(name);
    });

    var hasBlock = group.length > 0 || (actionsLeft && pinRight);
    if (hasBlock && actionsLeft) group.unshift(ACTION_COLUMN);
    if (hasBlock && table.querySelector('thead > tr > th.column-' + SELECTOR_COLUMN)) {
      group.unshift(SELECTOR_COLUMN);
    }

    var flagTitle = box.getAttribute('data-flag') || '';
    group.forEach(function (name) {
      if (name === SELECTOR_COLUMN || name === ACTION_COLUMN) return;
      var th = table.querySelector('thead > tr > th.column-' + name);
      if (!th) return;
      th.insertAdjacentHTML(
        'beforeend',
        '<i class="fa fa-thumbtack exm-pin-flag" title="' + flagTitle + '"></i>'
      );
    });

    var scBox = scrollBoxOf(table);
    var boxWidth = scBox ? scBox.clientWidth : Infinity;

    var rightWidth = 0;
    if (pinRight && !actionsLeft) {
      each(table.querySelectorAll('.column-' + ACTION_COLUMN), function (cell) {
        var w = cell.getBoundingClientRect().width;
        if (w > rightWidth) rightWidth = w;
      });
    }

    var budget = scBox ? Math.max(0, boxWidth * 0.6 - rightWidth) : Infinity;

    var left = 0;
    var keptData = 0;
    var dropped = 0;
    var lastKept = null;
    group.forEach(function (name) {
      var cells = table.querySelectorAll('.column-' + name);
      if (!cells.length) return;

      var width = 0;
      each(cells, function (cell) {
        var w = cell.getBoundingClientRect().width;
        if (w > width) width = w;
      });

      var isData = name !== SELECTOR_COLUMN && name !== ACTION_COLUMN;
      if (isData && keptData > 0 && left + width > budget) {
        dropped++;
        var straggler = table.querySelector('thead > tr > th.column-' + name + ' .exm-pin-flag');
        if (straggler) straggler.remove();
        return;
      }

      each(cells, function (cell) {
        cell.classList.add('exm-pin');
        cell.style.left = left + 'px';
      });
      if (isData) keptData++;
      lastKept = name;
      left += width;
    });
    if (lastKept) {
      each(table.querySelectorAll('.column-' + lastKept), function (cell) {
        cell.classList.add('exm-pin-last');
      });
    }

    if (notify && dropped > 0) {
      var narrowMsg = box.getAttribute('data-narrow') || '';
      if (narrowMsg && window.toastr && typeof toastr.info === 'function') {
        toastr.info(narrowMsg);
      }
    }

    if (pinRight && !actionsLeft && left + rightWidth <= boxWidth) {
      each(table.querySelectorAll('.column-' + ACTION_COLUMN), function (cell) {
        cell.classList.add('exm-pin', 'exm-pin-right-first');
        cell.style.right = '0px';
      });
    }

    each(box.querySelectorAll('.exm-pin-item'), function (item) {
      item.classList.toggle('active', pinned.indexOf(item.getAttribute('data-col')) > -1);
    });
    var rightItem = box.querySelector('.exm-pin-right');
    if (rightItem) rightItem.classList.toggle('active', pinRight);
    var btn = box.querySelector('.exm-pin-btn');
    if (btn) btn.classList.toggle('active', group.length > 0 || pinRight);

    updatePinShadow(table);
  }
`;

const OLD_SOURCE = source.replace(MARK, () => OLD_APPLY_PINS);

/* ------------------------------------------------ the page stand-in --- */

// selectors: tag, .class, #id, [attr], [attr="v"], [attr*="v"], :scope, descendant, ">", ","
function parseSelector(text) {
    return text.split(',').map((part) => {
        const steps = [];
        let rest = part.trim();
        let comb = null;
        while (rest) {
            const m = rest.match(/^(\s*>\s*|\s+)/);
            if (m) {
                comb = m[1].includes('>') ? '>' : ' ';
                rest = rest.slice(m[1].length);
                continue;
            }
            const c = rest.match(/^(?:[\w-]+|\*)?(?:\.[\w-]+|#[\w-]+|\[[^\]]+\]|:scope)*/);
            assert.ok(c && c[0], 'selector the stand-in knows: ' + text);
            const step = { comb, tag: null, classes: [], id: null, attrs: [], scope: false };
            const tokens = c[0].match(/^(?:[\w-]+|\*)|\.[\w-]+|#[\w-]+|\[[^\]]+\]|:scope/g);
            tokens.forEach((t) => {
                if (t === ':scope') step.scope = true;
                else if (t[0] === '.') step.classes.push(t.slice(1));
                else if (t[0] === '#') step.id = t.slice(1);
                else if (t[0] === '[') {
                    const a = t.slice(1, -1).match(/^([\w-]+)(?:(\*?=)"?([^"]*)"?)?$/);
                    assert.ok(a, 'attribute selector the stand-in knows: ' + t);
                    step.attrs.push({ name: a[1], op: a[2] || null, value: a[3] });
                } else if (t !== '*') step.tag = t.toUpperCase();
            });
            steps.push(step);
            rest = rest.slice(c[0].length);
            comb = null;
        }
        return steps;
    });
}

const selectorCache = new Map();
function selectorOf(text) {
    if (!selectorCache.has(text)) selectorCache.set(text, parseSelector(text));
    return selectorCache.get(text);
}

function matchStep(el, step, scope) {
    if (step.scope && el !== scope) return false;
    if (step.tag && el.tagName !== step.tag) return false;
    if (step.id && el.getAttribute('id') !== step.id) return false;
    for (const c of step.classes) if (!el.classList.contains(c)) return false;
    for (const a of step.attrs) {
        const v = el.getAttribute(a.name);
        if (v === null) return false;
        if (a.op === '=' && v !== a.value) return false;
        if (a.op === '*=' && !v.includes(a.value)) return false;
    }
    return true;
}

function matchSteps(el, steps, at, scope) {
    if (!matchStep(el, steps[at], scope)) return false;
    if (at === 0) return true;
    const comb = steps[at].comb;
    let p = el.parentNode;
    if (comb === '>') return !!p && p.nodeType === 1 && matchSteps(p, steps, at - 1, scope);
    while (p && p.nodeType === 1) {
        if (matchSteps(p, steps, at - 1, scope)) return true;
        p = p.parentNode;
    }
    return false;
}

function matchesSelector(el, text, scope) {
    return selectorOf(text).some((steps) => matchSteps(el, steps, steps.length - 1, scope));
}

/**
 * One page with one or more grids. `env` records what the script does to it:
 *   env.reads    the reads that need the layout, by kind: 'title' (a body cell asked whether its text is
 *                cut - the density pass), 'top' (where the scroll box starts - the header lock), 'box' (the
 *                width of the scroll box), 'scroll' (its scroll position and scrollable width), 'cell' (the
 *                width of a table cell)
 *   env.layouts  the kind of every read that came after a write inside a scroll box: there the browser
 *                lays the whole table out again. A write outside the tables (toolbar, menu) does not count.
 *   env.writes   the number of writes inside a scroll box (classes, inline styles, nodes put in or taken out)
 */
function makePage(opt) {
    const env = { reads: [], layouts: [], writes: 0, stale: true, toasts: [], listeners: {}, timers: [] };
    const scrollBoxes = [];
    const inTable = (el) => {
        for (let p = el; p; p = p.parentNode) if (scrollBoxes.includes(p)) return true;
        return false;
    };
    const write = (el) => {
        if (!inTable(el)) return;
        env.stale = true;
        env.writes++;
    };
    const read = (kind) => {
        if (env.stale) { env.layouts.push(kind); env.stale = false; }
        env.reads.push(kind);
    };

    class ClassList {
        constructor(el) { this.el = el; this.list = []; }
        get length() { return this.list.length; }
        contains(c) { return this.list.includes(c); }
        add(...cs) { cs.forEach((c) => { if (!this.list.includes(c)) { this.list.push(c); write(this.el); } }); }
        remove(...cs) {
            cs.forEach((c) => {
                const i = this.list.indexOf(c);
                if (i > -1) { this.list.splice(i, 1); write(this.el); }
            });
        }
        toggle(c, force) {
            const want = force === undefined ? !this.contains(c) : !!force;
            if (want) this.add(c); else this.remove(c);
            return want;
        }
    }

    class Style {
        constructor(el) { this.el = el; this.props = {}; }
        removeProperty(name) { if (name in this.props) { delete this.props[name]; write(this.el); } }
        set(name, value) { if (this.props[name] !== value) { this.props[name] = value; write(this.el); } }
        get left() { return this.props.left || ''; }
        set left(v) { this.set('left', v); }
        get right() { return this.props.right || ''; }
        set right(v) { this.set('right', v); }
        get maxHeight() { return this.props['max-height'] || ''; }
        set maxHeight(v) { this.set('max-height', v); }
        get marginLeft() { return this.props['margin-left'] || ''; }
        set marginLeft(v) { this.set('margin-left', v); }
        get display() { return this.props.display || ''; }
        set display(v) { this.set('display', v); }
    }

    class El {
        constructor(tag, className, attrs) {
            this.nodeType = 1;
            this.tagName = tag.toUpperCase();
            this.attrs = {};
            // classList[i], as columnNameOf reads it
            this.classList = new Proxy(new ClassList(this), {
                get: (target, key) => (typeof key === 'string' && /^\d+$/.test(key) ? target.list[Number(key)] : target[key]),
            });
            this.style = new Style(this);
            this.children = [];
            this.parentNode = null;
            this.listeners = {};
            this.isConnected = true;
            (className || '').split(/\s+/).filter(Boolean).forEach((c) => this.classList.list.push(c));
            Object.assign(this.attrs, attrs || {});
        }
        get parentElement() { return this.parentNode && this.parentNode.nodeType === 1 ? this.parentNode : null; }
        get id() { return this.attrs.id || ''; }
        get className() { return this.classList.list.join(' '); }
        get firstElementChild() { return this.children[0] || null; }
        get lastElementChild() { return this.children[this.children.length - 1] || null; }
        get nextElementSibling() {
            const all = this.parentNode ? this.parentNode.children : [];
            return all[all.indexOf(this) + 1] || null;
        }
        // the header types of the density pass are not part of this test
        get tHead() { return null; }
        get tBodies() { return []; }
        get title() { return this.attrs.title || ''; }
        set title(v) { this.attrs.title = String(v); }
        get textContent() { return this.text || this.children.map((c) => c.textContent).join(''); }
        getAttribute(name) {
            if (name === 'data-flag' && this.grid) this.grid.applied++;
            return name in this.attrs ? this.attrs[name] : null;
        }
        hasAttribute(name) { return name in this.attrs; }
        setAttribute(name, value) { this.attrs[name] = String(value); }
        removeAttribute(name) { delete this.attrs[name]; }
        matches(sel) { return matchesSelector(this, sel, this); }
        querySelectorAll(sel) {
            const found = [];
            const walk = (el) => el.children.forEach((c) => {
                if (matchesSelector(c, sel, this)) found.push(c);
                walk(c);
            });
            walk(this);
            return found;
        }
        querySelector(sel) { return this.querySelectorAll(sel)[0] || null; }
        appendChild(el) {
            if (el.parentNode) el.parentNode.children.splice(el.parentNode.children.indexOf(el), 1);
            el.parentNode = this;
            this.children.push(el);
            write(this);
            return el;
        }
        insertBefore(el, ref) {
            if (el.parentNode) el.parentNode.children.splice(el.parentNode.children.indexOf(el), 1);
            el.parentNode = this;
            const at = ref ? this.children.indexOf(ref) : this.children.length;
            this.children.splice(at, 0, el);
            write(this);
            return el;
        }
        removeChild(el) {
            this.children.splice(this.children.indexOf(el), 1);
            write(this);
            el.parentNode = null;
            return el;
        }
        remove() { if (this.parentNode) this.parentNode.removeChild(this); }
        // only what applyPins writes: the marker of a pinned column
        insertAdjacentHTML(where, html) {
            const m = html.match(/^<i class="([^"]*)" title="([^"]*)"><\/i>$/);
            assert.ok(m && where === 'beforeend', 'markup the stand-in knows: ' + html);
            this.appendChild(new El('i', m[1], { title: m[2] }));
        }
        addEventListener(type, fn) { (this.listeners[type] = this.listeners[type] || []).push(fn); }
        getBoundingClientRect() {
            if (this.gridOfBox) {
                read('top');
                const w = this.gridOfBox.boxWidth();
                return { top: 180, width: w, left: 0, right: w };
            }
            const g = this.gridOfCell;
            assert.ok(g, 'a width is only asked of a cell of a grid');
            read('cell');
            return { width: g.columnWidth(g.columnOf(this)), top: 0, left: 0, right: 0 };
        }
        get clientWidth() {
            if (this.gridOfBox) { read('box'); return this.gridOfBox.boxWidth(); }
            assert.equal(this.tagName, 'TD');
            read('title');
            return 50;
        }
        get scrollWidth() {
            if (this.gridOfBox) { read('scroll'); return this.gridOfBox.tableWidth(); }
            assert.equal(this.tagName, 'TD');
            read('title');
            return 50;
        }
        get scrollLeft() { read('scroll'); return this.scrolled || 0; }
        get scrollTop() { read('scroll'); return this.scrolledDown || 0; }
    }

    const html = new El('html');
    const head = html.appendChild(new El('head'));
    if (opt.modern) {
        head.appendChild(new El('link', '', { rel: 'stylesheet', href: 'https://example.test/vendor/exment/css/modern.css?v=1' }));
    }
    const body = html.appendChild(new El('body', '', opt.actions ? { 'data-exm-actions': opt.actions } : {}));

    function makeGrid(id, key, g) {
        const names = g.columns.map((c) => c.name);
        const base = {};
        g.columns.forEach((c) => { base[c.name] = c.width; });
        const grid = { id, key, applied: 0 };

        grid.columnOf = (cell) => cell.classList.list.filter((c) => c.indexOf('column-') === 0).map((c) => c.slice(7))
            .find((n) => n in base) || '';
        const flagOf = (name) => !!headCells[name] && headCells[name].children.some((c) => c.classList.contains('exm-pin-flag'));
        // The width of a column: its own, plus the marker when it has one. It does not depend on exm-pin,
        // exm-pin-last or left (sticky does not change a width). With modern.css, the action column frozen
        // on the right has a 1px line on its left and is 1px wider. With g.coupled, every marker in the
        // table takes a little from the other columns, so a width read before and after a marker is removed
        // differs.
        grid.columnWidth = (name) => {
            let w = base[name] + (flagOf(name) ? 17.25 : 0);
            if (g.coupled) w -= names.filter((n) => n !== name && flagOf(n)).length * 1.5;
            if (opt.modern && name === '__actions__' && headCells[name].classList.contains('exm-pin-right-first')) w += 1;
            return w;
        };
        grid.tableWidth = () => names.reduce((sum, n) => sum + grid.columnWidth(n), 0);
        // the box, less the vertical scrollbar that the head lock brings in
        grid.boxWidth = () => g.boxWidth - (sc.classList.contains('exm-headlock') && sc.style.maxHeight ? 15 : 0);

        const header = new El('div', 'box-header');
        const density = new El('div', 'exm-grid-tool exm-grid-density', { 'data-grid': id });
        density.appendChild(new El('a', 'exm-density-item', { 'data-density': 'comfortable' }));
        density.appendChild(new El('a', 'exm-wrap-item'));
        header.appendChild(density);
        const box = new El('div', 'exm-grid-tool exm-grid-pin', {
            'data-grid': id, 'data-key': key, 'data-view-key': key + ':v1', 'data-flag': 'pinned', 'data-narrow': 'too narrow',
        });
        box.grid = grid;
        box.appendChild(new El('a', 'exm-pin-btn'));
        box.appendChild(new El('a', 'exm-pin-head'));
        box.appendChild(new El('a', 'exm-pin-right'));
        box.appendChild(new El('a', 'exm-pin-preset', { 'data-preset': '2' }));
        const items = {};
        g.columns.filter((c) => c.name.indexOf('__') !== 0).concat(g.menuOnly || []).forEach((c) => {
            items[c.name] = box.appendChild(new El('a', 'exm-pin-item', { 'data-col': c.name }));
        });
        header.appendChild(box);
        body.appendChild(header);

        const sc = new El('div', 'box-body table-responsive');
        sc.gridOfBox = grid;
        sc.scrolled = g.scrolled || 0;
        scrollBoxes.push(sc);
        const table = new El('table', 'table', { id });
        const thead = table.appendChild(new El('thead'));
        const tbody = table.appendChild(new El('tbody'));
        const headRow = thead.appendChild(new El('tr'));
        const headCells = {};
        const cell = (tag, cls) => { const el = new El(tag, cls); el.gridOfCell = grid; return el; };
        g.columns.forEach((c) => { headCells[c.name] = headRow.appendChild(cell('th', 'column-' + c.name)); });
        grid.addRow = () => {
            const tr = tbody.appendChild(new El('tr'));
            // a body cell has the name of the column and, like the real one, a second class
            g.columns.forEach((c) => tr.appendChild(cell('td', 'column-' + c.name + ' column-ckey_' + c.name)));
            return tr;
        };
        for (let r = 0; r < g.rows; r++) {
            // a row with one wide cell and no column class: a group heading, "no data", a summary row
            if (g.wideRowAt === r) {
                const wide = tbody.appendChild(new El('tr', 'exm-group-row'));
                grid.wideCell = wide.appendChild(new El('td', '', { colspan: String(g.columns.length) }));
            }
            grid.addRow();
        }
        sc.appendChild(table);
        body.appendChild(sc);

        Object.assign(grid, { box, sc, table, tbody, items, headCells });
        // what the user sees of the pins
        grid.snapshot = () => {
            const one = (el) => [
                el.classList.list.filter((c) => c.indexOf('exm-') === 0).sort().join(' '),
                el.style.props.left === undefined ? '' : el.style.props.left,
                el.style.props.right === undefined ? '' : el.style.props.right,
            ].join('|');
            const rows = table.querySelectorAll('thead > tr, tbody > tr');
            return {
                head: rows[0].children.map((th) => grid.columnOf(th) + ':' + one(th)
                    + ':' + th.children.map((c) => (c.classList.contains('exm-pin-flag') ? 'flag=' + c.title : c.tagName)).join(',')),
                body: rows.slice(1).map((tr) => tr.children.map(one).join(';')),
                box: sc.classList.list.filter((c) => c.indexOf('exm-') === 0).sort().join(' '),
                maxHeight: sc.style.maxHeight,
                menu: box.children.map((c) => (c.attrs['data-col'] || c.className.replace(' active', '')) + '='
                    + c.classList.contains('active')).join(' '),
            };
        };
        return grid;
    }

    const grids = opt.grids.map((g, i) => makeGrid('grid-table' + (i ? '-' + (i + 1) : ''), 'tbl' + (i ? i + 1 : ''), g));

    const storage = () => {
        const data = new Map();
        return {
            data,
            getItem: (k) => (data.has(k) ? data.get(k) : null),
            setItem: (k, v) => data.set(k, String(v)),
            removeItem: (k) => data.delete(k),
        };
    };

    const document = {
        nodeType: 9,
        readyState: 'complete',
        head,
        body,
        documentElement: html,
        getElementById: (id) => html.querySelectorAll('#' + id)[0] || null,
        querySelectorAll: (sel) => html.querySelectorAll(sel),
        querySelector: (sel) => html.querySelectorAll(sel)[0] || null,
        createElement: (tag) => new El(tag),
        addEventListener: (type, fn) => { (env.listeners[type] = env.listeners[type] || []).push(fn); },
    };

    // jQuery: only the event bus the script uses for the PJAX events
    const bus = {};
    const $ = () => {
        const chain = {
            on: (events, a, b) => {
                const fn = typeof a === 'function' ? a : b;
                events.split(/\s+/).forEach((ev) => { (bus[ev] = bus[ev] || []).push(fn); });
                return chain;
            },
        };
        return chain;
    };
    $.fn = {};

    const win = {
        document,
        $,
        innerHeight: 900,
        pageYOffset: 0,
        localStorage: storage(),
        sessionStorage: storage(),
        toastr: { info: (msg) => env.toasts.push(msg) },
        addEventListener: (type, fn) => { (env.listeners['window:' + type] = env.listeners['window:' + type] || []).push(fn); },
        setTimeout: (fn, ms) => { env.timers.push({ fn, ms }); return env.timers.length; },
        clearTimeout: (id) => { if (env.timers[id - 1]) env.timers[id - 1].fn = null; },
        setInterval: () => 0,
        clearInterval: () => {},
        Promise,
        console,
    };
    win.window = win;

    const first = grids[0];
    return {
        env, win, grids, html, body,
        box: first.box, sc: first.sc, table: first.table, items: first.items, headCells: first.headCells,
        trigger: (ev) => (bus[ev] || []).forEach((fn) => fn({})),
        fire: (type, event) => (env.listeners[type] || []).forEach((fn) => fn(event)),
        runTimers: () => {
            const due = env.timers.splice(0);
            due.forEach((t) => { if (t.fn) t.fn(); });
        },
        // start counting again, on a page that is laid out
        settle: () => {
            env.reads.length = 0;
            env.layouts.length = 0;
            env.writes = 0;
            env.stale = false;
            grids.forEach((g) => { g.applied = 0; });
        },
        snapshot: () => ({ grids: grids.map((g) => g.snapshot()), toasts: env.toasts.slice() }),
    };
}

function columns(count, extra) {
    const list = [];
    if (extra.selector) list.push({ name: '__row_selector__', width: 36.5 });
    for (let i = 1; i <= count; i++) {
        const name = 'c' + i;
        list.push({ name, width: (extra.widths && extra.widths[name]) || 80 + ((i * 37) % 90) + (i % 3) * 0.33 });
    }
    if (extra.actions) list.push({ name: '__actions__', width: 96.75 });
    return list;
}

/**
 * Load grid_tools.js (the current one, or the one with the old applyPins) on a page with a grid of 20
 * columns x 100 rows. `setup.pins`: the stored pins (undefined = never chosen). The script applies the pins
 * once as it loads. `setup.second`: a second grid on the same page, with its own set-up.
 */
function load(code, setup) {
    const full = (one) => Object.assign({ selector: true, actionCol: true, boxWidth: 1200, rows: 100, cols: 20 }, one);
    const setups = [full(setup)].concat(setup.second ? [full(setup.second)] : []);
    const page = makePage({
        modern: setup.modern,
        actions: setup.actions,
        grids: setups.map((s) => ({
            columns: columns(s.cols, { selector: s.selector, actions: s.actionCol, widths: s.widths }),
            menuOnly: s.menuOnly,
            rows: s.rows,
            boxWidth: s.boxWidth,
            coupled: s.coupled,
            scrolled: s.scrolled,
            wideRowAt: s.wideRowAt,
        })),
    });
    const local = page.win.localStorage;
    setups.forEach((s, i) => {
        const key = 'tbl' + (i ? i + 1 : '');
        if (s.pins !== undefined) local.setItem('exment_grid_pin_' + key + ':v1', JSON.stringify(s.pins));
        if (s.pinRight !== undefined) local.setItem('exment_grid_pinright_' + key, s.pinRight ? '1' : '0');
        if (s.headLock !== undefined) local.setItem('exment_grid_pinhead_' + key, s.headLock ? '1' : '0');
    });
    vm.createContext(page.win);
    vm.runInContext(code, page.win, { filename: file });
    return page;
}

// a click in the page, as the delegated listeners of the script get it
function click(page, target) {
    page.fire('click', { target, preventDefault() {}, stopPropagation() {} });
}

// the pins applied again, as the resize timer does
function again(page) {
    page.fire('window:resize', {});
    page.runTimers();
}

const CASES = {
    'the first three columns': { pins: ['c1', 'c2', 'c3'] },
    'columns that are not next to each other, ticked in another order': { pins: ['c15', 'c2', 'c7'] },
    'no row selector column': { pins: ['c1', 'c2', 'c3'], selector: false },
    'no action column': { pins: ['c1', 'c4'], actionCol: false },
    'the action column on the left': { pins: ['c1', 'c2', 'c3'], actions: 'left' },
    'the action column on the left, not pinned': { pins: ['c2', 'c5'], actions: 'left', pinRight: false },
    'the action column on the left, no data column pinned': { pins: [], actions: 'left' },
    'the action column on the right, not pinned': { pins: ['c1', 'c2', 'c3'], pinRight: false },
    'a pinned column that the column picker has hidden': { pins: ['c1', 'c99', 'c3'], menuOnly: [{ name: 'c99' }] },
    'only a hidden column pinned': { pins: ['c99'], menuOnly: [{ name: 'c99' }] },
    'pins never chosen, a table wider than its box': {},
    'pins never chosen, a table that fits': { boxWidth: 5000 },
    'no pins': { pins: [] },
    'no pins, nothing pinned at all': { pins: [], pinRight: false },
    'the head lock off': { pins: ['c1', 'c2', 'c3'], headLock: false },
    'a narrow box: some pins are left out': { pins: ['c1', 'c2', 'c3', 'c4', 'c5'], boxWidth: 420 },
    'a narrow box, widths that move when a marker goes': {
        pins: ['c1', 'c2', 'c3', 'c9', 'c12', 'c20'], boxWidth: 640, coupled: true,
    },
    // c2 is too wide and is left out; c3 and c5 after it still fit, and their widths are read again
    'a wide column in the middle is left out, the ones after it are pinned': {
        pins: ['c1', 'c2', 'c3', 'c5'], widths: { c2: 300 }, boxWidth: 895, coupled: true,
    },
    'a phone: the first column alone is over': { pins: ['c1', 'c2', 'c3'], boxWidth: 330, coupled: true },
    'six pinned columns': { pins: ['c1', 'c2', 'c3', 'c4', 'c5', 'c6'], boxWidth: 3000 },
    // the shadows: scrolled sideways (the seam of the left block), and scrolled to the end
    'scrolled sideways': { pins: ['c1', 'c2', 'c3'], scrolled: 40 },
    'scrolled to the very end': { pins: ['c1', 'c2'], scrolled: 9000 },
    'scrolled sideways, a narrow box that leaves pins out': {
        pins: ['c1', 'c2', 'c3', 'c4', 'c5'], boxWidth: 420, scrolled: 40, coupled: true,
    },
    // a table that overflows its box by a hair: one pixel more or less decides the shadow on the right
    'a table 3px wider than its box': { pins: ['c1'], cols: 3, widths: { c1: 400, c2: 400, c3: 284.5 }, boxWidth: 1250 },
    // the modern design: action column on the left
    'the modern design': { pins: ['c1', 'c2', 'c3'], modern: true },
    'the modern design, pins never chosen': { modern: true },
    // the modern design with the action column on the right: its 1px line makes the column wider
    'the modern design, action column on the right': { pins: ['c1', 'c2', 'c3'], modern: true, actions: 'right' },
    'the modern design, action column on the right, scrolled to the end, a table 3px wider than its box': {
        pins: ['c1'], cols: 3, widths: { c1: 400, c2: 400, c3: 284.5 }, boxWidth: 1250, modern: true, actions: 'right',
    },
    'the modern design, action column on the right, a narrow box': {
        pins: ['c1', 'c2', 'c3', 'c4', 'c5'], boxWidth: 520, modern: true, actions: 'right', coupled: true,
    },
    // a row with one wide cell (a group heading, "no data", a summary row)
    'a row with one wide cell in the body': { pins: ['c1', 'c2', 'c3'], wideRowAt: 4 },
    'two grids on one page': { pins: ['c1', 'c2', 'c3'], second: { pins: ['c2', 'c4'], cols: 8, rows: 10, boxWidth: 500 } },
};

test('the pins come out the same as with the old applyPins', async (t) => {
    for (const [name, setup] of Object.entries(CASES)) {
        await t.test(name, () => {
            const now = load(source, setup);
            const old = load(OLD_SOURCE, setup);
            const same = (when) => assert.deepEqual(now.snapshot(), old.snapshot(), when);
            same('after the page is loaded');

            // the same pins applied again (as the resize timer does), twice
            [now, old].forEach(again);
            same('applied a second time');
            [now, old].forEach(again);
            same('applied a third time');

            // one more column pinned from the menu (with the toast), then taken out again
            [now, old].forEach((p) => click(p, p.items.c2));
            same('after a column is pinned or unpinned from the menu');
            [now, old].forEach((p) => click(p, p.items.c2));
            same('and back');

            // the switches of the menu: action column, head lock, "first 2 columns"; each one twice
            ['.exm-pin-right', '.exm-pin-head', '.exm-pin-preset', '.exm-pin-right', '.exm-pin-head'].forEach((sel) => {
                [now, old].forEach((p) => click(p, p.box.querySelector(sel)));
                same('after a click on ' + sel);
                [now, old].forEach(again);
                same('applied again after a click on ' + sel);
            });

            // the list scrolled sideways, then the pins applied again
            [now, old].forEach((p) => { p.sc.scrolled = 25; again(p); });
            same('after scrolling sideways');

            // rows that come later (lazy rows): the script goes over the rows again
            [now, old].forEach((p) => {
                p.grids[0].addRow();
                p.fire('admin:lazy-grid:loaded', {});
            });
            same('after a row was added');

            // a full page change: both events of PJAX
            [now, old].forEach((p) => { p.trigger('pjax:complete'); p.trigger('pjax:end'); });
        });
    }
});

test('the stand-in pins what is expected (so that "the same" is not "nothing")', () => {
    const page = load(source, { pins: ['c1', 'c2', 'c3'] });
    const pinned = page.table.querySelectorAll('thead > tr > th.exm-pin').map((th) => th.className.split(' ')[0]);
    assert.deepEqual(pinned, ['column-__row_selector__', 'column-c1', 'column-c2', 'column-c3', 'column-__actions__']);
    const lefts = page.table.querySelectorAll('thead > tr > th.exm-pin').map((th) => th.style.left);
    // selector 36.5, then c1 = 117.33 + 17.25 (marker), c2 = 154.66 + 17.25
    assert.deepEqual(lefts, ['0px', '36.5px', (36.5 + 117.33 + 17.25) + 'px',
        (36.5 + 117.33 + 17.25 + 154.66 + 17.25) + 'px', '']);
    // the body cells keep the class: the keyboard mode asks a cell whether it is pinned
    assert.equal(page.table.querySelectorAll('tbody > tr > td.exm-pin').length, 100 * 5);
    assert.equal(page.table.querySelectorAll('.exm-pin-last').length, 101);
    assert.equal(page.table.querySelectorAll('.exm-pin-right-first').length, 101);
    assert.equal(page.table.querySelectorAll('.exm-pin-flag').length, 3);

    // some pins are left out on a narrow box, and the toast is shown on the click only
    const narrow = load(source, { pins: ['c1', 'c2', 'c3', 'c4', 'c5'], boxWidth: 420 });
    assert.ok(narrow.table.querySelectorAll('thead > tr > th.exm-pin').length < 6);
    assert.deepEqual(narrow.env.toasts, []);
    click(narrow, narrow.items.c8);
    assert.deepEqual(narrow.env.toasts, ['too narrow']);

    // a column left out in the middle: the columns after it are pinned, at offsets made of the widths
    // read after its marker was taken out (every marker takes 1.5 from the other columns here)
    const middle = load(source, { pins: ['c1', 'c2', 'c3', 'c5'], widths: { c2: 300 }, boxWidth: 895, coupled: true });
    const kept = middle.table.querySelectorAll('thead > tr > th.exm-pin');
    assert.deepEqual(kept.map((th) => th.className.split(' ')[0]),
        ['column-__row_selector__', 'column-c1', 'column-c3', 'column-c5', 'column-__actions__']);
    // the selector and c1 were read with 4 markers in the table, c3 with 3 (the marker of c2 gone)
    const sel = 36.5 - 4 * 1.5;
    const c1 = 117.33 + 17.25 - 3 * 1.5;
    const c3 = 101 + 17.25 - 2 * 1.5;
    assert.deepEqual(kept.map((th) => th.style.left), ['0px', sel + 'px', (sel + c1) + 'px', (sel + c1 + c3) + 'px', '']);

    // the shadows follow the scroll position that was read with the widths
    const scrolled = load(source, { pins: ['c1', 'c2', 'c3'], scrolled: 40 });
    assert.ok(scrolled.sc.classList.contains('exm-pin-scrolled'));
    assert.ok(scrolled.sc.classList.contains('exm-pin-scrolled-end'));
    const atEnd = load(source, { pins: ['c1', 'c2'], scrolled: 9000 });
    assert.ok(!atEnd.sc.classList.contains('exm-pin-scrolled-end'));

    // a row with one wide cell is left alone
    const wide = load(source, { pins: ['c1', 'c2', 'c3'], wideRowAt: 4 });
    assert.equal(wide.grids[0].wideCell.className, '');
    assert.deepEqual(wide.grids[0].wideCell.style.props, {});
});

test('one layout of the table per pass, none when nothing changed', async (t) => {
    await t.test('a new page: the density pass lays the table out, the pin pass once more', () => {
        const page = load(source, { pins: ['c1', 'c2', 'c3'] });
        // 'title': the density pass asks the cells whether their text is cut (not part of the pins).
        // 'box': the first read of the pin pass after the markers went in. Nothing for the header lock
        // ('top') and nothing for the shadows ('scroll').
        assert.deepEqual(page.env.layouts, ['title', 'box']);
        // the header lock is read once, right after the density pass and before anything is written
        assert.equal(page.env.reads.filter((x) => x === 'top').length, 1);
        assert.equal(page.env.reads.indexOf('top'), page.env.reads.lastIndexOf('title') + 1);
        // every read of the pin pass is in one run: no write between the box, the scroll position and the widths
        const from = page.env.reads.indexOf('box');
        assert.deepEqual([...new Set(page.env.reads.slice(from))].sort(), ['box', 'cell', 'scroll']);
    });

    await t.test('the same with the action column on the left and with six pinned columns', () => {
        assert.deepEqual(load(source, { pins: ['c1', 'c2', 'c3'], modern: true }).env.layouts, ['title', 'box']);
        assert.deepEqual(load(source, { pins: ['c1', 'c2', 'c3', 'c4', 'c5', 'c6'], boxWidth: 3000 }).env.layouts,
            ['title', 'box']);
    });

    await t.test('pins never chosen: one more, to see whether the table is wider than its box', () => {
        assert.deepEqual(load(source, {}).env.layouts, ['title', 'scroll', 'box']);
    });

    await t.test('the same pins applied again: nothing is written, the table is not laid out', () => {
        for (const setup of [{ pins: ['c1', 'c2', 'c3'] }, { pins: ['c1', 'c2', 'c3'], modern: true }, {},
            { pins: ['c1', 'c2', 'c3'], scrolled: 40 }, { pins: [] }]) {
            const page = load(source, setup);
            page.settle();
            again(page);
            assert.equal(page.grids[0].applied, 1, 'the pass ran');
            assert.equal(page.env.writes, 0);
            assert.deepEqual(page.env.layouts, []);
        }
    });

    await t.test('the page set up again on the same table (both PJAX events): the pin pass writes nothing', async () => {
        const page = load(source, { pins: ['c1', 'c2', 'c3'] });
        page.settle();
        page.trigger('pjax:complete');
        page.trigger('pjax:end');
        await Promise.resolve();
        await Promise.resolve();
        // the density pass takes its class off the table and puts it back (2 writes), and its reads lay
        // the table out; the pin pass adds neither a write nor a layout
        assert.equal(page.env.writes, 2);
        assert.deepEqual(page.env.layouts, ['title']);
    });

    await t.test('one more column pinned: only the cells that change are written', () => {
        const page = load(source, { pins: ['c1', 'c2', 'c3'] });
        page.settle();
        click(page, page.items.c8);
        // the marker (1), exm-pin + left on the 101 cells of c8, exm-pin-last moved from c3 to c8
        assert.equal(page.env.writes, 1 + 101 * 2 + 101 * 2);
        assert.deepEqual(page.env.layouts, ['box']);

        // a column in the middle unpinned: its cells are cleared, the ones after it move left
        page.settle();
        click(page, page.items.c2);
        // marker out (1), c2: exm-pin and left off (202), c3 and c8: a new left (202)
        assert.equal(page.env.writes, 1 + 101 * 2 + 101 * 2);
        assert.deepEqual(page.env.layouts, ['box']);
    });

    await t.test('rows that come later: only the new cells are written', () => {
        const page = load(source, { pins: ['c1', 'c2', 'c3'] });
        page.settle();
        const tr = page.grids[0].addRow();
        page.env.writes = 0;
        page.fire('admin:lazy-grid:loaded', {});
        // 2 for the density pass (its class off the table and on again), then the new row only:
        // selector, c1, c2: exm-pin + left; c3: + exm-pin-last; the action column: exm-pin, exm-pin-right-first, right
        assert.equal(page.env.writes, 2 + 3 * 2 + 3 + 3);
        assert.deepEqual(page.env.layouts, ['title']);
        assert.equal(tr.querySelectorAll('.exm-pin').length, 5);
    });

    await t.test('everything unpinned: no class and no offset is left on any cell', () => {
        const page = load(source, { pins: ['c1', 'c2', 'c3'] });
        ['c1', 'c2', 'c3'].forEach((c) => click(page, page.items[c]));
        click(page, page.box.querySelector('.exm-pin-right'));
        assert.equal(page.table.querySelectorAll('.exm-pin, .exm-pin-last, .exm-pin-right-first, .exm-pin-flag').length, 0);
        const styled = page.table.querySelectorAll('th, td').filter((c) => Object.keys(c.style.props).length);
        assert.equal(styled.length, 0);
    });

    await t.test('a view with nothing pinned reads no cell and writes none', () => {
        const page = load(source, { pins: [], pinRight: false });
        assert.equal(page.env.reads.filter((x) => x === 'cell').length, 0);
        assert.equal(page.table.querySelectorAll('.exm-pin').length, 0);
        page.settle();
        again(page);
        assert.equal(page.env.writes, 0);
        assert.equal(page.env.reads.filter((x) => x === 'cell').length, 0);
    });

    await t.test('the modern design with the action column on the right is done the long way', () => {
        // its 1px line changes the width of the column, so the pins come off before the widths are read
        const page = load(source, { pins: ['c1', 'c2', 'c3'], modern: true, actions: 'right' });
        page.settle();
        again(page);
        assert.ok(page.env.writes > 500);
        // the widths, then the shadows after the last write
        assert.deepEqual(page.env.layouts, ['box', 'scroll']);
    });
});

test('two grids on one page do not touch each other', () => {
    const page = load(source, { pins: ['c1', 'c2', 'c3'], second: { pins: ['c2', 'c4'], cols: 8, rows: 10, boxWidth: 3000 } });
    const [one, two] = page.grids;
    assert.deepEqual(two.table.querySelectorAll('thead > tr > th.exm-pin').map((th) => th.className.split(' ')[0]),
        ['column-__row_selector__', 'column-c2', 'column-c4', 'column-__actions__']);
    const before = two.snapshot();
    page.settle();
    click(page, one.items.c8);
    assert.equal(one.applied, 1);
    assert.equal(two.applied, 0);
    assert.deepEqual(two.snapshot(), before);
    assert.equal(one.table.querySelectorAll('thead > tr > th.exm-pin').length, 6);
    // and the other way round
    const first = one.snapshot();
    click(page, two.items.c2);
    assert.deepEqual(one.snapshot(), first);
    assert.equal(two.table.querySelectorAll('thead > tr > th.column-c2.exm-pin').length, 0);
});

test('nothing is kept outside the table', () => {
    // the pins are classes and offsets on the cells of the table: a page change takes them away with the table
    const page = load(source, { pins: ['c1', 'c2', 'c3'] });
    assert.equal(page.html.querySelectorAll('style').length, 0);
    assert.equal(page.html.querySelectorAll('head > *').length, 0);
    assert.deepEqual(page.body.children.map((c) => c.className), ['box-header exm-grid-header', 'box-body table-responsive exm-headlock exm-pin-scrolled-end']);
});

test('applyPins runs once per page', async (t) => {
    // applyPins reads data-flag of the toolbar box exactly once per run
    await t.test('first load', () => {
        assert.equal(load(source, { pins: ['c1', 'c2', 'c3'] }).grids[0].applied, 1);
    });

    await t.test('a PJAX page change (pjax:complete and pjax:end come as a pair)', async () => {
        const page = load(source, { pins: ['c1', 'c2', 'c3'] });
        page.settle();
        page.trigger('pjax:complete');
        page.trigger('pjax:end');
        await Promise.resolve();
        await Promise.resolve();
        assert.equal(page.grids[0].applied, 1);
        // nothing is left waiting that would apply them again
        page.runTimers();
        assert.equal(page.grids[0].applied, 1);
    });

    await t.test('a window resize: many events, one pass', () => {
        const page = load(source, { pins: ['c1', 'c2', 'c3'] });
        page.settle();
        for (let i = 0; i < 20; i++) page.fire('window:resize', {});
        assert.equal(page.grids[0].applied, 0, 'nothing while the window is still moving');
        page.runTimers();
        assert.equal(page.grids[0].applied, 1);
    });

    await t.test('a click in the pin menu', () => {
        const page = load(source, { pins: ['c1', 'c2', 'c3'] });
        page.settle();
        click(page, page.items.c8);
        assert.equal(page.grids[0].applied, 1);
    });

    await t.test('scrolling does not apply the pins', () => {
        const page = load(source, { pins: ['c1', 'c2', 'c3'] });
        page.settle();
        assert.equal(page.sc.listeners.scroll.length, 1);
        page.sc.scrolled = 40;
        page.sc.listeners.scroll[0]({});
        assert.equal(page.grids[0].applied, 0);
        assert.equal(page.env.reads.filter((x) => x === 'cell').length, 0);
        assert.ok(page.sc.classList.contains('exm-pin-scrolled'));
    });
});
