namespace Exment {
    interface ReportPart {
        id: string;
        type: string;
        band: string;
        x: number;
        y: number;
        w: number;
        h: number;
        text?: string;
        field?: string;
        locked?: boolean;
        group?: string;
        [name: string]: any;
    }
    interface ReportDesign {
        matches?: Record<string, { from: number; to: number; name: string; mode: string; keys: string[][] }>;
        version: number;
        table: number;
        width: number;
        height: number;
        margin: number;
        margins?: Record<string, number>;
        items: ReportPart[];
        heights: Record<string, number>;
        groups: string[];
        detail: string;
        filters: { field: string; op: string; value: string; prompt?: string }[];
        filename?: string;
        backdrop?: string;
        event?: string;
        keep?: boolean;
        newpage?: boolean;
    }
    interface ReportInfo {
        id: number;
        name: string;
        revision: number;
        published: number;
        prompts?: Record<string, string>;
        custom_table_id: number;
    }
    interface ReportConfig {
        permissions: string[];
        schema: Record<
            number,
            {
                name: string;
                events: Record<string, string>;
                edit: boolean;
                fields: Record<string, string>;
                links: Record<string, [number, string]>;
            }
        >;
        views: Record<number, Record<number, string>>;
        view: number;
        table: number;
        reports: ReportInfo[];
        ids: string;
        url: string;
        messages: Record<string, string>;
        bands: string[];
        types: string[];
        codes: string[];
        functions: Record<string, number>;
    }

    export function reportDesigner(config: ReportConfig): void {
        const host = document.getElementById('rd');
        if (!host) return;
        const area = (id: string) => host.querySelector<HTMLElement>('#rd-' + id);
        const files = area('files'),
            tools = area('tools'),
            left = area('left'),
            right = area('right');
        const stage = area('stage'),
            status = area('status'),
            dialog = area('preview') as HTMLDialogElement;
        const { messages: t, bands } = config;
        let schema = config.schema;
        const tables = Object.keys(schema).map(Number);
        if (!tables.length || (config.table && !schema[config.table])) {
            status.textContent = t.error;
            return;
        }
        const papers = {
            A3: [297, 420],
            A4: [210, 297],
            A5: [148, 210],
            B4: [257, 364],
            B5: [182, 257],
            postcard: [100, 148],
            envelope: [120, 235],
            label: [90, 55],
            receipt: [80, 200],
        };
        const blank = (table: number): ReportDesign => ({
            version: 1,
            table,
            width: 210,
            height: 297,
            margin: 10,
            detail: '',
            groups: [],
            filters: [],
            items: [],
            heights: { first: 0, header: 0, group: 0, detail: 277, subtotal: 0, footer: 0, last: 0 },
        });
        let view = config.view;
        let d = blank(config.table || tables[0]),
            id = 0,
            name = '',
            revision = 0,
            ids = config.ids,
            password = '';
        let zoom = 2.6,
            grid = true,
            snap = true,
            auto = false,
            busy = false,
            dirty = false,
            active = 'detail';
        let serial = 0,
            seq = 0,
            timer = 0,
            sheet: HTMLElement,
            selected: string[] = [],
            clipboard: ReportPart[] = [];
        let expression: HTMLTextAreaElement = null;
        let versions = [],
            outputs = [],
            taskPage = 1,
            tasks = [],
            frequency = 'once',
            due = '',
            mail = false;
        const past: string[] = [],
            future: string[] = [];
        const allowed = (key: string) => config.permissions.includes(key);
        async function authorize(key: string) {
            const response = await fetch(config.url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]').content,
                },
                body: JSON.stringify({ action: key, table: d.table }),
            });
            if (!response.ok) notify(t.error);
            return response.ok;
        }
        const editable = () => !!schema[d.table]?.edit && allowed(id ? 'edit' : 'create');
        const selectedParts = () => d.items.filter((b) => selected.includes(b.id));
        const round = (n: number) => Math.round(n * 100) / 100;
        const limit = (v: number, a: number, b: number) => Math.max(a, Math.min(b, v));
        const px = (mm: number) => mm * zoom + 'px';
        const margin = (side: string) => d.margins?.[side] ?? d.margin;
        const innerWidth = () => d.width - margin('left') - margin('right');
        const offset = (band: string) =>
            margin('top') + bands.slice(0, bands.indexOf(band)).reduce((n, k) => n + (d.heights[k] || 0), 0);
        const partName = (b: ReportPart) =>
            config.reports.find((r) => +r.id === b.report)?.name || b.text || (b.field && label(b.field)) || t[b.type];
        function el<K extends keyof HTMLElementTagNameMap>(parent: HTMLElement, tag: K, text = '', css = '') {
            const node = document.createElement(tag);
            node.textContent = text;
            if (css) node.className = css;
            parent.appendChild(node);
            return node;
        }
        function button(parent: HTMLElement, key: string, fn: () => void, primary = false) {
            const b = el(
                parent,
                'button',
                Object.prototype.hasOwnProperty.call(t, key) ? t[key] : key,
                primary ? 'rd-primary' : '',
            );
            b.type = 'button';
            b.title = t[key] || key;
            b.onclick = fn;
            b.dataset.action = key;
            return b;
        }
        function input(parent: HTMLElement, key: string, value: any, fn: (v: any) => void, type = 'text') {
            const box = type === 'text' || type === 'password' ? parent : el(parent, 'label', t[key] || key);
            const a = el(box, 'input');
            a.type = type;
            a.title = a.placeholder = t[key] || key;
            a.setAttribute('aria-label', a.title);
            a.dataset.key = key;
            if (type === 'checkbox') a.checked = !!value;
            else a.value = value ?? '';
            if (type === 'number') a.step = '0.1';
            a.onchange = () => fn(type === 'checkbox' ? a.checked : type === 'number' ? Number(a.value) : a.value);
            return a;
        }
        function select(
            parent: HTMLElement,
            key: string,
            values: (string | [string | number, string])[],
            value: any,
            fn: (v: string) => void,
        ) {
            const a = el(parent, 'select');
            a.title = t[key] || key;
            a.setAttribute('aria-label', a.title);
            a.dataset.key = key;
            for (const val of values) {
                const [v, title] = Array.isArray(val) ? val : [val, t[val] || val];
                el(a, 'option', title).value = String(v);
            }
            a.value = String(value);
            a.onchange = () => fn(a.value);
            return a;
        }
        function details(parent: HTMLElement, key: string, open = false) {
            const node = el(parent, 'details');
            node.open = open;
            el(node, 'summary', t[key] || key);
            return node;
        }
        function label(path: string) {
            let table = d.table;
            return path
                .split('.')
                .map((k) => {
                    const meta = schema[table],
                        link = meta?.links[k];
                    if (link) {
                        table = link[0];
                        return link[1];
                    }
                    return meta?.fields[k] || '?';
                })
                .join(' / ');
        }
        function display(s: string) {
            return (s || '').replace(/\[([a-z0-9._]+)\]/g, (all, path) =>
                label(path).includes('?') ? all : '[' + label(path) + ']',
            );
        }
        function serialise(s: string) {
            return s.replace(/\[([^\]]+)\](?:\.\[[^\]]+\])*/g, (token) => {
                const text = token.slice(1, -1).replace(/\]\.\[/g, ' / ');
                let table = d.table;
                const keys = [];
                for (const part of text.split(' / ')) {
                    const m = schema[table];
                    const matches = [
                        ...Object.keys(m.fields).filter((k) => m.fields[k] === part),
                        ...Object.keys(m.links).filter((k) => m.links[k][1] === part),
                    ];
                    if (matches.length !== 1) return token;
                    const key = matches[0];
                    keys.push(key);
                    if (m.links[key]) table = m.links[key][0];
                }
                return '[' + keys.join('.') + ']';
            });
        }
        function notify(message: string) {
            status.textContent = message;
        }
        function remember() {
            past.push(JSON.stringify(d));
            if (past.length > 50) past.shift();
            future.length = 0;
        }
        let live = false,
            liveTimer = 0,
            liveUrl = '',
            liveRequest: AbortController;
        const livePanel = el(host, 'section', '', 'rd-live');
        livePanel.hidden = true;
        const liveTitle = el(livePanel, 'strong', t.live);
        const livePdf = el(livePanel, 'iframe');
        livePdf.title = t.live;
        function refreshLive() {
            clearTimeout(liveTimer);
            liveRequest?.abort();
            if (liveUrl) URL.revokeObjectURL(liveUrl);
            liveUrl = '';
            livePdf.removeAttribute('src');
            livePanel.hidden = !live;
            host.classList.toggle('rd-with-live', live);
            if (!live) return;
            const first = ids.split(',')[0].trim();
            if (!/^\d+$/.test(first) || d.filters.some((f) => f.prompt) || !d.items.length) {
                liveTitle.textContent = t.live_help;
                return;
            }
            liveTitle.textContent = t.working;
            const controller = (liveRequest = new AbortController());
            liveTimer = window.setTimeout(async () => {
                try {
                    const response = await fetch(config.url, {
                        method: 'POST',
                        signal: controller.signal,
                        headers: {
                            'Content-Type': 'application/json',
                            Accept: 'application/json',
                            'X-CSRF-TOKEN': document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]').content,
                        },
                        body: JSON.stringify({
                            action: 'preview',
                            id: id || null,
                            table: d.table,
                            ids: [+first],
                            definition: d,
                        }),
                    });
                    if (!response.ok || !response.headers.get('Content-Type')?.startsWith('application/pdf'))
                        throw Error();
                    const pdf = await response.blob();
                    if (controller.signal.aborted) return;
                    liveUrl = URL.createObjectURL(pdf);
                    livePdf.src = liveUrl + '#toolbar=0&view=FitH';
                    liveTitle.textContent = t.live + ' · ID ' + first;
                } catch {
                    if (!controller.signal.aborted) liveTitle.textContent = t.invalid;
                }
            }, 800);
        }

        function changed() {
            if (live) refreshLive();
            dirty = true;
            seq++;
            clearTimeout(timer);
            if (auto && name.trim() && d.items.length)
                timer = window.setTimeout(() => {
                    if (dirty && !busy) request('save');
                }, 3000);
        }
        function mutate(fn: () => void, full = false) {
            if (!editable() || busy) return;
            remember();
            fn();
            changed();
            if (full) render();
            else {
                draw();
                properties();
            }
        }
        function undo(from: string[], to: string[]) {
            if (!from.length || busy) return;
            to.push(JSON.stringify(d));
            d = JSON.parse(from.pop());
            selected = [];
            changed();
            render();
        }
        // Keep only the labels needed by this report. Never export record data or the whole schema.
        type Binding = { table: number; key: string; title: string; target?: number };
        type Package = { design: ReportDesign; bindings: Binding[] };
        function mapDesign(original: ReportDesign, lookup: (table: number, key: string) => [string, number?]) {
            const copy: ReportDesign = JSON.parse(JSON.stringify(original));
            normalise(copy);
            function path(token: string, root = original.table) {
                if (!token || /^f\d+$/.test(token)) return token;
                let current = root;
                return token
                    .split('.')
                    .map((key) => {
                        const [out, next] = lookup(current, key);
                        if (next) current = next;
                        return out;
                    })
                    .join('.');
            }
            const expression = (source: string) =>
                source.replace(/"(?:[^"]|"")*"|\[([a-z0-9._]+)\]/g, (all, field) =>
                    field ? '[' + path(field) + ']' : all,
                );
            copy.table = +lookup(original.table, '@table')[0];
            if (copy.event) copy.event = lookup(original.table, '@event' + copy.event)[0];
            copy.detail = path(copy.detail);
            copy.groups = copy.groups.map((k) => path(k));
            for (const filter of copy.filters) filter.field = path(filter.field);
            if (copy.filename) copy.filename = expression(copy.filename);
            for (const link of Object.values(copy.matches || {})) {
                link.keys = link.keys.map(([a, b]) => [path(a, link.from), path(b, link.to)]);
                link.from = +lookup(link.from, '@table')[0];
                link.to = +lookup(link.to, '@table')[0];
            }
            for (const part of copy.items) {
                for (const key of ['field', 'category', 'column']) if (part[key]) part[key] = path(part[key]);
                if (part.type === 'formula' || part.expression) part.text = expression(part.text);
                if (part.condition) part.condition = expression(part.condition);
                if (part.type === 'subreport') {
                    const [report, table] = lookup(original.table, '@report' + part.report);
                    part.report = +report;
                    part.keys = part.keys.map(([a, b]) => [path(a), path(b, table)]);
                }
            }
            return copy;
        }
        function portable(): Package {
            const bindings = new Map<string, Binding>();
            const remember = (table: number, key: string, title: string, target?: number) => {
                if (!title) throw Error(t.invalid);
                bindings.set(table + ':' + key, { table, key, title, target });
            };
            mapDesign(d, (table, key) => {
                const meta = schema[table];
                remember(table, '@table', meta.name);
                if (key === '@table') return [String(table)];
                const report = key.startsWith('@report') && config.reports.find((r) => +r.id === +key.slice(7));
                const target = report ? +report.custom_table_id : meta.links[key]?.[0];
                if (target) remember(target, '@table', schema[target].name);
                const title = report
                    ? report.name
                    : key.startsWith('@event')
                      ? meta.events[key.slice(6)]
                      : meta.links[key]?.[1] || meta.fields[key];
                remember(table, key, title, target);
                return [key, target];
            });
            return { design: d, bindings: Array.from(bindings.values()) };
        }
        function remap(pkg: Package): Promise<ReportDesign | null> {
            if (!Array.isArray(pkg.bindings) || pkg.bindings.length > 1500) throw Error(t.invalid);
            return new Promise((resolve, reject) => {
                dialog.replaceChildren();
                el(dialog, 'h3', t.mapping);
                const tablesBox = el(dialog, 'div'),
                    fieldsBox = el(dialog, 'div');
                const mapped = new Map<number, number>();
                const refs = new Map<string, [string, number?]>();
                const target = (items: [string, string][], title: string) => {
                    const matches = items.filter(([key, name]) => name === title);
                    return matches.length === 1 ? matches[0][0] : '';
                };
                const apply = button(
                    dialog,
                    'apply',
                    () => {
                        try {
                            const design = mapDesign(pkg.design, (table, key) => {
                                const match = refs.get(table + ':' + key);
                                if (!match?.[0]) throw Error(t.invalid);
                                return match;
                            });
                            dialog.onclose = null;
                            dialog.close();
                            resolve(design);
                        } catch (e) {
                            dialog.close();
                            reject(e);
                        }
                    },
                    true,
                );
                button(dialog, 'close', () => dialog.close());
                function update() {
                    apply.disabled = Array.from(refs.values()).some(([v]) => !v);
                }
                function fields() {
                    fieldsBox.replaceChildren();
                    refs.clear();
                    for (const { table, key, title, target: to } of pkg.bindings) {
                        const id = mapped.get(table),
                            meta = config.schema[id];
                        const k = table + ':' + key;
                        if (key === '@table') {
                            refs.set(k, [id ? String(id) : '']);
                            continue;
                        }
                        if (/^m\d+$/.test(key)) {
                            refs.set(k, [key, to]);
                            continue;
                        }
                        let options: [string, string][] = [];
                        if (meta) {
                            if (key.startsWith('@event')) options = Object.entries(meta.events);
                            else if (key.startsWith('@report'))
                                options = config.reports
                                    .filter((r) => r.published && +r.custom_table_id === mapped.get(to))
                                    .map((r) => [String(r.id), r.name]);
                            else if (to)
                                options = Object.entries(meta.links)
                                    .filter(([, v]) => v[0] === mapped.get(to))
                                    .map(([k, v]) => [k, v[1]]);
                            else options = Object.entries(meta.fields);
                        }
                        const initial = target(options, title);
                        refs.set(k, [initial, to]);
                        const row = el(fieldsBox, 'div');
                        el(row, 'span', (meta?.name || '?') + ' / ' + title + ' → ');
                        select(row, 'field', [['', t.unresolved], ...options], initial, (v) => {
                            refs.set(k, [v, to]);
                            update();
                        });
                    }
                    update();
                }
                for (const { table, key, title } of pkg.bindings) {
                    if (key !== '@table') continue;
                    const options: [string, string][] = tables
                        .filter((id) => table !== pkg.design.table || schema[id].edit)
                        .map((id) => [String(id), schema[id].name]);
                    const initial = target(options, title);
                    mapped.set(table, +initial);
                    const row = el(tablesBox, 'div');
                    el(row, 'strong', title + ' → ');
                    select(row, 'root', [['', t.unresolved], ...options], initial, (v) => {
                        mapped.set(table, +v);
                        fields();
                    });
                }
                fields();
                dialog.onclose = () => resolve(null);
                dialog.showModal();
            });
        }

        function normalise(layout: ReportDesign) {
            layout.groups ||= [];
            layout.filters ||= [];
            layout.detail ||= '';
            for (const k of bands) layout.heights[k] ||= 0;
        }
        function discard() {
            return !busy && (!dirty || confirm(t.dirty));
        }
        function reset(table: number) {
            live = false;
            refreshLive();
            d = blank(table);
            name = '';
            id = revision = 0;
            selected = [];
            versions = [];
            tasks = [];
            taskPage = 1;
            outputs = [];
            dirty = false;
            past.length = future.length = 0;
            active = 'detail';
            seq++;
            clearTimeout(timer);
            render();
        }
        function download(blob: Blob, title: string) {
            const link = document.createElement('a');
            link.href = URL.createObjectURL(blob);
            link.download = title;
            link.click();
            window.setTimeout(() => URL.revokeObjectURL(link.href), 30000);
        }
        function askParameters(prompts: Record<string, string>): Promise<Record<string, string> | null> {
            return new Promise((resolve) => {
                dialog.replaceChildren();
                const form = el(dialog, 'form');
                form.method = 'dialog';
                const fields: Record<string, HTMLInputElement> = {};
                for (const [key, title] of Object.entries(prompts)) {
                    const label = el(form, 'label', title);
                    const field = el(label, 'input');
                    field.required = true;
                    field.maxLength = 255;
                    field.className = 'form-control';
                    fields[key] = field;
                }
                const submit = el(form, 'button', t.apply);
                submit.type = 'submit';
                submit.className = 'btn btn-primary';
                button(dialog, 'close', () => dialog.close());
                form.onsubmit = (e) => {
                    e.preventDefault();
                    const result: Record<string, string> = {};
                    for (const [k, v] of Object.entries(fields)) result[k] = v.value;
                    dialog.onclose = null;
                    dialog.close();
                    resolve(result);
                };
                dialog.onclose = () => resolve(null);
                dialog.showModal();
            });
        }

        async function request(
            action: string,
            reportId = id,
            version = revision,
            candidate = d,
            task = 0,
            split = false,
            page = taskPage,
        ) {
            if (busy) return;
            if (action === 'save' && !name.trim()) {
                notify(t.name);
                return;
            }
            const stamp = ++seq;
            const binary = ['print', 'preview', 'zip', 'fetch'].includes(action);
            busy = true;
            notify(t.working);
            host.setAttribute('aria-busy', 'true');
            const shell = host.querySelector<HTMLElement>('.rd-shell');
            files.inert = tools.inert = shell.inert = true;
            try {
                const payload: any = {
                    action,
                    table: candidate.table,
                    id: reportId || null,
                    revision: version || null,
                };
                if (['preview', 'save', 'check'].includes(action)) payload.definition = candidate;
                if (action === 'save') {
                    payload.name = name.trim();
                    payload.bindings = portable().bindings;
                }
                if (task) payload.task = task;
                if (action === 'tasks' || task) payload.page = page;
                if (action === 'schedule') {
                    if (password) throw new Error(t.no_password);
                    if (split) Object.assign(payload, { frequency: 'once', part_size: partSize });
                    else Object.assign(payload, { frequency, due: due || null, mail });
                }
                if (split) payload.split = true;
                if (['preview', 'print', 'schedule', 'zip'].includes(action)) {
                    const prompts: Record<string, string> = {};
                    if (action === 'preview') {
                        candidate.filters.forEach((filter, i) => {
                            if (filter.prompt?.trim()) prompts[i] = filter.prompt;
                        });
                    } else Object.assign(prompts, config.reports.find((r) => +r.id === reportId)?.prompts || {});
                    if (Object.keys(prompts).length) {
                        const parameters = await askParameters(prompts);
                        if (!parameters) {
                            notify(t.help);
                            return;
                        }
                        payload.parameters = parameters;
                    }
                }
                if ((binary && action !== 'fetch') || action === 'schedule') {
                    if (ids.trim() && !/^\s*\d+(\s*,\s*\d+)*\s*$/.test(ids)) throw new Error(t.invalid);
                    payload.ids = ids
                        .split(',')
                        .map((x) => x.trim())
                        .filter(Boolean)
                        .map(Number);
                    payload.password = password;
                    if (view && !payload.ids.length) payload.view = view;
                }
                const response = await fetch(config.url, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-CSRF-TOKEN': document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]').content,
                    },
                    body: JSON.stringify(payload),
                });
                if (!response.ok) {
                    if (response.status === 429 && ['schedule', 'retry'].includes(action)) throw new Error(t.queue_full);
                    const error = await response.json().catch(() => ({}));
                    throw new Error(
                        response.status === 409
                            ? t.conflict
                            : response.status === 422
                              ? t.invalid + (error.position ? ' ' + t.token + ' ' + error.position : '')
                              : t.error,
                    );
                }
                const data = binary ? await response.blob() : await response.json();
                if (stamp !== seq || !host.isConnected) return;
                notify(t.help);
                if (binary) {
                    if (action === 'zip') return download(data, 'reports.zip');
                    const filename = decodeURIComponent(
                        response.headers.get('Content-Disposition')?.split("UTF-8''")[1] || 'report.pdf',
                    );
                    const url = URL.createObjectURL(data);
                    dialog.replaceChildren();
                    button(dialog, 'close', () => dialog.close());
                    button(dialog, 'download', () => download(data, filename), true);
                    const frame = el(dialog, 'iframe');
                    frame.src = url;
                    frame.title = t.preview;
                    dialog.onclose = () => {
                        frame.remove();
                        URL.revokeObjectURL(url);
                    };
                    dialog.showModal();
                    return;
                }
                if (data.tasks) {
                    taskPage = action === 'schedule' ? 1 : page;
                    tasks = data.tasks;
                    properties();
                    return;
                }
                if (action === 'check') {
                    if (candidate !== d) {
                        normalise(candidate);
                        reset(candidate.table);
                        d = candidate;
                        changed();
                        render();
                    }
                    notify(t.valid);
                    return;
                }
                if (action === 'open') {
                    const report = config.reports.find((r) => +r.id === reportId);
                    const candidate = data.repair ? await remap(data.repair) : data.definition;
                    if (!candidate || candidate.table !== +report.custom_table_id) {
                        render();
                        notify(t.invalid);
                        return;
                    }
                    reset(+report.custom_table_id);
                    d = candidate;
                    normalise(d);
                    versions = data.versions || [];
                    outputs = data.outputs || [];
                    id = reportId;
                    name = report.name;
                    revision = +report.revision;
                    dirty = !!data.repair || (!!version && version !== revision);
                } else {
                    config.reports = data.reports;
                    if (action === 'delete') {
                        reset(d.table);
                        return;
                    }
                    id = +data.id;
                    revision = +config.reports.find((r) => +r.id === id).revision;
                    dirty = false;
                    notify(t.saved + ' · v' + revision);
                }
                render();
            } catch (error) {
                notify(error.message || t.error);
            } finally {
                busy = false;
                host.removeAttribute('aria-busy');
                files.inert = tools.inert = shell.inert = false;
            }
        }
        function freshId() {
            while (d.items.some((v) => v.id === 'f' + serial)) serial++;
            return 'f' + serial++;
        }
        function clampPart(b: ReportPart) {
            b.w = round(limit(b.w, 0.1, innerWidth()));
            b.h = round(limit(b.h, 0.1, d.heights[b.band]));
            b.x = round(limit(b.x, 0, innerWidth() - b.w));
            b.y = round(limit(b.y, 0, d.heights[b.band] - b.h));
        }
        function add(type: string, field = '', x = 4, y = 4, band = active) {
            if (!d.heights[band]) band = 'detail';
            mutate(() => {
                const b: ReportPart = {
                    type,
                    band,
                    x,
                    y,
                    id: freshId(),
                    w: 45,
                    h: type === 'barcode' ? 28 : type === 'line' ? 0.2 : 9,
                };
                if (field) b.field = field;
                if (type === 'subreport') {
                    b.band = 'detail';
                    b.keys = [['id', 'id']];
                    b.w = innerWidth();
                    b.x = 0;
                    b.h = Math.min(20, d.heights.detail);
                    b.y = 0;
                }
                if (['chart', 'pivot'].includes(type)) {
                    b.band = ['first', 'last', 'footer', 'subtotal'].find((k) => d.heights[k] >= 20) || 'last';
                    if (!d.heights[b.band]) {
                        const height = Math.min(45, d.heights.detail - 1);
                        if (height < 5) return notify(t.invalid);
                        d.heights.detail -= height;
                        d.heights.last = height;
                        d.items.forEach(clampPart);
                    }
                    b.field = b.category = 'id';
                    if (type === 'pivot') b.column = 'id';
                    b.w = innerWidth();
                    b.x = b.y = 0;
                    b.h = d.heights[b.band];
                }
                if (type === 'text') b.text = t.text;
                if (type === 'formula') b.text = 'ROWNUMBER()';
                if (type === 'barcode') {
                    b.text = 'EXMENT-2026';
                    b.code = 'QRCODE,M';
                    b.w = 28;
                }
                clampPart(b);
                d.items.push(b);
                selected = [b.id];
                active = band;
            });
        }
        function dragTool(parent: HTMLElement, title: string, type: string, field = '') {
            const node = button(parent, title, () => {
                if (field && expression?.isConnected) {
                    expression.setRangeText(
                        '[' + label(field) + ']',
                        expression.selectionStart,
                        expression.selectionEnd,
                        'end',
                    );
                    expression.dispatchEvent(new Event('input'));
                    expression.focus();
                    return;
                }
                add(type, field, 4, 4 + ((d.items.length * 11) % Math.max(1, d.heights[active] - 15)));
            });
            if (field) node.textContent = node.title = title;
            node.draggable = true;
            node.dataset.part = type;
            node.ondragstart = (e) =>
                e.dataTransfer.setData('application/x-exment-part', JSON.stringify({ type, field }));
        }
        function tree(parent: HTMLElement, table: number, prefix = '', depth = 0) {
            const meta = schema[table];
            for (const [key, text] of Object.entries(meta.fields)) dragTool(parent, text, 'field', prefix + key);
            if (depth >= 12) return;
            for (const [key, [target, title]] of Object.entries(meta.links)) {
                const group = details(parent, title);
                group.querySelector('summary').textContent = title;
                group.ontoggle = () => {
                    if (!group.open || group.children.length > 1) return;
                    button(group, t.source + ' ↳', () =>
                        mutate(() => {
                            d.detail = prefix + key;
                        }, true),
                    );
                    tree(group, target, prefix + key + '.', depth + 1);
                };
            }
        }
        function remove() {
            mutate(() => {
                d.items = d.items.filter((b) => !selected.includes(b.id) || b.locked);
                selected = [];
            });
        }
        function paste() {
            if (!clipboard.length) return;
            mutate(() => {
                selected = [];
                for (const v of clipboard) {
                    const b = { ...v, x: v.x + 3, y: v.y + 3, id: freshId(), group: '', locked: false };
                    clampPart(b);
                    selected.push(b.id);
                    d.items.push(b);
                }
            });
        }
        function arrange(key: string) {
            const parts = selectedParts().filter((b) => !b.locked);
            if (!parts.length) return;
            mutate(() => {
                const first = parts[0],
                    group = 'g' + Date.now();
                const axis = key === 'spaceY' ? 'y' : 'x';
                if (key.startsWith('space')) parts.sort((a, b) => a[axis] - b[axis]);
                const start = parts[0][axis],
                    end = parts[parts.length - 1][axis];
                parts.forEach((b, i) => {
                    switch (key) {
                        case 'left':
                            b.x = first.x;
                            break;
                        case 'center':
                            b.x = first.x + (first.w - b.w) / 2;
                            break;
                        case 'right':
                            b.x = first.x + first.w - b.w;
                            break;
                        case 'top':
                            b.y = first.y;
                            break;
                        case 'middle':
                            b.y = first.y + (first.h - b.h) / 2;
                            break;
                        case 'bottom':
                            b.y = first.y + first.h - b.h;
                            break;
                        case 'same':
                            b.w = first.w;
                            b.h = first.h;
                            break;
                        case 'link':
                            b.group = group;
                            break;
                        case 'unlink':
                            delete b.group;
                            break;
                        case 'front':
                        case 'back':
                            d.items.splice(d.items.indexOf(b), 1);
                            if (key === 'front') d.items.push(b);
                            else d.items.unshift(b);
                            break;
                        default:
                            b[axis] = start + ((end - start) * i) / Math.max(1, parts.length - 1);
                    }
                    clampPart(b);
                });
            });
        }

        function point(e: MouseEvent) {
            const box = sheet.getBoundingClientRect();
            return [(e.clientX - box.left) / zoom - margin('left'), (e.clientY - box.top) / zoom];
        }
        function pointer(e: PointerEvent) {
            if (busy || e.button !== 0 || !editable()) return;
            e.preventDefault();
            stage.focus({ preventScroll: true });
            const hit = (e.target as HTMLElement).closest<HTMLElement>('.rd-item');
            const part = d.items.find((b) => b.id === hit?.dataset.id);
            const handle = (e.target as HTMLElement).dataset.resize || '';
            const [sx, sy] = point(e);
            const append = e.shiftKey || e.ctrlKey || e.metaKey;
            if (part) {
                active = part.band;
                const group = d.items
                    .filter((b) => b === part || (part.group && part.group === b.group))
                    .map((b) => b.id);
                if (append)
                    selected = selected.includes(part.id)
                        ? selected.filter((id) => !group.includes(id))
                        : selected.concat(group);
                else if (!selected.includes(part.id) || handle) selected = group;
            } else if (!append) selected = [];
            const initial = selected.slice();
            const before = selectedParts()
                .filter((b) => !b.locked)
                .map((b) => ({ ...b }));
            let moved = false;
            stage.setPointerCapture(e.pointerId);
            draw();
            properties();
            stage.onpointermove = (ev) => {
                const [x, y] = point(ev);
                if (!part) {
                    const l = Math.min(sx, x),
                        r = Math.max(sx, x),
                        a = Math.min(sy, y),
                        z = Math.max(sy, y);
                    selected = initial.concat(
                        d.items
                            .filter(
                                (b) =>
                                    b.x >= l &&
                                    b.x + b.w <= r &&
                                    b.y + offset(b.band) >= a &&
                                    b.y + offset(b.band) + b.h <= z,
                            )
                            .map((b) => b.id),
                    );
                    draw();
                    Object.assign(el(sheet, 'div', '', 'rd-selection').style, {
                        left: px(l + margin('left')),
                        top: px(a),
                        width: px(r - l),
                        height: px(z - a),
                    });
                    return;
                }
                if (!before.length || part.locked) return;
                if (!moved) {
                    remember();
                    moved = true;
                }
                let dx = x - sx,
                    dy = y - sy;
                const guides = [];
                if (snap && !ev.altKey && !handle) {
                    const original = before.find((b) => b.id === part.id);
                    if (!original) return;
                    dx = Math.round((original.x + x - sx) / 2) * 2 - original.x;
                    dy = Math.round((original.y + y - sy) / 2) * 2 - original.y;
                    for (const axis of ['x', 'y']) {
                        const key = axis === 'x' ? 'w' : 'h';
                        const edges = (b) => [b[axis], b[axis] + b[key] / 2, b[axis] + b[key]];
                        const targets = d.items
                            .filter((b) => !selected.includes(b.id) && b.band === part.band)
                            .reduce((out, b) => out.concat(edges(b)), [] as number[]);
                        for (const v of edges(original)) {
                            const match = targets.find((pos) => Math.abs(pos - v - (axis === 'x' ? dx : dy)) < 1);
                            if (match === undefined) continue;
                            if (axis === 'x') dx = match - v;
                            else dy = match - v;
                            guides.push([axis, match]);
                            break;
                        }
                    }
                }
                for (const old of before) {
                    const b = d.items.find((v) => v.id === old.id);
                    if (handle) {
                        if (b !== part) continue;
                        if (handle.includes('w')) {
                            b.x = limit(old.x + dx, 0, old.x + old.w - 1);
                            b.w = old.w + old.x - b.x;
                        }
                        if (handle.includes('n')) {
                            b.y = limit(old.y + dy, 0, old.y + old.h - 1);
                            b.h = old.h + old.y - b.y;
                        }
                        if (handle.includes('e')) b.w = limit(old.w + dx, 1, innerWidth() - b.x);
                        if (handle.includes('s')) b.h = limit(old.h + dy, 1, d.heights[b.band] - b.y);
                    } else {
                        b.x = old.x + dx;
                        b.y = old.y + dy;
                    }
                    clampPart(b);
                }
                draw();
                for (const [axis, value] of guides) {
                    Object.assign(
                        el(sheet, 'div', '', 'rd-guide').style,
                        axis === 'x'
                            ? { height: '100%', width: '1px', top: '0', left: px(margin('left') + value) }
                            : { width: '100%', height: '1px', left: '0', top: px(offset(part.band) + value) },
                    );
                }
            };
            stage.onpointerup = stage.onpointercancel = () => {
                stage.onpointermove = stage.onpointerup = stage.onpointercancel = null;
                if (moved) changed();
                draw();
                properties();
            };
        }
        function draw() {
            stage.replaceChildren();
            sheet = el(stage, 'div', '', 'rd-sheet');
            sheet.style.width = px(d.width);
            sheet.style.height = px(d.height);
            if (grid) {
                sheet.style.backgroundImage = 'radial-gradient(#cbd7e4 0.7px,transparent 0.9px)';
                sheet.style.backgroundSize = px(5) + ' ' + px(5);
            }
            if (d.backdrop && !d.backdrop.startsWith('JVBERi0')) {
                const bg = el(sheet, 'img');
                bg.alt = '';
                bg.src = 'data:image/png;base64,' + d.backdrop;
                bg.style.cssText = 'position:absolute;inset:0;width:100%;height:100%;pointer-events:none';
            }
            for (const k of bands) {
                if (!d.heights[k]) continue;
                const band = el(sheet, 'div', '', 'rd-band');
                Object.assign(band.style, {
                    left: px(margin('left')),
                    right: px(margin('right')),
                    top: px(offset(k)),
                    height: px(d.heights[k]),
                    borderBottom: '1px dashed #8aa3c9',
                });
                el(band, 'span', t[k]);
            }
            for (const b of d.items) {
                const node = el(sheet, 'div', '', 'rd-item' + (selected.includes(b.id) ? ' rd-focus' : ''));
                node.dataset.id = b.id;
                node.setAttribute('aria-label', t[b.type]);
                Object.assign(node.style, {
                    left: px(margin('left') + b.x),
                    top: px(offset(b.band) + b.y),
                    width: px(b.w),
                    height: px(b.h),
                    fontSize: px(((b.size || 10) * 25.4) / 72),
                    color: b.color || '#111',
                    backgroundColor: b.background || 'transparent',
                    justifyContent: { C: 'center', R: 'flex-end' }[b.align] || 'flex-start',
                    alignItems: { T: 'flex-start', B: 'flex-end' }[b.valign] || 'center',
                    fontWeight: b.style?.includes('B') ? 'bold' : 'normal',
                    fontStyle: b.style?.includes('I') ? 'italic' : 'normal',
                    textDecoration: b.style?.includes('U') ? 'underline' : 'none',
                    padding: px(b.pad || 0),
                    letterSpacing: px(b.spacing || 0),
                    lineHeight: String(b.leading ?? 1.25),
                    whiteSpace: b.wrap === false ? 'nowrap' : 'pre-wrap',
                    fontFamily:
                        b.font === 'dejavuserif'
                            ? 'serif'
                            : b.font === 'dejavusansmono'
                              ? 'monospace'
                              : b.font
                                ? 'sans-serif'
                                : '',
                    transform: 'rotate(' + (-b.rotate || 0) + 'deg)',
                    opacity: b.opacity ?? 1,
                    border: b.border || ['ellipse', 'rectangle'].includes(b.type) ? '1px solid currentColor' : '',
                    borderRadius: b.type === 'ellipse' ? '50%' : '0',
                    cursor: b.locked ? 'not-allowed' : 'move',
                });
                if (b.type === 'line')
                    node.style.background =
                        b.direction === '↓'
                            ? 'linear-gradient(to right,currentColor 1px,transparent 1px)'
                            : b.direction === '→'
                              ? 'linear-gradient(to bottom,currentColor 1px,transparent 1px)'
                              : 'linear-gradient(to ' +
                                (b.direction === '↗' ? 'bottom right' : 'bottom left') +
                                ',transparent 47%,currentColor 50%,transparent 53%)';
                else if (b.type === 'image' && b.image) {
                    const image = el(node, 'img');
                    image.src = 'data:image/png;base64,' + b.image;
                    image.style.cssText = 'width:100%;height:100%';
                    image.alt = t.image;
                } else if (!['rectangle', 'ellipse'].includes(b.type)) {
                    const span = el(node, 'span', b.type === 'barcode' ? b.code : display(partName(b)));
                    if (b.vertical) span.style.writingMode = 'vertical-rl';
                }
                if (selected.includes(b.id) && !b.locked) {
                    for (const key of ['nw', 'n', 'ne', 'e', 'se', 's', 'sw', 'w']) {
                        const h = el(node, 'i', '', 'rd-handle');
                        h.dataset.resize = key;
                        Object.assign(h.style, {
                            cursor: key + '-resize',
                            left: key.includes('w') ? '0' : key.includes('e') ? '100%' : '50%',
                            top: key.includes('n') ? '0' : key.includes('s') ? '100%' : '50%',
                        });
                    }
                }
            }
            if (editable()) {
                sheet.onpointerdown = pointer;
                sheet.ondragover = (e) => e.preventDefault();
                sheet.ondrop = (e) => {
                    e.preventDefault();
                    const raw = e.dataTransfer.getData('application/x-exment-part');
                    if (!raw) return;
                    const { type, field } = JSON.parse(raw);
                    if (!config.types.includes(type)) return;
                    const [x, y] = point(e);
                    const band = bands.find((k) => y >= offset(k) && y < offset(k) + d.heights[k]);
                    if (band) add(type, field, x, y - offset(band), band);
                };
            }
        }
        let partSize = 50;
        function schedule() {
            const report = config.reports.find((r) => +r.id === id);
            if (!report?.published || !allowed('schedule') || !allowed('print')) return;
            const panel = details(right, 'schedule', !!tasks.length || taskPage > 1);
            select(
                panel,
                'schedule',
                ['once', 'daily', 'weekly', 'monthly', 'monthEnd'],
                frequency,
                (v) => (frequency = v),
            );
            input(panel, 'due', due, (v) => (due = v), 'datetime-local');
            input(panel, 'mail', mail, (v) => (mail = v), 'checkbox');
            button(panel, 'schedule', () => {
                if (!mail || confirm(t.mail)) request('schedule');
            });
            if (allowed('batch')) {
                input(panel, 'part_size', partSize, (v) => (partSize = +v), 'number');
                button(panel, 'split_job', () => {
                    if (confirm(t.split_warn)) request('schedule', id, revision, d, 0, true);
                });
            }
            button(panel, 'tasks', () => request('tasks'));
            if (taskPage > 1)
                button(panel, '← ' + (taskPage - 1), () => request('tasks', id, revision, d, 0, false, taskPage - 1));
            if (tasks.length === 100)
                button(panel, taskPage + 1 + ' →', () => request('tasks', id, revision, d, 0, false, taskPage + 1));
            const batches = new Map<string, HTMLElement>();
            for (const task of tasks.filter((v) => +v.report_id === id)) {
                let container: HTMLElement = panel;
                if (task.batch_id) {
                    if (!batches.has(task.batch_id)) {
                        const percent = Math.floor((100 * task.completed) / task.parts);
                        const group = details(
                            panel,
                            task.due_at +
                                ' · v' +
                                task.revision +
                                ' · ' +
                                task.completed +
                                ' / ' +
                                task.parts +
                                ' (' +
                                percent +
                                '%)',
                            !batches.size || task.pending > 0,
                        );
                        batches.set(task.batch_id, group);
                        const progress = el(group, 'progress');
                        progress.max = task.parts;
                        progress.value = task.completed;
                        if (task.pending)
                            button(group, 'stopBatch', () => request('stopBatch', id, revision, d, +task.id));
                    }
                    if (['waiting', 'running'].includes(task.state)) continue;
                    container = batches.get(task.batch_id);
                }
                const label = task.part ? task.part + ' / ' + task.parts : task.due_at + ' · v' + task.revision;
                el(container, 'p', label + ' · ' + t[task.state]);
                if (task.artifact && task.state !== 'cancelled')
                    button(container, 'download', () => request('fetch', id, revision, d, +task.id));
                if (['failed', 'queue_full'].includes(task.state))
                    button(container, 'retry', () => request('retry', id, revision, d, +task.id));
                if (!['done', 'empty', 'cancelled'].includes(task.state))
                    button(container, 'cancel', () => request('cancel', id, revision, d, +task.id));
            }
        }
        function properties() {
            right.replaceChildren();
            expression = null;
            schedule();
            if (!editable()) return;
            const parts = selectedParts(),
                b = parts[0];
            if (parts.length) {
                el(right, 'h4', t.order + ' · ' + parts.length);
                const bar = el(right, 'div', '', 'rd-tools');
                for (const key of [
                    'left',
                    'center',
                    'right',
                    'top',
                    'middle',
                    'bottom',
                    'spaceX',
                    'spaceY',
                    'same',
                    'front',
                    'back',
                    'link',
                    'unlink',
                ])
                    button(bar, key, () => arrange(key));
                button(bar, 'copy', () => {
                    clipboard = parts;
                    paste();
                });
                button(bar, 'delete', remove);
            }
            if (parts.length === 1) {
                el(right, 'h4', t[b.type] + ' · ' + b.id);
                const property = (key: string, val: any) =>
                    mutate(() => {
                        b[key] = val;
                        clampPart(b);
                    });
                select(
                    right,
                    'band',
                    bands.filter((k) => d.heights[k]),
                    b.band,
                    (v) => property('band', v),
                );
                function formula(key: string) {
                    el(right, 'label', key === 'text' && b.type === 'formula' ? t.formula : t[key]);
                    const box = el(right, 'textarea');
                    box.value =
                        key === 'text' && b.type !== 'formula' && !b.expression ? b[key] || '' : display(b[key]);
                    box.dataset.key = key;
                    box.onfocus = () => {
                        expression = box;
                    };
                    const suggestions = el(right, 'div', '', 'rd-tools');
                    const hint = el(right, 'small');
                    const functions = Object.keys(config.functions);
                    const functionLabel = (name: string) => t['fn_' + name].split(' · ')[0];
                    const insert = (v: string, replace = 0) => {
                        if (!v) return;
                        const example = v + '(' + Array(Math.abs(config.functions[v])).fill('').join(',') + ')';
                        const start = box.selectionStart - replace;
                        box.setRangeText(example, start, box.selectionEnd, 'end');
                        box.focus();
                        box.selectionStart = box.selectionEnd = start + v.length + 1;
                        box.dispatchEvent(new Event('input'));
                        hint.textContent = t['fn_' + v];
                    };
                    box.oninput = () => {
                        remember();
                        b[key] =
                            key === 'text' && b.type !== 'formula' && !b.expression ? box.value : serialise(box.value);
                        changed();
                        draw();
                        suggestions.replaceChildren();
                        const prefix = box.value
                            .slice(0, box.selectionStart)
                            .match(/(?:^|[,(+\-*\/\s])([a-z]+)$/i)?.[1]
                            ?.toUpperCase();
                        if (prefix && (key === 'condition' || b.type === 'formula' || b.expression)) {
                            const matches = functions.filter((name) => name.startsWith(prefix));
                            hint.textContent = matches.length ? t['fn_' + matches[0]] : '';
                            for (const name of matches.slice(0, 6)) {
                                const option = button(suggestions, functionLabel(name), () => insert(name, prefix.length));
                                option.title = t['fn_' + name];
                            }
                        }
                    };
                    if (key === 'condition' || b.type === 'formula' || b.expression) {
                        const list = select(
                            right,
                            'functions',
                            [
                                ['', t.functions],
                                ...functions.map((name) => [name, functionLabel(name)] as [string, string]),
                            ],
                            '',
                            (v) => insert(v),
                        );
                        list.onchange = () => {
                            insert(list.value);
                            list.value = '';
                        };
                    }
                }
                if (['text', 'formula', 'barcode', 'check'].includes(b.type)) formula('text');
                if (['chart', 'pivot'].includes(b.type)) {
                    const axes = b.type === 'pivot' ? ['category', 'column', 'field'] : ['category', 'field'];
                    for (const key of axes) select(right, key, fieldOptions(), b[key], (v) => property(key, v));
                }
                if (b.type === 'field' && b.band === 'detail')
                    input(right, 'grow', b.grow || false, (v) => property('grow', v), 'checkbox');
                if (b.type === 'barcode')
                    for (const flag of ['expression', 'readable'])
                        input(right, flag, b[flag] || false, (v) => property(flag, v), 'checkbox');
                if (b.type === 'barcode') select(right, 'code', config.codes, b.code, (v) => property('code', v));
                if (['barcode', 'field', 'check'].includes(b.type)) {
                    const fields = fieldOptions();
                    select(right, 'field', [['', '—'], ...fields], b.field || '', (v) => property('field', v));
                }
                if (b.type === 'subreport') {
                    const reports = config.reports.filter((v) => v.published && +v.id !== id);
                    select(
                        right,
                        'subreport',
                        [['', t.open], ...reports.map((v) => [+v.id, v.name] as [number, string])],
                        b.report || '',
                        (v) => {
                            mutate(() => {
                                b.report = +v;
                                b.keys = [['id', 'id']];
                            });
                        },
                    );
                    const report = reports.find((v) => +v.id === b.report);
                    if (report) {
                        const options = Object.entries(schema[report.custom_table_id].fields);
                        b.keys.forEach((pair: string[], i: number) => {
                            const parentFields = fieldOptions();
                            for (const [k, [to, title]] of Object.entries(schema[d.table].links)) {
                                if (to === +report.custom_table_id) parentFields.push([k + '.id', title + ' / ID']);
                            }
                            select(right, 'parentField', parentFields, pair[0], (v) => mutate(() => (pair[0] = v)));
                            select(right, 'childField', options, pair[1], (v) => mutate(() => (pair[1] = v)));
                            if (b.keys.length > 1) button(right, 'remove', () => mutate(() => b.keys.splice(i, 1)));
                        });
                        button(right, 'addKey', () => mutate(() => b.keys.push(['id', 'id']))).disabled =
                            b.keys.length >= 8;
                    }
                }
                if (['seal', 'logo'].includes(b.type)) input(right, 'issuer', b.text || '', (v) => property('text', v));
                if (b.type === 'image') {
                    select(right, 'field', [['', '—'], ...fieldOptions()], b.field || '', (v) =>
                        mutate(() => {
                            b.field = v;
                            delete b.image;
                        }),
                    );
                    const file = el(right, 'input');
                    file.type = 'file';
                    file.accept = 'image/png,image/jpeg';
                    file.onchange = () => {
                        const chosen = file.files[0];
                        if (!chosen || chosen.size > 550000) return notify(t.invalid);
                        const reader = new FileReader();
                        reader.onload = () => {
                            if (file.isConnected)
                                mutate(() => {
                                    delete b.field;
                                    b.image = String(reader.result).split(',')[1];
                                });
                        };
                        reader.readAsDataURL(chosen);
                    };
                }
                for (const [key, value] of Object.entries({
                    x: 0,
                    y: 0,
                    w: 1,
                    h: 1,
                    size: 10,
                    rotate: 0,
                    pad: 0,
                    spacing: 0,
                    leading: 1.25,
                    opacity: 1,
                    level: 0,
                })) {
                    input(right, key, b[key] ?? value, (v) => property(key, v), 'number');
                }
                for (const key of ['color', 'background'])
                    input(
                        right,
                        key,
                        b[key] || (key === 'color' ? '#111111' : '#ffffff'),
                        (v) => property(key, v),
                        'color',
                    );
                if (b.type === 'line')
                    select(right, 'direction', ['↘', '↗', '→', '↓'], b.direction || '↘', (v) =>
                        property('direction', v),
                    );
                if (['field', 'text', 'formula', 'page', 'date'].includes(b.type)) {
                    select(
                        right,
                        'font',
                        [
                            ['', '—'],
                            ['dejavusans', 'DejaVu Sans'],
                            ['dejavuserif', 'DejaVu Serif'],
                            ['dejavusansmono', 'DejaVu Sans Mono'],
                        ],
                        b.font || '',
                        (v) => property('font', v),
                    );
                    input(right, 'wrap', b.wrap ?? true, (v) => property('wrap', v), 'checkbox');
                }
                select(right, 'style', [['', '—'], 'B', 'I', 'U', 'BI', 'BU', 'IU', 'BIU'], b.style || '', (v) =>
                    property('style', v),
                );
                select(
                    right,
                    'align',
                    [
                        ['L', t.left],
                        ['C', t.center],
                        ['R', t.right],
                    ],
                    b.align || 'L',
                    (v) => property('align', v),
                );
                select(
                    right,
                    'valign',
                    [
                        ['T', t.top],
                        ['M', t.middle],
                        ['B', t.bottom],
                    ],
                    b.valign || 'M',
                    (v) => property('valign', v),
                );
                select(right, 'format', ['text', 'yen', 'number', 'percent', 'date'], b.format || 'text', (v) =>
                    property('format', v),
                );
                for (const key of ['locked', 'border', 'vertical', 'fit'])
                    input(right, key, b[key] ?? key === 'fit', (v) => property(key, v), 'checkbox');
                formula('condition');
                return;
            }
            const paper = details(right, 'paper', true);
            const size = (w: number, h: number, m = d.margin, sides = d.margins) => {
                const delta =
                    h - d.height + margin('top') + margin('bottom') - (sides?.top ?? m) - (sides?.bottom ?? m);
                if ((sides?.left ?? m) + (sides?.right ?? m) >= w || Object.values(sides || {}).some((v) => v < 0))
                    return properties();
                if (w < 25 || h < 25 || m < 0 || m * 3 > Math.min(w, h) || d.heights.detail + delta < 1) {
                    notify(t.invalid);
                    properties();
                    return;
                }
                mutate(() => {
                    d.width = w;
                    d.height = h;
                    d.margin = m;
                    d.margins = sides;
                    d.heights.detail = round(d.heights.detail + delta);
                    d.items.forEach(clampPart);
                });
            };
            select(
                paper,
                'paper',
                ['custom', ...Object.keys(papers)],
                Object.keys(papers).find((k) => papers[k][0] === d.width && papers[k][1] === d.height) || 'custom',
                (v) => {
                    if (papers[v]) size(papers[v][0], papers[v][1]);
                },
            );
            button(paper, 'orientation', () => size(d.height, d.width));
            input(paper, 'width', d.width, (v) => size(v, d.height), 'number');
            input(paper, 'height', d.height, (v) => size(d.width, v), 'number');
            input(paper, 'margin', d.margin, (v) => size(d.width, d.height, v, {}), 'number');
            for (const side of ['top', 'right', 'bottom', 'left']) {
                input(
                    paper,
                    side,
                    margin(side),
                    (v) => size(d.width, d.height, d.margin, { ...d.margins, [side]: v }),
                    'number',
                );
            }
            const background = details(right, 'backdrop', !!d.backdrop);
            const file = el(background, 'input');
            file.type = 'file';
            file.accept = 'application/pdf,image/png,image/jpeg';
            file.onchange = () => {
                const selectedFile = file.files?.[0];
                if (!selectedFile) return;
                if (selectedFile.size > 562500) return notify(t.invalid);
                const reader = new FileReader();
                reader.onload = () => {
                    if (file.isConnected) mutate(() => (d.backdrop = String(reader.result).split(',')[1]));
                };
                reader.readAsDataURL(selectedFile);
            };
            if (d.backdrop) button(background, 'remove', () => mutate(() => delete d.backdrop));
            const panel = details(right, 'bands', true);
            for (const key of bands)
                input(
                    panel,
                    key,
                    d.heights[key] || 0,
                    (v) => {
                        const delta = key === 'detail' ? 0 : v - (d.heights[key] || 0);
                        if (v < 0 || d.heights.detail - delta < 1 || (!v && d.items.some((i) => i.band === key)))
                            return properties();
                        mutate(() => {
                            d.heights[key] = v;
                            d.heights.detail = round(d.heights.detail - delta);
                            d.items.forEach(clampPart);
                        }, true);
                    },
                    'number',
                );
            const opts = fieldOptions();
            const g = details(right, 'groups', true);
            input(g, 'keep', d.keep || false, (v) => mutate(() => (d.keep = v)), 'checkbox');
            input(g, 'newpage', d.newpage || false, (v) => mutate(() => (d.newpage = v)), 'checkbox');
            d.groups.forEach((key, i) => button(g, label(key) + ' ×', () => mutate(() => d.groups.splice(i, 1))));
            select(g, 'groups', [['', '+'], ...opts], '', (v) => {
                if (v) mutate(() => d.groups.push(v));
            });
            select(right, 'event', [['', '—'], ...Object.entries(schema[d.table].events)], d.event || '', (v) =>
                mutate(() => (d.event = v)),
            );
            const filters = details(right, 'filter', true);
            d.filters.forEach((f, i) => {
                select(filters, 'field', opts, f.field, (v) => mutate(() => (f.field = v)));
                select(filters, 'filter', ['=', '<>', '>', '<', '>=', '<=', 'exists', 'missing'], f.op, (v) =>
                    mutate(() => {
                        f.op = v;
                        if (['exists', 'missing'].includes(v)) delete f.prompt;
                    }),
                );
                input(filters, 'filter', f.value, (v) => mutate(() => (f.value = v)));
                if (!['exists', 'missing'].includes(f.op)) {
                    input(filters, 'prompt', f.prompt || '', (v) => mutate(() => (f.prompt = v)));
                }
                button(filters, 'remove', () => mutate(() => d.filters.splice(i, 1)));
            });
            button(filters, '+ ' + t.filter, () => mutate(() => d.filters.push({ field: 'id', op: '=', value: '' })));
            input(right, 'filename', display(d.filename), (v) =>
                mutate(() => {
                    if (v) d.filename = serialise(v);
                    else delete d.filename;
                }),
            );
            const hist = details(right, 'history');
            for (const v of versions)
                button(hist, 'v' + v.revision + ' · ' + v.created_at, () => {
                    if (discard()) request('open', id, +v.revision);
                });
            const audit = details(right, 'outputs');
            for (const v of outputs)
                el(audit, 'p', v.created_at + ' · v' + v.revision + ' · ' + v.pages + 'p · #' + v.user_id);
        }
        function fieldOptions(): [string, string][] {
            const keys = new Set(Object.keys(schema[d.table].fields));
            const paths = [d.detail, ...d.items.map((b) => b.field?.split('.').slice(0, -1).join('.'))];
            for (const path of paths.filter(Boolean)) {
                let table = d.table;
                for (const k of path.split('.')) table = schema[table]?.links[k]?.[0];
                if (!schema[table]) continue;
                Object.keys(schema[table].fields).forEach((k) => keys.add(path + '.' + k));
            }
            return Array.from(keys).map((k) => [k, label(k)] as [string, string]);
        }

        function matches() {
            const pane = details(left, 'matches', !!Object.keys(d.matches || {}).length);
            for (const [key, link] of Object.entries(d.matches || {})) {
                const change = (fn: () => void) => mutate(fn, true);
                input(pane, 'match_name', link.name, (v) => change(() => (link.name = v)));
                for (const side of ['from', 'to']) {
                    select(
                        pane,
                        side === 'from' ? 'root' : 'target',
                        tables.map((k) => [k, schema[k].name]),
                        link[side],
                        (v) =>
                            change(() => {
                                link[side] = +v;
                                link.keys = [['id', 'id']];
                            }),
                    );
                }
                select(
                    pane,
                    'matches',
                    [['all', t.all_matches], ['first', t.first_match], 'latest', 'oldest'],
                    link.mode,
                    (v) => change(() => (link.mode = v)),
                );
                link.keys.forEach((pair, i) => {
                    select(pane, 'parentField', Object.entries(schema[link.from].fields), pair[0], (v) =>
                        change(() => (pair[0] = v)),
                    );
                    select(pane, 'childField', Object.entries(schema[link.to].fields), pair[1], (v) =>
                        change(() => (pair[1] = v)),
                    );
                    if (link.keys.length > 1) button(pane, 'remove', () => change(() => link.keys.splice(i, 1)));
                });
                button(pane, 'addKey', () => change(() => link.keys.push(['id', 'id']))).disabled =
                    link.keys.length >= 8;
                button(pane, 'delete', () =>
                    change(() => {
                        delete d.matches[key];
                    }),
                );
            }
            button(pane, '+ ' + t.matches, () =>
                mutate(() => {
                    d.matches ||= {};
                    let n = 1;
                    while (d.matches['m' + n]) n++;
                    d.matches['m' + n] = {
                        from: d.table,
                        to: d.table,
                        name: t.matches + ' ' + n,
                        mode: 'all',
                        keys: [['id', 'id']],
                    };
                }, true),
            );
        }
        function render() {
            schema = JSON.parse(JSON.stringify(config.schema));
            for (const [key, link] of Object.entries(d.matches || {}))
                schema[link.from].links[key] = [link.to, link.name];
            files.replaceChildren();
            tools.replaceChildren();
            left.replaceChildren();
            select(
                files,
                'root',
                tables.map((k) => [k, schema[k].name]),
                d.table,
                (v) => {
                    if (discard()) {
                        view = 0;
                        ids = '';
                        reset(+v);
                    } else render();
                },
            );
            const reports = config.reports.filter((r) => +r.custom_table_id === d.table);
            const current = reports.find((r) => +r.id === id);
            select(
                files,
                'open',
                [
                    ['', t.open],
                    ...reports.map(
                        (r) => [r.id, r.name + ' · ' + (r.published ? t.published : t.draft)] as [number, string],
                    ),
                ],
                id || '',
                (v) => {
                    if (!v || !discard()) {
                        render();
                        return;
                    }
                    if (schema[d.table]?.edit && allowed('edit')) request('open', +v, 0);
                    else {
                        reset(d.table);
                        id = +v;
                        render();
                    }
                },
            );
            if (schema[d.table]?.edit && allowed('create'))
                button(files, 'new', () => {
                    if (discard()) reset(d.table);
                });
            if (editable()) {
                const field = input(files, 'name', name, (v) => {
                    name = v;
                });
                field.maxLength = 100;
                field.oninput = () => {
                    name = field.value;
                    changed();
                };
                if (allowed(id ? 'edit' : 'create')) button(files, 'save', () => request('save'), true);
                if (allowed('print')) button(files, 'preview', () => request('preview'));
                if (current) {
                    if (allowed('copy') && allowed('create'))
                        button(files, 'copy', async () => {
                            if (!(await authorize('copy'))) return;
                            id = revision = 0;
                            name += ' · ' + t.copy;
                            versions = [];
                            outputs = [];
                            changed();
                            render();
                        });
                    if (allowed('publish'))
                        button(files, 'publish', () => request('publish')).disabled =
                            dirty || +current.published === revision;
                    if (current.published && allowed('publish')) button(files, 'unpublish', () => request('unpublish'));
                    if (allowed('delete'))
                        button(files, 'delete', () => {
                            if (confirm(t.confirm)) request('delete');
                        });
                }
                button(tools, 'undo', () => undo(past, future));
                button(tools, 'redo', () => undo(future, past));
                input(
                    tools,
                    'grid',
                    grid,
                    (v) => {
                        grid = v;
                        draw();
                    },
                    'checkbox',
                );
                input(tools, 'snap', snap, (v) => (snap = v), 'checkbox');
                if (allowed('print'))
                    input(
                        tools,
                        'live',
                        live,
                        (v) => {
                            live = v;
                            refreshLive();
                            if (live) {
                                zoom = Math.max(0.378, Math.min(zoom, (stage.clientWidth - 52) / d.width));
                                render();
                            }
                        },
                        'checkbox',
                    );
                if (allowed(id ? 'edit' : 'create')) input(tools, 'auto', auto, (v) => (auto = v), 'checkbox');
                input(
                    tools,
                    'zoom',
                    round((zoom * 100) / 3.78),
                    (v) => {
                        zoom = limit(v, 10, 400) * 0.0378;
                        draw();
                    },
                    'number',
                );
                button(tools, 'all', () => {
                    zoom = Math.min((stage.clientWidth - 48) / d.width, (stage.clientHeight - 48) / d.height);
                    draw();
                });
                button(tools, 'validate', () => request('check'));
                if (allowed('export'))
                    button(tools, 'export', async () => {
                        if (!(await authorize('export'))) return;
                        download(
                            new Blob([JSON.stringify(portable())], { type: 'application/json' }),
                            (name || 'report') + '.json',
                        );
                    });
                const file = el(tools, 'input');
                file.type = 'file';
                file.accept = '.json';
                file.hidden = true;
                file.onchange = async () => {
                    const source = file.files[0];
                    if (!source || source.size > 1500000 || !discard()) return;
                    const ticket = seq;
                    try {
                        const parsed = JSON.parse(await source.text());
                        const candidate = parsed.design ? await remap(parsed) : parsed;
                        if (!candidate) return;
                        if (ticket === seq && file.isConnected) await request('check', 0, 0, candidate);
                    } catch {
                        notify(t.invalid);
                    }
                };
                if (allowed('create')) button(tools, 'import', () => file.click());
            }
            const views = config.views[d.table] || {};
            if (!views[view]) view = 0;
            select(files, 'view', [['', t.every], ...Object.entries(views)], view || '', (v) => (view = +v));
            const idsField = input(files, 'ids', ids, (v) => (ids = v));
            idsField.oninput = () => {
                ids = idsField.value;
                if (live) refreshLive();
            };
            input(files, 'password', password, (v) => (password = v), 'password').autocomplete = 'new-password';
            if (current?.published && allowed('print')) {
                button(files, 'print', () => request('print'), true);
                if (allowed('batch')) button(files, 'zip', () => request('zip'));
                if (allowed('batch')) button(files, 'split', () => request('zip', id, revision, d, 0, true));
            }
            if (!editable()) {
                properties();
                stage.replaceChildren();
                el(stage, 'h4', current?.name || t.open);
                return;
            }
            el(left, 'h4', t.items);
            select(
                left,
                'band',
                bands.filter((k) => d.heights[k]),
                active,
                (v) => (active = v),
            );
            const palette = el(left, 'div', '', 'rd-tools');
            for (const type of config.types.filter((k) => k !== 'field')) dragTool(palette, type, type);
            el(left, 'h4', t.source);
            button(left, d.detail ? label(d.detail) + ' ×' : schema[d.table].name, () =>
                mutate(() => (d.detail = ''), true),
            );
            matches();
            el(left, 'h4', t.fields);
            const search = input(left, 'search', '', () => {});
            const treeBox = el(left, 'div', '', 'rd-tree');
            tree(treeBox, d.table);
            search.oninput = () => {
                for (const b of Array.from(treeBox.querySelectorAll('button')))
                    b.hidden = !b.textContent.toLowerCase().includes(search.value.toLowerCase());
            };
            draw();
            properties();
        }
        stage.onkeydown = (e) => {
            if (busy || !editable()) return;
            const mod = e.ctrlKey || e.metaKey;
            const key = e.key.toLowerCase();
            if (mod && key === 'z') e.shiftKey ? undo(future, past) : undo(past, future);
            else if (mod && key === 'y') undo(future, past);
            else if (mod && key === 'a') {
                selected = d.items.map((b) => b.id);
                draw();
                properties();
            } else if (mod && ['c', 'x', 'd'].includes(key)) {
                clipboard = selectedParts().map((b) => ({ ...b }));
                if (key === 'x') remove();
                if (key === 'd') paste();
            } else if (mod && key === 'v') paste();
            else if (key === 'delete' || key === 'backspace') remove();
            else if (key.startsWith('arrow'))
                mutate(() => {
                    for (const b of selectedParts().filter((b) => !b.locked)) {
                        const step = (e.shiftKey ? 1 : 0.1) * (['arrowup', 'arrowleft'].includes(key) ? -1 : 1);
                        if (['arrowleft', 'arrowright'].includes(key)) b.x += step;
                        else b.y += step;
                        clampPart(b);
                    }
                });
            else return;
            e.preventDefault();
        };
        const leave = (e: BeforeUnloadEvent) => {
            if (dirty && host.isConnected) {
                e.preventDefault();
                e.returnValue = '';
            }
        };
        window.addEventListener('beforeunload', leave);
        const observer = new MutationObserver(() => {
            if (!host.isConnected) {
                clearTimeout(timer);
                seq++;
                live = false;
                refreshLive();
                observer.disconnect();
                window.removeEventListener('beforeunload', leave);
            }
        });
        observer.observe(document.body, { childList: true, subtree: true });
        render();
    }
}
