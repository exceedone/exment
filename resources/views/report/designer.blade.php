<style>
#rd {--accent:#2355bd;--edge:#d9e1ed;--rule:#8aa3c9;color:#20344f;background:white;border:1px solid var(--edge);border-radius:8px;font-size:13px}
#rd .rd-bar {display:flex;align-items:center;flex-wrap:wrap;gap:5px;padding:7px;border-bottom:1px solid var(--edge)}
#rd .rd-shell {display:grid;grid-template-columns:minmax(190px,20%) minmax(250px,1fr) minmax(222px,22%);height:73vh;min-height:530px}
#rd .rd-panel {overflow:auto;padding:10px}
#rd .rd-panel h4,#rd .rd-panel summary {font-size:14px;font-weight:600;margin:10px 0;padding:5px 0;border-bottom:1px solid var(--edge)}
#rd label {display:flex;gap:6px;align-items:center;justify-content:space-between;margin:5px 0;font-weight:normal}
#rd input:not([type=checkbox]),#rd select,#rd textarea {min-width:0;width:100%;max-width:100%;padding:4px 6px;border:1px solid #bdcadb;border-radius:4px;background:white;color:inherit;height:30px}
#rd textarea {height:75px;resize:vertical}
#rd input[type=number] {max-width:86px}
#rd input[type=color] {max-width:50px}
#rd .rd-bar input:not([type=checkbox]),#rd .rd-bar select {width:auto;max-width:165px}
#rd button {border:1px solid #c7d3e6;border-radius:4px;background:white;color:inherit;font-size:13px;padding:5px 8px;line-height:1.4;white-space:normal}
#rd button:hover,#rd button:focus-visible {background:#e7efff;color:#164291}
#rd button:disabled {opacity:.45;cursor:default}
#rd button.rd-primary {color:white;background:var(--accent);border-color:var(--accent)}
#rd .rd-tools {display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:5px}
#rd .rd-tree button {display:block;text-align:left;width:100%;border:0;padding:4px;overflow-wrap:anywhere}
#rd .rd-tree details {margin-left:9px}
#rd .rd-tree summary {border:0;margin:2px 0;font-size:13px;color:var(--accent)}
#rd .rd-stage {background:#e7ecf3;overflow:auto;position:relative;outline-offset:-2px;padding:24px}
#rd .rd-sheet {background:white;box-shadow:0 2px 12px #21375c26;position:relative;user-select:none;touch-action:none;color:#111}
#rd .rd-band {position:absolute;left:0;right:0;border-top:1px dashed var(--rule);pointer-events:none}
#rd .rd-band span {background:#e7f1ff;color:#2861a9;font-size:10px;position:absolute;top:0;left:0;transform:translate(-100%,0);writing-mode:vertical-rl}
#rd .rd-item {display:flex;position:absolute;cursor:move;outline:1px dotted #9cacbf;overflow-wrap:anywhere;white-space:pre-wrap;line-height:1.2}
#rd .rd-item>span {max-height:100%;max-width:100%;overflow:hidden}
#rd .rd-item.rd-focus {outline:2px solid var(--accent)}
#rd .rd-handle {width:9px;height:9px;position:absolute;border:1px solid var(--accent);background:white;transform:translate(-50%,-50%);z-index:4}
#rd .rd-guide {position:absolute;background:#ec3862;pointer-events:none;z-index:10}
#rd .rd-selection {position:absolute;background:#3269c824;border:1px solid var(--accent);pointer-events:none}
#rd .rd-notice {padding:7px 12px;background:#f3f7fd;overflow-wrap:anywhere}
#rd dialog {width:min(950px,94vw);border:0;border-radius:6px;color:inherit;padding:10px}
#rd dialog::backdrop {background:#14294288}
#rd iframe {width:100%;height:74vh;border:0}
#rd .rd-live {padding:8px;border:1px solid var(--rule)}
#rd .rd-live iframe {display:block;margin-top:8px;height:62vh}
@media(min-width:1300px){#rd.rd-with-live {display:grid;grid-template-columns:minmax(0,2fr) minmax(320px,1fr)}#rd.rd-with-live>.rd-bar,#rd.rd-with-live>.rd-notice{grid-column:1/-1}}
@media(max-width:940px){#rd .rd-shell{grid-template-columns:175px minmax(200px,1fr);height:auto}#rd .rd-panel,#rd .rd-stage{height:65vh}#rd .rd-shell>.rd-panel:last-child{grid-column:1/-1;height:auto;max-height:55vh}}
</style>
<div id="rd">
    <div class="rd-notice">{{ $config['messages']['document_hint'] }}</div>
    <div class="rd-bar" id="rd-files"></div>
    <div class="rd-bar" id="rd-tools"></div>
    <div id="rd-status" role="status" class="rd-notice">{{ $config['messages']['help'] }}</div>
    <div class="rd-shell">
        <div class="rd-panel" id="rd-left"></div>
        <div class="rd-stage" id="rd-stage" tabindex="0" aria-label="{{ $config['messages']['title'] }}"></div>
        <div class="rd-panel" id="rd-right"></div>
    </div>
    <dialog id="rd-preview"></dialog>
</div>
<script>
(function () {
    const config = {{ Illuminate\Support\Js::from($config) }};
    const mount = () => Exment.reportDesigner(config);
    if (window.Exment && Exment.reportDesigner) {
        mount();
    } else {
        const script = document.createElement('script');
        script.src = {{ Illuminate\Support\Js::from(admin_asset('vendor/exment/js/report_designer.js')) }};
        script.onload = mount;
        script.onerror = () => document.getElementById('rd-status').textContent = config.messages.error;
        document.head.appendChild(script);
    }
})();
</script>
