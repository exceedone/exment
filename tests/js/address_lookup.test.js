// The postal code lookup of the forms (public/vendor/exment/js/address_lookup.js), without a browser:
// node --test tests/js
// The script is loaded with a small stand-in of jQuery; the parts tested do not need the page.
'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

function load() {
    const chain = { on: () => chain, off: () => chain, find: () => chain, each: () => chain };
    const $ = () => chain;
    $.each = (obj, fn) => {
        if (Array.isArray(obj)) {
            obj.forEach((v, i) => fn(i, v));
        } else {
            Object.keys(obj || {}).forEach((k) => fn(k, obj[k]));
        }
    };
    $.trim = (s) => String(s === undefined || s === null ? '' : s).trim();
    $.map = (arr, fn) => arr.map((v, i) => fn(v, i));
    const context = { jQuery: $, document: {}, setTimeout, clearTimeout, JSON, String, Object, Math };
    context.window = context;
    vm.createContext(context);
    const file = path.join(__dirname, '..', '..', 'public', 'vendor', 'exment', 'js', 'address_lookup.js');
    vm.runInContext(fs.readFileSync(file, 'utf8'), context, { filename: file });
    return context.ExmentAddressLookup;
}

const lookup = load();
const empty = { value: '', text: '' };
const has = (value, text) => ({ value, text: text === undefined ? value : text });

test('the postal code and the digital address are read', () => {
    assert.equal(lookup.postalCodeOf('〒100-0001'), '1000001');
    assert.equal(lookup.postalCodeOf('１００－０００１'), '1000001');
    assert.equal(lookup.postalCodeOf('100-001'), null);
    assert.equal(lookup.digitalAddressOf('a1b-2c3d'), 'A1B2C3D');
});

test('the empty columns are filled', () => {
    const split = lookup.splitFill({
        prefecture: { current: empty, value: '東京都' },
        city: { current: empty, value: '千代田区' },
        town: { current: empty, value: '千代田' },
    });
    assert.deepEqual([...split.fill], ['prefecture', 'city', 'town']);
    assert.deepEqual([...split.conflicts], []);
});

test('a column with another value keeps it, and is a conflict to show', () => {
    const split = lookup.splitFill({
        prefecture: { current: has('大阪府'), value: '東京都' },
        city: { current: empty, value: '千代田区' },
        town: { current: has('梅田'), value: '千代田' },
    });
    assert.deepEqual([...split.fill], ['city']);
    assert.deepEqual([...split.conflicts], ['prefecture', 'town']);
});

test('a column with the candidate, or the candidate and more (a block), is no conflict', () => {
    const split = lookup.splitFill({
        prefecture: { current: has('東京都'), value: '東京都' },
        town: { current: has('千代田1-1'), value: '千代田' },
        address: { current: has('東京都千代田区千代田1-1 ビル 3F'), value: '東京都千代田区千代田' },
    });
    assert.deepEqual([...split.fill], []);
    assert.deepEqual([...split.conflicts], []);
});

test('a select is compared with its value and the text of its option', () => {
    const split = lookup.splitFill({
        prefecture: { current: has('13', '東京都'), value: '東京都' },
        city: { current: has('27', '大阪府'), value: '東京都' },
    });
    assert.deepEqual([...split.fill], []);
    assert.deepEqual([...split.conflicts], ['city']);
});

test('a candidate without a value fills nothing and is no conflict', () => {
    const split = lookup.splitFill({
        town: { current: has('梅田'), value: '' },
        address: { current: empty, value: null },
    });
    assert.deepEqual([...split.fill], []);
    assert.deepEqual([...split.conflicts], []);
});
