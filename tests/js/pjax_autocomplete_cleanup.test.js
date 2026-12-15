// Page change with many autocomplete fields (public/vendor/exment/js/common.js), without a browser:
// node --test tests/js
// Before PJAX replaces the page, the menus of the autocomplete fields in it are taken out of the
// document. jQuery UI then destroys each field as before, but show() in the destroy of the menu no
// longer asks the browser for the computed style once per field (#3145). The script runs here with
// a small stand-in of the page and of jQuery.
'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const file = path.join(__dirname, '..', '..', 'public', 'vendor', 'exment', 'js', 'common.js');
const source = fs.readFileSync(file, 'utf8');

class El {
    constructor(className = '') {
        this.nodeType = 1;
        this.className = className;
        this.children = [];
        this.parentNode = null;
    }
    appendChild(el) { el.parentNode = this; this.children.push(el); return el; }
    removeChild(el) { this.children = this.children.filter((c) => c !== el); el.parentNode = null; return el; }
    querySelectorAll(selector) {
        assert.equal(selector, '.ui-autocomplete-input');
        const found = [];
        const walk = (el) => el.children.forEach((c) => {
            if (c.className.split(/\s+/).includes('ui-autocomplete-input')) {
                found.push(c);
            }
            walk(c);
        });
        walk(this);
        return found;
    }
}

function load() {
    const data = new Map();
    const handlers = {};
    // every other call of jQuery answers itself (nothing found, nothing done)
    const chain = new Proxy(function () {}, {
        get: (target, name) => {
            if (name === 'on') {
                return (event, fn) => { if (typeof fn === 'function') { handlers[event] = fn; } return chain; };
            }
            if (name === 'length') {
                return 0;
            }
            return name === Symbol.toPrimitive ? () => '' : chain;
        },
        apply: () => chain,
    });
    const $ = () => chain;
    $.data = (el, key) => (data.get(el) || {})[key];
    const context = { $, jQuery: $, console, setTimeout: () => 0, clearTimeout: () => {}, document: { addEventListener: () => {} } };
    context.window = context;
    vm.createContext(context);
    // the last statement of a script is its value: the class (a "var" of the script is not on the context in every node)
    const CommonEvent = vm.runInContext(source + '\n;Exment.CommonEvent;', context, { filename: file });
    return { CommonEvent, data, handlers };
}

// a field with its autocomplete: the menu (<ul>) is in <body>, not next to the field
function field(page, parent, body) {
    const input = parent.appendChild(new El('form-control ui-autocomplete-input'));
    const menu = body.appendChild(new El('ui-menu ui-autocomplete'));
    page.data.set(input, { 'ui-autocomplete': { menu: { element: [menu] } } });
    return { input, menu };
}

test('the menus of the fields in the container leave the document; the others stay', () => {
    const page = load();
    const body = new El();
    const container = body.appendChild(new El());
    const row = container.appendChild(new El('has-many-form'));
    const inside = [field(page, container, body), field(page, row, body), field(page, row, body)];
    const outside = field(page, body, body);

    assert.equal(page.CommonEvent.detachAutocompleteMenus(container), 3);
    inside.forEach((f) => assert.equal(f.menu.parentNode, null));
    assert.equal(outside.menu.parentNode, body);
    // the fields and their autocomplete are untouched: jQuery UI destroys them when the page is replaced
    inside.forEach((f) => assert.ok(page.data.get(f.input)['ui-autocomplete']));
    // a second call finds nothing left to take out
    assert.equal(page.CommonEvent.detachAutocompleteMenus(container), 0);
});

test('a field without an autocomplete, or nothing to look in, is left alone', () => {
    const page = load();
    const body = new El();
    const container = body.appendChild(new El());
    container.appendChild(new El('ui-autocomplete-input'));
    const broken = container.appendChild(new El('ui-autocomplete-input'));
    page.data.set(broken, { 'ui-autocomplete': { menu: null } });

    assert.equal(page.CommonEvent.detachAutocompleteMenus(container), 0);
    assert.equal(page.CommonEvent.detachAutocompleteMenus(null), 0);
    assert.equal(page.CommonEvent.detachAutocompleteMenus({ nodeType: 9 }), 0);
});

test('it runs when PJAX is about to replace the container', () => {
    const page = load();
    page.CommonEvent.AddEventOnce();
    const body = new El();
    const container = body.appendChild(new El());
    const f = field(page, container, body);

    assert.equal(typeof page.handlers['pjax:beforeReplace'], 'function');
    page.handlers['pjax:beforeReplace']({ target: container });
    assert.equal(f.menu.parentNode, null);
});
