const { chromium } = require('playwright');
const assert = require('node:assert/strict');
(async () => {
    const {
        REPORT_BASE_URL: baseURL,
        REPORT_USER: user,
        REPORT_PASSWORD: password,
        REPORT_PARENT: parentTable,
        REPORT_CHILD: childTable,
        REPORT_EDGE: relation,
    } = process.env;
    assert(baseURL && user && password && /^d[0-9]+$/.test(relation) && +parentTable && +childTable);
    const url = new URL(baseURL);
    assert(['localhost', '127.0.0.1'].includes(url.hostname) && url.pathname.endsWith('/'));
    const browser = await chromium.launch({ channel: 'chrome', headless: true });
    const page = await browser.newPage({ baseURL, viewport: { width: 1640, height: 1150 } });
    try {
        page.setDefaultTimeout(15000);
        const errors = [];
        page.on('pageerror', (e) => errors.push(e.message));
        page.on('dialog', (d) => d.accept());
        await page.goto('auth/login');
        await page.fill('[name=username]', user);
        await page.fill('[name=password]', password);
        await page.click('button[type=submit]');
        await page.waitForLoadState('networkidle');
        await page.goto('report_designer?table=' + parentTable);
        await page.waitForLoadState('networkidle');
        const loc = (s) => page.locator(s).first();
        const act = (k) => loc('#rd [data-action="' + k + '"]');
        const field = (k) => loc('#rd [data-key="' + k + '"]');
        const submit = async (k) => {
            const response = page.waitForResponse(
                (r) => r.request().method() === 'POST' && r.url().endsWith('report_designer'),
            );
            await act(k).click();
            const r = await response;
            if (!r.ok()) throw new Error(k + ' ' + r.status());
            await page.waitForSelector('#rd:not([aria-busy])');
            return r;
        };
        await page.waitForSelector('.rd-sheet');
        const sheet = loc('.rd-sheet');
        await act('text').dragTo(sheet, { targetPosition: { x: 90, y: 90 } });
        await field('text').fill('受注明細書');
        await loc('#rd-right [data-key="size"]').fill('18');
        await loc('#rd-right [data-key="size"]').press('Tab');
        const handle = loc('[data-resize=se]');
        const box = await handle.boundingBox();
        await page.mouse.move(box.x + 3, box.y + 3);
        await page.mouse.down();
        await page.mouse.move(box.x + 40, box.y + 20, { steps: 6 });
        await page.mouse.up();
        assert(+(await field('w').inputValue()) > 45);
        await loc('.rd-tree button').dragTo(sheet, { targetPosition: { x: 90, y: 180 } });
        await act('formula').dragTo(sheet, { targetPosition: { x: 90, y: 240 } });
        await field('text').fill('ROUND([ID]*1.1, 2)');
        await field('name').fill('検証用帳票');
        await field('ids').fill('1,2');
        const data = await (await submit('save')).json();
        console.log('saved', data.id);
        await page.reload();
        await field('open').selectOption(String(data.id));
        await page.waitForSelector('.rd-item');
        assert.equal(await page.locator('.rd-item').count(), 3);
        await field('ids').fill('1,2');
        await submit('publish');
        const out = await submit('print');
        assert.equal((await out.body()).toString('ascii', 0, 5), '%PDF-');
        await act('close').click();

        const zip = await submit('zip');
        assert.equal((await zip.body()).toString('ascii', 0, 2), 'PK');
        await submit('copy');
        await page.waitForFunction(() => document.querySelector('#rd [data-key="name"]').value.includes(' · '));
        await field('name').fill('複製テスト');
        await submit('save');
        await submit('delete');
        console.log('CRUD OK');

        await field('open').selectOption(String(data.id));
        await page.waitForSelector('.rd-item');
        await submit('delete');
        await page.goto('report_designer?table=' + parentTable);
        await page.waitForSelector('.rd-sheet');
        await loc('input[type=file]').setInputFiles({
            name: 'lines.json',
            mimeType: 'application/json',
            buffer: Buffer.from(
                JSON.stringify({
                    version: 1,
                    table: +parentTable,
                    detail: relation,
                    width: 210,
                    height: 297,
                    margin: 10,
                    heights: { header: 12, detail: 12, footer: 12 },
                    items: [
                        { id: 'f1', type: 'field', field: relation + '.id', band: 'detail', x: 0, y: 0, w: 80, h: 10 },
                        { id: 'f2', type: 'page', band: 'footer', x: 0, y: 0, w: 80, h: 10 },
                    ],
                }),
            ),
        });
        await page.waitForSelector('.rd-item');
        await field('ids').fill('');
        const bands = await submit('preview');
        assert((await bands.body()).toString('ascii', 0, 5) === '%PDF-');
        await act('close').click();
        await page.reload();

        await page.goto('report_designer?table=' + childTable);
        await page.waitForSelector('.rd-sheet');
        const sh = loc('.rd-sheet');
        await field('detail').fill('11');
        await field('detail').press('Tab');
        await loc('.rd-tree button').dragTo(sh, { targetPosition: { x: 45, y: 38 } });
        await field('name').fill('子明細');
        const child = (await (await submit('save')).json()).id;
        await submit('publish');
        await page.goto('report_designer?table=' + parentTable + '&ids=1');
        await page.waitForSelector('.rd-sheet');
        await act('subreport').click();
        await loc('select[data-key=subreport]').selectOption(String(child));
        await loc('select[data-key=parentField]').selectOption(relation + '.id');
        await field('name').fill('親子一覧');
        const parent = (await (await submit('save')).json()).id;
        await submit('publish');
        const pdf = await submit('print');
        assert.equal((await pdf.body()).toString('ascii', 0, 5), '%PDF-');
        await act('close').click();
        await submit('delete');
        await page.goto('report_designer?table=' + childTable);
        await field('open').selectOption(String(child));
        await page.waitForSelector('.rd-item');
        await submit('delete');
        if (process.env.REPORT_DECODER) {
            await page.goto('report_designer?table=' + parentTable + '&ids=1');
            await page.waitForSelector('.rd-sheet');
            const codes = {
                C128: 'S-001',
                C39: 'A01',
                CODABAR: '12345',
                EAN8: '1234567',
                EAN13: '490123456789',
                I25: '123456',
                'ITF-14': '1490123456789',
                'GS1-128': '0109506000134352',
                DATAMATRIX: 'S-001',
                PDF417: 'S-001',
                'QRCODE,H': 'S-001',
            };
            const design = {
                version: 1, table: +parentTable, width: 210, height: 297, margin: 10,
                heights: { detail: 270 },
                items: Object.entries(codes).map(([code, text], i) => ({
                    id: 'f' + i, type: 'barcode', band: 'detail', code, text,
                    x: 0, y: i * 24, w: i === 8 || i === 10 ? 21 : 110, h: 21,
                })),
            };
            await loc('input[type=file]').setInputFiles({
                name: 'codes.json', mimeType: 'application/json', buffer: Buffer.from(JSON.stringify(design)),
            });
            await page.waitForSelector('.rd-item');
            await field('ids').fill('1');
            const input = await (await submit('preview')).body();
            require('node:child_process').execFileSync(process.env.REPORT_DECODER, [require('node:path').join(__dirname, 'decode.py')], { input });
            console.log('11 symbols decoded');
        }
        assert.deepEqual(errors, []);
        console.log('subreport', child, parent);
    } finally {
        await browser.close();
    }
})();
