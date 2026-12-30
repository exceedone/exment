{{-- The tables AI can see, and the columns of them it is given: for every AI that is given rows. Data from AiTablesController::index. --}}
@include('exment::ai_tables._styles')
<div class="exm-aic" id="exm-ai-tables">
<form method="POST" action="{{ $action }}">
    {{ csrf_field() }}
    <input type="hidden" name="tables" value="{}">
    <div class="aic-card">
        <p>{{ exmtrans('ai_tables.help') }}</p>
        <ul class="aic-sub" style="margin:8px 0 0;padding-left:20px">
            @foreach ($levels as $level => $label)
            <li><strong>{{ $label }}</strong>: {{ exmtrans('ai_tables.' . $level . '_help') }}</li>
            @endforeach
        </ul>
        {{-- how each AI saves what it changes --}}
        <p class="aic-sub" style="margin-top:8px">{{ exmtrans('ai_tables.write_note') }}</p>
        <p class="aic-sub" style="margin-top:8px">{{ exmtrans('ai_tables.permission') }} {{ exmtrans('ai_tables.ocr') }} <a href="{{ $masking_url }}">{{ exmtrans('ai_masking.open') }}</a>@if ($usage_url) · <a href="{{ $usage_url }}">{{ exmtrans('ai_usage.header') }}</a>@endif</p>
    </div>
    <div class="aic-card">
        <input type="search" class="aic-search" data-ai-tables-search placeholder="{{ exmtrans('ai_tables.search') }}" aria-label="{{ exmtrans('ai_tables.search') }}">
        <div class="aic-rows" data-ai-tables-rows></div>
        <div class="aic-empty" data-ai-tables-empty hidden>{{ exmtrans('ai_tables.not_found') }}</div>
    </div>
    <p class="aic-tables-foot">
        <a class="aic-btn" href="{{ $back_url }}">{{ trans('admin.back') }}</a>
        @if (!$read_only)
        <button type="submit" class="aic-btn is-primary">{{ trans('admin.save') }}</button>
        @endif
    </p>
</form>
</div>
<script type="application/json" id="exm-ai-tables-state">{!! json_encode([
    'tables' => $tables, 'levels' => $levels, 'column_levels' => $column_levels, 'columns_url' => $columns_url, 'locked' => $read_only,
    'text' => array_map(fn ($key) => exmtrans('ai_tables.' . $key), array_combine($keys = ['auto', 'auto_help', 'columns', 'columns_help', 'columns_closed', 'columns_failed', 'no_columns', 'masked', 'links', 'links_add', 'level'], $keys)),
], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) !!}</script>
<script>
(function () {
    var part = document.getElementById('exm-ai-tables');
    if (!part || part.dataset.ready) { return; }
    part.dataset.ready = '1';
    var form = part.querySelector('form');
    var state = JSON.parse(document.getElementById('exm-ai-tables-state').textContent);
    var text = state.text;
    var get = function (name) { return part.querySelector('[data-ai-tables-' + name + ']'); };
    var tables = {};
    // what was chosen and not saved: id => level; id => { id of the column => its level }
    var levels = {}, chosenColumns = {}, columns = {}, opened = {};

    function make(tag, className, content) {
        var el = document.createElement(tag);
        if (className) { el.className = className; }
        if (content !== undefined) { el.textContent = content; }
        if (tag === 'button') { el.type = 'button'; }
        return el;
    }
    // what is chosen ('': nobody chose), and what an AI is given by it
    function chosen(id) { return id in levels ? levels[id] : tables[id].level; }
    function levelOf(id) { return chosen(id) || tables[id].auto || 'none'; }
    function reads(id) { return levelOf(id) === 'read' || levelOf(id) === 'write'; }

    // the tables it points to that are closed: an AI would not know the status, the person in charge...
    function drawLinks(id, holder) {
        holder.replaceChildren();
        var closed = tables[id].links.filter(function (link) { return tables[link] && levelOf(link) === 'none'; });
        holder.hidden = closed.length === 0 || !reads(id);
        if (holder.hidden) { return; }
        holder.appendChild(make('span', 'aic-grow', text.links.replace(':tables', closed.map(function (link) { return tables[link].label; }).join(', '))));
        if (state.locked) { return; }
        var add = make('button', 'aic-btn', text.links_add);
        add.addEventListener('click', function () {
            closed.forEach(function (link) { choose(link, 'name'); });
            tables[id].select.focus();
        });
        holder.appendChild(add);
    }
    function drawColumns(id, holder) {
        holder.replaceChildren();
        if (columns[id] === undefined) {
            holder.appendChild(make('span', 'fa fa-spinner fa-spin'));
            fetch(state.columns_url + '/' + id, { credentials: 'same-origin', headers: { Accept: 'application/json' } }).then(function (response) {
                if (!response.ok) { throw new Error(); }
                return response.json();
            }).then(function (answer) { columns[id] = answer.columns; drawColumns(id, holder); }).catch(function () {
                holder.replaceChildren(make('p', 'aic-sub', text.columns_failed));
            });
            return;
        }
        // a table that is not read: AI-OCR alone follows its columns
        holder.appendChild(make('p', 'aic-sub', columns[id].length === 0 ? text.no_columns : (reads(id) ? text.columns_help : text.columns_closed)));
        var list = make('div', 'aic-columns');
        columns[id].forEach(function (column) {
            var label = make('label');
            label.appendChild(make('span', 'aic-grow', column.label + (column.masked ? ' (' + text.masked + ')' : '')));
            var level = make('select', 'aic-field');
            level.disabled = state.locked;
            Object.keys(state.column_levels).forEach(function (value) {
                var option = make('option', '', state.column_levels[value]);
                option.value = value;
                level.appendChild(option);
            });
            level.value = chosenColumns[id] && column.id in chosenColumns[id] ? chosenColumns[id][column.id] : column.level;
            level.addEventListener('change', function () { (chosenColumns[id] = chosenColumns[id] || {})[column.id] = level.value; });
            label.appendChild(level);
            label.title = column.name;
            list.appendChild(label);
        });
        holder.appendChild(list);
    }
    function drawRow(id) {
        var table = tables[id];
        table.select.value = chosen(id) || (table.auto ? '' : 'none');
        table.note.hidden = !table.auto || chosen(id) !== '';
        table.mark.classList.toggle('is-on', reads(id));
        table.button.setAttribute('aria-expanded', opened[id] ? 'true' : 'false');
        table.columns.hidden = !opened[id];
        if (!table.columns.hidden) { drawColumns(id, table.columns); }
        drawLinks(id, table.linked);
    }
    function choose(id, level) {
        levels[id] = level;
        drawRow(id);
        Object.keys(tables).forEach(function (other) {
            if (tables[other].links.indexOf(Number(id)) >= 0) { drawLinks(other, tables[other].linked); }
        });
    }
    state.tables.forEach(function (table) {
        var id = table.id;
        tables[id] = table;
        var row = table.row = make('div', 'aic-reading');
        var line = make('div', 'aic-row aic-table');
        table.mark = make('span', 'aic-icon');
        table.mark.appendChild(make('i', 'fa fa-table'));
        line.appendChild(table.mark);
        var name = make('div', 'aic-grow', table.label);
        name.appendChild(make('div', 'aic-sub', table.name));
        table.note = make('div', 'aic-sub', text.auto_help);
        name.appendChild(table.note);
        line.appendChild(name);
        table.button = make('button', 'aic-btn', text.columns);
        table.button.addEventListener('click', function () { opened[id] = !opened[id]; drawRow(id); });
        line.appendChild(table.button);
        table.select = make('select', 'aic-field');
        table.select.disabled = state.locked;
        table.select.setAttribute('aria-label', table.label + ': ' + text.level);
        // opened by itself for a feature: "automatic" is a choice too
        (table.auto ? [''] : []).concat(Object.keys(state.levels)).forEach(function (level) {
            if (level === 'write' && !table.writable) { return; }
            var option = make('option', '', level === '' ? text.auto.replace(':level', state.levels[table.auto]) : state.levels[level]);
            option.value = level;
            table.select.appendChild(option);
        });
        // opened to AI: its columns are shown at once, to take out what must not be given
        table.select.addEventListener('change', function () { choose(id, table.select.value); opened[id] = reads(id); drawRow(id); });
        line.appendChild(table.select);
        row.appendChild(line);
        table.linked = make('div', 'aic-note');
        row.appendChild(table.linked);
        table.columns = make('div', 'aic-reading-columns');
        row.appendChild(table.columns);
        get('rows').appendChild(row);
    });
    function search() {
        var q = get('search').value.trim().toLowerCase();
        var shown = 0;
        Object.keys(tables).forEach(function (id) {
            tables[id].row.hidden = (tables[id].label + ' ' + tables[id].name).toLowerCase().indexOf(q) < 0;
            shown += tables[id].row.hidden ? 0 : 1;
        });
        get('empty').hidden = shown > 0;
        get('rows').hidden = shown === 0;
    }
    get('search').addEventListener('input', search);
    get('search').addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); } });
    form.addEventListener('submit', function () {
        var sent = {};
        Object.keys(levels).concat(Object.keys(chosenColumns)).forEach(function (id) { sent[id] = { level: chosen(id), columns: chosenColumns[id] || {} }; });
        form.elements.tables.value = JSON.stringify(sent);
    });
    Object.keys(tables).forEach(drawRow);
})();
</script>
