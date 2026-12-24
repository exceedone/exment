// A form with more than the server reads at once (public/vendor/exment/js/form_limit.js), in jsdom:
// node --test tests/js
// PHP drops the fields after max_input_vars without an error. The page stops such a form and says why.
'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

let JSDOM = null;
try {
    ({ JSDOM } = require('jsdom'));
} catch (e) {
    JSDOM = null;
}
const skip = JSDOM ? false : 'jsdom is not installed (cd tests/js && npm ci)';

const LIMIT = { vars: 10, parts: 12, size: 5000, files: 20, recommendedFiles: 50, textFiles: 'files :count :max :recommend', recommended: 3000, textVars: 'too many :count :max :recommend', textSize: 'too large :size :max', help: 'https://example.com/m', helpText: 'manual' };

/**
 * A form with n fields, and what happens when it is sent.
 */
function send({ n, attributes = 'method="post"', limit = LIMIT, fields = '', value = '1', own = false, before = () => {}, jQuery = null }) {
    const begin = '<input type="hidden" name="_exment_form" value="1"' + (own ? " data-form-limit='" + JSON.stringify(limit) + "'" : '') + '>';
    const inputs = Array.from({ length: n - 2 }, (x, i) => '<input name="f[' + i + ']" value="' + value + '">').join('');
    const dom = new JSDOM('<form ' + attributes + '>' + begin + inputs + '<input type="hidden" name="_exment_end" value="1">' + fields + '<button type="submit">x</button></form>', { runScripts: 'outside-only' });
    const { window } = dom;
    const told = [];
    window.toastr = { error: (text) => told.push(text) };
    if (!own) {
        window.exmentFormLimit = limit;
    }
    if (jQuery) {
        window.jQuery = jQuery;
    }
    window.eval(fs.readFileSync(path.join(__dirname, '../../public/vendor/exment/js/form_limit.js'), 'utf8'));
    const sent = [];
    const form = window.document.querySelector('form');
    form.addEventListener('submit', (ev) => { ev.preventDefault(); sent.push([...new window.FormData(form).keys()]); });
    before(window, form);
    window.document.querySelector('button').click();
    return { sent, told };
}

test('a form with as many fields as the server reads is sent', { skip }, () => {
    const { sent, told } = send({ n: 10 });
    assert.deepEqual([sent.length, told], [1, []]);
});

test('one field more: not sent, and the user is told the numbers', { skip }, () => {
    for (const own of [false, true]) {
        const { sent, told } = send({ n: 11, own });
        assert.equal(sent.length, 0);
        assert.equal(told.length, 1);
        assert.match(told[0], /^too many 11 10 3000<br><a href="https:\/\/example.com\/m"/);
    }
});

test('the value recommended has room for the form', { skip }, () => {
    const { told } = send({ n: 4000 });
    assert.match(told[0], /^too many 4000 10 5000/);
});

test('files count as parts, and by their size', { skip }, () => {
    const multipart = 'method="post" enctype="multipart/form-data"';
    const files = (count) => Array.from({ length: count }, (x, i) => '<input type="file" name="file' + i + '">').join('');
    assert.equal(send({ n: 10, attributes: multipart, fields: files(2) }).sent.length, 1);
    assert.match(send({ n: 10, attributes: multipart, fields: files(3) }).told[0], /^too many 13 10 3000/);
});

/** The form sends n files with a content (an input of jsdom cannot be given a file). */
const withFiles = (n) => (window) => {
    const { FormData } = window;
    window.FormData = function (form) {
        const data = new FormData(form);
        for (let i = 0; i < n; i++) {
            data.append('chosen[]', new window.File(['x'], 'a' + i + '.txt'));
        }
        return data;
    };
};

test('as many files as the server takes are sent, one more is not; an empty input is not a file', { skip }, () => {
    const form = { n: 5, attributes: 'method="post" enctype="multipart/form-data"', limit: Object.assign({}, LIMIT, { vars: 1000, parts: 1020, size: 0 }) };
    const empty = Array.from({ length: 25 }, (x, i) => '<input type="file" name="row[' + i + '][file]">').join('');
    assert.equal(send({ ...form, before: withFiles(20) }).sent.length, 1);
    assert.equal(send({ ...form, before: withFiles(5), fields: empty }).sent.length, 1);
    for (const [n, recommend] of [[21, 50], [25, 50], [100, 120]]) {
        const { sent, told } = send({ ...form, before: withFiles(n), fields: empty });
        assert.equal(sent.length, 0);
        assert.match(told[0], new RegExp('^files ' + n + ' 20 ' + recommend + '<br>'));
    }
});

/** Give an input files, as when they are chosen. */
const choose = (window, input, n) => {
    Object.defineProperty(input, 'files', { configurable: true, value: Array.from({ length: n }, (x, i) => new window.File(['x'], 'a' + i + '.txt')) });
    input.dispatchEvent(new window.Event('change', { bubbles: true }));
};

test('too many files are told when they are chosen, also in an input its plugin disabled meanwhile', { skip }, async () => {
    const told = async (counts, attributes, locked = ' is-locked') => {
        let notices = 0;
        const fields = counts.map((n, i) => '<div class="file-input' + locked + '"><input type="file" name="row[' + i + '][file][]" multiple></div>').join('');
        send({ n: 5, attributes, limit: Object.assign({}, LIMIT, { vars: 1000, parts: 1020, size: 0 }), fields, before: (window, form) => {
            form.querySelectorAll('[type=file]').forEach((input, i) => {
                choose(window, input, counts[i]);
                input.disabled = true;
            });
            // not the notice of the button, pressed after this
            setTimeout(() => { window.toastr.error = () => notices++; }, 0);
        } });
        await new Promise((resolve) => setTimeout(resolve, 150));
        return notices > 0;
    };
    const post = 'method="post" enctype="multipart/form-data"';
    assert.equal(await told([20], post), false);
    assert.equal(await told([21], post), true);
    assert.equal(await told([5, 5, 5, 5], post), false);
    assert.equal(await told([5, 5, 5, 5, 5], post), true);
    assert.equal(await told([21], 'method="get"'), false);
    // disabled on purpose, not by the plugin: not sent, so not counted
    assert.equal(await told([21], post, ''), false);
});

test('files chosen just before are sent while the plugin has their input disabled, not the ones of a hidden field', { skip }, () => {
    const field = (name, locked) => '<div class="file-input' + locked + '"><input type="file" name="' + name + '" multiple></div>';
    const { sent, told } = send({ n: 5, attributes: 'method="post" enctype="multipart/form-data"', fields: field('doc', ' is-locked') + field('hidden', '') + '<input type="file" name="plain">', before: (window, form) => {
        for (const [name, n] of [['doc', 2], ['hidden', 21], ['plain', 21]]) {
            choose(window, form.querySelector('[name="' + name + '"]'), n);
            form.querySelector('[name="' + name + '"]').disabled = true;
        }
    } });
    assert.deepEqual([sent.length, told], [1, []]);
    assert.ok(sent[0].includes('doc'));
    assert.ok(!sent[0].includes('hidden') && !sent[0].includes('plain'), 'hidden by its condition: stays disabled');
});

/**
 * A form with file inputs of bootstrap-fileinput (with the real jQuery; the plugin takes 2 KB for one file): the events it
 * raises when files are chosen. A file too large: it raises "fileerror" with all the files chosen, then empties the input.
 */
const uploads = (fields) => {
    const jquery = fs.readFileSync(path.join(path.dirname(require.resolve('jquery')), 'jquery.js'), 'utf8');
    const { window } = new JSDOM('<form method="post" enctype="multipart/form-data">' + fields + '<button type="submit">x</button></form>', { runScripts: 'outside-only' });
    window.eval(jquery);
    window.exmentFormLimit = Object.assign({}, LIMIT, { textLarge: 'large :name (:max)' });
    let told = [];
    window.toastr = { error: (text) => told.push(text.replace(/<br>.*/, '')) };
    window.eval(fs.readFileSync(path.join(__dirname, '../../public/vendor/exment/js/form_limit.js'), 'utf8'));
    const $ = window.jQuery;
    const form = window.document.querySelector('form');
    const input = (name) => form.querySelector('[name="' + name + '"]');
    form.querySelectorAll('[type=file]').forEach((el) => $.data(el, 'fileinput', { maxFileSize: 2, maxFileSizeHuman: '2 KB' }));
    let sent = 0;
    form.addEventListener('submit', (ev) => { ev.preventDefault(); sent++; });
    return {
        $, form, input,
        pick: (name, sizes) => {
            const files = Object.entries(sizes).map(([file, size]) => new window.File(['x'.repeat(size)], file));
            const refused = files.some((file) => file.size > 2048);
            const set = (value) => Object.defineProperty(input(name), 'files', { configurable: true, value });
            set(files);
            if (refused) {
                $(input(name)).trigger('fileerror', [{ files }, 'red text']);
                set([]);
            }
        },
        save: () => {
            told = [];
            sent = 0;
            window.document.querySelector('button').click();
            return [sent, told];
        },
    };
};

test('a file too large for its field: not sent, and the user is told which one; also when smaller ones were chosen with it', { skip }, () => {
    const page = uploads('<input type="file" name="value[doc]"><input type="file" name="value[docs][]" multiple><input type="file" name="rows[new_1][value][doc]"><input type="hidden" name="rows[new_1][_remove_]" value="0">');
    assert.deepEqual(page.save(), [1, []], 'nothing chosen');
    page.pick('value[doc]', { 'just.txt': 2048 });
    assert.deepEqual(page.save(), [1, []], 'as large as it may be');
    page.pick('value[docs][]', { 'small.txt': 10, 'a:max.txt': 2049, 'b.txt': 3000 });
    assert.deepEqual(page.save(), [0, ['large a:max.txt, b.txt (2 KB)']]);
    assert.deepEqual(page.save(), [0, ['large a:max.txt, b.txt (2 KB)']], 'each time');
    page.pick('rows[new_1][value][doc]', { 'row.txt': 3000 });
    assert.deepEqual(page.save(), [0, ['large a:max.txt, b.txt, row.txt (2 KB)']]);
    page.pick('value[docs][]', { 'small.txt': 10 });
    assert.deepEqual(page.save(), [0, ['large row.txt (2 KB)']], 'others chosen instead');
    page.input('rows[new_1][_remove_]').value = '1';
    assert.deepEqual(page.save(), [1, []], 'the row is taken out');
});

test('a file too large that is taken out of the field again, or is not sent, stops nothing', { skip }, () => {
    for (const event of ['filecleared', 'fileremoved', 'filereset']) {
        const page = uploads('<input type="file" name="doc">');
        page.pick('doc', { 'large.txt': 3000 });
        assert.equal(page.save()[0], 0);
        page.$(page.input('doc')).trigger(event);
        assert.deepEqual(page.save(), [1, []], event);
    }
    const hidden = uploads('<div class="form-group"><input type="file" name="doc" data-filter="{}"></div>');
    hidden.pick('doc', { 'large.txt': 3000 });
    hidden.form.querySelector('.form-group').style.display = 'none';
    assert.deepEqual(hidden.save(), [1, []], 'hidden by its condition');
});

test('another error of the field is left to the field', { skip }, () => {
    const page = uploads('<input type="file" name="doc">');
    page.$(page.input('doc')).trigger('fileerror', [{ files: [{ name: 'a.txt', size: 5 }] }, 'red text']);
    page.$(page.input('doc')).trigger('fileerror', [{}, 'red text']);
    assert.deepEqual(page.save(), [1, []]);
});

test('the last field says how many files are sent, for this time only', { skip }, async () => {
    let form = null;
    let value = null;
    const empty = '<input type="file" name="a[]"><input type="file" name="b">';
    send({ n: 5, attributes: 'method="post" enctype="multipart/form-data"', limit: Object.assign({}, LIMIT, { vars: 1000, parts: 1020, size: 0 }), fields: empty, before: (window, el) => {
        withFiles(20)(window);
        form = el;
        el.addEventListener('submit', () => { value = el.querySelector('[name=_exment_end]').value; });
    } });
    assert.equal(value, 'files:20');
    // sent again at once (held and sent on by another script): not the number of the time before
    form.dispatchEvent(new form.ownerDocument.defaultView.Event('submit', { bubbles: true, cancelable: true }));
    await new Promise((resolve) => setTimeout(resolve, 20));
    assert.equal(form.querySelector('[name=_exment_end]').value, '1');
});

test('a file of a field its condition hides is not sent, also when it was hidden while it was read', { skip }, () => {
    const field = (name, box, attributes) => '<div class="form-group" style="display:none"><div class="file-input' + box + '"><input type="file" name="' + name + '" ' + attributes + '></div></div>';
    const { sent } = send({ n: 5, attributes: 'method="post" enctype="multipart/form-data"', fields: field('reading', ' is-locked', 'data-filter="{}"') + field('read', '', 'data-filter="{}"') + field('other_tab', '', ''), before: (window, form) => {
        for (const name of ['reading', 'read', 'other_tab']) {
            choose(window, form.querySelector('[name="' + name + '"]'), 1);
        }
        form.querySelector('[name="reading"]').disabled = true;
    } });
    const files = sent[0].filter((name) => ['reading', 'read', 'other_tab'].includes(name));
    assert.deepEqual(files, ['other_tab'], 'hidden for another reason: sent');
});

test('a form that is too large is not sent', { skip }, () => {
    const { sent, told } = send({ n: 6, value: 'x'.repeat(2000) });
    assert.equal(sent.length, 0);
    assert.match(told[0], /^too large /);
});

test('the size is counted in bytes, not in letters', { skip }, () => {
    const form = { n: 3, attributes: 'method="post" enctype="multipart/form-data"' };
    assert.equal(send({ ...form, value: 'x'.repeat(4000) }).sent.length, 1);
    assert.match(send({ ...form, value: '\u3042'.repeat(1600) }).told[0], /^too large /);
});

test('the last field stays the last one', { skip }, () => {
    const { sent } = send({ n: 5, before: (window, form) => {
        const added = window.document.createElement('input');
        added.name = 'added';
        form.appendChild(added);
    } });
    assert.equal(sent[0][sent[0].length - 1], '_exment_end');
});

test('a search (GET), and a page without the limits, are left alone', { skip }, () => {
    assert.equal(send({ n: 50, attributes: 'method="get"' }).sent.length, 1);
    assert.equal(send({ n: 50, limit: null }).sent.length, 1);
    assert.equal(send({ n: 50, limit: Object.assign({}, LIMIT, { vars: 0, size: 0 }) }).sent.length, 1);
});

/** What the user is told when what was sent ends like this. */
const answered = async ({ status, textStatus = 'error', mark = null, type = 'POST', files = [], leave = null, direct = false, login = null, body = '' }) => {
    const handlers = {};
    let page = null;
    let form = null;
    const limit = Object.assign({}, LIMIT, { textGone: 'gone :name', textNoAnswer: 'no answer', textMaintenance: 'maintenance' });
    const { told } = send({ n: 5, attributes: 'method="post" enctype="multipart/form-data"', limit, fields: '<input type="file" name="doc">', before: (window, el) => {
        page = window;
        form = el;
        if (login !== null) {
            el.insertAdjacentHTML('afterend', '<input id="admin_uri" value="https://example.com/admin/"><input id="exment_expired_error" value="expired">');
            window.fetch = (url, options) => (login === 0 ? Promise.reject(new Error('off')) : Promise.resolve({ status: url === 'https://example.com/admin/webapi/version' && options.headers['X-Requested-With'] === 'XMLHttpRequest' ? login : 404 }));
        }
        if (files.length > 0) {
            Object.defineProperty(el.querySelector('[name=doc]'), 'files', { configurable: true, value: files.map((ok) => ({ name: ok ? 'here.txt' : 'gone.txt', slice: () => ({ arrayBuffer: () => (ok ? Promise.resolve() : Promise.reject(new Error('gone'))) }) })) });
        }
    }, jQuery: () => ({ on: (name, selector, handler) => { handlers[name] = handler || selector; } }) });
    if (leave) {
        page.dispatchEvent(new page.Event(leave));
    }
    const xhr = { status, responseText: body, getResponseHeader: (name) => (name === 'X-Exment' ? mark : null) };
    const said = direct ? page.exmentTellNoAnswer(xhr, textStatus, form) : handlers['pjax:error']({ relatedTarget: form }, xhr, textStatus, '', { type });
    await new Promise((resolve) => setTimeout(resolve, 20));
    return direct ? [said, told] : told;
};

test('a save without an answer: it may have been saved, look before saving again', { skip }, async () => {
    for (const status of [0, 500, 502, 503, 504, 520, 524]) {
        assert.deepEqual(await answered({ status }), ['no answer'], String(status));
    }
    assert.deepEqual(await answered({ status: 504, direct: true }), [true, ['no answer']]);
});

test('no word of it: given up here, the page is left, a page opened, an answer of Exment', { skip }, async () => {
    assert.deepEqual(await answered({ status: 0, textStatus: 'abort' }), []);
    assert.deepEqual(await answered({ status: 0, leave: 'beforeunload' }), []);
    assert.deepEqual(await answered({ status: 0, leave: 'pagehide' }), []);
    assert.deepEqual(await answered({ status: 0, leave: 'pageshow' }), ['no answer'], 'back from the cache');
    assert.deepEqual(await answered({ status: 504, type: 'GET' }), []);
    assert.deepEqual(await answered({ status: 504, mark: '1' }), []);
    assert.deepEqual(await answered({ status: 500, mark: '1', direct: true }), [false, []], 'an error of Exment');
    // 413 with a message: larger than the server takes, the page stays
    assert.deepEqual(await answered({ status: 413, mark: '1', body: '{"result":false,"message":"too much"}' }), ['too much']);
    assert.deepEqual(await answered({ status: 413, body: '<html>of a proxy</html>' }), [], 'blocked_notice.js');
    for (const status of [403, 413, 419, 422]) {
        assert.deepEqual(await answered({ status, direct: true }), [false, []], String(status));
    }
});

test('the login is over, and the browser stopped at the login of another site: the page has expired', { skip }, async () => {
    assert.deepEqual(await answered({ status: 0, login: 401 }), ['expired']);
    assert.deepEqual(await answered({ status: 0, login: 200 }), ['no answer']);
    assert.deepEqual(await answered({ status: 0, login: 0 }), ['no answer']);
    assert.deepEqual(await answered({ status: 504, login: 401 }), ['no answer'], 'the server had it');
});

test('a chosen file that is gone comes first: nothing was sent', { skip }, async () => {
    assert.deepEqual(await answered({ status: 0, files: [true, false] }), ['gone gone.txt']);
    assert.deepEqual(await answered({ status: 0, files: [true] }), ['no answer']);
    assert.deepEqual(await answered({ status: 504, files: [false] }), ['no answer'], 'it was sent');
});

test('the site is in maintenance: nothing was saved, and the same form can be sent again', { skip }, async () => {
    const operator = JSON.stringify({ code: 'maintenance', message: 'Until 15:00', end_at: null });
    // "down" of Laravel: a page for PJAX, JSON for the windows and the buttons
    assert.deepEqual(await answered({ status: 503, mark: '1', body: '<!DOCTYPE html><title>Service Unavailable</title>' }), ['maintenance']);
    assert.deepEqual(await answered({ status: 503, mark: '1', body: '{"message":"Service Unavailable"}', direct: true }), [true, ['maintenance']]);
    // the maintenance of the administrator: with the message
    assert.deepEqual(await answered({ status: 503, mark: '1', body: operator }), ['maintenance Until 15:00']);
    assert.deepEqual(await answered({ status: 503, mark: '1', body: operator, direct: true }), [true, ['maintenance Until 15:00']]);
    // the files are not asked for: it was sent
    assert.deepEqual(await answered({ status: 503, mark: '1', files: [false] }), ['maintenance']);
    assert.deepEqual(await answered({ status: 503, mark: '1', type: 'GET' }), [], 'a page opened');
});

test('a 503 with words of its own (a table being prepared) is left to the caller', { skip }, async () => {
    const body = JSON.stringify({ result: false, code: 'table_initializing', message: 'prepared', toastr: 'prepared' });
    assert.deepEqual(await answered({ status: 503, mark: '1', body, direct: true }), [false, []]);
});

/** A form sent with PJAX from its page, and the address and the state after the answer (jquery.pjax.js: pushState after the sending). */
const address = ({ status, textStatus = 'error', type = 'POST', leave = null, other = false, times = 1 }) => {
    const FORM = 'https://example.com/admin/data/t/create?x=1';
    const dom = new JSDOM('<form method="post"></form>', { runScripts: 'outside-only', url: FORM });
    const { window } = dom;
    const handlers = {};
    window.exmentFormLimit = Object.assign({}, LIMIT, { textNoAnswer: 'no answer', textMaintenance: 'maintenance' });
    window.toastr = { error: () => ({ remove: () => {} }) };
    window.jQuery = () => ({ on: (name, selector, handler) => { handlers[name] = handler || selector; } });
    window.eval(fs.readFileSync(path.join(__dirname, '../../public/vendor/exment/js/form_limit.js'), 'utf8'));
    window.history.replaceState({ id: 7, container: '#pjax-container' }, '');
    const ev = { relatedTarget: window.document.querySelector('form') };
    const from = [];
    for (let i = 0; i < times; i++) {
        const xhr = { status, responseText: '', getResponseHeader: () => null };
        from.push(window.location.href);
        handlers['pjax:beforeSend'](ev, xhr, { type });
        window.history.pushState(null, '', '/admin/data/t');
        if (leave) {
            window.dispatchEvent(new window.Event(leave));
        }
        if (status !== 200) {
            handlers['pjax:error'](ev, other ? {} : xhr, textStatus, '', { type });
        }
    }
    return { page: window.location.href, state: window.history.state && window.history.state.id, from, FORM };
};

test('no answer: the page has the address of its form again, so a refused save after it comes back to the form', { skip }, () => {
    for (const status of [0, 500, 502, 503, 504, 520, 524, 403, 419]) {
        const { page, state, FORM } = address({ status });
        assert.equal(page, FORM, String(status));
        assert.equal(state, 7, 'the state of the form, for the back button');
    }
    const twice = address({ status: 504, times: 3 });
    assert.deepEqual(twice.from, [twice.FORM, twice.FORM, twice.FORM], 'every save is sent from the form');
});

test('the address stays: an answer, a page opened, given up for another page, the page is left', { skip }, () => {
    const list = 'https://example.com/admin/data/t';
    assert.equal(address({ status: 200 }).page, list);
    assert.equal(address({ status: 504, type: 'GET' }).page, list);
    assert.equal(address({ status: 0, textStatus: 'abort' }).page, list);
    assert.equal(address({ status: 0, leave: 'pagehide' }).page, list);
    assert.equal(address({ status: 504, other: true }).page, list, 'another request');
});
