// Many select2 fields made at once (public/vendor/exment/js/common.js, quietSelect2WheelSetup), with the real
// libraries: jQuery 3.7.1 and select2.full 4.0.13 of exment-admin-core, in jsdom.
// The libraries are not in this repository, so the tests are skipped when they are not found (CI: skipped; the
// stand-in tests of select2_wheel_setup.test.js always run). To run them:
//   mkdir /tmp/jsdom && cd /tmp/jsdom && npm i jsdom@24
//   NODE_PATH=/tmp/jsdom/node_modules EXMENT_TEST_ADMIN_CORE=/path/to/exment-admin-core node --test tests/js
// (EXMENT_TEST_ADMIN_CORE is not needed when exment-admin-core is the folder next to this repository, as in
// vendor/exceedone.)
// What is counted: a read that makes the browser work out the styles (getComputedStyle, offsetWidth, ...) of an
// element in the document, after something was written to the document. In a browser each one is a
// "Recalculate Style" of the page.
'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const root = path.join(__dirname, '..', '..');
const exmentJs = path.join(root, 'public', 'vendor', 'exment', 'js');

function findLibraries() {
    let JSDOM;
    try {
        JSDOM = require('jsdom').JSDOM;
    }
    catch (e) {
        return { skip: 'jsdom is not installed (see the top of this file)' };
    }
    const cores = [process.env.EXMENT_TEST_ADMIN_CORE, path.join(root, '..', 'exment-admin-core')].filter(Boolean);
    for (const core of cores) {
        const plugins = path.join(core, 'resources', 'assets', 'AdminLTE', 'plugins');
        const files = {
            jquery: path.join(plugins, 'jQuery', 'jQuery-3.7.1.min.js'),
            select2: path.join(plugins, 'select2', 'select2.full.min.js'),
            ja: path.join(plugins, 'select2', 'i18n', 'ja.js'),
        };
        if (Object.values(files).every((f) => fs.existsSync(f))) {
            return { JSDOM, files };
        }
    }
    return { skip: 'exment-admin-core is not found (set EXMENT_TEST_ADMIN_CORE)' };
}

const libs = findLibraries();
const options = libs.skip ? { skip: libs.skip } : {};

/**
 * A page with the libraries and the scripts of Exment.
 * @param quiet false: the setup of jquery-mousewheel is left as select2 ships it (the page before this change)
 */
function makePage(quiet) {
    const dom = new libs.JSDOM('<!DOCTYPE html><html lang="ja"><head><style>html { font-size: 14px; }</style></head><body><div id="pjax-container"></div></body></html>', {
        runScripts: 'outside-only', pretendToBeVisual: true, url: 'http://localhost/admin/data/parent/1/edit',
    });
    const w = dom.window;
    const log = { on: false, dirty: false, forced: 0, sites: new Map() };

    const read = (kind, node) => {
        if (!log.on || !log.dirty || (node && node.isConnected === false)) {
            return;
        }
        log.dirty = false;
        log.forced++;
        const stack = new Error().stack.split('\n').slice(3).map((l) => l.trim())
            .filter((l) => /select2|common\.js/.test(l)).slice(0, 3).map((l) => l.replace(/\s*\(.*$/, '')).join(' < ');
        const key = kind + ' ' + stack;
        log.sites.set(key, (log.sites.get(key) || 0) + 1);
    };
    const wrote = (node) => {
        if (log.on && !(node && node.isConnected === false)) {
            log.dirty = true;
        }
    };

    // reads
    const getComputedStyle = w.getComputedStyle;
    w.getComputedStyle = function (el) {
        const style = getComputedStyle.apply(this, arguments);
        // the browser works the styles out when a property is read
        return new Proxy(style, {
            get(target, name) {
                if (typeof name === 'string') {
                    read('getComputedStyle', el);
                }
                const value = Reflect.get(target, name);
                return typeof value === 'function' ? value.bind(target) : value;
            },
        });
    };
    for (const proto of [w.HTMLElement.prototype, w.Element.prototype]) {
        for (const name of ['offsetWidth', 'offsetHeight', 'offsetTop', 'offsetLeft', 'offsetParent', 'clientWidth', 'clientHeight',
            'scrollWidth', 'scrollHeight', 'scrollTop', 'scrollLeft', 'innerText']) {
            const d = Object.getOwnPropertyDescriptor(proto, name);
            if (d && d.get) {
                Object.defineProperty(proto, name, {
                    configurable: true,
                    get() { read(name, this); return d.get.call(this); },
                    set(v) { if (d.set) { d.set.call(this, v); } },
                });
            }
        }
        for (const name of ['getClientRects', 'getBoundingClientRect', 'focus']) {
            if (Object.prototype.hasOwnProperty.call(proto, name)) {
                const original = proto[name];
                proto[name] = function () { read(name, this); return original.apply(this, arguments); };
            }
        }
    }
    // writes
    const method = (proto, name) => {
        const original = proto[name];
        if (typeof original === 'function') {
            proto[name] = function () {
                const before = this.isConnected;
                const result = original.apply(this, arguments);
                if (before || this.isConnected) { wrote(null); }
                return result;
            };
        }
    };
    ['appendChild', 'insertBefore', 'removeChild', 'replaceChild'].forEach((name) => method(w.Node.prototype, name));
    ['setAttribute', 'removeAttribute', 'insertAdjacentHTML', 'append', 'prepend', 'after', 'before', 'remove', 'replaceWith']
        .forEach((name) => method(w.Element.prototype, name));
    const setter = (proto, name) => {
        const d = Object.getOwnPropertyDescriptor(proto, name);
        if (d && d.set) {
            Object.defineProperty(proto, name, { configurable: true, get: d.get, set(v) { d.set.call(this, v); wrote(this); } });
        }
    };
    setter(w.Node.prototype, 'textContent');
    ['innerHTML', 'className'].forEach((name) => setter(w.Element.prototype, name));
    const classList = Object.getOwnPropertyDescriptor(w.Element.prototype, 'classList');
    Object.defineProperty(w.Element.prototype, 'classList', {
        configurable: true,
        get() {
            const el = this;
            const list = classList.get.call(this);
            return new Proxy(list, {
                get(target, name) {
                    const value = Reflect.get(target, name);
                    if (typeof value !== 'function') { return value; }
                    return function () { const r = value.apply(target, arguments); wrote(el); return r; };
                },
            });
        },
    });
    const styleOf = Object.getOwnPropertyDescriptor(w.HTMLElement.prototype, 'style') || Object.getOwnPropertyDescriptor(w.Element.prototype, 'style');
    Object.defineProperty(w.HTMLElement.prototype, 'style', {
        configurable: true,
        get() {
            const el = this;
            const style = styleOf.get.call(this);
            return new Proxy(style, {
                get(target, name) {
                    const value = Reflect.get(target, name);
                    return typeof value === 'function' ? value.bind(target) : value;
                },
                set(target, name, value) { target[name] = value; wrote(el); return true; },
            });
        },
        set(v) { styleOf.set.call(this, v); wrote(this); },
    });

    // as <script src>: a top-level const of one file is seen by the next
    const context = dom.getInternalVMContext();
    const run = (file) => new vm.Script(fs.readFileSync(file, 'utf8'), { filename: path.basename(file) }).runInContext(context);
    run(libs.files.jquery);
    const $ = w.jQuery;
    // Chrome passes this one-time test of jQuery; jsdom has no layout and fails it, which would add a read of
    // "position" each time a width is set
    $.support.scrollboxSize = () => true;
    run(libs.files.select2);
    run(libs.files.ja);
    const special = $.event.special.mousewheel;
    const shipped = { getLineHeight: special.getLineHeight, getPageHeight: special.getPageHeight };
    // jQuery tests the browser the first time a size is asked for: do that now, so it is not counted
    const warm = w.document.createElement('ul');
    shipped.getLineHeight(warm);
    shipped.getPageHeight(warm);
    $(w.document.body).width();

    // the scripts of Exment, without their ready handlers (they need the whole admin page)
    const ready = $.fn.ready;
    $.fn.ready = function () { return this; };
    w.admin_base_path = (p) => '/admin/' + p;
    for (const name of ['common_all.js', 'common.js', 'webapi.js', 'admin.webapi.js']) {
        run(path.join(exmentJs, name));
    }
    $.fn.ready = ready;
    const CommonEvent = vm.runInContext('Exment.CommonEvent', context);
    const installed = special.exmentQuietSetup === true;
    if (!quiet) {
        special.getLineHeight = shipped.getLineHeight;
        special.getPageHeight = shipped.getPageHeight;
        delete special.exmentQuietSetup;
        CommonEvent.quietSelect2WheelSetup = () => false;
    }

    // select2 puts random letters into its ids: the same letters on every page, so two pages can be compared
    let seed = 1;
    w.Math.random = () => { seed = (seed * 16807) % 2147483647; return seed / 2147483647; };

    let made = 0;
    const select2 = $.fn.select2;
    $.fn.select2 = function (arg) {
        if (arg === undefined || typeof arg === 'object') { made += this.length; }
        return select2.apply(this, arguments);
    };
    for (const key of Object.keys(select2)) { $.fn.select2[key] = select2[key]; }

    return {
        w, $, log, special, shipped, installed, CommonEvent,
        made: () => made,
        // run fn and count the reads that work the styles out
        count(fn) {
            log.forced = 0; log.sites = new Map(); log.dirty = true; log.on = true;
            try { fn(); } finally { log.on = false; }
            return log.forced;
        },
    };
}

// the cell of a field in a row of a child table (admin-core select.blade.php / multipleselect.blade.php in
// hasmanytable.blade.php)
function cell(kind, i) {
    const name = 'child[' + i + '][value][' + kind + ']';
    const wrap = (inner) => '<td style="vertical-align:middle;"><div class="form-group row"><label class="col-md-2 control-label">x</label><div class="col-md-8 ">' + inner + '</div></div></td>';
    switch (kind) {
        case 'single': // select: one value, chosen
            return wrap('<input type="hidden" name="' + name + '"/><select class="form-control value_single" style="width: 100%;" name="' + name + '" data-value="b"><option value=""></option><option value="a">A</option><option value="b" selected>B</option><option value="c">C</option></select>');
        case 'empty': // select: nothing chosen (the placeholder shows)
            return wrap('<input type="hidden" name="' + name + '"/><select class="form-control value_empty" style="width: 100%;" name="' + name + '" data-value=""><option value=""></option><option value="a">A</option></select>');
        case 'multiple': // multiple select with values
            return wrap('<select class="form-control value_multiple" style="width: 100%;" name="' + name + '[]" multiple="multiple" data-placeholder="choose" data-value="a,b"><option value="a" selected>A</option><option value="b" selected>B</option><option value="c">C</option></select><input type="hidden" name="' + name + '[]"/>');
        case 'reference': // "select from another table" with more than 100 choices: ajax, with a value
            return wrap('<input type="hidden" name="' + name + '"/><select class="form-control value_reference" style="width: 100%;" name="' + name + '" data-target_table_name="t2" data-add-select2="reference" data-add-select2-as-modal="" data-add-select2-ajax="http://localhost/admin/webapi/data/t2/select" data-add-select2-ajax-webapi="data/t2" data-add-select2-expand="[]" data-value="5"><option value=""></option><option value="5" selected>Record &lt;5&gt;</option></select>');
        case 'disabled':
            return wrap('<input type="hidden" name="' + name + '"/><select class="form-control value_disabled" style="width: 100%;" name="' + name + '" disabled data-value="a"><option value=""></option><option value="a" selected>A</option></select>');
        case 'readonly':
            return wrap('<input type="hidden" name="' + name + '"/><select class="form-control value_readonly" style="width: 100%;" name="' + name + '" readonly data-value="a"><option value=""></option><option value="a" selected>A</option></select>');
    }
    throw new Error(kind);
}

const kinds = ['single', 'empty', 'multiple', 'reference', 'disabled', 'readonly'];

function rowHtml(i, list) {
    return '<tr class="has-many-table-child-row has-many-table-row">' + list.map((k) => cell(k, i)).join('')
        + '<td class="text-center"><a class="btn btn-warning remove">x</a></td></tr>';
}

function fill(page, rows, list) {
    let html = '<form><table id="has-many-table-child-table" class="table has-many-table"><tbody>';
    for (let i = 1; i <= rows; i++) { html += rowHtml(i, list); }
    page.w.document.getElementById('pjax-container').innerHTML = html + '</tbody></table></form>';
}

// what the page does when it is shown: the script of each field of admin-core (Select::render: one script per
// field, all rows at once), then CommonEvent.addSelect2() of Exment (pjax:complete / ready)
function init(page, list) {
    const $ = page.$;
    for (const kind of list) {
        const config = { dropdownParent: null, allowClear: true, tags: false, language: 'ja', placeholder: { id: '', text: 'choose' } };
        if (kind === 'readonly') { config.containerCssClass = 'select2-readonly'; }
        $('.value_' + kind).not('.admin-added-select2').select2(config).addClass('admin-added-select2');
    }
    page.CommonEvent.addSelect2();
}

// the select2 boxes of the page as text: the box, the classes and style of the select, the data the wheel setup stored
function snapshot(page) {
    const $ = page.$;
    // (Array.from: an array of this side, so that two pages can be compared)
    return Array.from($('#pjax-container select').map(function () {
        const instance = $(this).data('select2');
        const list = instance.$results[0];
        return [
            this.outerHTML.replace(/<option[\s\S]*<\/option>/, ''),
            $(this).next('.select2-container')[0].outerHTML,
            instance.$dropdown[0].outerHTML,
            'wheel: ' + $.data(list, 'mousewheel-line-height') + ' / ' + $.data(list, 'mousewheel-page-height'),
        ].join('\n');
    }).get());
}

test('the page is set up when common.js is loaded after select2', options, () => {
    assert.equal(makePage(true).installed, true);
});

for (const selects of [60, 240]) {
    test(selects + ' select2 fields in a child table: the styles are worked out once, not once per field', options, () => {
        const list = ['single', 'reference'];
        const rows = selects / list.length;
        // admin-core makes every select, then Exment makes the ajax ones again: 1.5 select2 per select
        const made = selects * 1.5;

        const before = makePage(false);
        fill(before, rows, list);
        assert.equal(before.count(() => init(before, list)), made, 'before: one per select2 that is made');
        assert.equal(before.made(), made);
        assert.deepEqual([...before.log.sites.keys()].map((k) => k.replace(/:\d+:\d+/g, '')), ['getComputedStyle at Object.getLineHeight < at HTMLUListElement.setup']);

        const after = makePage(true);
        fill(after, rows, list);
        assert.equal(after.count(() => init(after, list)), 1, 'after: once for the whole page');
        assert.equal(after.made(), made);

        assert.deepEqual(snapshot(after), snapshot(before));
    });
}

test('each kind of select2 field is the same box as before', options, () => {
    const before = makePage(false);
    const after = makePage(true);
    for (const page of [before, after]) {
        fill(page, 3, kinds);
        init(page, kinds);
    }
    const a = snapshot(after);
    const b = snapshot(before);
    assert.equal(a.length, 3 * kinds.length);
    assert.deepEqual(a, b);
    // the snapshot is not empty talk: it holds the things that must stay
    const text = a.join('\n');
    for (const part of ['select2-selection--single', 'select2-selection--multiple', 'select2-selection__clear', 'select2-selection__placeholder',
        'select2-container--disabled', 'select2-readonly', 'width: 100%', 'Record &lt;5&gt;', 'wheel: ']) {
        assert.ok(text.includes(part), part);
    }
    assert.ok(!/wheel: (undefined|NaN)/.test(text));
});

test('a multiple select with nothing chosen still measures its box (select2 itself, not changed here)', options, () => {
    const page = makePage(true);
    page.w.document.getElementById('pjax-container').innerHTML = '<form><table><tbody>'
        + [1, 2, 3].map((i) => '<tr><td><select class="form-control value_none" style="width: 100%;" name="m' + i + '[]" multiple="multiple" data-placeholder="choose"><option value="a">A</option></select></td></tr>').join('')
        + '</tbody></table></form>';
    const forced = page.count(() => init(page, ['none']));
    // 1 for the page, and Search.resizeSearch of select2 once per field
    assert.equal(forced, 1 + 3);
});

test('choosing a value fires change once and sets the select', options, () => {
    const page = makePage(true);
    const $ = page.$;
    fill(page, 2, kinds);
    init(page, kinds);

    // by the API
    const $single = $('.value_single').first();
    let changes = 0;
    $single.on('change', () => { changes++; });
    $single.val('c').trigger('change');
    assert.equal(changes, 1);
    assert.equal($single.val(), 'c');
    assert.equal($single.next('.select2-container').find('.select2-selection__rendered').attr('title'), 'C');

    // by the mouse: open the list and release the button on a choice
    const $second = $('.value_single').eq(1);
    let changes2 = 0;
    $second.on('change', () => { changes2++; });
    $second.select2('open');
    const $choices = $('.select2-results__option[aria-selected]');
    assert.equal($choices.length, 3);
    $choices.filter((i, el) => $(el).text() === 'A').trigger('mouseup');
    assert.equal(changes2, 1);
    assert.equal($second.val(), 'a');
    assert.equal($('.select2-container--open').length, 0, 'the list is closed');

    // the clear button
    const $clear = $second.next('.select2-container').find('.select2-selection__clear');
    assert.equal($clear.length, 1);
    $clear.trigger('mousedown');
    assert.equal($second.val(), '');
    assert.equal(changes2, 2);

    // a multiple select by the API
    const $multiple = $('.value_multiple').first();
    let changes3 = 0;
    $multiple.on('change', () => { changes3++; });
    $multiple.val(['c']).trigger('change');
    assert.equal(changes3, 1);
    assert.equal($multiple.next('.select2-container').find('.select2-selection__choice').map((i, el) => el.getAttribute('title')).get().join(), 'C');
});

test('the wheel on an open list still works with the stored numbers', options, () => {
    const page = makePage(true);
    const $ = page.$;
    fill(page, 1, ['single']);
    init(page, ['single']);
    const $select = $('.value_single');
    $select.select2('open');
    const list = $select.data('select2').$results[0];
    assert.equal(list.isConnected, true);
    // a wheel event that counts in lines (deltaMode 1) is multiplied by the stored line height
    let factor = null;
    $(list).on('mousewheel', (e) => { factor = e.deltaFactor; });
    const event = new page.w.WheelEvent('wheel', { deltaY: 3, deltaMode: 1, bubbles: true, cancelable: true });
    list.dispatchEvent(event);
    assert.ok($.data(list, 'mousewheel-line-height') > 0);
    assert.equal(factor, 3 * $.data(list, 'mousewheel-line-height'));
});

test('a row added later gets its select2 fields, and nothing is made again', options, async () => {
    const page = makePage(true);
    const $ = page.$;
    const list = ['single', 'reference'];
    fill(page, 3, list);
    init(page, list);
    const instances = $('#pjax-container select').map(function () { return $(this).data('select2'); }).get();
    assert.equal(instances.length, 6);
    const made = page.made();
    await Promise.resolve();

    // later (another click): the "+" of the child table: append the row, run the scripts of the fields, then Exment's click handler
    $('#has-many-table-child-table tbody').append(rowHtml(4, list));
    const forced = page.count(() => init(page, list));
    assert.equal(forced, 1);
    assert.equal(page.made(), made + 3, 'only the selects of the new row (the ajax one twice, as before)');

    const $selects = $('#pjax-container select');
    assert.equal($selects.length, 8);
    $selects.each(function () {
        assert.ok($(this).hasClass('select2-hidden-accessible'));
        assert.equal($(this).nextAll('.select2-container').length, 1, 'one box per select');
    });
    assert.equal($('#pjax-container .select2-container').length, 8);
    // the first rows keep their select2
    instances.forEach((instance, i) => assert.equal($selects.eq(i).data('select2'), instance));

    // a row is removed (hidden) and the page is set up again: nothing is made
    $('#has-many-table-child-table tbody tr').eq(1).hide();
    init(page, list);
    assert.equal(page.made(), made + 3);
});

test('the line height is asked again in the next script (a changed font size is seen)', options, async () => {
    const page = makePage(true);
    const $ = page.$;
    fill(page, 2, ['single']);
    init(page, ['single']);
    const first = $.data($('.value_single').first().data('select2').$results[0], 'mousewheel-line-height');
    await Promise.resolve();

    page.w.document.documentElement.style.fontSize = '20px';
    $('#has-many-table-child-table tbody').append(rowHtml(3, ['single']));
    init(page, ['single']);
    const later = $.data($('.value_single').last().data('select2').$results[0], 'mousewheel-line-height');
    assert.equal(later, 20);
    assert.notEqual(first, 20);
});
