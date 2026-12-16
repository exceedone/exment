// The pinned columns of the data list (applyPins in public/vendor/exment/js/grid_tools.js), without a
// browser: node --test tests/js
// applyPins read the widths of one pinned column, wrote its cells, then read the next column: the browser
// had to lay the whole table out once per pinned column. Now every width is read first and every offset is
// written after. Checked here, with a stand-in of the page (widths are fixed numbers, every read of the
// layout and every write to the page is recorded):
//   1. the result (classes, left / right, markers, toast) is the same as with the old applyPins, which is
//      kept below as a copy;
//   2. no write happens between the reads of the widths, and the number of layouts no longer grows with
//      the number of pinned columns;
//   3. applyPins runs once per page (first load, PJAX, resize, a click in the pin menu).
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

// applyPins as it was before the change (develop/8.0.0 at 67a1d79f1, the same on develop/7.3.3)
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
 * One page. `env` records what the script does to it:
 *   env.log     'R' for a read that needs the layout, 'W' for a write that makes the layout stale,
 *               'C' for a read of the width of a table cell (also an 'R')
 *   env.layouts how many times a read came after a write (the browser lays the page out again)
 */
function makePage(opt) {
    const env = { log: [], layouts: 0, stale: true, toasts: [], listeners: {}, timers: [], flagReads: 0 };
    const write = () => { env.stale = true; env.log.push('W'); };
    const read = (kind) => {
        if (env.stale) { env.layouts++; env.stale = false; }
        env.log.push(kind || 'R');
    };

    class ClassList {
        constructor(el) { this.el = el; this.list = []; }
        get length() { return this.list.length; }
        contains(c) { return this.list.includes(c); }
        add(...cs) { cs.forEach((c) => { if (!this.list.includes(c)) { this.list.push(c); write(); } }); }
        remove(...cs) {
            cs.forEach((c) => {
                const i = this.list.indexOf(c);
                if (i > -1) { this.list.splice(i, 1); write(); }
            });
        }
        toggle(c, force) {
            const want = force === undefined ? !this.contains(c) : !!force;
            if (want) this.add(c); else this.remove(c);
            return want;
        }
    }

    class Style {
        constructor() { this.props = {}; }
        removeProperty(name) { if (name in this.props) { delete this.props[name]; write(); } }
        set(name, value) { if (this.props[name] !== value) { this.props[name] = value; write(); } }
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
            this.style = new Style();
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
        get nextElementSibling() {
            const all = this.parentNode ? this.parentNode.children : [];
            return all[all.indexOf(this) + 1] || null;
        }
        get title() { return this.attrs.title || ''; }
        set title(v) { this.attrs.title = String(v); }
        get textContent() { return this.text || this.children.map((c) => c.textContent).join(''); }
        getAttribute(name) {
            if (name === 'data-flag' && this.classList.contains('exm-grid-pin')) env.flagReads++;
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
            write();
            return el;
        }
        insertBefore(el, ref) {
            if (el.parentNode) el.parentNode.children.splice(el.parentNode.children.indexOf(el), 1);
            el.parentNode = this;
            const at = ref ? this.children.indexOf(ref) : this.children.length;
            this.children.splice(at, 0, el);
            write();
            return el;
        }
        removeChild(el) {
            this.children.splice(this.children.indexOf(el), 1);
            el.parentNode = null;
            write();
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
            if (this === sc) { read(); return { top: opt.top === undefined ? 180 : opt.top, width: boxWidth(), left: 0, right: boxWidth() }; }
            const name = columnOf(this);
            assert.ok(name, 'a width is only asked of a cell of a column');
            read('C');
            return { width: columnWidth(name), top: 0, left: 0, right: 0 };
        }
        get clientWidth() { read(); assert.equal(this, sc); return boxWidth(); }
        get scrollWidth() { read(); assert.equal(this, sc); return tableWidth(); }
        get scrollLeft() { read(); return this.scrolled || 0; }
        get scrollTop() { read(); return 0; }
    }

    const names = opt.columns.map((c) => c.name);
    const base = {};
    opt.columns.forEach((c) => { base[c.name] = c.width; });

    function columnOf(cell) {
        return cell.classList.list.filter((c) => c.indexOf('column-') === 0).map((c) => c.slice(7))
            .find((n) => n in base) || '';
    }
    const flagOf = (name) => !!headCells[name] && headCells[name].children.some((c) => c.classList.contains('exm-pin-flag'));
    // The width of a column: its own, plus the marker when it has one. It does not depend on
    // exm-pin / left (sticky does not change a width). With opt.coupled, every marker in the table
    // takes a little from the other columns, so a width read before and after a marker is removed differs.
    function columnWidth(name) {
        let w = base[name] + (flagOf(name) ? 17.25 : 0);
        if (opt.coupled) w -= names.filter((n) => n !== name && flagOf(n)).length * 1.5;
        return w;
    }
    const tableWidth = () => names.reduce((sum, n) => sum + columnWidth(n), 0);
    // the box, less the vertical scrollbar that the head lock brings in
    const boxWidth = () => opt.boxWidth - (sc.classList.contains('exm-headlock') && sc.style.maxHeight ? 15 : 0);

    const body = new El('body', '', opt.actions ? { 'data-exm-actions': opt.actions } : {});
    const html = new El('html');
    html.appendChild(body);

    const box = new El('div', 'exm-grid-tool exm-grid-pin', {
        'data-grid': 'grid-table', 'data-key': 'tbl', 'data-view-key': 'tbl:v1', 'data-flag': 'pinned', 'data-narrow': 'too narrow',
    });
    box.appendChild(new El('a', 'exm-pin-btn'));
    box.appendChild(new El('a', 'exm-pin-head'));
    box.appendChild(new El('a', 'exm-pin-right'));
    box.appendChild(new El('a', 'exm-pin-preset', { 'data-preset': '2' }));
    const items = {};
    opt.columns.filter((c) => c.name.indexOf('__') !== 0).concat(opt.menuOnly || []).forEach((c) => {
        items[c.name] = box.appendChild(new El('a', 'exm-pin-item', { 'data-col': c.name }));
    });
    const header = new El('div', 'box-header');
    header.appendChild(box);
    body.appendChild(header);

    const sc = new El('div', 'box-body table-responsive');
    const table = new El('table', 'table exm-grid', { id: 'grid-table' });
    const thead = table.appendChild(new El('thead'));
    const tbody = table.appendChild(new El('tbody'));
    const headRow = thead.appendChild(new El('tr'));
    const headCells = {};
    opt.columns.forEach((c) => { headCells[c.name] = headRow.appendChild(new El('th', 'column-' + c.name)); });
    for (let r = 0; r < opt.rows; r++) {
        const tr = tbody.appendChild(new El('tr'));
        // a body cell has the name of the column and, like the real one, a second class
        opt.columns.forEach((c) => tr.appendChild(new El('td', 'column-' + c.name + ' column-ckey_' + c.name)));
    }
    sc.appendChild(table);
    body.appendChild(sc);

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

    return {
        env, win, box, sc, table, items, headCells, body,
        trigger: (ev) => (bus[ev] || []).forEach((fn) => fn({})),
        fire: (type, event) => (env.listeners[type] || []).forEach((fn) => fn(event)),
        runTimers: () => {
            const due = env.timers.splice(0);
            due.forEach((t) => { if (t.fn) t.fn(); });
        },
        // what the user sees of the pins
        snapshot: () => {
            const cell = (el) => [
                el.classList.list.filter((c) => c.indexOf('exm-') === 0).sort().join(' '),
                el.style.props.left === undefined ? '' : el.style.props.left,
                el.style.props.right === undefined ? '' : el.style.props.right,
            ].join('|');
            const rows = table.querySelectorAll('thead > tr, tbody > tr');
            return {
                head: rows[0].children.map((th) => columnOf(th) + ':' + cell(th)
                    + ':' + th.children.filter((c) => c.classList.contains('exm-pin-flag')).map((c) => c.title).join(',')),
                body: rows.slice(1).map((tr) => tr.children.map(cell).join(';')),
                box: sc.classList.list.filter((c) => c.indexOf('exm-') === 0).sort().join(' '),
                maxHeight: sc.style.maxHeight,
                menu: box.children.map((c) => (c.attrs['data-col'] || c.className.replace(' active', '')) + '='
                    + c.classList.contains('active')).join(' '),
                toasts: env.toasts.slice(),
            };
        },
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
 * Load grid_tools.js (the current one, or the one with the old applyPins) on a page of 20 columns x 100
 * rows. `setup.pins`: the stored pins (undefined = never chosen). The script applies the pins once as it loads.
 */
function load(code, setup) {
    const s = Object.assign({ selector: true, actionCol: true, boxWidth: 1200, rows: 100, cols: 20 }, setup);
    const page = makePage({
        columns: columns(s.cols, { selector: s.selector, actions: s.actionCol, widths: s.widths }),
        menuOnly: s.menuOnly,
        rows: s.rows,
        boxWidth: s.boxWidth,
        actions: s.actions,
        coupled: s.coupled,
    });
    const local = page.win.localStorage;
    if (s.pins !== undefined) local.setItem('exment_grid_pin_tbl:v1', JSON.stringify(s.pins));
    if (s.pinRight !== undefined) local.setItem('exment_grid_pinright_tbl', s.pinRight ? '1' : '0');
    if (s.headLock !== undefined) local.setItem('exment_grid_pinhead_tbl', s.headLock ? '1' : '0');
    vm.createContext(page.win);
    vm.runInContext(code, page.win, { filename: file });
    return page;
}

// a click in the page, as the delegated listeners of the script get it
function click(page, target) {
    page.fire('click', { target, preventDefault() {}, stopPropagation() {} });
}

// the part of the log from the first read of a cell width to the last one
function widthPass(log) {
    const first = log.indexOf('C');
    const last = log.lastIndexOf('C');
    return first < 0 ? [] : log.slice(first, last + 1);
}

const CASES = {
    'the first three columns': { pins: ['c1', 'c2', 'c3'] },
    'columns that are not next to each other, ticked in another order': { pins: ['c15', 'c2', 'c7'] },
    'no row selector column': { pins: ['c1', 'c2', 'c3'], selector: false },
    'no action column': { pins: ['c1', 'c4'], actionCol: false },
    'the action column on the left (modern design)': { pins: ['c1', 'c2', 'c3'], actions: 'left' },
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
};

test('the pins come out the same as with the old applyPins', async (t) => {
    for (const [name, setup] of Object.entries(CASES)) {
        await t.test(name, () => {
            const now = load(source, setup);
            const old = load(OLD_SOURCE, setup);
            assert.deepEqual(now.snapshot(), old.snapshot(), 'after the page is loaded');

            // the same pins applied again (as the resize timer does)
            now.fire('window:resize', {}); now.runTimers();
            old.fire('window:resize', {}); old.runTimers();
            assert.deepEqual(now.snapshot(), old.snapshot(), 'applied a second time');

            // one more column pinned from the menu (with the toast), then taken out again
            [now, old].forEach((p) => click(p, p.items.c8));
            assert.deepEqual(now.snapshot(), old.snapshot(), 'after a column is pinned from the menu');
            [now, old].forEach((p) => click(p, p.items.c8));
            assert.deepEqual(now.snapshot(), old.snapshot(), 'after it is unpinned');

            // the switches of the menu: action column, head lock, "first 2 columns"
            ['.exm-pin-right', '.exm-pin-head', '.exm-pin-preset'].forEach((sel) => {
                [now, old].forEach((p) => click(p, p.box.querySelector(sel)));
                assert.deepEqual(now.snapshot(), old.snapshot(), 'after a click on ' + sel);
            });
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
    assert.equal(page.table.querySelectorAll('tbody > tr > td.exm-pin').length, 100 * 5);
    assert.equal(page.table.querySelectorAll('.exm-pin-last').length, 101);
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
});

test('the widths are all read before the offsets are written', async (t) => {
    const layouts = (code, pins) => {
        const page = load(code, { pins, boxWidth: 3000 });
        // a second pass over a page that is already laid out: what a resize or a click costs
        page.env.log.length = 0;
        page.env.layouts = 0;
        page.env.stale = false;
        page.fire('window:resize', {});
        page.runTimers();
        return { layouts: page.env.layouts, pass: widthPass(page.env.log), first: load(code, { pins, boxWidth: 3000 }).env };
    };

    await t.test('no write between the reads of the widths', () => {
        const now = layouts(source, ['c1', 'c2', 'c3']);
        assert.ok(now.pass.length >= 5 * 101, 'the widths of the 5 frozen columns are read');
        assert.equal(now.pass.filter((x) => x === 'W').length, 0);
        assert.equal(widthPass(now.first.log).filter((x) => x === 'W').length, 0);

        const old = layouts(OLD_SOURCE, ['c1', 'c2', 'c3']);
        assert.ok(old.pass.filter((x) => x === 'W').length > 0, 'the old applyPins wrote between the reads');
    });

    await t.test('the layouts do not grow with the number of pinned columns', () => {
        const sets = [['c1'], ['c1', 'c2', 'c3'], ['c1', 'c2', 'c3', 'c4', 'c5', 'c6']];
        const now = sets.map((pins) => layouts(source, pins));
        const old = sets.map((pins) => layouts(OLD_SOURCE, pins));

        // again: one for the widths (after the reset and the markers), one for the shadows at the end
        assert.deepEqual(now.map((r) => r.layouts), [2, 2, 2]);
        // first time on a new page: one more, for the height of the head lock
        assert.deepEqual(now.map((r) => r.first.layouts), [3, 3, 3]);

        // the old one: one more per frozen column (the selector and the action column count too)
        assert.deepEqual(old.map((r) => r.layouts), [3, 5, 8]);
        assert.deepEqual(old.map((r) => r.first.layouts), [4, 6, 9]);
    });

    await t.test('a view with no pins reads no cell and writes none', () => {
        const page = load(source, { pins: [], pinRight: false });
        assert.equal(page.env.log.filter((x) => x === 'C').length, 0);
        assert.equal(page.table.querySelectorAll('.exm-pin').length, 0);
        page.env.log.length = 0;
        page.fire('window:resize', {});
        page.runTimers();
        assert.equal(page.env.log.filter((x) => x === 'W' || x === 'C').length, 0);
    });
});

test('applyPins runs once per page', async (t) => {
    // applyPins reads data-flag of the toolbar box exactly once per run
    await t.test('first load', () => {
        assert.equal(load(source, { pins: ['c1', 'c2', 'c3'] }).env.flagReads, 1);
    });

    await t.test('a PJAX page change (pjax:complete and pjax:end come as a pair)', async () => {
        const page = load(source, { pins: ['c1', 'c2', 'c3'] });
        page.env.flagReads = 0;
        page.trigger('pjax:complete');
        page.trigger('pjax:end');
        await Promise.resolve();
        await Promise.resolve();
        assert.equal(page.env.flagReads, 1);
        // nothing is left waiting that would apply them again
        page.runTimers();
        assert.equal(page.env.flagReads, 1);
    });

    await t.test('a window resize: many events, one pass', () => {
        const page = load(source, { pins: ['c1', 'c2', 'c3'] });
        page.env.flagReads = 0;
        for (let i = 0; i < 20; i++) page.fire('window:resize', {});
        assert.equal(page.env.flagReads, 0, 'nothing while the window is still moving');
        page.runTimers();
        assert.equal(page.env.flagReads, 1);
    });

    await t.test('a click in the pin menu', () => {
        const page = load(source, { pins: ['c1', 'c2', 'c3'] });
        page.env.flagReads = 0;
        click(page, page.items.c8);
        assert.equal(page.env.flagReads, 1);
    });

    await t.test('scrolling does not apply the pins', () => {
        const page = load(source, { pins: ['c1', 'c2', 'c3'] });
        page.env.flagReads = 0;
        page.env.log.length = 0;
        assert.equal(page.sc.listeners.scroll.length, 1);
        page.sc.scrolled = 40;
        page.sc.listeners.scroll[0]({});
        assert.equal(page.env.flagReads, 0);
        assert.equal(page.env.log.filter((x) => x === 'C').length, 0);
        assert.ok(page.sc.classList.contains('exm-pin-scrolled'));
    });
});
