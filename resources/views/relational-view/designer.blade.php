<style>
#rv .rv-row {display:flex; flex-wrap:wrap; align-items:center; gap:7px; margin:7px 0}
#rv .rv-map svg {position:absolute; left:0; top:0; pointer-events:none}
#rv .rv-fields .btn.rv-key {border-left:4px solid #3683ad; background:#e6f1f7; color:#193f58}
#rv .rv-map {position:relative; display:flex; overflow:auto; align-items:flex-start; padding:8px 0 14px}
#rv .rv-node {flex:0 0 240px; border:1px solid #9daebb; border-radius:5px; padding:10px}
#rv .rv-link {flex:0 0 190px; padding:10px; margin-top:4px}
#rv .rv-fields {max-height:190px; overflow:auto; margin:8px 0}
#rv .rv-relations {max-height:124px; overflow:auto; padding-top:5px; border-top:1px solid #9daebb}
#rv .rv-relations .btn {width:100%; text-align:left; color:#175577; background:#edf6fb; white-space:normal}
#rv .rv-node .rv-row {justify-content:space-between; margin:0; overflow-wrap:anywhere}
#rv .rv-section {display:inline-flex; flex-wrap:wrap; gap:5px; align-items:center; margin:8px 8px 8px 0}
#rv .rv-section:has(.rv-row) {display:flex}
#rv .rv-fields button {text-align:left; width:100%; white-space:normal}
#rv .form-control {width:auto; max-width:100%; min-width:75px}
#rv .rv-row .form-control {max-width:min(320px,100%)}
#rv .rv-node select,#rv .rv-link select {margin:4px 0; width:100%}
#rv .rv-map .rv-over {outline:2px solid #3683ad}
#rv .rv-output {overflow:auto; max-height:55vh}
#rv th {position:sticky; top:0; background:#e6f1f7; color:#193f58}
#rv td {white-space:pre-wrap; min-width:80px; overflow-wrap:anywhere}
#rv .rv-muted {color:#777; font-style:italic}
</style>
<div id="rv" class="box box-primary">
    <div class="box-header"><h3 class="box-title">{{ $messages['title'] }}</h3></div>
    <div class="box-body">
        <div class="rv-row" id="rv-saved"></div>
        <p>{{ $messages['hint'] }}</p>
        <div id="rv-editor"></div>
        <div class="rv-row" id="rv-actions"></div>
        <div role="status" aria-live="polite" id="rv-status"></div>
        <div class="rv-output" id="rv-output"></div>
        <div class="rv-row" id="rv-pages"></div>
    </div>
</div>
<script>
(function () {
    const tables = {{ Illuminate\Support\Js::from($schema) }};
    const edges = {{ Illuminate\Support\Js::from($edges) }};
    const t = {{ Illuminate\Support\Js::from($messages) }};
    const operators = {{ Illuminate\Support\Js::from($operators) }};
    const root = {{ $root }};
    const url = {{ Illuminate\Support\Js::from($url) }};
    let saved = {{ Illuminate\Support\Js::from($saved) }};
    const mount = () => Exment.relationalView(tables, edges, t, operators, root, url, saved);
    if (window.Exment && Exment.relationalView) {
        mount();
    } else {
        const script = document.createElement('script');
        script.src = {{ Illuminate\Support\Js::from(admin_asset('vendor/exment/js/relational_view.js')) }};
        script.onload = mount;
        script.onerror = () => document.getElementById('rv-status').textContent = t.failed;
        document.head.appendChild(script);
    }
})();
</script>
