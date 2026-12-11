// The left menu split into the settings and the site (public/vendor/exment/js/site-menu.js), without
// a browser: node --test tests/js
// pjax compares the version of the page shown with the header X-PJAX-Version of the page it loads,
// and loads the whole page when they differ: the version is the area of the left menu.
'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

function load(area, before) {
    const menu = area === null ? null : { getAttribute: (name) => (name === 'data-exm-area' ? area : null) };
    const document = { getElementById: (id) => (id === 'exm-sidebar-menu' ? menu : null) };
    const $ = { pjax: { defaults: { version: before } } };
    const context = { jQuery: $, document };
    context.window = context;
    vm.createContext(context);
    const file = path.join(__dirname, '..', '..', 'public', 'vendor', 'exment', 'js', 'site-menu.js');
    vm.runInContext(fs.readFileSync(file, 'utf8'), context, { filename: file });
    return { $, context };
}

test('the version of a page of the settings and of the site', () => {
    assert.equal(load('admin').$.pjax.defaults.version(), 'exment-admin');
    assert.equal(load('site').$.pjax.defaults.version(), 'exment-site');
});

test('the version of the server matches the one the sidebar was drawn for', () => {
    // Services\Site\SiteMenu::pjaxVersion(): "exment-" and the area
    const php = fs.readFileSync(path.join(__dirname, '..', '..', 'src', 'Services', 'Site', 'SiteMenu.php'), 'utf8');
    assert.match(php, /return 'exment-' \. static::currentArea\(\);/);
    const blade = fs.readFileSync(path.join(__dirname, '..', '..', 'resources', 'views', 'vendor', 'admin', 'partials', 'sidebar.blade.php'), 'utf8');
    assert.match(blade, /id="exm-sidebar-menu"[^>]*data-exm-area=/);
});

test('without the split: the version pjax had (the meta of the page, as before)', () => {
    assert.equal(load(null, () => 'meta-version').$.pjax.defaults.version(), 'meta-version');
    assert.equal(load('', () => undefined).$.pjax.defaults.version(), undefined);
    assert.equal(load(null, 'fixed').$.pjax.defaults.version(), 'fixed');
});

test('set once, also when the script is loaded again', () => {
    const { $, context } = load('admin', () => 'meta-version');
    const version = $.pjax.defaults.version;
    context.ExmentSiteMenu.install($);
    assert.equal($.pjax.defaults.version, version);
});

test('no pjax: nothing to do', () => {
    const context = { jQuery: undefined, document: { getElementById: () => null } };
    context.window = context;
    vm.createContext(context);
    const file = path.join(__dirname, '..', '..', 'public', 'vendor', 'exment', 'js', 'site-menu.js');
    assert.doesNotThrow(() => vm.runInContext(fs.readFileSync(file, 'utf8'), context, { filename: file }));
    assert.equal(context.ExmentSiteMenu.versionOf(context.document), undefined);
});
