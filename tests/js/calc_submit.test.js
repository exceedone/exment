// A form sent while a calculation is still going on (public/vendor/exment/js/calc.js, webapi.js), in
// jsdom: node --test tests/js
// The save button pressed right after a number was typed sent the form before the total was worked out.
// The form is held until the calculations have ended, and sent once; it is never held for good.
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

const js = (name) => fs.readFileSync(path.join(__dirname, '../../public/vendor/exment/js', name), 'utf8');
const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

// price (another table) * qty = amount, sum of amount = total
const formulas = (byServer) => {
    const formula = (trigger, target, key, type) => ({
        trigger_block: 'default', trigger_column: trigger, target_block: 'default', target_column: target, type, by_server: byServer,
        formulas: [{ formula_string: key + ' * 1', params: [type === 'select_table'
            ? { type, key, select_pivot_column: 'product', formula_column: 'price' }
            : { type, key, formula_column: trigger }] }],
    });
    return { '': { calc_formulas: { a: formula('qty', 'amount', '${p}', 'select_table'), b: formula('amount', 'total', '${v}', 'dynamic') }, calc_counts: {} } };
};

/**
 * The page of a form; answer(): the promise of the record of the other table.
 */
function page(answer, { byServer = true, data = formulas(byServer), wrap = true } = {}) {
    const dom = new JSDOM('<form id="f"><input class="qty"><input class="product" value="1"><input class="amount" value="100"><input class="total" value="100">'
        + '<button type="submit" id="save" name="go" value="1">Save</button></form><form id="other"><button type="submit">x</button></form>', { runScripts: 'outside-only', pretendToBeVisual: true });
    const { window } = dom;
    window.eval(fs.readFileSync(require.resolve('jquery'), 'utf8'));
    const sent = [];
    const told = [];
    Object.assign(window, {
        hasValue: (v) => !(v === undefined || v === null || v === '' || v.length === 0),
        rmcomma: (v) => v, pFloat: parseFloat,
        math: { evaluate: (text) => window.eval(text) },
        toastr: { warning: (text) => told.push(text) },
    });
    window.eval('var Exment = {};');
    window.eval(js('webapi.js'));
    window.eval(js('calc.js'));
    const { Exment, $ } = window;
    Exment.CommonEvent = {
        getClassKey: (key) => '.' + key,
        getDefaultBox: () => $('#f'),
        getBlockElement: () => $('#f'),
        findModel: () => Exment.WebApi.track(answer()),
        isBlockedAnswer: () => false,
        setValue: ($to, value) => { if (String(value) !== $to.val()) { $to.val(value).trigger('change'); } },
    };
    window.document.addEventListener('submit', (ev) => {
        ev.preventDefault();
        sent.push({ form: ev.target.id, button: ev.submitter && ev.submitter.id, total: $('.total').val() });
    });
    Exment.CalcEvent.SUBMIT_WAIT = 300;
    // an error ends in the console of the browser; here it would end the test
    const setCalc = Exment.CalcEvent.setCalc;
    if (wrap) {
        Exment.CalcEvent.setCalc = (...args) => setCalc(...args).catch(() => {});
    }
    Exment.CalcEvent.setCalcEvent(data, [], 'not ended', 'not answered');
    return { window, $, Exment, sent, told, save: () => window.document.getElementById('save').click(), type: (value) => $('.qty').val(value).trigger('change') };
}

const later = (ms, price = 600) => () => new Promise((resolve) => setTimeout(() => resolve({ value: { price } }), ms));

test('the form is sent when the calculation has ended, once, with its button', { skip }, async () => {
    const p = page(later(80));
    p.type('6');
    p.save();
    p.save();
    assert.deepEqual(p.sent, []);
    await sleep(30);
    p.save();
    await sleep(250);
    assert.deepEqual(p.sent, [{ form: 'f', button: 'save', total: '600' }]);
    assert.equal(p.window.document.getElementById('save').disabled, false);
    // the next one at once
    p.save();
    assert.equal(p.sent.length, 2);
});

test('nothing is held without a calculation going on', { skip }, async () => {
    const p = page(later(10));
    p.save();
    assert.equal(p.sent.length, 1);
    p.type('6');
    await sleep(100);
    p.save();
    assert.deepEqual(p.sent[1], { form: 'f', button: 'save', total: '600' });
});

test('no answer: sent after the limit when the server works the numbers out', { skip }, async () => {
    const p = page(() => new Promise(() => {}));
    p.type('6');
    p.save();
    await sleep(150);
    assert.equal(p.sent.length, 0);
    await sleep(350);
    assert.equal(p.sent.length, 1);
    assert.deepEqual(p.told, []);
});

test('no answer: the user is told when a number is saved as sent, and the next press sends', { skip }, async () => {
    const p = page(() => new Promise(() => {}), { byServer: false });
    p.type('6');
    p.save();
    await sleep(500);
    assert.deepEqual([p.sent.length, p.told], [0, ['not ended']]);
    assert.equal(p.window.document.getElementById('save').disabled, false);
    p.save();
    assert.equal(p.sent.length, 1);
});

test('a request of the form before that never ends does not hold the next form', { skip }, async () => {
    let answer = () => new Promise(() => {});
    const p = page(() => answer(), { byServer: false });
    p.type('6');
    p.save();
    // another form is shown (PJAX) while the first one waits
    p.window.document.getElementById('f').outerHTML = '<form id="f"><input class="qty"><input class="product" value="1"><input class="amount" value="100"><input class="total" value="100"><button type="submit" id="save">Save</button></form>';
    p.Exment.CalcEvent.setCalcEvent(formulas(false), [], 'not ended');
    p.save();
    assert.equal(p.sent.length, 1);

    // and its own calculation is waited for; a late answer of the form before changes nothing
    let late;
    answer = () => new Promise((resolve) => { late = resolve; });
    p.type('5');
    await sleep(5);
    p.Exment.CalcEvent.setCalcEvent(formulas(false), [], 'not ended');
    answer = later(100);
    p.type('6');
    late({ value: { price: 1 } });
    await sleep(30);
    p.save();
    assert.equal(p.sent.length, 1);
    await sleep(250);
    assert.deepEqual([p.sent.length, p.sent[1].total, p.told], [2, '600', []]);
});

for (const [name, answer] of [['an error answer', () => Promise.reject(new Error('500'))], ['a js error', () => Promise.resolve({ get value() { throw new Error('x'); } })]]) {
    test(name + ': sent, or the user is told first', { skip }, async () => {
        const server = page(answer);
        server.type('6');
        server.save();
        await sleep(100);
        assert.deepEqual([server.sent.length, server.told], [1, []]);

        const sent = page(answer, { byServer: false });
        sent.type('6');
        await sleep(50);
        sent.save();
        await sleep(100);
        assert.deepEqual([sent.sent.length, sent.told], [0, ['not ended']]);
        sent.save();
        assert.equal(sent.sent.length, 1);
    });
}

test('a column calculated from the one that failed counts too', { skip }, async () => {
    const data = formulas(true);
    data[''].calc_formulas.b.by_server = false;
    const p = page(() => Promise.reject(new Error('500')), { data });
    p.type('6');
    p.save();
    await sleep(100);
    assert.deepEqual([p.sent.length, p.told], [0, ['not ended']]);
});

// The record of the other table is not answered: a 500, no connection, an error page with the status 200. The error ended in
// the console only ("undefined"), and nothing was said on the page.
test('a record that is not answered: said once, what was typed stays, and it goes away with the next answer', { skip }, async () => {
    const lost = [];
    const onLost = (e) => lost.push(e);
    process.on('unhandledRejection', onLost);
    try {
        const refused = (status) => (p) => p.$.Deferred().reject({ status, statusText: 'error' });
        const cases = [['a 500', refused(500), 1], ['no connection', refused(0), 1], ['an error page', (p) => p.$.Deferred().resolve('<html></html>'), 1],
            ['too slow', refused(408), 1], ['too many', refused(429), 1], ['a refused record', refused(403), 0], ['a deleted record', refused(404), 0]];
        for (const [name, answer, times] of cases) {
            let p;
            let next = () => answer(p);
            p = page(() => next(), { byServer: false, wrap: false });
            const shown = [];
            p.window.toastr.error = (text, title, options) => {
                assert.equal(options.timeOut, 0, 'it stays until it is closed');
                shown.push(text);
                return p.$('<div class="toast-shown">').appendTo('body');
            };
            p.window.toastr.warning = (text) => {
                p.told.push(text);
                return p.$('<div class="toast-shown toast-save">').appendTo('body');
            };
            // clear() leaves it on the page for a second, and longer with the pointer above it (toastr 2)
            p.window.toastr.clear = () => {};
            p.window.toastr.remove = ($toast) => $toast.remove();
            const onPage = () => Array.from(p.$('.toast-shown').toArray(), (element) => (p.$(element).hasClass('toast-save') ? 'save' : 'calc'));
            // jsdom has no layout
            p.$.expr.pseudos.visible = (element) => element.isConnected;
            p.type('6');
            await sleep(30);
            p.type('7');
            await sleep(30);
            assert.deepEqual(shown, times === 1 ? ['not answered'] : [], name);
            assert.deepEqual([p.$('.qty').val(), p.$('.amount').val(), p.$('.total').val()], ['7', '100', '100'], name);
            // as before: not saved with the old number without a word
            p.save();
            await sleep(50);
            assert.deepEqual([p.sent.length, p.told], [0, ['not ended']], name);
            // one message, never both: the one of the save, and after the next failure the one of the calculation
            assert.deepEqual(onPage(), ['save'], name);
            p.type('9');
            await sleep(30);
            assert.deepEqual(onPage(), [times === 1 ? 'calc' : 'save'], name);
            next = later(5);
            p.type('8');
            await sleep(60);
            assert.deepEqual([p.$('.amount').val(), onPage()], ['600', times === 1 ? [] : ['save']], name);
        }
        assert.deepEqual(lost, []);
    } finally {
        process.off('unhandledRejection', onLost);
    }
});

test('the message goes away when the row that failed is deleted', { skip }, async () => {
    const formula = { trigger_block: 'default', trigger_column: 'qty', target_block: 'default', target_column: 'amount', type: 'select_table', by_server: false,
        formulas: [{ formula_string: '${p} * 1', params: [{ type: 'select_table', key: '${p}', select_pivot_column: 'product', formula_column: 'price' }] }] };
    // no total: nothing is calculated when the row goes
    const p = page(() => p.$.Deferred().reject({ status: 500, statusText: 'error' }), { data: { '': { calc_formulas: { a: formula }, calc_counts: {} } } });
    p.$.expr.pseudos.visible = (element) => element.isConnected;
    p.window.toastr.error = () => p.$('<div class="toast-shown">').appendTo('body');
    p.window.toastr.remove = ($toast) => $toast.remove();
    p.$('#f').children('input').wrapAll('<div class="has-many-table-row"></div>');
    p.$('#f').append('<a class="remove btn"></a>');
    p.type('6');
    await sleep(30);
    assert.equal(p.$('.toast-shown').length, 1);
    p.$('.remove').trigger('admin_hasmany_row_change');
    await sleep(10);
    assert.equal(p.$('.toast-shown').length, 1, 'another row was deleted');
    p.$('.has-many-table-row').hide();
    p.$('.remove').trigger('admin_hasmany_row_change');
    await sleep(10);
    assert.equal(p.$('.toast-shown').length, 0);
});

test('another form, and a form without calculated columns, get nothing', { skip }, async () => {
    const p = page(later(50));
    p.type('6');
    p.window.document.querySelector('#other button').click();
    assert.equal(p.sent[0].form, 'other');

    const added = [];
    const q = page(later(50), { data: { '': { calc_formulas: {}, calc_counts: {} } } });
    q.window.document.addEventListener = (type) => added.push(type);
    q.Exment.CalcEvent.setCalcEvent({ '': { calc_formulas: {}, calc_counts: {} } }, [], '');
    assert.equal(added.includes('submit'), false);
    q.save();
    assert.equal(q.sent.length, 1);
});
