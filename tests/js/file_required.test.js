// The trash button of a stored file (public/vendor/exment/js/file-required.js), with the real jQuery on a page of
// jsdom, without a browser: npm ci, then: node --test tests/js
// The input of a column that has a stored file is drawn without "required". The script put it on every file input
// whose button was pressed, also on a column that is not required (the browser then stopped the save: "choose a
// file"), when the deletion was cancelled, and when other files were left.
'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

let JSDOM = null;
try {
    ({ JSDOM } = require('jsdom'));
    require.resolve('jquery');
} catch (e) {
    JSDOM = null;
}
const options = { skip: JSDOM ? false : 'jsdom and jquery are not installed (npm ci)' };
const source = fs.readFileSync(path.join(__dirname, '..', '..', 'public', 'vendor', 'exment', 'js', 'file-required.js'), 'utf8');

// a file input as bootstrap-fileinput draws it: the stored files, each with a copy for the zoom
const field = (id, required, files, type = 'file') => '<div class="file-input"><div class="file-preview"><div class="file-preview-thumbnails">'
    + files.map((f) => `<div class="file-preview-frame file-preview-initial" id="${f}"><button type="button" class="kv-file-remove"></button></div>`).join('')
    + '<div class="kv-zoom-cache">' + files.map((f) => `<div class="file-preview-frame file-preview-initial kv-zoom-thumb" id="zoom-${f}"></div>`).join('') + '</div>'
    + `</div></div><input type="file" id="${id}" data-column_type="${type}"${required ? ' data-file-required="1"' : ''}></div>`;

const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

async function page(body) {
    const { window } = new JSDOM('<!DOCTYPE html><body><form>' + body + '</form></body>', { runScripts: 'outside-only' });
    window.eval(fs.readFileSync(require.resolve('jquery'), 'utf8'));
    window.eval(source);
    window.eval(source); // loaded again: one handler
    await new Promise((resolve) => window.$(resolve)); // the page is ready
    await wait(20);
    return window.$;
}

/** The button pressed, the question answered with yes, and the file deleted by the server. */
function remove($, id, file) {
    $('#' + file + ' .kv-file-remove').trigger('click');
    $('#' + file).addClass('file-deleted');
    $('#' + id).trigger($.Event('filedeleted'), ['uuid', {}, {}]);
    $('#' + file + ', #zoom-' + file).remove();
}

test('a column that is not required stays so', options, async () => {
    for (const type of ['file', 'image']) {
        const $ = await page(field('a', false, ['f1'], type));
        remove($, 'a', 'f1');
        await wait(150);
        assert.equal($('#a').prop('required'), false);
        assert.equal($('form')[0].checkValidity(), true, 'the browser does not stop the save');
    }
});

test('a required column asks for a file when its last file was deleted', options, async () => {
    for (const type of ['file', 'image']) {
        const $ = await page(field('a', true, ['f1'], type));
        assert.equal($('#a').prop('required'), false, 'drawn without required: it has a file');
        remove($, 'a', 'f1');
        assert.equal($('#a').prop('required'), true);
        assert.equal($('form')[0].checkValidity(), false, 'the browser stops the save');
    }
});

test('a required column with other files left is not asked', options, async () => {
    const $ = await page(field('a', true, ['f1', 'f2']));
    remove($, 'a', 'f1');
    assert.equal($('#a').prop('required'), false);
    remove($, 'a', 'f2');
    assert.equal($('#a').prop('required'), true);
});

test('a deletion that is cancelled or that failed changes nothing', options, async () => {
    for (const required of [false, true]) {
        const $ = await page(field('a', required, ['f1']));
        // the question answered with "cancel": nothing more happens
        $('#f1 .kv-file-remove').trigger('click');
        await wait(150);
        assert.equal($('#a').prop('required'), false, 'cancelled');
        // the server did not delete it
        $('#f1 .kv-file-remove').trigger('click');
        $('#a').trigger($.Event('filedeleteerror'), [{}, 'error']);
        await wait(150);
        assert.equal($('#a').prop('required'), false, 'failed');
        assert.equal($('form')[0].checkValidity(), true);
    }
});

/** The plugin of a field: what it keeps in "ajaxAborted" stops the submit of the form (_submitForm). */
function plugin($, id) {
    const self = { ajaxAborted: false };
    $.data($('#' + id)[0], 'fileinput', self);
    $('#' + id).on('filebeforedelete', () => new Promise((resolve) => { self.confirm = resolve; }));
    const raise = (name, args) => {
        const e = $.Event(name);
        $('#' + id).trigger(e, args);
        if (!self.ajaxAborted) {
            self.ajaxAborted = e.result;
        }
    };
    // the click on the button, as the plugin does it
    self.click = () => {
        self.ajaxAborted = false;
        raise('filebeforedelete', ['uuid', {}]);
        self.ajaxAborted.then((result) => {
            if (!result) {
                self.request = $.Deferred();
                const jqXHR = self.request.promise({});
                self.ajaxAborted = false;
                raise('filepredelete', ['uuid', jqXHR, {}]);
                self.started = !self.ajaxAborted;
            }
        });
    };
    self.stops = () => !!self.ajaxAborted;
    return self;
}

test('after "cancel" the form is sent', options, async () => {
    const $ = await page(field('a', false, ['f1']));
    const p = plugin($, 'a');
    p.click();
    assert.equal(p.stops(), true, 'the plugin has the question');
    await wait(20);
    assert.equal(p.stops(), false);
    assert.equal(p.request, undefined, 'nothing is deleted');
});

const data = ($) => { $('#a').attr('data-file-deleting', 'wait a moment'); $.toasts = []; $('form')[0].ownerDocument.defaultView.toastr = { warning: (m) => $.toasts.push(m) }; };
const submit = ($) => { const w = $('form')[0].ownerDocument.defaultView; $('form')[0].dispatchEvent(new w.Event('submit', { bubbles: true, cancelable: true })); };

test('while a file is deleted the form is not sent and the page says why; after the file has gone it is', options, async () => {
    const $ = await page(field('a', false, ['f1', 'f2']));
    data($);
    const p = plugin($, 'a');
    submit($);
    assert.deepEqual($.toasts, []);
    p.click();
    await wait(20);
    p.confirm();
    await wait(20);
    assert.equal(p.started, true, 'the request goes out');
    assert.equal(p.stops(), true);
    submit($);
    assert.deepEqual($.toasts, ['wait a moment'], 'once, although the script was loaded twice');
    const first = p.request;
    // the button of the second file, answered with "cancel", while the first one runs
    p.click();
    await wait(20);
    assert.equal(p.stops(), true);
    first.resolve({ result: true });
    await wait(20);
    assert.equal(p.stops(), true, 'the picture fades: "required" and the updated time are not there yet');
    $('#a').trigger($.Event('filedeleted'), ['another', {}, {}]);
    await wait(20);
    assert.equal(p.stops(), true, 'the event of another file');
    $('#a').trigger($.Event('filedeleted'), ['uuid', {}, {}]);
    await wait(20);
    assert.equal(p.stops(), false);
    submit($);
    assert.equal($.toasts.length, 1);
});

test('a deletion that failed lets the form go at once, one without its event after 3 seconds', options, async () => {
    for (const [answer, ms, stops] of [[(r) => r.reject({ status: 500 }), 20, false], [(r) => r.resolve({ error: 'x' }), 20, false], [(r) => r.resolve({ result: true }), 2000, true], [(r) => r.resolve({ result: true }), 3200, false]]) {
        const $ = await page(field('a', false, ['f1']));
        const p = plugin($, 'a');
        p.click();
        await wait(20);
        p.confirm();
        await wait(20);
        answer(p.request);
        await wait(ms);
        assert.equal(p.stops(), stops);
    }
});

test('only the field of the file, also in a row added later', options, async () => {
    const $ = await page(field('a', true, ['f1']) + field('b', true, ['g1']));
    $('form').append(field('c', true, ['h1']));
    remove($, 'c', 'h1');
    assert.deepEqual(['a', 'b', 'c'].map((id) => $('#' + id).prop('required')), [false, false, true]);
});
