// Many select2 fields made at once (public/vendor/exment/js/common.js, quietSelect2WheelSetup), without a browser:
// node --test tests/js
// select2.full carries jquery-mousewheel. While a select2 field is made, the setup of the 'mousewheel' event of its
// list asks for the font size of <html> (the list is not in the document yet) right after the select2 box was put
// into the page, so the browser works the styles of the page out again: once per field. After the change the
// question is asked once per running script. The script runs here with a small stand-in of the page, of jQuery and
// of jquery-mousewheel (its two questions, as in jquery-mousewheel 3.1.13). The same with the real libraries:
// select2_wheel_setup_real.test.js.
'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const file = path.join(__dirname, '..', '..', 'public', 'vendor', 'exment', 'js', 'common.js');
const source = fs.readFileSync(file, 'utf8');

function element(page, connected, style) {
    return {
        nodeType: 1,
        isConnected: connected,
        fontSize: '',
        height: 0,
        getAttribute: (name) => (name === 'style' && style ? style : null),
        parent: page.html,
    };
}

/**
 * @param wheel false: jquery-mousewheel is not loaded yet when the script runs
 * @param readyState the state of the document when the script runs
 */
function load({ wheel = true, readyState = 'complete' } = {}) {
    const page = {
        // the browser: the styles are stale after a write, and a question about them works them out again
        stale: false,
        recalculated: 0,
        write() { page.stale = true; },
        asked(el) {
            if (el.isConnected && page.stale) {
                page.stale = false;
                page.recalculated++;
            }
        },
        listeners: {},
        calls: { line: 0, height: 0 },
    };
    page.html = { nodeType: 1, isConnected: true, fontSize: '14px', height: 900, getAttribute: () => null };

    // every other call of jQuery answers itself (nothing found, nothing done)
    const chain = new Proxy(function () {}, {
        get: (target, name) => (name === 'length' ? 0 : (name === Symbol.toPrimitive ? () => '' : chain)),
        apply: () => chain,
    });
    const $ = (el) => {
        if (!el || el.nodeType !== 1) {
            return chain;
        }
        return {
            length: 1,
            css: (name) => { assert.equal(name, 'fontSize'); page.asked(el); return el.fontSize; },
            height: () => { page.asked(el); return el.height; },
            offsetParent: () => $(el.isConnected ? el.parent : page.html),
        };
    };
    $.event = { special: {} };
    // the two questions of jquery-mousewheel 3.1.13 (special.getLineHeight, special.getPageHeight)
    const mousewheel = {
        getLineHeight(elem) {
            page.calls.line++;
            const $elem = $(elem);
            const $parent = $elem.offsetParent();
            return parseInt($parent.css('fontSize'), 10) || parseInt($elem.css('fontSize'), 10) || 16;
        },
        getPageHeight(elem) {
            page.calls.height++;
            return $(elem).height();
        },
    };
    page.shipped = { getLineHeight: mousewheel.getLineHeight, getPageHeight: mousewheel.getPageHeight };
    page.mousewheel = mousewheel;
    if (wheel) {
        $.event.special.mousewheel = mousewheel;
    }
    const document = {
        readyState,
        documentElement: page.html,
        addEventListener: (name, fn) => { page.listeners[name] = fn; },
    };
    const context = { $, jQuery: $, console, setTimeout: () => 0, clearTimeout: () => {}, document, Promise };
    context.window = context;
    vm.createContext(context);
    page.$ = $;
    page.CommonEvent = vm.runInContext(source + '\n;Exment.CommonEvent;', context, { filename: file });
    return page;
}

// what select2 does for each field: put the box into the page, then bind 'mousewheel' on its list (not in the
// document), whose setup asks the two questions
function makeFields(page, count) {
    const stored = [];
    for (let i = 0; i < count; i++) {
        page.write();
        const list = element(page, false);
        stored.push([page.mousewheel.getLineHeight(list), page.mousewheel.getPageHeight(list)]);
    }
    return stored;
}

for (const count of [60, 240]) {
    test(count + ' fields: the styles are worked out once, not ' + count + ' times, and the numbers are the same', () => {
        const before = load({ wheel: false });
        before.$.event.special.mousewheel = before.mousewheel; // as shipped: the script did not see it
        const storedBefore = makeFields(before, count);
        assert.equal(before.recalculated, count);

        const after = load();
        assert.equal(after.mousewheel.exmentQuietSetup, true);
        const storedAfter = makeFields(after, count);
        assert.equal(after.recalculated, 1);
        assert.equal(after.calls.line, 1);
        assert.equal(after.calls.height, 0);

        assert.deepEqual(storedAfter, storedBefore);
        assert.deepEqual(storedAfter[count - 1], [14, 0]);
    });
}

test('the font size is asked again in the next script', async () => {
    const page = load();
    assert.deepEqual(makeFields(page, 3), [[14, 0], [14, 0], [14, 0]]);
    assert.equal(page.calls.line, 1);

    await Promise.resolve();
    page.html.fontSize = '20px';
    assert.deepEqual(makeFields(page, 2), [[20, 0], [20, 0]]);
    assert.equal(page.calls.line, 2);
    assert.equal(page.recalculated, 2);
});

test('an element in the document is asked as before', () => {
    const page = load();
    const parent = { nodeType: 1, isConnected: true, fontSize: '18px', height: 0, getAttribute: () => null };
    const list = element(page, true);
    list.parent = parent;
    list.height = 240;
    for (let i = 0; i < 3; i++) {
        assert.equal(page.mousewheel.getLineHeight(list), 18);
        assert.equal(page.mousewheel.getPageHeight(list), 240);
    }
    assert.equal(page.calls.line, 3);
    assert.equal(page.calls.height, 3);
    // and its answer is not kept for the lists out of the document
    assert.equal(page.mousewheel.getLineHeight(element(page, false)), 14);
});

test('an element out of the document with a style of its own is asked as before', () => {
    const page = load();
    const list = element(page, false, 'height: 120px');
    list.height = 120;
    assert.equal(page.mousewheel.getPageHeight(list), 120);
    assert.equal(page.calls.height, 1);
});

test('a font size of <html> that is not a number is not kept (the answer may be of the element)', () => {
    const page = load();
    page.html.fontSize = '';
    const a = element(page, false);
    a.fontSize = '12px';
    const b = element(page, false);
    b.fontSize = '';
    assert.equal(page.mousewheel.getLineHeight(a), 12);
    assert.equal(page.mousewheel.getLineHeight(b), 16);
    assert.equal(page.calls.line, 2);
});

test('an element the browser cannot place is asked as before', () => {
    const page = load();
    const old = element(page, undefined); // no isConnected (an old browser)
    old.parent = page.html;
    assert.equal(page.mousewheel.getLineHeight(old), 14);
    assert.equal(page.mousewheel.getLineHeight(old), 14);
    assert.equal(page.calls.line, 2);
});

test('it is set up once, and does nothing without jquery-mousewheel', () => {
    const page = load();
    const wrapped = page.mousewheel.getLineHeight;
    assert.notEqual(wrapped, page.shipped.getLineHeight);
    assert.equal(page.CommonEvent.quietSelect2WheelSetup(), false);
    assert.equal(page.mousewheel.getLineHeight, wrapped);

    const none = load({ wheel: false });
    assert.equal(none.CommonEvent.quietSelect2WheelSetup(), false);
    assert.equal(none.mousewheel.exmentQuietSetup, undefined);
    // select2 was loaded later (not while the page loads): the next addSelect2() sets it up
    none.$.event.special.mousewheel = none.mousewheel;
    none.CommonEvent.addSelect2();
    assert.equal(none.mousewheel.exmentQuietSetup, true);
});

test('select2 loaded after this script while the page loads: set up when the document is ready', () => {
    const page = load({ wheel: false, readyState: 'loading' });
    assert.equal(page.mousewheel.exmentQuietSetup, undefined);
    assert.equal(typeof page.listeners.DOMContentLoaded, 'function');
    page.$.event.special.mousewheel = page.mousewheel;
    page.listeners.DOMContentLoaded();
    assert.equal(page.mousewheel.exmentQuietSetup, true);
    makeFields(page, 30);
    assert.equal(page.recalculated, 1);
});
