'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { JSDOM } = require('jsdom');

const script = fs.readFileSync(path.join(__dirname, '../../public/vendor/exment/js/relational_view.js'), 'utf8');

function designer(t) {
    const parts = ['saved', 'editor', 'actions', 'status', 'output', 'pages'];
    const html = '<meta name="csrf-token" content="test"><div id="rv">' +
        parts.map(name => '<div id="rv-' + name + '"></div>').join('') + '</div>';
    const { window } = new JSDOM(html, { runScripts: 'outside-only' });
    t.after(() => window.close());
    window.eval(script);
    const tables = {};
    for (let i = 1; i <= 5; i++) {
        tables[i] = { label: 'Table ' + i, fields: { id: { label: 'ID', number: true } } };
    }
    const edges = {};
    for (let i = 1; i <= 4; i++) {
        edges['r' + i] = { from: i + 1, to: i, label: 'N:1' };
    }
    const requests = [];
    window.fetch = async (url, options) => {
        requests.push(JSON.parse(options.body));
        return { ok: true, json: async () => ({
            labels: ['<img src=x>'], rows: [{v0: '<script>bad()</script>'}], saved: {}, more: true
        }) };
    };
    window.Exment.relationalView(tables, edges, {
        combine:'Add list', match_left:'Keep left rows', count_all:'Rows', summary:'Summary', absent:'No value', present:'Has a value',
        parent_child:'Parent and child', pattern:'Matches pattern', filter:'Filter'
    }, ['=', 'like', 'null', 'not null'], 1, '/run', {});
    const all = selector => Array.from(window.document.querySelectorAll(selector));
    const click = selector => all(selector)[0].click();
    const run = async () => {
        click('#rv-actions button');
        await new Promise(resolve => setImmediate(resolve));
        return requests.at(-1);
    };
    return {window, all, click, run, requests};
}

test('following the relations builds a chain and uses the selected occurrence of a table', async t => {
    const {all, run} = designer(t);
    for (let i = 1; i <= 4; i++) {
        all('.rv-node').at(-1).querySelector('.rv-relations button:last-child').click();
    }
    all('.rv-node').at(-1).querySelector('.rv-fields button').click();
    assert.equal(all('.rv-map svg path').length, 4);
    const branch = (await run()).definition.branches[0];
    assert.deepEqual(branch.joins.map(j => [j.node, j.table, j.reverse]),
        [[0,2,true], [1,3,true], [2,4,true], [3,5,true]]);
    assert.equal(branch.columns[1].field, 'n4_id');
});

test('dragging either way builds the same key and a union copy can be changed independently', async t => {
    const {all, click, run} = designer(t);
    click('.rv-map + .rv-row button');
    const fields = all('.rv-fields button');
    fields[1].ondragstart({dataTransfer: {setData() {}}});
    fields[0].ondrop({preventDefault() {}});
    all('#rv-editor button').find(button => button.textContent === '+ Add list').click();
    const type = all('.rv-link select')[0];
    type.value = 'full';
    type.onchange();
    const branches = (await run()).definition.branches;
    assert.equal(branches[0].joins[0].type, 'left');
    assert.equal(branches[1].joins[0].type, 'full');
    assert.deepEqual(branches[1].joins[0].keys, [{left:'n0_id', right:'n1_id'}]);
});

test('labels and values are text, paging uses the same definition', async t => {
    const {all, click, run, requests} = designer(t);
    const first = await run();
    assert.equal(all('#rv-output img, #rv-output script').length, 0);
    assert.equal(all('#rv-output td')[0].textContent, '<script>bad()</script>');
    click('#rv-pages button:last-child');
    assert.equal(requests[1].page, 2);
    assert.deepEqual(requests[1].definition, first.definition);
});

test('the designer translates choices without saving automatic headings', async t => {
    const {all, click, run} = designer(t);
    click('.rv-relations button');
    assert.equal(all('.rv-link select')[0].selectedOptions[0].textContent, 'Keep left rows');
    all('#rv-editor button').find(button => button.textContent === '+ Filter').click();
    const summary = all('select[aria-label="Summary"]')[0];
    summary.value = 'count_all';
    summary.onchange();
    const text = all('#rv-editor')[0].textContent;
    assert.match(text, /Matches pattern/);
    assert.match(text, /Parent and child/);
    assert.doesNotMatch(text, /\b(SELECT|JOIN|UNION|DISTINCT|WHERE|HAVING|ORDER BY|NULL|LIKE|COUNT)\b/i);
    const column = (await run()).definition.branches[0].columns[0];
    assert.equal(column.aggregate, 'count_all');
    assert.equal(column.label, undefined);
});
