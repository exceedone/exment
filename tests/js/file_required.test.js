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
                const headers = self.headers = {};
                const jqXHR = self.request.promise({ setRequestHeader: (name, value) => { headers[name] = value; } });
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

const start = async (body) => {
    const $ = await page('<input type="hidden" name="updated_at" class="updated_at" value="before">' + body
        + '<input type="hidden" name="rows[3][updated_at]" class="updated_at" value="of the row">');
    $('body').append('<form><input type="hidden" name="updated_at" class="updated_at" value="of another form"></form>');
    const p = plugin($, 'a');
    p.press = async () => { p.click(); await wait(20); p.confirm(); await wait(20); assert.equal(p.started, true, 'the request goes out'); return { request: p.request }; };
    p.times = () => Array.from($('.updated_at').get(), (e) => e.value);
    return [$, p];
};

test('while the server deletes the file the form is not sent; with the answer it has the new time of the record', options, async () => {
    const [, p] = await start(field('a', false, ['f1', 'f2']));
    const { request: first } = await p.press();
    assert.equal(p.stops(), true);
    // the button of the second file, answered with "cancel", while the first one runs
    p.click();
    await wait(20);
    assert.equal(p.stops(), true);
    first.resolve({ result: true, updateValue: { updated_at: 'after' } });
    // at once: not with "filedeleted", which comes when the picture has faded
    assert.deepEqual(p.times(), ['after', 'of the row', 'of another form'], 'only the field of the record of the page');
    assert.equal(p.stops(), false);

    // the second file
    const { request: second } = await p.press();
    assert.equal(p.stops(), true);
    second.resolve({ result: true, updateValue: { updated_at: 'after the second' } });
    assert.equal(p.times()[0], 'after the second');
    await wait(20);
    assert.equal(p.stops(), false);
});

test('two deletions: the time of the last answer stays, whenever the pictures have faded', options, async () => {
    // the last one also when the clock of the server went back
    for (const [timeA, timeB] of [['18:00:01', '18:00:02'], ['18:00:39', '18:00:38'], ['18:00:01', '18:00:01']]) {
        for (const order of [['a', 'b'], ['b', 'a']]) {
            const $ = await page('<input type="hidden" name="updated_at" class="updated_at" value="before">' + field('a', false, ['f1']) + field('b', false, ['g1']));
            for (const [id, time] of [['a', timeA], ['b', timeB]]) {
                const p = plugin($, id);
                p.click();
                await wait(5);
                p.confirm();
                await wait(5);
                // the handler of admin-core on the field: the values of its own answer
                $('#' + id).on('filedeleted', () => { $('.updated_at').val(time); });
                p.request.resolve({ result: true, updateValue: { updated_at: time } });
                assert.equal($('.updated_at').val(), time);
            }
            for (const id of order) {
                $('#' + id).trigger($.Event('filedeleted'), ['uuid', {}, {}]);
                assert.equal($('.updated_at').val(), timeB, `${order}, ${timeA} / ${timeB}`);
            }
        }
    }
});

test('a handler that returns something to "filedeleted" does not stop the form', options, async () => {
    const [$, p] = await start(field('a', false, ['f1']));
    const { request } = await p.press();
    request.resolve({ result: true, updateValue: { updated_at: 'after' } });
    $('#a').on('filedeleted', () => 123);
    const event = $.Event('filedeleted');
    $('#a').trigger(event, ['uuid', {}, {}]);
    $.data($('#a')[0], 'fileinput').ajaxAborted = event.result; // what the plugin does with it
    assert.equal(event.result, 123, 'our handlers return nothing');
    assert.equal(p.stops(), true);
    await wait(20);
    assert.equal(p.stops(), false);
});

test('the deletion sends the updated time the page has, the one of the answer before it, and the address of its form', options, async () => {
    const [$, p] = await start(field('a', false, ['f1', 'f2']));
    $('#a').closest('form').attr('action', 'http://localhost/admin/data/parent/7');
    const sent = (time) => ({ 'X-Exment-Updated-At': time, 'X-Exment-Form-Action': 'http://localhost/admin/data/parent/7' });
    const { request: first } = await p.press();
    assert.deepEqual(p.headers, sent('before'));
    first.resolve({ result: true, updateValue: { updated_at: 'after' } });
    await wait(20);
    await p.press();
    assert.deepEqual(p.headers, sent('after'));

    // a form without the time (a new record): nothing is sent
    const q = plugin(await page(field('a', false, ['f1'])), 'a');
    q.click();
    await wait(20);
    q.confirm();
    await wait(20);
    assert.deepEqual(q.headers, {});
});

test('a deletion that failed lets the form go and changes no field', options, async () => {
    for (const answer of [(r) => r.reject({ status: 500 }), (r) => r.resolve({ error: 'x', updateValue: { updated_at: 'x' } }), (r) => r.resolve({ result: false, updateValue: { updated_at: 'x' } }), (r) => r.resolve('<html>')]) {
        const [, p] = await start(field('a', false, ['f1']));
        answer((await p.press()).request);
        await wait(20);
        assert.equal(p.stops(), false);
        assert.deepEqual(p.times(), ['before', 'of the row', 'of another form']);
    }
});

test('while a file is deleted the other trash buttons of the form wait', options, async () => {
    const [$, p] = await start(field('a', false, ['f1', 'f2']) + field('b', false, ['g1']));
    $('body').append('<form>' + field('c', false, ['h1']) + '</form>');
    $('#g1 .kv-file-remove').prop('disabled', true); // disabled by the page: left alone
    const disabled = () => ['f1', 'f2', 'g1', 'h1'].map((f) => $('#' + f + ' .kv-file-remove').prop('disabled'));
    p.click();
    await wait(20);
    assert.deepEqual(disabled(), [false, false, true, false], 'not while the question is open');
    for (const answer of [(r) => r.reject({ status: 500 }), (r) => r.resolve({ error: 'x' }), (r) => r.resolve({ result: true, updateValue: { updated_at: 'x' } })]) {
        const { request } = await p.press();
        assert.deepEqual(disabled(), [true, true, true, false]);
        answer(request);
        assert.deepEqual(disabled(), [false, false, true, false]);
        await wait(20);
    }
});

test('a save pressed while a file is deleted tells to wait; the other buttons of the form wait too', options, async () => {
    const [$, p] = await start(field('a', false, ['f1', 'f2']) + field('b', false, ['g1']));
    $('body').append('<form>' + field('c', false, ['h1']) + '</form>');
    $('#g1 .kv-file-remove').prop('disabled', true); // disabled by the page: left alone
    const { defaultView: window } = $('form')[0].ownerDocument;
    const told = [];
    window.toastr = { warning: (message) => told.push(message) };
    $('#a').attr('data-file-deleting', 'wait a moment');
    const save = () => $('form')[0].dispatchEvent(new window.Event('submit', { bubbles: true, cancelable: true }));
    const disabled = () => ['f1', 'f2', 'g1', 'h1'].map((f) => $('#' + f + ' .kv-file-remove').prop('disabled'));
    save();
    assert.deepEqual(told, []);
    for (const answer of [(r) => r.reject({ status: 500 }), (r) => r.resolve({ result: true, updateValue: { updated_at: 'x' } })]) {
        told.length = 0;
        const { request } = await p.press();
        assert.deepEqual(disabled(), [true, true, true, false]);
        save();
        assert.deepEqual(told, ['wait a moment'], 'once, although the script was loaded twice');
        answer(request);
        assert.deepEqual(disabled(), [false, false, true, false]);
        save();
        assert.equal(told.length, 1);
        await wait(20);
    }
});

test('only the field of the file, also in a row added later', options, async () => {
    const $ = await page(field('a', true, ['f1']) + field('b', true, ['g1']));
    $('form').append(field('c', true, ['h1']));
    remove($, 'c', 'h1');
    assert.deepEqual(['a', 'b', 'c'].map((id) => $('#' + id).prop('required')), [false, false, true]);
});
