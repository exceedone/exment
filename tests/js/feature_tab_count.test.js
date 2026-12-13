// Feature management (resources/views/feature/index.blade.php), without a browser: node --test tests/js
// While searching, the count of each tab is the number of rows found in it, and a tab where nothing
// is found is dimmed; without a search, the full count again. The part that counts is read from the
// script of the page (between its markers) and run here.
'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const file = path.join(__dirname, '..', '..', 'resources', 'views', 'feature', 'index.blade.php');
const blade = fs.readFileSync(file, 'utf8');

function script() {
    const match = blade.match(/<script>([\s\S]*?)<\/script>/);
    assert.ok(match, 'the page has its script');
    // the values Blade writes into the script: any string will do to read it
    return match[1].replace(/@json\((?:[^()]|\([^()]*\))*\)/g, '""');
}

function tabCount() {
    const match = blade.match(/\/\/ exm-feature-tab-count:begin([\s\S]*?)\/\/ exm-feature-tab-count:end/);
    assert.ok(match, 'the script has the part that counts');
    const context = {};
    vm.createContext(context);
    vm.runInContext(match[1] + '\nthis.tabCount = tabCount;', context, { filename: file });
    return context.tabCount;
}

const rows = (...hidden) => hidden.map((h) => ({ hidden: h }));

test('the script of the page can be read (a broken script leaves the page without its tabs)', () => {
    assert.doesNotThrow(() => new vm.Script(script(), { filename: file }));
});

test('while searching: the rows found in the tab', () => {
    const count = tabCount();
    assert.deepEqual({ ...count(53, rows(true, false, true, true), true) }, { count: 1, none: false });
    assert.deepEqual({ ...count(3, rows(false, false, false), true) }, { count: 3, none: false });
});

test('while searching: a tab where nothing is found counts 0 and is dimmed', () => {
    const count = tabCount();
    assert.deepEqual({ ...count(53, rows(true, true), true) }, { count: 0, none: true });
    assert.deepEqual({ ...count(0, [], true) }, { count: 0, none: true });
});

test('without a search: the full count again, nothing dimmed', () => {
    const count = tabCount();
    // the rows hidden by the search before are not counted any more: the count of the server is shown
    assert.deepEqual({ ...count(53, rows(true, true, false), false) }, { count: 53, none: false });
    assert.deepEqual({ ...count(0, [], false) }, { count: 0, none: false });
});

test('a NodeList-like list of rows is counted too', () => {
    const count = tabCount();
    const list = { length: 2, 0: { hidden: false }, 1: { hidden: false } };
    assert.equal(count(9, list, true).count, 2);
});

test('the page has what the script needs', () => {
    // the full count of each tab is kept on its badge, to be shown again when the search is cleared
    assert.match(blade, /<span class="exm-feature-tab-count" data-feature-count="\{\{ \$exmCount \}\}">\{\{ \$exmCount \}\}<\/span>/);
    // the counts follow each search and filter
    const js = script();
    assert.match(js, /countTabs\(searching\);\s*\}/);
    assert.match(js, /tab\.classList\.toggle\('exm-feature-tab-none', result\.none\)/);
    // the tab of the plugins counts its plugins (as the server does), the others their features
    assert.match(js, /name === pluginTab \? 'tr\[data-feature-plugin\]' : 'tr\[data-feature-row\]'/);
    // dimmed, but still a tab that can be chosen (not disabled)
    assert.match(blade, /\.exm-feature-tabs button\.exm-feature-tab-none \{ opacity: \.4; \}/);
    assert.doesNotMatch(js, /exm-feature-tab-none[^\n]*disabled/);
    // the number found of all is told to screen readers
    assert.match(blade, /data-feature-shown aria-live="polite"/);
});
