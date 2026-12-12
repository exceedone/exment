// Feature management (resources/views/feature/index.blade.php), without a browser: node --test tests/js
// The rows of a tab are in groups under headings. A heading folds its group, and the groups folded
// are kept for this browser; while searching, a group's count is the number of its rows found and a
// heading with none found is hidden. A feature not used is dimmed. The parts that decide are read
// from the script of the page (between their markers) and run here.
'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const file = path.join(__dirname, '..', '..', 'resources', 'views', 'feature', 'index.blade.php');
const blade = fs.readFileSync(file, 'utf8');
const row = fs.readFileSync(path.join(__dirname, '..', '..', 'resources', 'views', 'feature', '_row.blade.php'), 'utf8');

function script() {
    const match = blade.match(/<script>([\s\S]*?)<\/script>/);
    assert.ok(match, 'the page has its script');
    return match[1].replace(/@json\((?:[^()]|\([^()]*\))*\)/g, '""');
}

function groups() {
    const match = blade.match(/\/\/ exm-feature-groups:begin([\s\S]*?)\/\/ exm-feature-groups:end/);
    assert.ok(match, 'the script has the part of the groups');
    const context = {};
    vm.createContext(context);
    vm.runInContext(match[1] + '\nthis.readFolded = readFolded; this.toggleFolded = toggleFolded; this.groupCount = groupCount;', context, { filename: file });
    return context;
}

const rows = (...hidden) => hidden.map((h) => ({ hidden: h }));

test('the script of the page can be read', () => {
    assert.doesNotThrow(() => new vm.Script(script(), { filename: file }));
});

test('the groups folded: read from what the browser kept, anything broken is nothing folded', () => {
    const { readFolded } = groups();
    assert.deepEqual([...readFolded('["core.apps","integration.notify"]')], ['core.apps', 'integration.notify']);
    assert.deepEqual([...readFolded(null)], []);
    assert.deepEqual([...readFolded('')], []);
    assert.deepEqual([...readFolded('{broken')], []);
    assert.deepEqual([...readFolded('{"a":1}')], []);
    assert.deepEqual([...readFolded('["core.data", 3, "", null]')], ['core.data']);
});

test('a heading folds its group, a second click opens it again; the others stay as they are', () => {
    const { toggleFolded } = groups();
    let list = [];
    list = toggleFolded(list, 'core.apps');
    assert.deepEqual([...list], ['core.apps']);
    list = toggleFolded(list, 'core.data');
    assert.deepEqual([...list], ['core.apps', 'core.data']);
    list = toggleFolded(list, 'core.apps');
    assert.deepEqual([...list], ['core.data']);
});

test('the count of a group: while searching, its rows found; a group with none is hidden', () => {
    const { groupCount } = groups();
    assert.deepEqual({ ...groupCount(7, rows(true, false, true), true) }, { count: 1, hide: false });
    assert.deepEqual({ ...groupCount(7, rows(true, true), true) }, { count: 0, hide: true });
    // without a search: all of them again, the heading shown
    assert.deepEqual({ ...groupCount(7, rows(true, true), false) }, { count: 7, hide: false });
});

test('the page has what the script needs', () => {
    const js = script();
    // a group is a tbody under its heading (the search and the count of the changes look in each tbody)
    assert.match(blade, /<tbody @if \(\$exmHeadings\) data-feature-group="\{\{ \$exmCategory \}\}\.\{\{ \$exmGroup \}\}" @endif>/);
    assert.match(blade, /data-feature-group-toggle aria-expanded="true"/);
    // folded only while not searching: the rows found are always in sight
    assert.match(blade, /\.exm-feature:not\(\.exm-feature-searching\) tbody\[data-feature-collapsed\] > tr\[data-feature-row\] \{ display: none; \}/);
    assert.match(js, /form\.classList\.toggle\('exm-feature-searching', searching\);/);
    // the folded groups are kept in localStorage; the tab chosen stays in sessionStorage
    assert.match(js, /localStorage\.setItem\(foldKey, JSON\.stringify\(folded\)\)/);
    assert.match(js, /var foldKey = 'exment\.feature\.folded';/);
    // the counts follow the search, with the tabs
    assert.match(js, /countGroups\(searching\);\s*countTabs\(searching\);/);
    // a heading of a group folded with a change not saved yet shows it
    assert.match(js, /exm-feature-group-changed/);
    // a feature not used is dimmed, from the server and when its switch changes
    assert.match(row, /\(\$disabled \|\| !\$s\['enabled'\]\) \? 'exm-feature-off' : ''/);
    assert.match(js, /row\.classList\.toggle\('exm-feature-off', !sw\.checked\)/);
    // the heading rows are not features: they are not counted (no data-feature-row on them)
    const head = blade.match(/<tr[^>]*data-feature-group-head[^>]*>/);
    assert.ok(head, 'the heading of a group');
    assert.doesNotMatch(head[0], /data-feature-row/);
});

test('the filter chosen is kept for this browser ("new" and anything else: all)', () => {
    const match = blade.match(/\/\/ exm-feature-filter-kept:begin([\s\S]*?)\/\/ exm-feature-filter-kept:end/);
    assert.ok(match, 'the script has the part of the filter kept');
    const context = {};
    vm.createContext(context);
    vm.runInContext(match[1] + '\nthis.keptFilter = keptFilter;', context, { filename: file });
    assert.equal(context.keptFilter('on'), 'on');
    assert.equal(context.keptFilter('off'), 'off');
    assert.equal(context.keptFilter('new'), 'all');
    assert.equal(context.keptFilter(null), 'all');
    assert.equal(context.keptFilter('<x>'), 'all');
    const js = script();
    assert.match(js, /localStorage\.setItem\(filterKey, keptFilter\(filter\)\)/);
    assert.match(js, /var filterKey = 'exment\.feature\.filter';/);
});
