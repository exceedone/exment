// The token in the header of a request (public/vendor/exment/js/common.js, changeModelData), in jsdom:
// node --test tests/js
// The menu and the notification settings ask the server when a choice is made, with the token in the header. It
// was set for every request that followed ($.ajaxSetup, also on the pages opened later in the same tab): a large
// form of which the server dropped the end, with its token, was saved in part instead of being refused.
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
const skip = JSDOM ? false : 'jsdom and jquery are not installed (cd tests/js && npm ci)';

test('the token is in the header of its own request, not of the next one', { skip }, async () => {
    const dom = new JSDOM('<form><input type="hidden" name="_token" value="the-token"><select class="menu_target"><option value="7" selected>x</option></select></form>', { runScripts: 'outside-only', url: 'http://localhost/' });
    const { window } = dom;
    window.eval(fs.readFileSync(require.resolve('jquery'), 'utf8'));
    const { $ } = window;
    // the scripts of the whole page do not start here
    $.fn.ready = function () { return this; };
    window.hasValue = (v) => !(v === undefined || v === null || v === '' || v.length === 0);
    window.eval(fs.readFileSync(path.join(__dirname, '../../public/vendor/exment/js/common.js'), 'utf8') + ';window.Exment = Exment;');
    const { CommonEvent } = window.Exment;
    window.Exment.WebApi = { track: (request) => request };
    CommonEvent.getParentRow = () => $('form');
    CommonEvent.setModelItemKey = () => {};

    const requests = [];
    $.ajaxTransport('+*', (options) => ({
        send: (headers, complete) => {
            requests.push({ url: options.url, type: options.type, token: headers['X-CSRF-TOKEN'] });
            complete(200, 'success', { json: {} });
        },
        abort: () => {},
    }));

    const $target = $('.menu_target').data('changedata', { getitem: { uri: '/target' } });
    await CommonEvent.changeModelData($target);
    await $.ajax({ url: '/save', type: 'POST', data: 'a=1' });

    assert.deepEqual(requests, [
        { url: '/target', type: 'POST', token: 'the-token' },
        { url: '/save', type: 'POST', token: undefined },
    ]);
});
