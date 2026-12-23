// The calculations of the rows of a child table when many rows change at once (a rate of the parent that every
// row is calculated from, rows added by a script; public/vendor/exment/js/calc.js, webapi.js), in jsdom:
// node --test tests/js
// More than 100 calculations in one go stopped with an alert, and the total was one of some of the rows.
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
const row = '<tr class="has-many-table-row has-many-table-rows-row"><td><input class="qty"></td><td><input class="product"></td><td><input class="amount" readonly></td><td>x</td></tr>';

const param = (type, key, column, more) => Object.assign({ type, key, formula_column: column }, more);
const formula = (block, trigger, target_block, target, type, formula_string, params) => ({
    trigger_block: block, trigger_column: trigger, target_block, target_column: target, type, by_server: false, formulas: [{ formula_string, params }],
});

/**
 * A form with the rows "price of the product * qty" and their total; find(id): the record of a product.
 */
function page({ find = (id) => Promise.resolve({ value: { price: id === '2' ? 7 : 10 } }), more = {}, rows = {}, parent = {} } = {}) {
    const dom = new JSDOM('<form id="f"><input class="total"><input class="rate" value="2"><input class="a"><input class="b"><div class="has-many-table-div hasmanyblock-rows"><div class="add"></div>'
        + '<table class="has-many-table" data-grid-input="1"><tbody>' + row + '</tbody></table></div><button type="submit" id="save"></button></form>', { runScripts: 'outside-only', pretendToBeVisual: true });
    const { window } = dom;
    window.eval(fs.readFileSync(require.resolve('jquery'), 'utf8'));
    const { $ } = window;
    // jsdom has no layout: a row is visible while its display is not none
    window.eval("jQuery.expr.pseudos.visible = function (el) { return el.style.display !== 'none'; };");
    const alerts = [];
    let requests = 0;
    Object.assign(window, {
        hasValue: (v) => !(v === undefined || v === null || v === '' || v.length === 0),
        rmcomma: (v) => v, pFloat: parseFloat, alert: (text) => alerts.push(text),
        math: { evaluate: (text) => Function('return (' + text + ')')() },
        toastr: { warning: () => {} },
    });
    window.eval('var Exment = {}; Exment.GetBox = { make: function () { return { getBox: function () { return jQuery("#f"); } }; } };');
    window.GetBox = window.Exment.GetBox;
    window.eval(js('webapi.js'));
    window.eval(js('calc.js'));
    const { Exment } = window;
    Exment.CommonEvent = {
        getClassKey: (key) => '.' + key,
        getDefaultBox: () => $('#f'),
        getBlockElement: (block) => (block === 'rows' ? $('.hasmanyblock-rows') : $('#f')),
        findModel: (table, id) => { requests++; return Exment.WebApi.track(find(id)); },
        setValue: ($to, value) => { if (String(value) !== $to.val()) { $to.val(value).trigger('change'); } },
    };
    $('.add').on('click', () => $('tbody').append(row));
    const amount = [param('dynamic', '${q}', 'qty'), param('select_table', '${p}', 'price', { select_pivot_column: 'product' })];
    const start = Exment.CalcEvent.start;
    // an error ends in the console of the browser; here it would end the test
    const setCalc = Exment.CalcEvent.setCalc;
    Exment.CalcEvent.setCalc = (...args) => setCalc(...args).catch(() => {});
    let calculations = 0;
    Exment.CalcEvent.start = (...args) => { calculations++; return start(...args); };
    Exment.CalcEvent.setCalcEvent({
        rows: { calc_formulas: Object.assign({
            qty: formula('rows', 'qty', 'rows', 'amount', 'dynamic', '${q} * ${p}', amount),
            product: formula('rows', 'product', 'rows', 'amount', 'select_table', '${q} * ${p}', amount),
        }, rows) },
        '': { calc_formulas: Object.assign({ total: formula('rows', 'amount', 'default', 'total', 'summary', '${s} * 1', [param('summary', '${s}', 'amount', { child_relation_name: 'rows' })]) }, more) },
        parent: { calc_formulas: parent },
    }, [], 'not ended');
    const sent = [];
    window.document.addEventListener('submit', (ev) => { ev.preventDefault(); sent.push($('.total').val()); });
    // the rows of the lines, each value as typed
    const paste = (lines) => {
        lines.forEach(([qty, product], n) => {
            if (n > 0) {
                $('.add').trigger('click');
            }
            const $row = $('tr').last();
            $row.find('.qty').val(qty).trigger('change');
            $row.find('.product').val(product).trigger('change');
        });
    };
    return { window, $, Exment, alerts, sent, paste, counts: () => ({ requests, calculations }), total: () => $('.total').val(), save: () => window.document.getElementById('save').click() };
}

for (const n of [10, 60, 150]) {
    test(n + ' rows filled at once: every amount and the total', { skip }, async () => {
        const p = page();
        p.paste(Array.from({ length: n }, (x, i) => [i + 1, '1']));
        p.save();
        assert.deepEqual(p.sent, []);
        for (let i = 0; i < 200 && p.sent.length === 0; i++) {
            await sleep(20);
        }
        const total = 10 * n * (n + 1) / 2;
        assert.deepEqual([p.alerts, p.sent, p.$('.amount').length], [[], [String(total)], n]);
        assert.equal(p.$('.amount').last().val(), String(n * 10));
        // the product read once or twice, the total worked out a few times, not once per row
        const { requests, calculations } = p.counts();
        assert.ok(requests <= 4, requests + ' requests');
        assert.ok(calculations <= 2 * n + 5, calculations + ' calculations');
    });
}

test('a rate of the parent changes every row, and the total once', { skip }, async () => {
    const n = 150;
    const p = page({ parent: { rate: formula('default', 'rate', 'rows', 'amount', 'parent', '${q} * ${r}', [param('dynamic', '${q}', 'qty'), param('parent', '${r}', 'rate')]) } });
    for (let i = 1; i < n; i++) {
        p.$('.add').trigger('click');
    }
    p.$('.qty').val('1');
    p.$('.rate').val('3').trigger('change');
    p.save();
    for (let i = 0; i < 200 && p.sent.length === 0; i++) {
        await sleep(20);
    }
    assert.deepEqual([p.alerts, p.sent], [[], [String(3 * n)]]);
    assert.ok(p.$('.amount').toArray().every((input) => input.value === '3'));
});

test('an earlier answer does not replace the result of a later number', { skip }, async () => {
    const answers = [];
    const p = page({ find: () => new Promise((resolve) => answers.push(resolve)) });
    const $row = p.$('tr').first();
    $row.find('.qty').val('2');
    $row.find('.product').val('1').trigger('change');
    await sleep(5);
    $row.find('.product').val('2');
    $row.find('.qty').val('3').trigger('change');
    await sleep(5);
    answers[1]({ value: { price: 7 } });
    await sleep(20);
    answers[0]({ value: { price: 10 } });
    await sleep(30);
    assert.deepEqual([$row.find('.amount').val(), p.total()], ['21', '21']);
});

test('a calculation that started before a failure does not clear it', { skip }, async () => {
    const answers = [];
    const p = page({ find: (id) => new Promise((resolve, reject) => answers.push({ id, resolve, reject })) });
    const $row = p.$('tr').first();
    $row.find('.qty').val('2');
    $row.find('.product').val('1').trigger('change');
    $row.find('.product').val('2').trigger('change');
    await sleep(5);
    answers.find((a) => a.id === '2').reject(new Error('500'));
    await sleep(5);
    answers.find((a) => a.id === '1').resolve({ value: { price: 10 } });
    await sleep(30);
    assert.equal(p.Exment.CalcEvent.failed.size, 1);
    p.save();
    await sleep(60);
    assert.deepEqual(p.sent, []);
    // calculated again: sent
    $row.find('.product').trigger('change');
    await sleep(5);
    answers[answers.length - 1].resolve({ value: { price: 7 } });
    await sleep(30);
    p.save();
    assert.deepEqual(p.sent, ['14']);
});

test('an earlier calculation that fails does not hold the result of a later one', { skip }, async () => {
    for (const laterFirst of [true, false]) {
        const answers = {};
        const p = page({ find: (id) => new Promise((resolve, reject) => { answers[id] = { resolve, reject }; }) });
        const $row = p.$('tr').first();
        $row.find('.qty').val('2');
        $row.find('.product').val('1').trigger('change');
        $row.find('.product').val('2').trigger('change');
        await sleep(5);
        const steps = [() => answers['1'].reject(new Error('500')), () => answers['2'].resolve({ value: { price: 7 } })];
        for (const step of laterFirst ? steps.reverse() : steps) {
            step();
            await sleep(20);
        }
        p.save();
        await sleep(60);
        assert.deepEqual([p.total(), p.sent], ['14', ['14']]);
    }
});

test('formulas that lead to one another stop, and the user is told', { skip }, async () => {
    const p = page({ more: {
        a: formula('default', 'b', 'default', 'a', 'dynamic', '${b} + 1', [param('dynamic', '${b}', 'b')]),
        b: formula('default', 'a', 'default', 'b', 'dynamic', '${a} + 1', [param('dynamic', '${a}', 'a')]),
    } });
    p.$('.a').val('1').trigger('change');
    for (let i = 0; i < 150 && p.alerts.length === 0; i++) {
        await sleep(20);
    }
    const value = p.$('.a').val();
    await sleep(60);
    assert.deepEqual([p.alerts.length, p.$('.a').val()], [1, value]);
});

test('formulas of a row that lead to one another in two ways stop too', { skip }, async () => {
    const step = (from, to) => formula('rows', from, 'rows', to, 'dynamic', '${v} + 1', [param('dynamic', '${v}', from)]);
    const p = page({ rows: { x: step('qty', 'product'), y: step('qty', 'amount'), z: step('product', 'qty'), w: step('amount', 'qty') } });
    p.$('tr').first().find('.qty').val('1').trigger('change');
    for (let i = 0; i < 150 && p.alerts.length === 0; i++) {
        await sleep(20);
    }
    await sleep(200);
    assert.equal(p.alerts.length, 1);
    assert.ok(p.counts().calculations < 1000, p.counts().calculations + ' calculations');
    assert.equal(p.Exment.WebApi.isWaiting(), false);
});
