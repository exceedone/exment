// A file deleted with its button on the edit page (public/vendor/exment/js/common.js,
// sendVersionWithFileDelete), with the real jQuery on a page of jsdom, without a browser:
// npm ci, then: node --test tests/js
// The deletion saves the record at once. The page sends the version it opened (_exment_version) with it and takes the
// version after it from the answer (file-required.js); without that, its next save was stopped as if another person had changed the record.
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

const script = (name) => fs.readFileSync(path.join(__dirname, '..', '..', 'public', 'vendor', 'exment', 'js', name), 'utf8');
const source = script('common.js');

function page(body) {
    const dom = new JSDOM('<!DOCTYPE html><body>' + body + '</body>', { runScripts: 'outside-only' });
    const { window } = dom;
    window.eval(fs.readFileSync(require.resolve('jquery'), 'utf8'));
    // the two handlers on the document that are needed here, not the whole start of the page
    window.eval(source.replace(/^\s*Exment\.CommonEvent\.AddEvent(Once)?\(\);.*$/gm, '')
        + '\n;window.CommonEvent = Exment.CommonEvent;');
    const $ = window.$;
    window.CommonEvent.bindForTest = () => $(window.document).off('filepredelete').on('filepredelete', (event, key, jqXHR) => {
        window.CommonEvent.sendVersionWithFileDelete(event.target, jqXHR);
    });
    window.CommonEvent.bindForTest();
    window.eval(script('file-required.js'));
    return $;
}

/** The button of a file: bootstrap-fileinput raises "filepredelete" on the input in beforeSend. */
function remove($, input) {
    const deferred = $.Deferred();
    const headers = {};
    const jqXHR = deferred.promise({ setRequestHeader: (name, value) => { headers[name] = value; } });
    $(input).trigger($.Event('filepredelete'), ['uuid', jqXHR, {}]);
    return { headers, answer: (res) => deferred.resolve(res), fail: () => deferred.reject({ status: 400 }) };
}

const FORM = '<form id="f"><input type="hidden" name="_exment_version" class="_exment_version" value="v1">'
    + '<input type="hidden" name="_exment_version_children" value="tables:3"><div><input type="file" id="a"><input type="file" id="b"></div></form>';

test('the version of the page is sent, and the new one is taken when the answer comes', options, () => {
    const $ = page(FORM);
    const first = remove($, '#a');
    assert.deepEqual(first.headers, { 'X-Exment-Version': 'v1', 'X-Exment-Version-Children': 'tables:3' });
    first.answer({ result: true, updateValue: { updated_at: 'x', _exment_version: 'v2' } });
    assert.equal($('[name="_exment_version"]').val(), 'v2');

    // the next one sends the new version
    const second = remove($, '#b');
    assert.equal(second.headers['X-Exment-Version'], 'v2');
    second.answer({ result: true, updateValue: { _exment_version: 'v3' } });
    assert.equal($('[name="_exment_version"]').val(), 'v3');
});

test('a deletion that is refused, or an answer without a version, leaves the version of the page', options, () => {
    const $ = page(FORM);
    remove($, '#a').fail();
    assert.equal($('[name="_exment_version"]').val(), 'v1');
    remove($, '#a').answer({ result: true, updateValue: { updated_at: 'x' } });
    assert.equal($('[name="_exment_version"]').val(), 'v1');
});

test('only the form of the file; a page without a version sends nothing', options, () => {
    const $ = page(FORM + '<form id="other"><input type="hidden" name="_exment_version" value="o1"><input type="file" id="c"></form>'
        + '<form><input type="file" id="d"></form>');
    remove($, '#a').answer({ result: true, updateValue: { _exment_version: 'v2' } });
    assert.equal($('#other [name="_exment_version"]').val(), 'o1');
    assert.deepEqual(remove($, '#d').headers, {});
});

test('the page writes the version of an earlier deletion when its picture has faded: the last one stays', options, () => {
    const $ = page(FORM);
    // admin-core: the handler of the field, CallbackExmentAjax with the values of its own answer
    $('#a').on('filedeleted', () => $('._exment_version').val('v2'));
    $('#b').on('filedeleted', () => $('._exment_version').val('v3'));
    remove($, '#a').answer({ result: true, updateValue: { _exment_version: 'v2' } });
    const second = remove($, '#b');
    assert.equal(second.headers['X-Exment-Version'], 'v2');
    second.answer({ result: true, updateValue: { _exment_version: 'v3' } });
    for (const input of ['#a', '#b']) {
        $(input).trigger($.Event('filedeleted'), ['uuid', {}, {}]);
        assert.equal($('[name="_exment_version"]').val(), 'v3', input);
    }
});

test('the page binds it once, with its other handlers on the document', () => {
    for (const file of ['public/vendor/exment/js/common.js', 'src/Web/ts/common.ts']) {
        const text = fs.readFileSync(path.join(__dirname, '..', '..', file), 'utf8');
        const once = text.slice(text.indexOf('static AddEventOnce()'), text.indexOf('static sendVersionWithFileDelete('));
        assert.equal((once.match(/on\('filepredelete'/g) || []).length, 1, file);
        assert.match(once, /CommonEvent\.sendVersionWithFileDelete\(event\.target, jqXHR\)/);
    }
});
