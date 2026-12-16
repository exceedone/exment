// Page change with the widgets that keep something outside the page (public/vendor/exment/js/common.js,
// releaseWidgets), with the real libraries: jQuery 3.7.1, Bootstrap 5.3.3, select2.full 4.0.13 and
// bootstrap-fileinput of exment-admin-core, in jsdom.
// The libraries are not in this repository, so the tests are skipped when they are not found (CI: skipped; the
// stand-in tests of pjax_widget_release.test.js always run). To run them:
//   mkdir /tmp/jsdom && cd /tmp/jsdom && npm i jsdom@26
//   NODE_PATH=/tmp/jsdom/node_modules EXMENT_TEST_ADMIN_CORE=/path/to/exment-admin-core node --test tests/js
// (EXMENT_TEST_ADMIN_CORE is not needed when exment-admin-core is the folder next to this repository, as in
// vendor/exceedone.)
// What is counted after every page change: the handlers jQuery keeps for the window and the document, the
// listeners added to them directly, the entries of the cache of select2, the observers that still observe, the
// handlers on the preview dialog of the file inputs, the elements directly in <body>, and the instances of
// Bootstrap of elements that left the page.
'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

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
        const assets = path.join(core, 'resources', 'assets');
        const files = [
            path.join(assets, 'AdminLTE', 'plugins', 'jQuery', 'jQuery-3.7.1.min.js'),
            path.join(assets, 'open-admin', 'js', 'bootstrap.bundle.min.js'),
            path.join(assets, 'AdminLTE', 'plugins', 'select2', 'select2.full.min.js'),
            path.join(assets, 'bootstrap-fileinput', 'js', 'fileinput.min.js'),
        ];
        if (files.every((f) => fs.existsSync(f))) {
            return { JSDOM, files };
        }
    }
    return { skip: 'exment-admin-core is not found (set EXMENT_TEST_ADMIN_CORE)' };
}

const libs = findLibraries();
const options = libs.skip ? { skip: libs.skip } : {};
const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

const BOOTSTRAP = ['Tooltip', 'Popover', 'Dropdown', 'Collapse', 'Tab', 'Modal'];

/**
 * A page with the libraries and the scripts of Exment.
 * @param cleanup false: 'pjax:beforeReplace' is not sent (the page before this change)
 */
async function makePage(cleanup) {
    const html = '<!DOCTYPE html><html><head></head><body>'
        + '<header><a href="#" id="header-tip" data-bs-toggle="tooltip" title="menu">m</a>'
        + '<select id="header-select"><option value="1">a</option><option value="2">b</option></select></header>'
        + '<div id="pjax-container"></div>'
        + '<div class="modal fade show" id="open-modal"><div class="modal-dialog"><div class="modal-content"><input type="file" id="modal-file"></div></div></div>'
        + '</body></html>';
    const dom = new libs.JSDOM(html, { runScripts: 'dangerously', pretendToBeVisual: true, url: 'http://localhost/admin/data/parent' });
    const w = dom.window;
    const d = w.document;
    const page = { w, d, cleanup, errors: [] };
    w.addEventListener('error', (e) => { page.errors.push(String(e.message)); });

    // the listeners put on the window and the document directly
    page.direct = { window: 0, document: 0 };
    const add = w.EventTarget.prototype.addEventListener;
    const remove = w.EventTarget.prototype.removeEventListener;
    const kept = new WeakMap();
    const keyOf = (type, o) => type + '|' + (typeof o === 'boolean' ? o : !!(o && o.capture));
    const nameOf = (t) => (t === w ? 'window' : (t === d ? 'document' : null));
    w.EventTarget.prototype.addEventListener = function (type, fn, o) {
        const name = nameOf(this);
        if (name && fn) {
            const map = kept.get(this) || new Map();
            kept.set(this, map);
            const set = map.get(keyOf(type, o)) || new Set();
            map.set(keyOf(type, o), set);
            if (!set.has(fn)) { set.add(fn); page.direct[name]++; }
        }
        return add.call(this, type, fn, o);
    };
    w.EventTarget.prototype.removeEventListener = function (type, fn, o) {
        const name = nameOf(this);
        const set = name && kept.get(this) ? kept.get(this).get(keyOf(type, o)) : null;
        if (set && set.has(fn)) { set.delete(fn); page.direct[name]--; }
        return remove.call(this, type, fn, o);
    };
    // the observers that observe something now
    page.observing = new Set();
    const Observer = w.MutationObserver;
    w.MutationObserver = class extends Observer {
        observe(target, o) { page.observing.add(this); return super.observe(target, o); }
        disconnect() { page.observing.delete(this); return super.disconnect(); }
    };
    // jsdom has no layout: every element in the document is visible and has a size
    Object.defineProperty(w.HTMLElement.prototype, 'offsetWidth', { get() { return this.isConnected ? 100 : 0; } });
    Object.defineProperty(w.HTMLElement.prototype, 'offsetHeight', { get() { return this.isConnected ? 20 : 0; } });
    w.HTMLElement.prototype.getClientRects = function () { return this.isConnected ? [{ width: 100, height: 20 }] : []; };
    w.matchMedia = w.matchMedia || (() => ({ matches: false, addListener() {}, removeListener() {}, addEventListener() {}, removeEventListener() {} }));

    const run = (code, name) => {
        const el = d.createElement('script');
        el.textContent = code + '\n//# sourceURL=' + name;
        d.head.appendChild(el);
        d.head.removeChild(el);
    };
    libs.files.forEach((f) => run(fs.readFileSync(f, 'utf8'), path.basename(f)));
    run('function LA() {} LA.token = "x";', 'la.js');
    ['numberformat.js', 'common_all.js', 'common.js'].forEach((f) => run(fs.readFileSync(path.join(exmentJs, f), 'utf8'), f));
    const $ = page.$ = w.jQuery;
    // as admin-core does (adminlte2-shim.js): one delegated tooltip on <body>
    new w.bootstrap.Tooltip(d.body, { selector: "[data-bs-toggle='tooltip']" });
    $('#header-select').select2();
    $('#modal-file').fileinput({ showUpload: false });
    page.utils = $.fn.select2.amd.require('select2/utils');
    page.container = d.getElementById('pjax-container');
    page.left = []; // elements of the pages that left

    // a page as the forms make it: rows with a button with a tooltip, a select2 and a file input
    page.show = (rows) => {
        let body = '';
        for (let i = 0; i < rows; i++) {
            body += '<tr><td><select class="form-control sel" name="s' + i + '"><option value=""></option><option value="1" selected>one</option><option value="2">two</option></select></td>'
                + '<td><input type="file" class="up" name="f' + i + '"' + (i % 2 ? ' id="file_' + i + '"' : '') + '></td>'
                + '<td><a href="javascript:void(0);" class="btn remove" data-bs-toggle="tooltip" title="remove">x</a></td></tr>';
        }
        const content = '<div id="app"><a href="/admin/data/parent/1/edit" id="link" data-bs-toggle="tooltip" title="edit">edit</a>'
            + '<button type="button" id="menu" class="btn dropdown-toggle" data-bs-toggle="dropdown">menu</button><ul class="dropdown-menu"><li><a class="dropdown-item" href="#">1</a></li></ul>'
            + '<a id="filter-button" data-bs-toggle="collapse" href="#filter-box">filter</a><div class="collapse" id="filter-box">filter</div>'
            + '<form><table><tbody>' + body + '</tbody></table></form></div>';
        if (page.cleanup) {
            // as jquery.pjax does, just before container.html(...)
            $(page.container).trigger('pjax:beforeReplace', [null, {}]);
        }
        page.left.push(...Array.from(page.container.querySelectorAll('[data-bs-toggle], .collapse')));
        $(page.container).html(content);
        // the scripts of the page
        $('.sel').not('.admin-added-select2').select2({ allowClear: true, placeholder: { id: '', text: 'select' } }).addClass('admin-added-select2');
        $('.up').each(function (index, element) { $(element).fileinput({ showPreview: true, showUpload: false, showRemove: false }); });
    };
    // what a user does on the page before leaving it by the link
    page.use = async () => {
        const over = (el) => el.dispatchEvent(new w.MouseEvent('mouseover', { bubbles: true }));
        over(d.querySelector('#pjax-container a.remove'));
        d.getElementById('menu').dispatchEvent(new w.MouseEvent('click', { bubbles: true }));
        d.getElementById('filter-button').dispatchEvent(new w.MouseEvent('click', { bubbles: true }));
        const $select = $('#pjax-container select.sel').first();
        $select.select2('open');
        $select.select2('close');
        over(d.getElementById('link'));
        await sleep(20);
    };
    const handlers = (target) => {
        const events = $._data(target, 'events') || {};
        const out = {};
        Object.keys(events).sort().forEach((type) => { out[type] = events[type].length; });
        return out;
    };
    page.counts = () => {
        const modal = d.getElementById('kvFileinputModal');
        return {
            window: handlers(w),
            document: handlers(d),
            direct: Object.assign({}, page.direct),
            select2Cache: page.cacheWithElement().length,
            observing: page.observing.size,
            dialogHandlers: modal ? Object.values(handlers(modal)).reduce((a, b) => a + b, 0) : 0,
            bodyChildren: d.body.children.length,
            tips: d.querySelectorAll('.tooltip, .popover').length,
        };
    };
    // the entries of the cache of select2 that hold an element (a select, an option). The rest holds no element:
    // the "Searching..." line of a dropdown that was opened, a few words that select2 never takes out.
    page.cacheWithElement = () => Object.keys(page.utils.__cache).filter((id) => {
        const entry = page.utils.__cache[id];
        const items = Array.isArray(entry.data) ? entry.data : [entry.data];
        return !!(entry.select2 || entry.element || items.some((item) => item && item.element));
    });
    page.instancesOfLeftElements = () => page.left.filter((el) => BOOTSTRAP.some((name) => w.bootstrap[name].getInstance(el))).length;
    // the scripts of Exment put their handlers on the document when it is ready
    for (let i = 0; i < 100 && !(($._data(d, 'events') || {})['pjax:beforeReplace']); i++) {
        await sleep(5);
    }
    assert.equal((($._data(d, 'events') || {})['pjax:beforeReplace'] || []).length, 1);
    return page;
}

test('page changes: nothing of the old pages is kept outside the page', options, async () => {
    const ROWS = 6;
    const page = await makePage(true);
    // (a file input outside the container keeps the preview dialog, with the handlers of all file inputs: see below)
    page.$('#modal-file').fileinput('destroy');
    page.show(ROWS);
    await page.use();
    page.show(ROWS);
    await page.use();
    const first = page.counts();
    for (let i = 0; i < 8; i++) {
        page.show(ROWS);
        await page.use();
        assert.deepEqual(page.counts(), first, 'page change ' + (i + 1));
        assert.equal(page.instancesOfLeftElements(), 0);
    }
    // the cache of select2: only elements that are in the page now (the select in the header, the selects shown)
    const elementOf = (entry) => (entry.select2 ? entry.select2.$element[0] : (entry.element ? entry.element[0] : [].concat(entry.data).filter((item) => item && item.element)[0].element));
    assert.deepEqual(page.cacheWithElement().filter((id) => !page.d.contains(elementOf(page.utils.__cache[id]))), []);
    assert.deepEqual(page.errors, []);
});

test('the widgets of the new page work, and the ones outside the container were not touched', options, async () => {
    const page = await makePage(true);
    const { w, d, $ } = page;
    const headerTip = d.getElementById('header-tip');
    headerTip.dispatchEvent(new w.MouseEvent('mouseover', { bubbles: true }));
    await sleep(20);
    const headerInstance = w.bootstrap.Tooltip.getInstance(headerTip);
    assert.ok(headerInstance);
    assert.equal(d.querySelectorAll('.tooltip').length, 1);
    const openModal = new w.bootstrap.Modal(d.getElementById('open-modal'));
    const dialog = d.getElementById('kvFileinputModal');
    assert.ok(dialog);

    page.show(4);
    await page.use();
    page.show(4);

    // outside: the tooltip of the header is still shown, the modal has its instance, the select2 of the header
    // works, and the preview dialog of the file input in the modal is the same element
    assert.equal(w.bootstrap.Tooltip.getInstance(headerTip), headerInstance);
    assert.equal(d.querySelectorAll('.tooltip').length, 1);
    assert.equal(w.bootstrap.Modal.getInstance(d.getElementById('open-modal')), openModal);
    assert.ok($('#header-select').data('select2'));
    $('#header-select').val('2').trigger('change');
    assert.equal($('#header-select').next('.select2').find('.select2-selection__rendered').text(), 'b');
    assert.equal(d.getElementById('kvFileinputModal'), dialog);
    assert.ok($('#modal-file').data('fileinput'));

    // the new page: a tooltip shows
    const button = d.querySelector('#pjax-container a.remove');
    button.dispatchEvent(new w.MouseEvent('mouseover', { bubbles: true }));
    await sleep(20);
    assert.ok(w.bootstrap.Tooltip.getInstance(button));
    assert.equal(d.querySelectorAll('.tooltip').length, 2);
    assert.equal(d.querySelector('.tooltip:last-of-type .tooltip-inner').textContent, 'remove');
    // select2 opens, and a click on an option selects it
    const $select = $('#pjax-container select.sel').first();
    assert.equal($select.next('.select2').find('.select2-selection__rendered').attr('title'), 'one');
    $select.select2('open');
    const optionsShown = Array.from(d.querySelectorAll('.select2-results__option'));
    assert.deepEqual(optionsShown.map((li) => li.textContent), ['one', 'two']);
    $(optionsShown[1]).trigger('mouseup');
    assert.equal($select.val(), '2');
    assert.equal($select.next('.select2').find('.select2-selection__rendered').attr('title'), 'two');
    assert.equal(d.querySelectorAll('.select2-container--open').length, 0);
    // the file inputs are there, each with its box
    const files = d.querySelectorAll('#pjax-container input.up');
    assert.equal(files.length, 4);
    files.forEach((input) => {
        assert.ok($(input).data('fileinput'));
        assert.ok(input.closest('.file-input'));
    });
    // the dropdown opens
    d.getElementById('menu').dispatchEvent(new w.MouseEvent('click', { bubbles: true }));
    assert.ok(d.querySelector('#pjax-container .dropdown-menu').classList.contains('show'));
    assert.deepEqual(page.errors, []);
});

test('with no file input left outside the container, the preview dialog is made again by the next page', options, async () => {
    const page = await makePage(true);
    const { d, $ } = page;
    $('#modal-file').fileinput('destroy');
    d.getElementById('open-modal').remove();
    const dialog = d.getElementById('kvFileinputModal');
    page.show(3);
    page.show(3);
    const again = d.getElementById('kvFileinputModal');
    assert.ok(again);
    assert.notEqual(again, dialog);
    assert.equal(d.querySelectorAll('#kvFileinputModal').length, 1);
    assert.equal(again.parentNode, d.body);
    // five handlers for each of the three file inputs of the page shown, none of the page before
    const events = $._data(again, 'events') || {};
    assert.equal(Object.values(events).reduce((a, b) => a + b.length, 0), 15);
});

test('a select2 that is destroyed leaves the plain select with its value; the cleanup twice does nothing more', options, async () => {
    const page = await makePage(true);
    const { d, $, w } = page;
    page.show(3);
    await page.use();
    const $select = $('#pjax-container select.sel').first();
    $select.val('2').trigger('change');
    const before = page.counts();
    const released = w.Exment.CommonEvent.releaseWidgets(page.container);
    // the tooltips of the button and of the link, the dropdown and the collapse; 3 selects; 3 file inputs
    assert.deepEqual(Object.assign({}, released), { bootstrap: 4, select2: 3, fileinput: 3 });
    assert.equal($select.val(), '2');
    assert.equal($select.hasClass('select2-hidden-accessible'), false);
    assert.equal(d.querySelectorAll('#pjax-container .select2').length, 0);
    assert.equal(d.querySelectorAll('.tooltip').length, 0);
    // the title the tooltip took is back on the link
    assert.equal(d.getElementById('link').getAttribute('title'), 'edit');
    const after = page.counts();
    assert.ok(after.select2Cache < before.select2Cache);
    assert.deepEqual(Object.assign({}, w.Exment.CommonEvent.releaseWidgets(page.container)), { bootstrap: 0, select2: 0, fileinput: 3 });
    assert.deepEqual(page.counts(), after);
    assert.deepEqual(page.errors, []);
});

test('without the cleanup the old pages pile up (the test can fail)', options, async () => {
    const page = await makePage(false);
    page.show(6);
    await page.use();
    page.show(6);
    await page.use();
    const first = page.counts();
    for (let i = 0; i < 8; i++) {
        page.show(6);
        await page.use();
    }
    const last = page.counts();
    assert.ok(last.select2Cache >= first.select2Cache + 8 * 6, 'the cache of select2 grows: ' + first.select2Cache + ' -> ' + last.select2Cache);
    assert.ok(last.observing >= first.observing + 8 * 6, 'observers: ' + first.observing + ' -> ' + last.observing);
    assert.ok(last.dialogHandlers >= first.dialogHandlers + 8 * 6 * 5, 'handlers on the preview dialog: ' + first.dialogHandlers + ' -> ' + last.dialogHandlers);
    assert.ok((last.window.resize || 0) > (first.window.resize || 0), 'resize handlers of the file inputs without an id');
    assert.ok(last.direct.window > first.direct.window, 'listeners of Popper on the window');
    assert.ok(page.instancesOfLeftElements() >= 8 * 4, 'instances of Bootstrap of elements that left: ' + page.instancesOfLeftElements());
});
