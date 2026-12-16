// Many file fields made at once (public/vendor/exment/js/common.js, quietFileInputProbe), without a browser:
// node --test tests/js
// bootstrap-fileinput tests the browser each time a file field is made ($h.canOrientImage): it puts an
// <img style="width:1px;height:1px"> after the file input, asks $img.css('image-orientation') and removes it. The
// image is in the document and the box of the field before has just been put into the page, so the browser works
// the styles of the page out again: once per field. After the change jQuery has a hook for that question and the
// browser is asked once per running script. The script runs here with a small stand-in of the page and of jQuery
// (css() with cssHooks, as jQuery does it) and the test of bootstrap-fileinput 5.5.4. The same with the real
// libraries: fileinput_probe_real.test.js.
'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const file = path.join(__dirname, '..', '..', 'public', 'vendor', 'exment', 'js', 'common.js');
const source = fs.readFileSync(file, 'utf8');

/**
 * @param known what the browser answers for image-orientation ('' or undefined: it does not know the property)
 * @param hooks cssHooks that are there before the script runs
 */
function load({ known = 'from-image', hooks = {} } = {}) {
    const page = {
        // the browser: the styles are stale after a write, and a question about them works them out again
        stale: false,
        recalculated: 0,
        asked: 0,
        known,
        write() { page.stale = true; },
        computed(el) {
            page.asked++;
            if (el.isConnected && page.stale) {
                page.stale = false;
                page.recalculated++;
            }
            return el.isConnected ? (el.orientation !== undefined ? el.orientation : page.known) : '';
        },
    };
    // every other call of jQuery answers itself (nothing found, nothing done)
    const chain = new Proxy(function () {}, {
        get: (target, name) => (name === 'length' ? 0 : (name === Symbol.toPrimitive ? () => '' : chain)),
        apply: () => chain,
    });
    const $ = () => chain;
    $.cssHooks = hooks;
    // jQuery.css(): the hook first, the computed style when the hook answers nothing
    $.css = (el, name) => {
        assert.equal(name, 'image-orientation');
        const hook = $.cssHooks.imageOrientation;
        let value;
        if (hook && 'get' in hook) {
            value = hook.get(el, true, undefined);
        }
        if (value === undefined) {
            const computed = page.computed(el);
            value = computed === '' || computed === undefined ? undefined : computed;
        }
        return value;
    };
    const document = { readyState: 'complete', addEventListener: () => {} };
    const context = { $, jQuery: $, console, setTimeout: () => 0, clearTimeout: () => {}, document, Promise };
    context.window = context;
    vm.createContext(context);
    page.$ = $;
    page.CommonEvent = vm.runInContext(source + '\n;Exment.CommonEvent;', context, { filename: file });
    return page;
}

function image(connected, after) {
    return {
        nodeName: 'IMG',
        isConnected: connected,
        attributes: { length: 1 },
        style: { length: 2, width: '1px', height: '1px' },
        previousElementSibling: after === undefined ? { nodeName: 'INPUT', type: 'file' } : after,
    };
}

// $h.canOrientImage of bootstrap-fileinput 5.5.4: the image is put after the file input (a write), asked, removed
function canOrientImage(page, img) {
    page.write();
    const flag = page.$.css(img || image(true), 'image-orientation');
    page.write();
    return !!flag;
}

// what fileinput does for each field: the test, then the box of the field is put into the page
function makeFields(page, count) {
    const answers = [];
    for (let i = 0; i < count; i++) {
        answers.push(canOrientImage(page));
        page.write();
    }
    return answers;
}

for (const count of [30, 120]) {
    test(count + ' file fields: the styles are worked out once, not ' + count + ' times, and the answers are the same', () => {
        const before = load();
        delete before.$.cssHooks.imageOrientation; // the page before this change
        const answersBefore = makeFields(before, count);
        assert.equal(before.recalculated, count);

        const after = load();
        assert.equal(after.$.cssHooks.imageOrientation.exmentQuietProbe, true);
        const answersAfter = makeFields(after, count);
        assert.equal(after.recalculated, 1);
        assert.equal(after.asked, 1);

        assert.deepEqual(answersAfter, answersBefore);
        assert.ok(answersAfter.every((a) => a === true));
    });
}

test('the browser is asked again in the next script', async () => {
    const page = load();
    makeFields(page, 3);
    assert.equal(page.asked, 1);
    await Promise.resolve();
    makeFields(page, 2);
    assert.equal(page.asked, 2);
    assert.equal(page.recalculated, 2);
});

test('a browser that does not know image-orientation: nothing is kept, the answer stays "no"', () => {
    for (const known of ['']) {
        const page = load({ known });
        assert.deepEqual(makeFields(page, 3), [false, false, false]);
        // asked twice per field (the hook, then jQuery itself), but the styles are worked out once per field as before
        assert.equal(page.asked, 6);
        assert.equal(page.recalculated, 3);
    }
});

test('only the test image of fileinput is answered from the kept answer', () => {
    const page = load();
    makeFields(page, 1); // "from-image" is kept now
    const css = (el) => page.$.css(el, 'image-orientation');
    const turned = (el) => { el.orientation = 'none'; return el; };

    // not after a file input
    assert.equal(css(turned(image(true, null))), 'none');
    assert.equal(css(turned(image(true, { nodeName: 'INPUT', type: 'text' }))), 'none');
    assert.equal(css(turned(image(true, { nodeName: 'DIV' }))), 'none');
    // another style, another attribute, another element
    const wide = turned(image(true));
    wide.style = { length: 2, width: '2px', height: '1px' };
    assert.equal(css(wide), 'none');
    const more = turned(image(true));
    more.style = { length: 3, width: '1px', height: '1px' };
    assert.equal(css(more), 'none');
    const withClass = turned(image(true));
    withClass.attributes = { length: 2 };
    assert.equal(css(withClass), 'none');
    const div = turned(image(true));
    div.nodeName = 'DIV';
    assert.equal(css(div), 'none');
    // not in the document: jQuery gets no answer from the browser, as before
    assert.equal(css(image(false)), undefined);
    // broken things do not throw
    assert.equal(css({ nodeName: 'IMG', isConnected: true, orientation: 'none' }), 'none');

    // the test image itself: the kept answer, the browser is not asked
    const asked = page.asked;
    assert.equal(css(turned(image(true))), 'from-image');
    assert.equal(page.asked, asked);
});

test('style[name] (not the computed style) is not answered by the hook', () => {
    const page = load();
    makeFields(page, 1);
    assert.equal(page.$.cssHooks.imageOrientation.get(image(true), false, undefined), undefined);
    assert.equal('set' in page.$.cssHooks.imageOrientation, false);
});

test('it is put in once, and a hook that is there already is left alone', () => {
    const page = load();
    const hook = page.$.cssHooks.imageOrientation;
    assert.equal(page.CommonEvent.quietFileInputProbe(), false);
    assert.equal(page.$.cssHooks.imageOrientation, hook);

    const other = { get: () => 'theirs' };
    const page2 = load({ hooks: { imageOrientation: other } });
    assert.equal(page2.$.cssHooks.imageOrientation, other);
    assert.equal(page2.CommonEvent.quietFileInputProbe(), false);
});
