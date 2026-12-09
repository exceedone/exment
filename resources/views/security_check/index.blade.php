{{-- The security check (ISS02833): each item now / the good state / how to fix it; a button where Exment can fix it (SecurityCheckController::fix) --}}
<div class="box box-default">
    <div class="box-body">
        <p>{{ exmtrans('security_check.explain') }}</p>
        <div class="security_progress" style="margin-bottom:10px">
            <span class="bold" id="exment-sc-progress">{{ exmtrans('security_check.progress', ['done' => 0, 'total' => count($check->items())]) }}</span>
            <span class="text-muted" id="exment-sc-current"></span>
            <span class="text-muted" id="exment-sc-checked-at" hidden></span>
            <button type="button" class="btn btn-sm btn-default" id="exment-sc-again" style="margin-left:8px" disabled><i class="fa fa-refresh"></i> {{ exmtrans('security_check.again') }}</button>
        </div>
        @if(!$serverItems)
        <p class="text-muted">{{ exmtrans('security_check.server_items_hidden') }}</p>
        @endif
        <div class="container-fluid">
            <div class="row row-eq-height">
                @foreach($check->items() as $item)
                {{-- checked afterwards, one item at a time (the page is shown at once) --}}
                <div class="col-xs-12 col-sm-6 require_item security_item" data-security="{{ $item->getKey() }}" data-security-pending>
                    <h4 class="require_item_header">
                        <i class="fa fa-spinner fa-spin" aria-hidden="true"></i>
                        {{ $item->getLabel() }}
                    </h4>
                    <p>{{ $item->getExplain() }}</p>
                    <p class="text-muted security_checking">{{ exmtrans('security_check.checking') }}</p>
                </div>
                @endforeach
                {{-- ISS02935: what is in front of the site, tried from this browser --}}
                <div class="col-xs-12 col-sm-6 require_item security_item" data-security="firewall">
                    <h4 class="require_item_header">
                        <i class="fa fa-question-circle" aria-hidden="true" id="exment-fw-icon"></i>
                        {{ exmtrans('security_check.item.firewall.label') }}
                    </h4>
                    <p>{{ exmtrans('security_check.item.firewall.explain') }}</p>
                    <p>{{ exmtrans('security_check.now') }} : <span class="bold" id="exment-fw-result">{{ exmtrans('security_check.item.firewall.not_yet') }}</span></p>
                    <p class="text-warning" id="exment-fw-warning" hidden>{{ exmtrans('security_check.item.firewall.warning') }}
                        <a href="{{ getManualUrl('troubleshooting_firewall') }}" target="_blank" rel="noopener noreferrer">{{ exmtrans('blocked_notice.help') }}</a></p>
                    <pre id="exment-fw-detail" hidden style="white-space: pre-wrap;"></pre>
                    <div class="security_buttons">
                        <button type="button" class="btn btn-sm btn-default" id="exment-fw-run" data-url="{{ $firewallUrl }}">{{ exmtrans('security_check.item.firewall.run') }}</button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
<script>
(function () {
    // the items, checked one after another: the progress, the item being checked, then its result
    var url = @json($itemUrl);
    var text = {
        progress: @json(exmtrans('security_check.progress', ['done' => ':done', 'total' => ':total'])),
        current: @json(exmtrans('security_check.current', ['name' => ':name'])),
        checkedAt: @json(exmtrans('security_check.checked_at', ['minutes' => ':minutes'])),
        justNow: @json(exmtrans('security_check.checked_now')),
        failed: @json(exmtrans('security_check.item_failed'))
    };
    var progress = document.getElementById('exment-sc-progress');
    var current = document.getElementById('exment-sc-current');
    var checkedAt = document.getElementById('exment-sc-checked-at');
    var again = document.getElementById('exment-sc-again');
    var run = function (refresh) {
        var items = Array.prototype.slice.call(document.querySelectorAll('[data-security-pending]'));
        var total = document.querySelectorAll('[data-security]').length - 1; // the firewall is tried by a button
        var done = total - items.length;
        var oldest = null;
        again.disabled = true;
        var next = function () {
            progress.textContent = text.progress.replace(':done', done).replace(':total', total);
            if (!items.length) {
                current.textContent = '';
                again.disabled = false;
                if (oldest !== null) {
                    var minutes = Math.floor((Date.now() / 1000 - oldest) / 60);
                    checkedAt.textContent = minutes < 1 ? text.justNow : text.checkedAt.replace(':minutes', minutes);
                    checkedAt.hidden = false;
                }
                return;
            }
            var box = items.shift();
            var name = (box.querySelector('.require_item_header') || {}).textContent || '';
            current.textContent = text.current.replace(':name', name.trim());
            fetch(url.replace('__KEY__', box.getAttribute('data-security')) + (refresh ? '?refresh=1' : ''), {credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json'}})
                .then(function (r) { if (!r.ok) { throw new Error(r.status); } return r.json(); })
                .then(function (json) {
                    box.innerHTML = json.html;
                    box.removeAttribute('data-security-pending');
                    if (oldest === null || json.checked_at < oldest) { oldest = json.checked_at; }
                }, function () {
                    var p = box.querySelector('.security_checking');
                    if (p) { p.textContent = text.failed; p.className = 'text-danger security_checking'; }
                    box.removeAttribute('data-security-pending');
                })
                .then(function () { done++; next(); });
        };
        next();
    };
    again.addEventListener('click', function () {
        document.querySelectorAll('[data-security]').forEach(function (box) {
            if (box.getAttribute('data-security') === 'firewall') { return; }
            box.setAttribute('data-security-pending', '1');
            var icon = box.querySelector('.require_item_header i');
            if (icon) { icon.className = 'fa fa-spinner fa-spin'; icon.style.color = ''; }
        });
        checkedAt.hidden = true;
        run(true);
    });
    run(false);
})();
</script>
<script>
(function () {
    var btn = document.getElementById('exment-fw-run');
    if (!btn) { return; }
    btn.addEventListener('click', function () {
        var result = document.getElementById('exment-fw-result');
        var warning = document.getElementById('exment-fw-warning');
        var detail = document.getElementById('exment-fw-detail');
        var icon = document.getElementById('exment-fw-icon');
        btn.disabled = true;
        result.textContent = @json(exmtrans('security_check.item.firewall.running'));
        var body = new FormData();
        body.append('_token', (document.querySelector('meta[name="csrf-token"]') || {}).content || '');
        // the words a firewall refuses in a body: an URL of this computer, an IP address, a path
        body.append('probe', 'http://localhost/ http://127.0.0.1:8080/ 169.254.169.254 ../../etc/passwd C:\\Windows\\win.ini');
        var done = function (blocked, status, names) {
            btn.disabled = false;
            result.textContent = blocked ? @json(exmtrans('security_check.result_ng')) : @json(exmtrans('security_check.result_ok'));
            icon.className = 'fa ' + (blocked ? 'fa-exclamation-triangle' : 'fa-check-circle');
            icon.style.color = blocked ? '#dd4b39' : '#00a65a';
            warning.hidden = !blocked;
            detail.hidden = !blocked;
            detail.textContent = blocked ? ('HTTP ' + status + '\n' + (names || []).join(', ')) : '';
        };
        fetch(btn.getAttribute('data-url'), {method: 'POST', body: body, credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest'}})
            .then(function (r) {
                var names = [];
                r.headers.forEach(function (v, k) { names.push(k); });
                done(!r.headers.has('X-Exment') || !r.ok, r.status, names);
            }, function () { done(true, 0, []); });
    });
})();
</script>
