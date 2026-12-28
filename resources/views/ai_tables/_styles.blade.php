{{-- The look of the page of the tables AI can see. The colors are those of the theme (light and dark). --}}
<style>
.exm-aic { --aic-line: var(--exm-ui-line, #e6e8eb); --aic-bg: var(--exm-ui-bg, #fff); --aic-sub: var(--exm-ui-text-sub, #5f6b7a); --aic-accent: var(--exm-ui-accent, #2563eb); --aic-soft: var(--exm-ui-accent-soft, #eff4ff); --aic-hover: var(--exm-ui-bg-hover, #f3f5f7); --aic-ring: var(--exm-ui-accent-ring, rgba(37, 99, 235, .22)); text-align: left; line-height: 1.6; }
.exm-aic [hidden] { display: none !important; }
.exm-aic h3 { font-size: 16px; font-weight: 600; margin: 0; }
.exm-aic p { margin: 0; }
.exm-aic h3 + .aic-sub { margin-top: 4px; }
.exm-aic label { font-weight: normal; margin: 0; }
.exm-aic .aic-sub { color: var(--aic-sub); font-size: 13px; text-wrap: pretty; }
.exm-aic .aic-card { background: var(--aic-bg); border: 1px solid var(--aic-line); border-radius: 10px; padding: 20px; margin-bottom: 16px; }
.exm-aic .aic-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; }
.exm-aic .aic-grow { flex: 1 1 0; min-width: 0; overflow-wrap: anywhere; }
.exm-aic button:focus-visible, .exm-aic a:focus-visible, .exm-aic summary:focus-visible { outline: 0; box-shadow: 0 0 0 3px var(--aic-ring); }
.exm-aic .aic-btn { display: inline-flex; align-items: center; justify-content: center; gap: 8px; min-height: 36px; padding: 6px 14px; border: 1px solid var(--aic-line); border-radius: 8px; background: var(--aic-bg); color: inherit; font: inherit; font-size: 14px; cursor: pointer; }
.exm-aic .aic-btn:hover { background: var(--aic-hover); }
.exm-aic .aic-btn.is-primary { background: var(--aic-accent); border-color: var(--aic-accent); color: #fff; }
.exm-aic .aic-btn.is-primary:hover { filter: brightness(.93); }
.exm-aic .aic-icon { flex: none; display: inline-flex; align-items: center; justify-content: center; width: 36px; height: 36px; border-radius: 8px; background: var(--aic-hover); color: var(--aic-sub); font-size: 16px; }
.exm-aic .aic-icon.is-on { background: var(--aic-accent); color: #fff; }
.exm-aic .aic-row { display: flex; align-items: center; gap: 12px; padding: 12px 0; border-top: 1px solid var(--exm-ui-line-soft, #eff1f3); }
.exm-aic .aic-rows { margin-top: 14px; }
.exm-aic .aic-rows .aic-row:last-child { padding-bottom: 0; }
.exm-aic .aic-empty { margin-top: 14px; padding: 24px 16px; border: 1px dashed var(--aic-line); border-radius: 10px; text-align: center; color: var(--aic-sub); }
.exm-aic .aic-note { display: flex; gap: 10px; align-items: flex-start; padding: 12px 14px; margin-bottom: 16px; border-radius: 8px; background: var(--aic-soft); font-size: 13px; }
.exm-aic .aic-search { width: 100%; min-height: 36px; padding: 6px 12px; margin-bottom: 6px; border: 1px solid var(--aic-line); border-radius: 8px; background: var(--aic-bg); color: inherit; font: inherit; font-size: 14px; }
.exm-aic .aic-search:focus, .exm-aic .aic-field:focus { outline: 0; border-color: var(--aic-accent); box-shadow: 0 0 0 3px var(--aic-ring); }
.exm-aic .aic-field { min-height: 36px; padding: 6px 12px; border: 1px solid var(--aic-line); border-radius: 8px; background: var(--aic-bg); color: inherit; font: inherit; font-size: 14px; max-width: 100%; }
.exm-aic .aic-reading { border-top: 1px solid var(--exm-ui-line-soft, #eff1f3); }
.exm-aic .aic-reading .aic-row { border-top: 0; }
.exm-aic .aic-rows .aic-reading .aic-row:last-child { padding-bottom: 12px; }
.exm-aic .aic-reading .aic-note { align-items: center; margin: 0 0 12px; }
.exm-aic .aic-reading-columns { padding: 0 0 16px 48px; }
.exm-aic .aic-columns { display: grid; grid-template-columns: repeat(auto-fill, minmax(320px, 1fr)); gap: 8px 32px; margin-top: 8px; }
.exm-aic .aic-columns label { display: flex; align-items: center; gap: 8px; margin: 0; font-weight: normal; overflow-wrap: anywhere; }
.exm-aic .aic-tables-foot { position: sticky; bottom: 0; z-index: 5; display: flex; justify-content: flex-end; gap: 8px; padding: 12px 0; background: var(--exm-ui-bg-sub, #f7f8f9); }
.exm-aic a.aic-btn:hover { text-decoration: none; }
@media (max-width: 767px) {
    .exm-aic .aic-card { padding: 16px; }
    .exm-aic .aic-table { flex-wrap: wrap; }
    .exm-aic .aic-table .aic-grow { flex-basis: calc(100% - 100px); }
}
</style>
