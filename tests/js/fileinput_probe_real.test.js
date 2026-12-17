// Many file fields made at once (public/vendor/exment/js/common.js, quietFileInputProbe), with the real libraries:
// jQuery 3.7.1 and bootstrap-fileinput 5.5.4 (fileinput.min.js, ja.min.js) of exment-admin-core, in jsdom.
// The libraries are not in this repository, so the tests are skipped when they are not found (CI: skipped; the
// stand-in tests of fileinput_probe.test.js always run). To run them:
//   mkdir /tmp/jsdom && cd /tmp/jsdom && npm i jsdom@24
//   NODE_PATH=/tmp/jsdom/node_modules EXMENT_TEST_ADMIN_CORE=/path/to/exment-admin-core node --test tests/js
// (EXMENT_TEST_ADMIN_CORE is not needed when exment-admin-core is the folder next to this repository, as in
// vendor/exceedone.)
// What is counted: a read that makes the browser work out the styles (getComputedStyle, offsetWidth, ...) of an
// element in the document, after something was written to the document. In a browser each one is a
// "Recalculate Style" of the page. jsdom does not know "image-orientation", so the page has a style rule for it
// (a browser answers "from-image" by itself).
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
        const assets = path.join(core, 'resources', 'assets');
        const files = {
            jquery: path.join(assets, 'AdminLTE', 'plugins', 'jQuery', 'jQuery-3.7.1.min.js'),
            fileinput: path.join(assets, 'bootstrap-fileinput', 'js', 'fileinput.min.js'),
            ja: path.join(assets, 'bootstrap-fileinput', 'js', 'ja.min.js'),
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
 * @param quiet false: without the hook for the test image of bootstrap-fileinput (the page before this change)
 */
function makePage(quiet) {
    const dom = new libs.JSDOM('<!DOCTYPE html><html lang="ja"><head><style>html { font-size: 14px; } img { image-orientation: from-image; } img.turned { image-orientation: none; }</style></head><body><div id="pjax-container"></div></body></html>', {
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
            .filter((l) => /fileinput|common\.js/.test(l)).slice(0, 3).map((l) => l.replace(/\s*\(.*$/, '')).join(' < ');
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
    // Chrome passes this one-time test of jQuery; jsdom has no layout and fails it
    $.support.scrollboxSize = () => true;
    run(libs.files.fileinput);
    run(libs.files.ja);
    // jQuery tests the browser the first time a size is asked for: do that now, so it is not counted
    $(w.document.body).width();

    // the scripts of Exment, without their ready handlers (they need the whole admin page)
    const ready = $.fn.ready;
    $.fn.ready = function () { return this; };
    w.admin_base_path = (p) => '/admin/' + p;
    for (const name of ['common_all.js', 'common.js']) {
        run(path.join(exmentJs, name));
    }
    $.fn.ready = ready;
    const CommonEvent = vm.runInContext('Exment.CommonEvent', context);
    const hook = $.cssHooks.imageOrientation;
    const installed = !!hook && hook.exmentQuietProbe === true;
    if (!quiet) {
        delete $.cssHooks.imageOrientation;
    }

    // fileinput puts the time and random letters into its ids: the same on every page, so two pages can be compared
    let seed = 1;
    w.Math.random = () => { seed = (seed * 16807) % 2147483647; return seed / 2147483647; };
    w.Date.prototype.getTime = () => 1700000000000;

    const ajax = [];
    $.ajax = (settings) => { ajax.push(settings); return { abort() {} }; };

    return {
        w, $, log, installed, CommonEvent, ajax,
        // run fn and count the reads that work the styles out
        count(fn) {
            log.forced = 0; log.sites = new Map(); log.dirty = true; log.on = true;
            try { fn(); } finally { log.on = false; }
            return log.forced;
        },
    };
}

// the options of a file field: admin-core UploadField::setupDefaultOptions() + File::render(), as Exment's file
// column sets them (removable)
function fieldOptions(kind) {
    const o = {
        overwriteInitial: true, msgPlaceholder: 'choose a file', retainable: false, sortable: true, download: true, delete: true,
        confirm_delete: true, language: 'ja', initialPreviewAsData: true, browseLabel: 'Browse', cancelLabel: 'Cancel',
        showRemove: false, showUpload: false, showCancel: false, dropZoneEnabled: false,
        previewFileIconSettings: { txt: '<i class="fa fa-file text-primary"></i>', pdf: '<i class="fa fa-file-pdf-o text-primary"></i>' },
        deleteExtraData: { file: '_file_del_', _file_del_: '', _token: 'token', _method: 'PUT' },
        deleteUrl: '/admin/data/parent/1',
        fileActionSettings: { showRemove: true, showDrag: false },
        maxFileSize: 2048,
    };
    if (kind === 'file' || kind === 'disabled' || kind === 'readonly') {
        o.initialPreviewConfig = [{ caption: 'a.txt', key: 0, type: 'other', downloadUrl: 'http://localhost/admin/files/abc' }];
    }
    if (kind === 'image') {
        o.initialPreviewConfig = [{ caption: 'photo.png', key: 0, type: 'image', downloadUrl: 'http://localhost/admin/files/img' }];
    }
    if (kind === 'multiple') {
        o.overwriteInitial = false;
        o.initialPreview = ['http://localhost/admin/files/m1', 'http://localhost/admin/files/m2'];
        o.initialPreviewConfig = [
            { caption: 'one.txt', key: 0, type: 'other', downloadUrl: 'http://localhost/admin/files/m1' },
            { caption: 'two.pdf', key: 1, type: 'pdf', downloadUrl: 'http://localhost/admin/files/m2' },
        ];
    }
    return o;
}

// the cell of a file field in a row of a child table (admin-core file.blade.php / multiplefile.blade.php in
// hasmanytable.blade.php)
function cell(kind, i) {
    const name = 'child[' + i + '][value][' + kind + ']';
    const wrap = (inner) => '<td style="vertical-align:middle;"><div class="form-group row"><label class="col-md-2 control-label">x</label><div class="col-md-8">' + inner + '</div></div></td>';
    const initial = (url, caption, type) => ' data-initial-preview="' + url + '" data-initial-caption="' + caption + '" data-initial-type="' + type + '" data-initial-download-url="' + url + '"';
    switch (kind) {
        case 'empty':
            return wrap('<input type="file" class="value_empty" name="' + name + '" />');
        case 'file': // a file was saved before
            return wrap('<input type="file" class="value_file" name="' + name + '"' + initial('http://localhost/admin/files/abc', 'a.txt', 'other') + ' />');
        case 'image':
            return wrap('<input type="file" class="value_image" name="' + name + '" accept="image/*"' + initial('http://localhost/admin/files/img', 'photo.png', 'image') + ' />');
        case 'multiple':
            return wrap('<input type="file" class="value_multiple" name="' + name + '[]" multiple />');
        case 'disabled':
            return wrap('<input type="file" class="value_disabled" name="' + name + '" disabled' + initial('http://localhost/admin/files/abc', 'a.txt', 'other') + ' />');
        case 'readonly':
            return wrap('<input type="file" class="value_readonly" name="' + name + '" readonly' + initial('http://localhost/admin/files/abc', 'a.txt', 'other') + ' />');
    }
    throw new Error(kind);
}

const kinds = ['empty', 'file', 'image', 'multiple', 'disabled', 'readonly'];

function rowHtml(i, list) {
    return '<tr class="has-many-table-child-row has-many-table-row">' + list.map((k) => cell(k, i)).join('')
        + '<td class="text-center"><a class="btn btn-warning remove">x</a></td></tr>';
}

function fill(page, rows, list) {
    let html = '<form><table id="has-many-table-child-table" class="table has-many-table"><tbody>';
    for (let i = 1; i <= rows; i++) { html += rowHtml(i, list); }
    page.w.document.getElementById('pjax-container').innerHTML = html + '</tbody></table></form>';
}

// what the page does when it is shown: the script of each field of admin-core (File::setupScripts: each element
// of the field; MultipleFile: all at once). A field that is made already is left alone by fileinput.
function init(page, list) {
    const $ = page.$;
    for (const kind of list) {
        if (kind === 'multiple') {
            $('.value_multiple').fileinput(fieldOptions(kind));
            continue;
        }
        $('.value_' + kind).each(function (index, element) {
            $(element).fileinput(fieldOptions(kind));
        });
    }
}

// the file fields of the page as text: the whole box of each field (with the file input in it), what the test of
// the browser answered, and the dialog fileinput puts into <body>
function snapshot(page) {
    const $ = page.$;
    // (Array.from: an array of this side, so that two pages can be compared)
    const fields = Array.from($('#pjax-container input[type="file"]').map(function () {
        const instance = $(this).data('fileinput');
        return $(this).closest('.file-input')[0].outerHTML + '\ncanOrientImage: ' + instance.canOrientImage;
    }).get());
    fields.push(Array.from($('body').children().not('#pjax-container').map(function () { return this.outerHTML; }).get()).join('\n'));
    return fields;
}

test('the hook is put in when common.js is loaded', options, () => {
    assert.equal(makePage(true).installed, true);
});

for (const inputs of [30, 120]) {
    test(inputs + ' file fields in a child table: the styles are worked out once, not once per field', options, () => {
        const list = ['empty', 'file'];
        const rows = inputs / list.length;

        const before = makePage(false);
        fill(before, rows, list);
        assert.equal(before.count(() => init(before, list)), inputs, 'before: one per file field');
        assert.deepEqual([...before.log.sites.keys()].map((k) => k.replace(/:\d+:\d+/g, '')),
            ['getComputedStyle at Object.canOrientImage < at ' + 'a._init < at new a']);

        const after = makePage(true);
        fill(after, rows, list);
        assert.equal(after.count(() => init(after, list)), 1, 'after: once for the whole page');

        assert.deepEqual(snapshot(after), snapshot(before));
    });
}

test('each kind of file field is the same box as before', options, () => {
    const before = makePage(false);
    const after = makePage(true);
    for (const page of [before, after]) {
        fill(page, 3, kinds);
        init(page, kinds);
    }
    const a = snapshot(after);
    const b = snapshot(before);
    assert.equal(a.length, 3 * kinds.length + 1);
    assert.deepEqual(a, b);
    // the snapshot is not empty talk: it holds the things that must stay
    const text = a.join('\n');
    for (const part of ['file-caption-name', 'btn-file', 'file-preview-frame', 'kv-file-remove', 'kv-file-download', 'a.txt', 'photo.png',
        'file-preview-image kv-preview-data', 'one.txt', 'two.pdf', 'file-caption-disabled', 'canOrientImage: true', 'kvFileinputModal']) {
        assert.ok(text.includes(part), part);
    }
    assert.ok(!text.includes('canOrientImage: false'));
    // the test images are gone
    assert.equal(after.$('img[style*="1px"]').length, 0);
});

test('another image is asked as before, and setting image-orientation works', options, () => {
    const page = makePage(true);
    const $ = page.$;
    fill(page, 2, ['empty']);
    init(page, ['empty']); // the answer for the test images is kept now ("from-image")
    const $turned = $('<img class="turned">').appendTo('#pjax-container');
    assert.equal($turned.css('image-orientation'), 'none');
    // looks like the test image, but is not after a file input
    const $lone = $('<img class="turned">').css({ width: '1px', height: '1px' }).removeAttr('class').addClass('turned').appendTo('#pjax-container');
    assert.equal($lone.css('image-orientation'), 'none');
    // fileinput sets it on its previews (autoOrientImage)
    const $img = $('<img>').appendTo('#pjax-container').css('image-orientation', 'none');
    assert.equal($img[0].style.getPropertyValue('image-orientation'), 'none');
});

test('choosing a file shows its name, and clearing empties the field', options, () => {
    const page = makePage(true);
    const $ = page.$;
    fill(page, 1, ['empty']);
    init(page, ['empty']);
    const $input = $('.value_empty');
    const $box = $input.closest('.file-input');
    assert.equal($box.find('.file-caption-name').val(), '');

    let selected = 0;
    $input.on('fileselect', () => { selected++; });
    Object.defineProperty($input[0], 'files', { configurable: true, value: [new page.w.File(['hello'], 'report.txt', { type: 'text/plain' })] });
    $input.trigger('change');
    assert.equal(selected, 1);
    assert.equal($box.find('.file-caption-name').val(), 'report.txt');
    assert.equal($input.fileinput('getFilesCount'), 1);

    let cleared = 0;
    $input.on('filecleared', () => { cleared++; });
    $input.fileinput('clear');
    assert.equal(cleared, 1);
    assert.equal($box.find('.file-caption-name').val(), '');
});

test('removing a saved file asks the server with the delete flag', options, () => {
    const page = makePage(true);
    const $ = page.$;
    fill(page, 1, ['file']);
    init(page, ['file']);
    const $box = $('.value_file').closest('.file-input');
    const $remove = $box.find('.file-preview-frame .kv-file-remove');
    assert.equal($remove.length, 1);
    assert.equal($box.find('.kv-file-download').attr('href'), 'http://localhost/admin/files/abc');
    $remove.trigger('click');
    assert.equal(page.ajax.length, 1);
    assert.equal(page.ajax[0].url, '/admin/data/parent/1');
    assert.equal(page.ajax[0].data._file_del_, '');
    assert.equal(page.ajax[0].data.file, '_file_del_');
    assert.equal(page.ajax[0].data._method, 'PUT');
});

test('a row added later gets its file fields, and nothing is made again', options, async () => {
    const page = makePage(true);
    const $ = page.$;
    const list = ['empty', 'file'];
    fill(page, 3, list);
    init(page, list);
    const instances = Array.from($('#pjax-container input[type="file"]').map(function () { return $(this).data('fileinput'); }).get());
    assert.equal(instances.length, 6);
    await Promise.resolve();

    // later (another click): the "+" of the child table appends the row and runs the scripts of the fields
    $('#has-many-table-child-table tbody').append(rowHtml(4, list));
    assert.equal(page.count(() => init(page, list)), 1);

    const $inputs = $('#pjax-container input[type="file"]');
    assert.equal($inputs.length, 8);
    assert.equal($('#pjax-container .file-input').length, 8, 'one box per file field');
    instances.forEach((instance, i) => assert.equal($inputs.eq(i).data('fileinput'), instance));
    assert.equal($inputs.last().data('fileinput').canOrientImage, true);
});

test('a browser that does not know image-orientation: asked every time, the answer stays "no"', options, () => {
    const page = makePage(true);
    const $ = page.$;
    // take the style rule of the stand-in page away: jsdom then answers nothing, like such a browser
    page.w.document.querySelector('style').textContent = 'html { font-size: 14px; }';
    fill(page, 3, ['empty']);
    assert.equal(page.count(() => init(page, ['empty'])), 3);
    $('.value_empty').each(function () {
        assert.equal($(this).data('fileinput').canOrientImage, false);
    });
});

test('page change: the file fields made this way are released (releaseWidgets), and the next page is made the same way', options, async (t) => {
    const page = makePage(true);
    const $ = page.$;
    if (typeof page.CommonEvent.releaseWidgets !== 'function') {
        t.skip('this version has no releaseWidgets');
        return;
    }
    const list = ['empty', 'file'];
    fill(page, 3, list);
    init(page, list);
    const container = page.w.document.getElementById('pjax-container');
    // what pjax:beforeReplace does, then the page is replaced
    const released = page.CommonEvent.releaseWidgets(container);
    assert.equal(released.fileinput, 6);
    await Promise.resolve();

    fill(page, 2, list);
    assert.equal(page.count(() => init(page, list)), 1);
    const $inputs = $('#pjax-container input[type="file"]');
    assert.equal($inputs.length, 4);
    $inputs.each(function () {
        assert.equal($(this).data('fileinput').canOrientImage, true);
    });
    assert.equal($('#pjax-container .file-input').length, 4);
    assert.equal(page.CommonEvent.releaseWidgets(container).fileinput, 4);
});
