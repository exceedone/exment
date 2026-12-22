// The question before a column is added to a large table on MariaDB (public/vendor/exment/js/alter-wait.js), with the real
// jQuery on a page of jsdom: npm ci, then: node --test tests/js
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
const source = fs.readFileSync(path.join(__dirname, '..', '..', 'public', 'vendor', 'exment', 'js', 'alter-wait.js'), 'utf8');
const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

const notice = (text) => `<div id="exment-alter-wait" data-title="others wait" data-confirm="OK" data-cancel="Cancel">${text}</div>`;
const form = (multiple = '0', name = 'column_name') => `<form><input name="${name}" value="a"><input type="hidden" name="options[multiple_enabled]" value="${multiple}"><button type="submit">save</button></form>`;

/** A window whose page is changed as by pjax; asked: the boxes shown, sent: the forms that got through. */
function start() {
    const { window } = new JSDOM('<!DOCTYPE html><body></body>', { runScripts: 'outside-only' });
    window.eval(fs.readFileSync(require.resolve('jquery'), 'utf8'));
    const asked = [];
    let sent = 0;
    let answer = { value: true };
    window.swal = (box) => {
        asked.push(box);
        return Promise.resolve(answer);
    };
    window.eval(source);
    window.eval(source); // loaded again: one question
    window.document.addEventListener('submit', (event) => {
        sent++;
        event.preventDefault();
    });
    return {
        asked,
        sent: () => sent,
        answer: (value) => { answer = value; },
        page: (html) => { window.document.body.innerHTML = html; },
        save: async () => {
            window.document.querySelector('button[type="submit"]').click();
            await wait(20);
        },
    };
}

test('the words are the ones of the page that asks, also after another table was opened', options, async () => {
    const w = start();
    w.page(notice('table A, 1,000,000 records') + form());
    await w.save();
    assert.equal(w.sent(), 1);
    w.page(notice('table B, 200,000 records') + form());
    await w.save();
    assert.deepEqual(w.asked.map((box) => box.text), ['table A, 1,000,000 records', 'table B, 200,000 records']);
    assert.deepEqual([w.asked[1].title, w.asked[1].confirmButtonText, w.asked[1].cancelButtonText], ['others wait', 'OK', 'Cancel']);
    assert.equal(w.sent(), 2);
});

test('cancel sends nothing, and the next save asks again', options, async () => {
    const w = start();
    w.page(notice('table A') + form());
    w.answer({ dismiss: 'cancel' });
    await w.save();
    assert.equal(w.sent(), 0);
    w.answer({ value: true });
    await w.save();
    assert.equal(w.asked.length, 2);
    assert.equal(w.sent(), 1);
    await w.save();
    assert.equal(w.asked.length, 3, 'one answer is for one save');
});

test('no question: a page without the notice, another form, a column that stays in the JSON', options, async () => {
    const w = start();
    for (const html of [form(), notice('table A') + form('0', 'query'), notice('table A') + form('1')]) {
        w.page(html);
        await w.save();
    }
    assert.equal(w.asked.length, 0);
    assert.equal(w.sent(), 3);
});

test('the search index of a long text: asked when it is turned on, for the types of the page', options, async () => {
    const w = start();
    const search = '<div id="exment-alter-wait-search" data-types="text textarea" data-title="t" data-confirm="OK" data-cancel="Cancel">search</div>';
    const column = (type, on) => `<form><input type="hidden" name="column_type" value="${type}"><input type="hidden" name="options[index_enabled]" value="${on}"><button type="submit">save</button></form>`;
    for (const [type, on, asks] of [['text', '1', 1], ['text', '0', 0], ['integer', '1', 0], ['textarea', '1', 1]]) {
        w.asked.length = 0;
        w.page(search + column(type, on));
        await w.save();
        assert.equal(w.asked.length, asks, type + ' ' + on);
    }
    assert.equal(w.sent(), 4);
});
