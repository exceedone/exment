// Feature management (resources/views/feature/*.blade.php), without a browser: node --test tests/js
// The menu column: the note ("No menu.") and the link to the menu screen each on its own line and
// wrapped as text. Inline, the link ran past the narrow cell: its first letter was cut and showed
// as an "x" over the note.
'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const views = path.join(__dirname, '..', '..', 'resources', 'views', 'feature');
const index = fs.readFileSync(path.join(views, 'index.blade.php'), 'utf8');
const row = fs.readFileSync(path.join(views, '_row.blade.php'), 'utf8');

test('the note and the link of the menu column are apart, not one inline line', () => {
    for (const [note, link] of [['menu_none', 'menu_link'], ['menu_pack', 'menu_pack_link']]) {
        const pattern = new RegExp(`<span class="exm-feature-help exm-feature-menu-note">\\{\\{ exmtrans\\('feature\\.${note}'\\) \\}\\}</span><a class="exm-feature-help exm-feature-menu-link" href="\\{\\{ \\$menu_url \\}\\}">\\{\\{ exmtrans\\('feature\\.${link}'\\) \\}\\}</a>`);
        assert.match(row, pattern, note);
    }
    // no link inside the note any more
    assert.doesNotMatch(row, /<span class="exm-feature-help">\{\{ exmtrans\('feature\.menu_(none|pack)'\) \}\} <a /);
});

test('each on its own line, wrapped as text, within the cell', () => {
    const rule = index.match(/\.exm-feature \.exm-feature-menu-note, \.exm-feature \.exm-feature-menu-link \{([^}]*)\}/);
    assert.ok(rule, 'the rule of the menu column');
    assert.match(rule[1], /display: block;/);
    assert.match(rule[1], /max-width: 100%;/);
    assert.match(rule[1], /white-space: normal;/);
    assert.doesNotMatch(rule[1], /nowrap/);
    // the column a little wider (two tables: the features and the plugins)
    assert.equal(index.split('style="width:170px">{{ exmtrans(\'feature.menu\') }}').length - 1, 2);
    assert.doesNotMatch(index, /style="width:150px">\{\{ exmtrans\('feature\.menu'\) \}\}/);
});
