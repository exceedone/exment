namespace Exment {
    interface RelationTableInfo {
        label: string;
        fields: Record<string, { label: string; number: boolean }>;
    }
    interface RelationEdge {
        from: number;
        to: number;
        label: string;
        key?: string;
    }
    interface RelationJoin {
        table: number;
        type: string;
        keys: { left: string; right: string }[];
        edge?: string;
        node?: number;
        reverse?: boolean;
    }
    interface RelationCondition {
        field?: string;
        index?: number;
        direction?: string;
        op?: string;
        value?: string;
    }
    interface RelationBranch {
        table: number;
        joins: RelationJoin[];
        columns: { field: string; label?: string; aggregate?: string }[];
        filters: RelationCondition[];
        having: RelationCondition[];
        distinct: boolean;
        all?: boolean;
    }
    interface RelationDefinition {
        branches: RelationBranch[];
        sort: RelationCondition[];
    }

    export function relationalView(
        tables: Record<number, RelationTableInfo>, edges: Record<string, RelationEdge>,
        t: Record<string, string>, operators: string[], root: number, url: string,
        saved: Record<string, { name: string; definition: RelationDefinition }>
    ): void {
        const host = document.getElementById('rv');
        if (!host) return;
        const area = (id: string) => host.querySelector<HTMLElement>('#rv-' + id);
        const editor = area('editor');
        const branch = (table: number): RelationBranch => ({table, joins:[], columns:[{field:'n0_id'}], filters:[], having:[], distinct:false});
        const fresh = (): RelationDefinition => ({branches:[branch(root)], sort:[]});
        let definition = fresh(), active = 0, name = '', dragged = null, revision = 0;
        const tableOptions = Object.entries(tables).map(([id, table]) => [id, table.label]);
        function element<K extends keyof HTMLElementTagNameMap>(parent: HTMLElement, tag: K, text?: string | number, css?: string) {
            const el = document.createElement(tag);
            if (text !== undefined) el.textContent = String(text);
            if (css) el.className = css;
            parent.appendChild(el);
            return el;
        }
        const row = parent => element(parent, 'div', '', 'rv-row');
        function button(parent: HTMLElement, label: string, click: () => void, primary = false) {
            const el = element(parent, 'button', label, 'btn btn-sm btn-' + (primary ? 'primary' : 'default'));
            el.type = 'button';
            el.onclick = click;
            return el;
        }
        function select(parent: HTMLElement, title: string, options: (string | (string | number | boolean)[])[], value: string | number, change: (v: string) => void) {
            const el = element(parent, 'select', '', 'form-control input-sm');
            el.setAttribute('aria-label', title);
            for (const item of options) {
                const [key, label] = Array.isArray(item) ? item : [item, item];
                element(el, 'option', String(label)).value = String(key);
            }
            el.value = String(value);
            if (el.selectedIndex < 0) {
                element(el, 'option', t.missing).selected = true;
            }
            el.onchange = () => { change(el.value); render(); };
            return el;
        }
        function input(parent: HTMLElement, title: string, value: string, change: (v: string) => void) {
            const el = element(parent, 'input', '', 'form-control input-sm');
            el.placeholder = title;
            el.setAttribute('aria-label', title);
            el.value = value ?? '';
            el.oninput = () => { change(el.value); invalidate(); };
            return el;
        }
        function remove(parent, list, i, after = () => {}) {
            button(parent, '×', () => {list.splice(i, 1); after(); render();}).title = t.remove;
        }
        function invalidate() {
            revision++;
            for (const id of ['status','output','pages']) area(id).replaceChildren();
        }
        function load(data: RelationDefinition, title: string) {
            definition = JSON.parse(JSON.stringify(data));
            definition.sort ||= [];
            for (const b of definition.branches) {
                b.joins ||= [];
                b.filters ||= [];
                b.having ||= [];
                for (const join of b.joins) join.keys ||= [];
            }
            name = title;
            active = 0;
            render();
        }
        function render() {
            invalidate();
            const offset = editor.querySelector('.rv-map')?.scrollLeft || 0;
            editor.replaceChildren();
            const top = area('saved');
            top.replaceChildren();
            select(top, t.open, [['',t.open], ...Object.entries(saved).map(([key, v]) => [key, v.name])], '', key => {
                if (key) load(saved[key].definition, saved[key].name);
            });
            button(top, t.clear, () => load(fresh(), ''));
            input(top, t.name, name, value => name = value).maxLength = 80;
            button(top, t.save, () => {
                if (!name.trim()) return area('status').textContent = t.name;
                if (!Object.values(saved).some(v => v.name === name.trim()) || confirm(t.confirm)) run('save');
            });
            button(top, t.remove, () => {
                if (Object.values(saved).some(v => v.name === name.trim()) && confirm(t.delete)) run('delete');
            });
            const tabs = row(editor);
            const branches = definition.branches;
            branches.forEach((item, i) => button(tabs, (i ? (item.all ? 'UNION ALL ' : 'UNION ') : 'SELECT ') + (i+1),
                () => {active = i; render();}, active === i));
            button(tabs, '+ UNION', () => {
                branches.push(JSON.parse(JSON.stringify(branches[active])));
                active = branches.length - 1;
                render();
            }).disabled = branches.length >= 8;
            const b = branches[active];
            if (branches.length > 1) element(editor, 'p', t.union);
            if (active) {
                select(tabs, 'UNION', ['UNION','UNION ALL'], b.all ? 'UNION ALL' : 'UNION', value => b.all = value === 'UNION ALL');
                select(tabs, t.add, tableOptions, b.table, id => branches[active] = {...branch(+id), all:b.all});
                remove(tabs, branches, active, () => active = 0);
            }
            const nodes = [b, ...b.joins];
            const fields: [string, string, boolean][] = [];
            nodes.forEach((node, i) => {
                const info = tables[node.table];
                if (!info) return;
                for (const [key, col] of Object.entries(info.fields)) {
                    fields.push(['n'+i+'_'+key, (i+1)+'. '+info.label+' · '+col.label, col.number]);
                }
            });
            const labels: Record<string, string> = {};
            for (const [key, label] of fields) labels[key] = label;
            const nodeOf = (key: string) => Number(key.split('_')[0].slice(1));
            const map = element(editor, 'div', '', 'rv-map');
            const relationKeys = new Set<string>();
            b.joins.forEach((join, index) => {
                if (join.type === 'cross') return;
                for (const pair of join.keys) {
                    relationKeys.add(pair.left);
                    relationKeys.add(pair.right);
                }
                const edge = edges[join.edge];
                if (edge) {
                    const child = join.reverse ? index + 1 : join.node;
                    const parent = join.reverse ? join.node : index + 1;
                    relationKeys.add('n' + parent + '_id');
                    if (edge.key) relationKeys.add('n' + child + '_' + edge.key);
                }
            });
            function add(join: Partial<RelationJoin> & {table: number}) {
                if (b.joins.length >= 24) return;
                b.joins.push({type:'left', keys:[], ...join});
                render();
                const target = editor.querySelector('.rv-map');
                target.scrollLeft = target.scrollWidth;
            }
            nodes.forEach((source, i) => {
                const node = b.joins[i-1];
                if (i) {
                    const link = element(map, 'div', '', 'rv-link');
                    select(link, 'JOIN', ['inner','left','right','full','cross'].map(v => [v, v.toUpperCase()+' JOIN']), node.type, type => node.type = type);
                    if (node.type !== 'cross') {
                        if (node.edge) element(link, 'strong', (node.node+1)+' ↔ '+(i+1)+' · '+(edges[node.edge]?.label || t.missing));
                        const left = fields.filter(([key]) => nodeOf(key) < i);
                        const right = fields.filter(([key]) => nodeOf(key) === i);
                        node.keys.forEach((pair, k) => {
                            select(link, 'L', left, pair.left, v => pair.left = v);
                            element(link, 'span', ' = ');
                            remove(link, node.keys, k);
                            select(link, 'R', right, pair.right, v => pair.right = v);
                        });
                        button(link, '+ '+t.key, () => {
                            node.keys.push({left:left[0][0], right:right[0][0]});
                            render();
                        }).disabled = !left.length || !right.length;
                    }
                }
                const card = element(map, 'div', '', 'rv-node');
                const title = row(card);
                element(title, 'strong', (i+1)+'. '+(tables[source.table]?.label || t.missing));
                if (i) button(title, '×', () => {
                    if (!confirm(t.reset)) return;
                    b.joins.splice(i-1);
                    b.columns = b.columns.filter(c => nodeOf(c.field) < i);
                    b.filters = b.filters.filter(c => nodeOf(c.field) < i);
                    b.having = []; definition.sort = [];
                    render();
                }).title = t.remove;
                const list = element(card, 'div', '', 'rv-fields');
                for (const [key, col] of Object.entries(tables[source.table]?.fields || {})) {
                    const field = 'n'+i+'_'+key;
                    const el = button(list, '+ '+col.label, () => { b.columns.push({field}); render(); });
                    el.disabled = b.columns.length >= 64;
                    if (relationKeys.has(field)) el.classList.add('rv-key');
                    el.draggable = true;
                    el.ondragstart = e => { dragged = field; e.dataTransfer.setData('text/plain', field); };
                    el.ondragend = () => dragged = null;
                    el.ondragover = e => {
                        if (dragged && nodeOf(dragged) !== i) {e.preventDefault(); el.classList.add('rv-over');}
                    };
                    el.ondragleave = () => el.classList.remove('rv-over');
                    el.ondrop = e => {
                        e.preventDefault();
                        if (!dragged || nodeOf(dragged) === i) return;
                        const [left, right] = nodeOf(dragged) < i ? [dragged,field] : [field,dragged];
                        const join = b.joins[nodeOf(right)-1];
                        join.keys.push({left,right});
                        if (join.type === 'cross') join.type = 'inner';
                        dragged = null;
                        render();
                    };
                }
                const links = [];
                Object.entries(edges).forEach(([edge, info]) => {
                    for (const reverse of [false,true]) {
                        if (source.table !== (reverse ? info.to : info.from)) continue;
                        const table = reverse ? info.from : info.to;
                        links.push({edge, reverse, table, node:i, label:(reverse ? '← ' : '→ ')+tables[table].label+' · '+info.label});
                    }
                });
                links.sort((left, right) => Number(left.edge[0] !== 'r') - Number(right.edge[0] !== 'r'));
                if (!links.length) return;
                const relations = element(card, 'div', '', 'rv-relations');
                links.forEach(item => {
                    const {label, ...join} = item;
                    button(relations, label, () => add(join));
                });
            });
            // A link can start at any previous table. Trace each such edge above
            // the cards so a branch is distinct from the adjacent join.
            if (b.joins.length) {
                const cards = map.querySelectorAll<HTMLElement>('.rv-node');
                const height = 16 + 5 * b.joins.length;
                map.style.paddingTop = height + 'px';
                const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
                svg.setAttribute('width', String(map.scrollWidth));
                svg.setAttribute('height', String(height));
                svg.setAttribute('aria-hidden', 'true');
                map.appendChild(svg);
                b.joins.forEach((join, j) => {
                    const sources = new Set<number>();
                    if (join.type !== 'cross') {
                        if (join.edge) sources.add(join.node);
                        for (const pair of join.keys) sources.add(nodeOf(pair.left));
                    }
                    if (!sources.size) sources.add(j);
                    for (const from of sources) {
                        if (!cards[from]) continue;
                        const x = cards[from].offsetLeft + 145 + j * 2;
                        const end = cards[j+1].offsetLeft + 90;
                        const y = height - 10 - j * 5;
                        const path = document.createElementNS(svg.namespaceURI, 'path');
                        path.setAttribute('d', 'M'+x+' '+height+' V'+y+' H'+end+' V'+height+' m-4 -6 l4 6 4 -6');
                        path.setAttribute('fill', 'none');
                        path.setAttribute('stroke', '#3683ad');
                        path.setAttribute('stroke-width', '2');
                        if (join.type === 'cross') path.setAttribute('stroke-dasharray','4 4');
                        svg.appendChild(path);
                    }
                });
            }
            map.scrollLeft = offset;
            const controls = row(editor);
            const picker = select(controls, t.manual, tableOptions, root, () => {});
            picker.onchange = null;
            button(controls, '+ '+t.add, () => add({table:+picker.value}));
            const distinct = element(controls, 'label');
            const check = element(distinct, 'input');
            check.type = 'checkbox'; check.checked = b.distinct;
            check.onchange = () => { b.distinct = check.checked; invalidate(); };
            distinct.append(' DISTINCT');
            element(editor, 'h4', t.fields);
            element(editor, 'small', t.group);
            const outputs = b.columns.map((c,i) => [i, (i+1)+'. '+(c.label || labels[c.field] || t.missing)]);
            b.columns.forEach((c,i) => {
                const line = row(editor);
                element(line, 'span', i+1);
                select(line, t.fields, fields, c.field, field => {c.field = field; c.aggregate = '';});
                const ops = ['','count','count_all','count_distinct','min','max'];
                if (fields.find(f => f[0] === c.field)?.[2]) ops.push('sum','avg');
                select(line, 'SQL', ops.map(v => [v, v ? v.toUpperCase().replace('COUNT_ALL','COUNT(*)').replace('_',' ') : '—']), c.aggregate || '', v => c.aggregate = v);
                if (!active) input(line, t.alias, c.label, value => c.label = value).maxLength = 128;
                for (const delta of [-1,1]) {
                    const j = i + delta;
                    const move = button(line, delta < 0 ? '↑' : '↓', () => {
                        [b.columns[i], b.columns[j]] = [b.columns[j], b.columns[i]];
                        for (const f of [...b.having, ...(active ? [] : definition.sort)]) {
                            if (f.index === i || f.index === j) f.index = i+j-f.index;
                        }
                        render();
                    });
                    move.disabled = !b.columns[j]; move.title = delta < 0 ? t.up : t.down;
                }
                remove(line, b.columns, i, () => {
                    for (const list of [b.having, ...(active ? [] : [definition.sort])]) {
                        for (let j=list.length-1; j>=0; j--) {
                            if (list[j].index === i) list.splice(j,1);
                            else if (list[j].index > i) list[j].index--;
                        }
                    }
                });
            });
            const sections: [RelationCondition[], string, (string | number | boolean)[][], RelationCondition][] = [
                [b.filters, 'WHERE', fields, {field:'n0_id',op:'='}],
                [b.having, 'HAVING', outputs, {index:0,op:'>'}],
            ];
            if (!active) sections.push([definition.sort, 'ORDER BY', outputs, {index:0,direction:'asc'}]);
            for (const [list, title, options, initial] of sections) {
                const section = element(editor, 'div', '', 'rv-section');
                button(section, '+ '+title, () => {list.push(initial); render();}).disabled = !options.length;
                list.forEach((f,i) => {
                    const line = row(section);
                    select(line, title, options, f.field ?? f.index, v => f.field ? f.field = v : f.index = +v);
                    if (f.direction) select(line, t.sort, ['asc','desc'], f.direction, v => f.direction = v);
                    else {
                        select(line, t.filter, operators, f.op, v => f.op = v);
                        if (!f.op.endsWith('null')) input(line, t.filter, f.value, v => f.value = v);
                    }
                    remove(line, list, i);
                });
            }
        }
        async function run(action: 'run' | 'save' | 'delete', page = 1) {
            if (page === 1 && action !== 'delete' && definition.branches.some(b => b.joins.some(j => j.type === 'cross')) && !confirm(t.cross)) return;
            invalidate();
            const current = revision;
            area('status').textContent = t.loading;
            try {
                const payload: RelationDefinition = JSON.parse(JSON.stringify(definition));
                for (const b of payload.branches) {
                    if (action === 'delete') break;
                    const nodes = [b,...b.joins];
                    for (const c of b.columns) {
                        const [n,key] = c.field.split('_');
                        const index = +n.slice(1);
                        const id = nodes[index].table;
                        const table = tables[id];
                        const prefix = nodes.filter(node => node.table === id).length > 1 ? (index+1)+'. ' : '';
                        c.label ||= (c.aggregate ? c.aggregate.toUpperCase()+' ' : '') + prefix + table.label+' · '+table.fields[key].label;
                    }
                }
                const response = await fetch(url, {
                    method:'POST', headers:{'Content-Type':'application/json',Accept:'application/json','X-CSRF-TOKEN':document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]').content},
                    body:JSON.stringify({action, name:name.trim(), page, definition:payload})
                });
                const data = await response.json();
                if (current !== revision || !host.isConnected) return;
                if (!response.ok) { area('status').textContent = response.status === 422 ? data.message : t.failed; return; }
                saved = data.saved;
                if (action === 'delete') return load(fresh(), '');
                if (action === 'save') render();
                area('status').textContent = (action === 'save' ? t.saved+' ' : '') + (data.rows.length ? t.result : t.empty);
                const table = element(area('output'), 'table', '', 'table table-bordered table-striped');
                const head = element(element(table, 'thead'), 'tr');
                data.labels.forEach(label => element(head, 'th', label));
                const body = element(table,'tbody');
                data.rows.forEach(record => {
                    const tr = element(body, 'tr');
                    data.labels.forEach((_,i) => {
                        const value = record['v'+i];
                        element(tr, 'td', value ?? 'NULL', value === null ? 'rv-muted' : '');
                    });
                });
                const pages = area('pages');
                button(pages, t.prev, () => run('run', page-1)).disabled = page === 1;
                element(pages, 'span', page);
                button(pages, t.next, () => run('run', page+1)).disabled = !data.more;
            } catch {
                if (current === revision) area('status').textContent = t.failed;
            }
        }
        button(area('actions'), t.run, () => run('run'), true);
        render();
    }
}
