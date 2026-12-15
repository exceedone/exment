{{-- The preview of a document that cannot be made, opened in a tab of its own (DocumentLayoutDataController::preview): why, and the way on. --}}
<!doctype html>
<html lang="{{ str_replace('_', '-', strval(app()->getLocale())) }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>{{ exmtrans('document_layout.render.error_title') }}</title>
<style>
:root { --bg: #f4f5f7; --card: #fff; --line: #dde1e6; --text: #222; --muted: #5f6b7a; --accent: #3c8dbc; --warn: #c0392b; }
@media (prefers-color-scheme: dark) { :root { --bg: #1e1f22; --card: #2b2d31; --line: #3a3d42; --text: #e6e6e6; --muted: #a8b0ba; --accent: #6fb3dc; --warn: #ff8a7a; } }
* { box-sizing: border-box; }
body { margin: 0; background: var(--bg); color: var(--text); font-family: system-ui, -apple-system, "Segoe UI", "Hiragino Sans", "Yu Gothic UI", sans-serif; line-height: 1.6; }
main { max-width: 720px; margin: 48px auto; padding: 0 16px; }
.card { background: var(--card); border: 1px solid var(--line); border-left: 4px solid var(--warn); border-radius: 6px; padding: 20px; }
h1 { font-size: 1.25rem; margin: 0 0 8px; }
.muted { color: var(--muted); }
.actions { margin-top: 16px; display: flex; gap: 8px; flex-wrap: wrap; }
.btn { display: inline-block; font: inherit; padding: 8px 20px; border-radius: 4px; border: 1px solid var(--accent); background: var(--accent); color: #fff; text-decoration: none; }
.btn.secondary { background: transparent; color: var(--accent); }
</style>
</head>
<body>
<main>
    <div class="card" id="document-preview-error" data-reason="{{ $reason }}">
        <h1>{{ exmtrans('document_layout.render.error_title') }}</h1>
        <p>{{ $message }}</p>
        @if($reason === 'no_issuer' && !$may_set_issuer)
            <p class="muted">{{ exmtrans('document_layout.render.ask_issuer') }}</p>
        @endif
        <div class="actions">
            @if($reason === 'no_issuer' && $may_set_issuer)
                <a class="btn" id="document-preview-error-issuer" href="{{ $issuer_url }}">{{ exmtrans('document_layout.render.open_issuer') }}</a>
            @endif
            @if($back_url !== null)
                <a class="btn secondary" href="{{ $back_url }}">{{ exmtrans('document_layout.render.back_to_data') }}</a>
            @endif
        </div>
    </div>
</main>
</body>
</html>
