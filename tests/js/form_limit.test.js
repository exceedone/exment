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

const LIMIT = { vars: 10, parts: 12, size: 5000, recommended: 3000, textVars: 'too many :count :max :recommend', textSize: 'too large :size :max', help: 'https://example.com/m', helpText: 'manual' };

/**
 * A form with n fields, and what happens when it is sent.
 */
function send({ n, attributes = 'method="post"', limit = LIMIT, fields = '', value = '1', own = false, before = () => {} }) {
    const begin = '<input type="hidden" name="_exment_form" value="1"' + (own ? " data-form-limit='" + JSON.stringify(limit) + "'" : '') + '>';
    const inputs = Array.from({ length: n - 2 }, (x, i) => '<input name="f[' + i + ']" value="' + value + '">').join('');
    const dom = new JSDOM('<form ' + attributes + '>' + begin + inputs + '<input type="hidden" name="_exment_end" value="1">' + fields + '<button type="submit">x</button></form>', { runScripts: 'outside-only' });
    const { window } = dom;
    const told = [];
    window.toastr = { error: (text) => told.push(text) };
    if (!own) {
        window.exmentFormLimit = limit;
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

test('a form that is too large is not sent', { skip }, () => {
    const { sent, told } = send({ n: 6, value: 'x'.repeat(2000) });
    assert.equal(sent.length, 0);
    assert.match(told[0], /^too large /);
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
