{{-- A document sent by mail (ISS02990, S5): the page of its link, for people who do not sign in. Data from DocumentReceiveController. --}}
<!doctype html>
<html lang="{{ str_starts_with(strval(app()->getLocale()), 'ja') ? 'ja' : 'en' }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="no-referrer">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>{{ !$gone && $title !== '' ? $title . ' - ' : '' }}{{ $site_name }}</title>
<style>
:root { --bg: #f4f5f7; --card: #fff; --line: #dde1e6; --text: #222; --muted: #5f6b7a; --accent: #3c8dbc; }
@media (prefers-color-scheme: dark) { :root { --bg: #1e1f22; --card: #2b2d31; --line: #3a3d42; --text: #e6e6e6; --muted: #a8b0ba; --accent: #6fb3dc; } }
* { box-sizing: border-box; }
body { margin: 0; background: var(--bg); color: var(--text); font-family: system-ui, -apple-system, "Segoe UI", "Hiragino Sans", "Yu Gothic UI", sans-serif; line-height: 1.6; }
main { max-width: 960px; margin: 24px auto; padding: 0 16px; }
.card { background: var(--card); border: 1px solid var(--line); border-radius: 6px; padding: 20px; margin-bottom: 16px; }
h1 { font-size: 1.25rem; margin: 0 0 8px; overflow-wrap: anywhere; }
.muted { color: var(--muted); font-size: .9rem; }
.btn { display: inline-block; font: inherit; padding: 8px 20px; border-radius: 4px; border: 1px solid var(--accent); background: var(--accent); color: #fff; text-decoration: none; }
table { width: 100%; border-collapse: collapse; margin: 8px 0 16px; }
th, td { padding: 6px; border-bottom: 1px solid var(--line); text-align: left; vertical-align: top; overflow-wrap: anywhere; }
th { color: var(--muted); font-weight: normal; width: 35%; }
.paper { background: #fff; border: 1px solid var(--line); aspect-ratio: 210 / 297; width: 100%; max-width: 760px; margin: 0 auto; display: block; }
</style>
</head>
<body>
<main>
@if($gone)
    <div class="card" id="document-receive-gone">
        <h1>{{ exmtrans('document_delivery.gone_title') }}</h1>
        <p>{{ exmtrans('document_delivery.gone') }}</p>
    </div>
@else
    <div class="card" id="document-receive">
        <h1>{{ exmtrans('document_delivery.received', ['issuer' => $issuer, 'title' => $title]) }}</h1>
        <table>
            @foreach($rows as $row)
                <tr><th>{{ $row['label'] }}</th><td>{{ $row['value'] }}</td></tr>
            @endforeach
        </table>
        <a class="btn" href="{{ $download_url }}" id="document-receive-download">{{ exmtrans('document_delivery.download', ['title' => $title]) }}</a>
        <p class="muted">{{ exmtrans('document_delivery.until', ['date' => $expires_at->format('Y-m-d')]) }}</p>
    </div>
    <div class="card">
        <iframe class="paper" src="{{ $pdf_url }}" title="{{ $title }}"></iframe>
    </div>
    <script>
    // the page was shown in a browser: the opening is written (a fetch of the link alone is not)
    (function () {
        var token = document.querySelector('meta[name="csrf-token"]');
        fetch(@json($opened_url), {method: 'POST', credentials: 'same-origin', headers: {'X-CSRF-TOKEN': token ? token.content : ''}}).catch(function () {});
    })();
    </script>
@endif
</main>
</body>
</html>
