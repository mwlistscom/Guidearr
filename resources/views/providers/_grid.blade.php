{{-- Shared providers grid: Tabulator + bottom icon toolbar + add/edit & log overlays.
     wire:navigate-safe (Flux/Livewire): assets load once, init runs on every navigation. --}}

@assets
<link href="https://cdnjs.cloudflare.com/ajax/libs/tabulator/6.3.1/css/tabulator_midnight.min.css" rel="stylesheet">
<script src="https://cdnjs.cloudflare.com/ajax/libs/tabulator/6.3.1/js/tabulator.min.js"></script>
@endassets

<meta name="csrf-token" content="{{ csrf_token() }}">

<style>
    .gx-card { --gx-accent:#f47521; }
    .gx-card .tabulator { background:#16171a; border:1px solid rgba(255,255,255,.10); border-radius:.6rem .6rem 0 0; font-size:.8rem; }
    .gx-card .tabulator .tabulator-header { background:#1c1d21; font-size:.78rem; }
    .gx-card .tabulator .tabulator-header .tabulator-col .tabulator-col-content { padding:5px 8px; }
    .gx-card .tabulator-row { min-height:0; }
    .gx-card .tabulator-row .tabulator-cell { padding:3px 8px; height:auto; }
    .gx-card .tabulator-row.tabulator-row-even { background:#191a1e; }
    .gx-card .tabulator-placeholder { color:#9aa; }
    .gx-toolbar { display:flex; gap:.4rem; align-items:center; background:#1c1d21;
        border:1px solid rgba(255,255,255,.10); border-top:none; border-radius:0 0 .6rem .6rem; padding:.45rem .6rem; }
    .gx-toolbar button { background:transparent; border:1px solid transparent; color:#cbd; cursor:pointer;
        padding:.3rem; border-radius:.35rem; line-height:0; }
    .gx-toolbar button:hover { background:rgba(255,255,255,.10); color:#fff; }
    .gx-toolbar svg { width:18px; height:18px; }
    .gx-act { display:inline-flex; gap:.5rem; }
    .gx-act button { background:transparent; border:none; color:#aab; cursor:pointer; padding:.2rem; border-radius:.35rem; line-height:0; }
    .gx-act button:hover { color:#fff; background:rgba(255,255,255,.08); }
    .gx-act button.danger:hover { color:#f87171; background:rgba(248,113,113,.12); }
    .gx-act svg { width:16px; height:16px; }
    .gx-ok { color:#6ee7b7; } .gx-fail { color:#f87171; } .gx-never { color:#9aa; } .gx-warn { color:#fbbf24; }
    .gx-state { font-size:.72rem; font-weight:700; padding:.1rem .5rem; border-radius:.3rem; background:rgba(255,255,255,.06); }

    .gx-overlay { position:fixed; inset:0; background:rgba(0,0,0,.6); display:none; align-items:flex-start;
        justify-content:center; z-index:60; padding:4rem 1rem; }
    .gx-overlay.show { display:flex; }
    .gx-modal { background:#1b1c20; border:1px solid rgba(255,255,255,.14); border-radius:.8rem; width:100%;
        max-width:30rem; padding:1.3rem 1.4rem; color:#e6e7ea; }
    .gx-modal.wide { max-width:70rem; }

    /* inline channel/group browser */
    .gx-browse-pane { margin-top:1rem; }
    .gx-browse-head { display:flex; align-items:center; gap:.6rem; margin-bottom:.7rem; flex-wrap:wrap; }
    .gx-browse-head h2 { font-size:1.05rem; font-weight:800; margin:0; color:#e6e7ea; }
    .gx-browse-head input { flex:1; min-width:12rem; background:#0e0f13; border:1px solid rgba(255,255,255,.16);
        color:#e6e7ea; border-radius:.5rem; padding:.4rem .6rem; font-size:.85rem; }
    .gx-count { font-size:.78rem; color:#9aa; }
    .gx-split { display:flex; gap:1rem; align-items:flex-start; }
    .gx-pane { min-width:0; }
    .gx-pane-ch { flex:3; }
    .gx-pane-gr { flex:1; }
    .gx-pane .tabulator { background:#16171a; border:1px solid rgba(255,255,255,.10); font-size:.8rem; }
    .gx-pane .tabulator .tabulator-header { background:#1c1d21; font-size:.78rem; }
    .gx-pane .tabulator-row .tabulator-cell { padding:3px 8px; }
    .gx-pane-ch .tabulator { border-radius:0; }
    .gx-pane-gr .tabulator { border-radius:0; }
    /* guide (XMLTV) viewer */
    .gx-gsplit { display:grid; grid-template-columns:1fr 1.3fr; gap:1rem; align-items:start; }
    .gx-gsplit > div { min-width:0; }
    .gx-logo { height:22px; max-width:44px; object-fit:contain; vertical-align:middle; }
    .gx-guide-prog { background:#16171a; border:1px solid rgba(255,255,255,.10); border-radius:.4rem; height:56vh; display:flex; flex-direction:column; }
    .gx-prog-head { padding:.55rem .7rem; font-weight:700; color:#e6e7ea; border-bottom:1px solid rgba(255,255,255,.10); background:#1c1d21; }
    .gx-prog-list { overflow:auto; flex:1; }
    .gx-prog-empty { padding:1rem; color:#8a8f98; font-size:.85rem; }
    .gx-prog-retry { margin-left:.4rem; padding:.15rem .5rem; font:inherit; color:#e8eaed; cursor:pointer;
                     background:#2a2d33; border:1px solid #3a3f47; border-radius:4px; }
    .gx-prog-retry:hover { background:#343841; }
    .gx-prog-item { display:flex; gap:.7rem; padding:.5rem .7rem; border-bottom:1px solid rgba(255,255,255,.06); }
    .gx-prog-time { flex:0 0 6.5rem; font-size:.74rem; color:#8ab4f8; font-family:ui-monospace,monospace; line-height:1.3; }
    .gx-prog-time span { display:block; color:#6b7280; }
    .gx-prog-title { font-size:.86rem; color:#e6e7ea; font-weight:600; }
    .gx-prog-cat { font-size:.68rem; color:#f47521; border:1px solid rgba(244,117,33,.4); border-radius:1rem; padding:0 .4rem; margin-left:.3rem; }
    .gx-prog-sub { font-size:.78rem; color:#aab; font-style:italic; }
    .gx-prog-desc { font-size:.78rem; color:#9aa0aa; margin-top:.15rem; line-height:1.35; }
    .gx-pane-filter { width:100%; box-sizing:border-box; background:#0e0f13;
        border:1px solid rgba(255,255,255,.10); border-bottom:none; border-radius:.6rem .6rem 0 0;
        color:#e6e7ea; padding:.42rem .6rem; font-size:.85rem; }
    .gx-pane-filter:focus { outline:none; border-color:rgba(244,117,33,.5); }
    .gx-pane-title { background:#1c1d21; border:1px solid rgba(255,255,255,.10); border-bottom:none;
        border-radius:.6rem .6rem 0 0; padding:.45rem .7rem; font-size:.8rem; font-weight:700; color:#cbd; }
    .gx-addinline { display:inline-flex; gap:.4rem; align-items:center; flex-wrap:wrap; }
    .gx-addinline input, .gx-addinline select { background:#0e0f13; border:1px solid rgba(255,255,255,.16);
        color:#e6e7ea; border-radius:.45rem; padding:.35rem .5rem; font-size:.82rem; }
    .gx-addinline #gx-add-name { width:11rem; } .gx-addinline #gx-add-url { width:16rem; } .gx-addinline #gx-add-group { width:10rem; }
    .gx-addinline .gx-btn { padding:.35rem .7rem; font-size:.82rem; }
    .gx-add-err { color:#f87171; font-size:.8rem; }
    .gx-pane-gr .tabulator-row { cursor:pointer; }
    .gx-pane-gr .tabulator-row.tabulator-selected { background:rgba(244,117,33,.18) !important; }
    .gx-pane-ch .tabulator-row { cursor:pointer; }
    .gx-pane-ch .tabulator-row.tabulator-selected { background:rgba(244,117,33,.16) !important; }
    .gx-ce-iconrow { display:flex; gap:.7rem; align-items:flex-end; margin-bottom:.8rem; }
    .gx-ce-logo-prev { width:54px; height:54px; object-fit:contain; background:#0e0f13;
        border:1px solid rgba(255,255,255,.16); border-radius:.5rem; padding:3px; flex:none; }
    .gx-fchip { font-size:.78rem; font-weight:700; color:#f47521; background:rgba(244,117,33,.14);
        border:1px solid rgba(244,117,33,.4); border-radius:1rem; padding:.15rem .6rem; }
    .gx-logo { height:24px; max-width:46px; object-fit:contain; vertical-align:middle; }
    .gx-act-del { background:transparent; border:none; color:#aab; cursor:pointer; padding:.2rem; border-radius:.35rem; line-height:0; }
    .gx-act-del:hover { color:#f87171; background:rgba(248,113,113,.12); }
    .gx-act-del svg { width:15px; height:15px; }
    .gx-modal h2 { font-size:1.1rem; font-weight:800; margin-bottom:1rem; }
    .gx-field { margin-bottom:.8rem; }
    .gx-field label { display:block; font-size:.8rem; color:#aab; margin-bottom:.25rem; }
    .gx-field input, .gx-field select { width:100%; background:#0e0f13; border:1px solid rgba(255,255,255,.16);
        color:#e6e7ea; border-radius:.5rem; padding:.45rem .6rem; font-size:.9rem; }
    .gx-row2 { display:flex; gap:.8rem; } .gx-row2 > * { flex:1; }
    .gx-check { display:flex; align-items:center; gap:.5rem; }
    .gx-check input { width:auto; }
    .gx-modal-actions { display:flex; justify-content:flex-end; gap:.6rem; margin-top:1.2rem; }
    .gx-btn { background:var(--gx-accent,#f47521); color:#1a1205; border:none; font-weight:700; padding:.5rem .9rem;
        border-radius:.55rem; cursor:pointer; font-size:.9rem; }
    .gx-btn.secondary { background:#26272b; color:#e6e7ea; border:1px solid rgba(255,255,255,.14); }
    .gx-btn:hover { filter:brightness(1.06); }
    .gx-err { color:#f87171; font-size:.85rem; min-height:1.1rem; margin-top:.3rem; }
    .gx-btn.danger-btn { background:#dc2626; color:#fff; }
    .gx-btn.danger-btn:hover { background:#ef4444; }
    .gx-del p { font-size:.88rem; margin:0 0 .45rem; }
    .gx-del p.lead { color:#aab; }
    .gx-del ul { list-style:none; margin:0 0 1rem; padding:0; border-radius:.5rem; overflow:hidden; }
    .gx-del li { font-size:.88rem; padding:.4rem .65rem; background:rgba(255,255,255,.04);
        border-bottom:1px solid rgba(255,255,255,.06); }
    .gx-del li:last-child { border-bottom:none; }
    .gx-del ul.gone li { background:rgba(248,113,113,.10); color:#fecaca; }
    .gx-del li .sub { display:block; font-size:.76rem; color:#9aa; margin-top:.1rem; }
    .gx-del .kind { font-weight:800; color:#e6e7ea; }
    .gx-del .warn { color:#f87171; font-weight:700; margin-top:.2rem; }
    .gx-log { max-height:22rem; overflow:auto; font:.8rem/1.5 ui-monospace,monospace; }
    .gx-log .e { padding:.45rem .2rem; border-bottom:1px solid rgba(255,255,255,.07); }
    .gx-log .t { color:#9aa; }
</style>

<div class="gx-card">
    <div id="provider-grid"></div>
    <div class="gx-toolbar">
        <button title="Add provider" onclick="GXP.openAdd()">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 5v14M5 12h14"/></svg>
        </button>
        <button title="Reload" onclick="GXP.reload()">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M23 4v6h-6"/><path d="M1 20v-6h6"/><path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"/></svg>
        </button>
    </div>
</div>

{{-- Add / Edit overlay --}}
<div class="gx-overlay" id="gx-form-overlay">
    <div class="gx-modal">
        <h2 id="gx-form-title">Add provider</h2>
        <input type="hidden" id="f-id">
        <div class="gx-field"><label>Name</label><input id="f-name" maxlength="128"></div>
        <div class="gx-field"><label>Type</label>
            <select id="f-type" onchange="GXP.syncType()">
                <option value="xtream">Xtream</option>
                <option value="m3u">M3U</option>
                <option value="xmltv">M3U Guide XML</option>
                <option value="manual">Manual</option>
                <option value="combined">Combined guide</option>
                @if (\App\Support\SdAccess::allows(auth()->id()))
                    <option value="schedulesdirect">Schedules Direct</option>
                @endif
            </select>
        </div>
        <div class="gx-field" data-when="url"><label id="f-url-label">URL</label><input id="f-url" maxlength="1024" placeholder="https://…"></div>
        <div class="gx-field" data-when="xtream"><label>Username</label><input id="f-username" maxlength="255"></div>
        <div class="gx-field" data-when="m3u"><label>EPG / XMLTV URL (optional)</label><input id="f-epg" maxlength="1024" placeholder="https://…/epg.xml or .xml.gz"></div>
        <div class="gx-field" data-when="xtream"><label>Password</label><input id="f-password" type="password" maxlength="255"></div>
        <div class="gx-row2">
            <div class="gx-field"><label>EPG shift (hrs)</label><input id="f-myshift" type="number" min="-23" max="23" value="0"></div>
            <div class="gx-field"><label>Refresh hour</label>
                <select id="f-refresh">
                    <option value="">Auto (1–3 am)</option>
                    @for ($h = 0; $h < 24; $h++)
                        <option value="{{ $h }}">{{ sprintf('%02d', $h) }}:00</option>
                    @endfor
                </select>
            </div>
        </div>
        <div class="gx-field gx-check"><input type="checkbox" id="f-enabled"><label style="margin:0">Enabled</label></div>
        <div class="gx-field gx-check" title="When a guide is imported, build EPG entries for event/PPV channels (ESPN+, PPV, Peacock, SN+/TSN+…) that have no guide data, by reading the upcoming event embedded in the channel name. Leave on.">
            <input type="checkbox" id="f-enhance"><label style="margin:0">Enhance Guide</label></div>
        <div class="gx-err" id="gx-form-err"></div>
        <div class="gx-modal-actions">
            <button class="gx-btn secondary" onclick="GXP.closeForm()">Cancel</button>
            <button class="gx-btn" id="gx-save" onclick="GXP.save()">Submit</button>
        </div>
    </div>
</div>

{{-- The channel/group browser markup lives in providers/_browser.blade.php so it can
     render full-width below the page rows. Include it once on any page that uses this grid. --}}

{{-- Delete-provider confirmation. Built from /providers/{id}/delete-impact so it can name
     every playlist that goes with the provider before anything is touched. --}}
<div class="gx-overlay" id="gx-del-overlay">
    <div class="gx-modal">
        <h2>Delete provider</h2>
        <div class="gx-del" id="gx-del-body"></div>
        <div class="gx-modal-actions">
            <button class="gx-btn secondary" onclick="GXP.closeDelete()">Cancel</button>
            <button class="gx-btn danger-btn" id="gx-del-btn" onclick="GXP.runDelete()">Delete</button>
        </div>
    </div>
</div>

{{-- Log overlay --}}
<div class="gx-overlay" id="gx-log-overlay">
    <div class="gx-modal">
        <h2>Update log — <span id="gx-log-name"></span> <span class="gx-state" id="gx-log-state">…</span></h2>
        <div class="gx-log" id="gx-log-body"></div>
        <div class="gx-modal-actions"><button class="gx-btn secondary" onclick="GXP.closeLog()">Close</button></div>
    </div>
</div>

<div class="gx-overlay" id="gx-chedit-overlay">
    <div class="gx-modal">
        <h2>Edit channel</h2>
        <div class="gx-ce-iconrow">
            <img id="gx-ce-logo-img" class="gx-ce-logo-prev" alt="" onerror="this.style.visibility='hidden'">
            <div class="gx-field" style="flex:1;margin:0">
                <label>Icon URL</label>
                <input id="gx-ce-logo" placeholder="https://…/logo.png" oninput="GXP.cePreview()">
            </div>
        </div>
        <div class="gx-field"><label>Name</label><input id="gx-ce-name"></div>
        <div class="gx-field"><label>tvg-name</label><input id="gx-ce-tvgname"></div>
        <div class="gx-field"><label>Group</label><select id="gx-ce-group"></select></div>
        <div class="gx-field"><label>Type</label>
            <select id="gx-ce-type"><option>Live</option><option>VOD</option><option value="user">user</option></select>
        </div>
        <div class="gx-field"><label>Stream URL</label><input id="gx-ce-url"></div>
        <div class="gx-err" id="gx-ce-err"></div>
        <div class="gx-modal-actions">
            <button class="gx-btn secondary" onclick="GXP.closeEditChannel()">Cancel</button>
            <button class="gx-btn" onclick="GXP.saveEditChannel()">Save</button>
        </div>
    </div>
</div>

<script>
// (Re)install on every load so deploys apply even across SPA (wire:navigate) sessions.
window.GXP = (function () {
        const csrf = () => document.querySelector('meta[name=csrf-token]')?.content || '';
        const J = async (url, method = 'GET', body = null) => {
            const r = await fetch(url, {
                method,
                headers: { 'X-CSRF-TOKEN': csrf(), 'Accept': 'application/json',
                           ...(body ? { 'Content-Type': 'application/json' } : {}) },
                body: body ? JSON.stringify(body) : null,
            });
            let data = {}; try { data = await r.json(); } catch (e) {}
            return { ok: r.ok, status: r.status, data };
        };
        const $ = id => document.getElementById(id);
        const icon = p => `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">${p}</svg>`;
        const ICONS = {
            refresh: icon('<path d="M23 4v6h-6"/><path d="M1 20v-6h6"/><path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"/>'),
            log:     icon('<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/><path d="M8 13h8M8 17h8"/>'),
            browse:  icon('<rect x="3" y="3" width="18" height="18" rx="2"/><path d="M3 9h18M9 9v12"/>'),
            edit:    icon('<path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z"/>'),
            del:     icon('<path d="M3 6h18M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/>'),
        };
        const sClass = s => s === 'ok' ? 'gx-ok' : (s === 'failed' ? 'gx-fail' : 'gx-never');
        let table = null;

        function init() {
            const el = $('provider-grid');
            if (!el || el.__built || !window.Tabulator) return;
            el.__built = true;
            table = new Tabulator(el, {
                layout: 'fitColumns', rowHeight: 30, maxHeight: '170px', editTriggerEvent: 'dblclick',
                placeholder: 'No providers yet — use + to add one.',
                ajaxURL: '{{ route('providers.data') }}',
                columns: [
                    { title: 'Name', field: 'name', widthGrow: 2, editor: 'input', cellEdited: c => GXP.saveCell(c) },
                    { title: 'URL', field: 'url', widthGrow: 3, editor: 'input', cellEdited: c => GXP.saveCell(c),
                      formatter: c => `<span style="color:#8ab4f8">${c.getValue() ?? ''}</span>` },
                    { title: 'Enable', field: 'enabled', width: 90, hozAlign: 'center',
                      formatter: c => `<input type="checkbox" ${c.getValue() ? 'checked' : ''} style="pointer-events:none">`,
                      cellClick: (e, c) => { const d = c.getRow().getData(); GXP.toggle(d.id, d.name); } },
                    { title: 'Type', field: 'type', width: 100, formatter: c => (c.getValue() || '').toUpperCase() },
                    { title: 'Last Refresh', field: 'last_refresh_at', width: 170,
                      formatter: c => { const d = c.getRow().getData();
                        return `<span class="${sClass(d.last_status)}">${d.last_refresh_at ?? '—'}</span>`; } },
                    { title: 'Actions', field: '_act', width: 150, hozAlign: 'center', headerSort: false,
                      formatter: () => `<span class="gx-act">
                            <button data-a="refresh" title="Refresh">${ICONS.refresh}</button>
                            <button data-a="browse" title="Browse channels">${ICONS.browse}</button>
                            <button data-a="log" title="Log">${ICONS.log}</button>
                            <button data-a="edit" title="Edit">${ICONS.edit}</button>
                            <button data-a="del" class="danger" title="Delete">${ICONS.del}</button></span>`,
                      cellClick: (e, c) => {
                            const a = e.target.closest('button')?.dataset.a; if (!a) return;
                            const d = c.getRow().getData();
                            ({ refresh: () => GXP.refresh(d.id, d.name), browse: () => GXP.openBrowse(d.id, d.name, d.type),
                               log: () => GXP.openLog(d.id, d.name),
                               edit: () => GXP.openEdit(d.id), del: () => GXP.del(d.id, d.name) }[a])();
                      } },
                ],
            });
            table.on('rowClick', (e, row) => {   // Tabulator 6: rowClick must be registered via .on()
                if (e.target.closest('.gx-act') || e.target.closest('input')) return; // let actions/checkbox work
                const d = row.getData();
                GXP.openBrowse(d.id, d.name, d.type);
            });
        }

        const reload = () => table && table.replaceData();

        function syncType() {
            const t = $('f-type').value;
            document.querySelectorAll('[data-when]').forEach(el => {
                const w = el.dataset.when;
                const sd = t === 'schedulesdirect';
                el.style.display = t === 'combined' ? 'none' : ((w === 'url' && t !== 'manual' && !sd) || (w === 'xtream' && (t === 'xtream' || sd)) || (w === 'm3u' && t === 'm3u')) ? '' : 'none';
            });
            $('f-url-label').textContent = t === 'xtream' ? 'Server URL' : 'URL';
            // Schedules Direct: account login; the password is stored only as the hash its API takes.
            $('f-password').placeholder = t === 'schedulesdirect' && $('f-id').value ? 'leave blank to keep' : $('f-password').placeholder;
        }

        function fill(d) {
            $('f-id').value = d.id ?? '';
            $('f-name').value = d.name ?? '';
            $('f-type').value = d.type ?? 'xtream';
            // Type is fixed once a provider exists — changing it would strand its channel/guide
            // store. A disabled <select> still returns .value to payload(), so the type is still
            // submitted; we just prevent the user from changing it.
            const lockType = !!d.id;
            $('f-type').disabled = lockType;
            $('f-type').style.opacity = lockType ? '.55' : '';
            $('f-type').style.cursor = lockType ? 'not-allowed' : '';
            $('f-type').title = lockType ? 'Type can’t be changed for an existing provider.' : '';
            $('f-url').value = d.url ?? '';
            $('f-epg').value = d.epg_url ?? '';
            $('f-username').value = d.username ?? '';
            $('f-password').value = d.password ?? '';
            $('f-myshift').value = d.myshift ?? 0;
            $('f-refresh').value = (d.refresh_hour === null || d.refresh_hour === undefined) ? '' : d.refresh_hour;
            $('f-enabled').checked = !!d.enabled;
            $('f-enhance').checked = (d.enhance_guide ?? true);
            $('gx-form-err').textContent = '';
            syncType();
        }

        function openAdd() {
            fill({ type: 'xtream', enabled: true, refresh_hour: '' });
            $('f-password').placeholder = '';
            $('gx-form-title').textContent = 'Add provider';
            $('gx-form-overlay').classList.add('show');
        }
        async function openEdit(id) {
            const { ok, data } = await J('/providers/' + id);
            if (!ok) return alert('Could not load provider.');
            fill(data);
            $('f-password').placeholder = 'leave blank to keep';
            $('gx-form-title').textContent = 'Edit provider';
            $('gx-form-overlay').classList.add('show');
        }
        const closeForm = () => $('gx-form-overlay').classList.remove('show');

        const payload = () => ({
            name: $('f-name').value.trim(),
            type: $('f-type').value,
            url: $('f-url').value.trim() || null,
            epg_url: $('f-epg').value.trim() || null,
            username: $('f-username').value.trim() || null,
            password: $('f-password').value,
            myshift: parseInt($('f-myshift').value || '0', 10),
            refresh_hour: $('f-refresh').value === '' ? null : parseInt($('f-refresh').value, 10),
            enabled: $('f-enabled').checked,
            enhance_guide: $('f-enhance').checked,
        });

        async function save() {
            const id = $('f-id').value;
            const name = $('f-name').value.trim();
            const btn = $('gx-save'); btn.disabled = true; btn.textContent = 'Validating…';
            $('gx-form-err').textContent = '';
            const { ok, data } = id ? await J('/providers/' + id, 'PUT', payload())
                                    : await J('/providers', 'POST', payload());
            btn.disabled = false; btn.textContent = 'Submit';
            if (ok) { closeForm(); reload(); if (data.msgid) openFeed(data.msgid, name); }
            else { $('gx-form-err').textContent = data.message || 'Could not save (check the fields and URL/type).'; }
        }

        async function toggle(id, name) {
            const { data } = await J('/providers/' + id + '/toggle', 'POST');
            reload();
            if (data && data.msgid) openFeed(data.msgid, name || '');
        }

        async function saveCell(cell) {
            const id = cell.getRow().getData().id;
            const { ok, data } = await J('/providers/' + id + '/cell', 'PATCH',
                { field: cell.getField(), value: cell.getValue() });
            if (!ok) { cell.restoreOldValue(); alert(data.message || 'Could not save that change.'); }
        }

        async function refresh(id, name) {
            const { ok, data } = await J('/providers/' + id + '/refresh', 'POST');
            reload();
            if (ok && data.msgid) openFeed(data.msgid, name);
        }

        // ----- delete provider (HTML dialog, built from the server's impact preview) -----
        let delFn = null;

        // Rows for the "these go too" / "these change" lists. Names are provider-supplied, so esc().
        function delList(rows, gone) {
            return '<ul class="' + (gone ? 'gone' : '') + '">'
                 + rows.map(p => {
                     if (gone) return '<li>' + esc(p.name) + '</li>';
                     const loses = p.others
                         ? 'loses this provider\'s channels' + (p.guide ? ' and its guide source' : '')
                           + ' — ' + p.others + ' other provider' + (p.others === 1 ? ' remains' : 's remain')
                         : 'loses its guide source — keeps all its channels';
                     return '<li>' + esc(p.name) + '<span class="sub">' + loses + '</span></li>';
                 }).join('')
                 + '</ul>';
        }

        function openDelete(id, name, imp) {
            const gone = (imp && imp.deleted) || [];
            const kept = (imp && imp.affected) || [];

            let html = '<p class="lead">This will permanently delete:</p>'
                     + '<ul class="gone"><li><span class="kind">Provider</span> — ' + esc(name) + '</li></ul>';

            if (gone.length) {
                html += '<p class="lead">…and ' + (gone.length === 1 ? 'this playlist, which has' : 'these '
                      + gone.length + ' playlists, which have') + ' no other source:</p>'
                      + delList(gone, true);
            }

            if (kept.length) {
                html += '<p class="lead">' + (kept.length === 1 ? 'This playlist is kept' : 'These '
                      + kept.length + ' playlists are kept') + ', but will change:</p>'
                      + delList(kept, false);
            }

            if (!gone.length && !kept.length) {
                html += '<p class="lead">No playlists use this provider.</p>';
            }

            html += '<p class="warn">This cannot be undone.</p>';

            $('gx-del-body').innerHTML = html;
            $('gx-del-btn').textContent = gone.length
                ? 'Delete provider + ' + gone.length + ' playlist' + (gone.length === 1 ? '' : 's')
                : 'Delete provider';
            delFn = () => doDelete(id, gone.length);
            $('gx-del-overlay').classList.add('show');
        }

        const closeDelete = () => { $('gx-del-overlay').classList.remove('show'); delFn = null; };

        async function runDelete() { const fn = delFn; closeDelete(); if (fn) await fn(); }

        async function doDelete(id, goneCount) {
            const { ok, data } = await J('/providers/' + id, 'DELETE');
            if (!ok) { alert((data && data.message) || 'Could not delete provider.'); return; }
            if (Number(browseProvider) === Number(id)) closeBrowse();

            // The playlists this took with it live on a DIFFERENT page, which wire:navigate may
            // serve from its cache — so mark the list stale for whenever it is next shown, and
            // refresh it outright if it happens to be on this page already.
            if ((data && data.deleted_playlists || []).length || goneCount) {
                const stamp = String(Date.now());
                // This tab (or the next page it shows): a per-tab marker.
                try { sessionStorage.setItem('gx-playlists-stale', stamp); } catch (e) {}
                // Every OTHER tab: a localStorage write raises a 'storage' event there.
                try { localStorage.setItem('gx-playlists-changed', stamp); } catch (e) {}
                if (window.GXPL && window.GXPL.reload) window.GXPL.reload();
            }
            reload();
        }

        async function del(id, name) {
            // Check the blast radius first. J() swallows an HTTP error and fetch() throws on a
            // network one — both must abort, because a delete that silently takes playlists with
            // it must never be confirmed against an unknown impact.
            let res;
            try {
                res = await J('/providers/' + id + '/delete-impact');
            } catch (e) {
                alert('Could not reach the server to check what this delete would affect.\nNothing was deleted — please try again.');
                return;
            }
            if (!res.ok) {
                alert('Could not check what this delete would affect (HTTP ' + res.status + ').\nNothing was deleted — please try again.');
                return;
            }

            openDelete(id, name, res.data);
        }

        // ----- live feed/log overlay (polls feed_logs by msgid) -----
        let feedTimer = null, feedSince = 0, feedMsgid = null;
        const levelClass = l => l === 'error' ? 'gx-fail' : (l === 'warn' ? 'gx-warn' : 'gx-ok');

        function appendLines(lines) {
            const body = $('gx-log-body');
            lines.forEach(l => {
                const div = document.createElement('div'); div.className = 'e';
                div.innerHTML = `<span class="t">${l.at ?? ''}</span> <span class="${levelClass(l.level)}">[${(l.level || 'info').toUpperCase()}]</span> ${(l.message || '').replace(/</g, '&lt;')}`;
                body.appendChild(div);
                if (l.id > feedSince) feedSince = l.id;
            });
            body.scrollTop = body.scrollHeight;
        }

        function stopFeed() { if (feedTimer) { clearInterval(feedTimer); feedTimer = null; } }

        async function pollFeed() {
            if (!feedMsgid) return;
            const { ok, data } = await J('/providers/feed/' + feedMsgid + '?since=' + feedSince);
            if (!ok) { stopFeed(); return; }
            if (data.logs && data.logs.length) appendLines(data.logs);
            const badge = $('gx-log-state');
            badge.textContent = (data.state || '').toUpperCase();
            badge.className = 'gx-state ' + (data.state === 'error' ? 'gx-fail' : (data.state === 'done' ? 'gx-ok' : 'gx-never'));
            if (data.done) {
                stopFeed();
                if (!$('gx-log-done-note')) {
                    const note = document.createElement('div');
                    note.id = 'gx-log-done-note'; note.className = 'e gx-ok';
                    note.style.cssText = 'margin-top:.6rem;font-weight:700';
                    note.textContent = '✓ You can close this window now.';
                    $('gx-log-body').appendChild(note);
                    $('gx-log-body').scrollTop = $('gx-log-body').scrollHeight;
                }
            }
        }

        function openFeed(msgid, name) {
            stopFeed();
            feedMsgid = msgid; feedSince = 0;
            $('gx-log-name').textContent = name || '';
            $('gx-log-body').innerHTML = '';
            $('gx-log-state').textContent = '…';
            $('gx-log-overlay').classList.add('show');
            pollFeed();
            feedTimer = setInterval(pollFeed, 1500);
        }

        async function openLog(id, name) {
            const { data } = await J('/providers/' + id + '/logs');
            if (!data.msgid) {
                $('gx-log-name').textContent = name || '';
                $('gx-log-state').textContent = '—';
                $('gx-log-body').innerHTML = '<div class="e t">No update has run for this provider yet.</div>';
                $('gx-log-overlay').classList.add('show');
                return;
            }
            openFeed(data.msgid, name);
        }
        const closeLog = () => { stopFeed(); $('gx-log-overlay').classList.remove('show'); };

        // ----- inline channel/group browser over the provider's SQLite store -----
        let browseTable = null, groupsTable = null, guideTable = null, browseProvider = null, browseGroups = [], browseGroupFilter = null, searchTimer = null;

        function esc(s) { return String(s ?? '').replace(/[&<>"]/g, m => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[m])); }

        async function openBrowse(id, name, type) {
            if (window.GXPLE) window.GXPLE.close();   // close the playlist editor if open
            if ((type || '') === 'xmltv') { return openGuide(id, name); }  // guide providers show the EPG, not channels/groups
            if ((type || '') === 'schedulesdirect') { window.location.href = '/providers/' + id + '/matches'; return; }
            if ((type || '') === 'combined') { window.location.href = '/providers/' + id + '/combined'; return; }
            const gp = $('gx-guide-pane'); if (gp) gp.hidden = true;
            browseProvider = id;
            $('gx-browse-name').textContent = name || '';
            $('gx-browse-search').value = '';
            $('gx-browse-count').textContent = '';
            $('gx-addrow').hidden = true;
            $('gx-browse-pane').hidden = false;
            browseGroupFilter = null;
            setFilterChip();
            if (browseTable) { browseTable.destroy(); browseTable = null; }
            if (groupsTable) { groupsTable.destroy(); groupsTable = null; }

            // groups first — needed for the Group dropdown editor + the right pane
            const { data: g } = await J('/providers/' + id + '/groups');
            const groupRows = (g && g.groups) || [];
            browseGroups = groupRows.map(r => r.group_title);
            if (!browseGroups.length) browseGroups = ['[Dummy]'];
            const sel = $('gx-add-group');
            sel.innerHTML = browseGroups.map(t => `<option value="${esc(t)}">${esc(t)}</option>`).join('');

            buildChannelsTable();

            groupsTable = new Tabulator('#provider-groups', {
                layout: 'fitColumns', height: '56vh', data: groupRows,
                placeholder: 'No groups.', selectableRows: 1,
                pagination: true, paginationMode: 'local', paginationSize: 50,
                columns: [
                    { title: 'Group', field: 'group_title', widthGrow: 3 },
                    { title: 'Ch', field: 'channels', width: 52, hozAlign: 'right' },
                ],
            });
            // Tabulator 6 requires event callbacks via .on() — rowClick as a constructor option is ignored.
            groupsTable.on('rowClick', (e, row) => {  // click a group to filter (exact); click again to clear
                const t = row.getData().group_title;
                console.log('[GXP] group rowClick:', t);
                if (browseGroupFilter === t) { browseGroupFilter = null; groupsTable.deselectRow(); }
                else { browseGroupFilter = t; groupsTable.deselectRow(); row.select(); }
                setFilterChip();
                reloadChannels();
            });
        }

        function setFilterChip() {
            const chip = $('gx-browse-filter');
            if (!chip) return;
            if (browseGroupFilter) { chip.textContent = '● ' + browseGroupFilter; chip.style.display = ''; }
            else { chip.textContent = ''; chip.style.display = 'none'; }
        }

        // Rebuild the channels table from scratch — the SAME path as the initial load, so the group/search
        // filter is applied via a fresh remote-paginated request (no reliance on setData/replaceData reload quirks).
        function buildChannelsTable() {
            console.log('[GXP] buildChannelsTable, group =', browseGroupFilter);
            if (browseTable) { browseTable.destroy(); browseTable = null; }
            browseTable = new Tabulator('#provider-channels', {
                layout: 'fitColumns', height: '56vh', editTriggerEvent: 'dblclick',
                placeholder: 'No channels — process this provider first.',
                selectableRows: 1,
                pagination: true, paginationMode: 'remote', paginationSize: 50,
                ajaxURL: '/providers/' + browseProvider + '/channels',
                ajaxParams: () => {
                    const p = { search: $('gx-browse-search').value || '', group: browseGroupFilter || '' };
                    console.log('[GXP] channels ajaxParams →', JSON.stringify(p));
                    return p;
                },
                ajaxResponse: (url, params, response) => {
                    console.log('[GXP] channels response: url=', url, 'sentParams=', JSON.stringify(params), 'total=', response.total);
                    if (response.error) {
                        $('gx-browse-count').innerHTML = '<span style="color:#f87171">Error: ' + esc(response.error) + '</span>';
                    } else {
                        $('gx-browse-count').textContent = (response.total ?? 0) + ' channels';
                    }
                    return response;
                },
                columns: [
                    { title: 'Logo', field: 'tvg_logo', width: 60, hozAlign: 'center', headerSort: false,
                      formatter: c => c.getValue() ? `<img class="gx-logo" src="${esc(c.getValue())}" onerror="this.style.display='none'">` : '' },
                    { title: 'Name', field: 'name', widthGrow: 2, editor: 'input', cellEdited: c => GXP.saveChannel(c) },
                    { title: 'tvg-name', field: 'tvg_name', widthGrow: 2, editor: 'input', cellEdited: c => GXP.saveChannel(c) },
                    { title: 'Group', field: 'group_title', widthGrow: 1,
                      editor: 'list', editorParams: { values: browseGroups, autocomplete: true, freetext: false },
                      cellEdited: c => GXP.saveChannel(c) },
                    { title: 'Type', field: 'type', width: 78, editor: 'list', editorParams: { values: ['Live', 'VOD', 'user'] }, cellEdited: c => GXP.saveChannel(c) },
                    { title: 'URL', field: 'url', widthGrow: 3, editor: 'input', cellEdited: c => GXP.saveChannel(c),
                      formatter: c => `<span style="color:#8ab4f8">${esc(c.getValue())}</span>` },
                    { title: '', field: '_d', width: 46, hozAlign: 'center', headerSort: false,
                      formatter: () => `<button class="gx-act-del" title="Delete">${ICONS.del}</button>`,
                      cellClick: (e, c) => { if (e.target.closest('button')) GXP.delChannel(c.getRow().getData().id); } },
                ],
            });
        }

        async function refreshGroups() {
            if (!groupsTable || !browseProvider) return;
            const { data } = await J('/providers/' + browseProvider + '/groups');
            const rows = (data && data.groups) || [];
            groupsTable.replaceData(rows);
            browseGroups = rows.map(r => r.group_title);
            if (!browseGroups.length) browseGroups = ['[Dummy]'];
            $('gx-add-group').innerHTML = browseGroups.map(t => `<option value="${esc(t)}">${esc(t)}</option>`).join('');
            if (browseGroupFilter) {
                const r = groupsTable.getRows().find(x => x.getData().group_title === browseGroupFilter);
                if (r) r.select(); else browseGroupFilter = null;
            }
        }

        // Rebuild = the proven initial-load path, so the current group/search always take effect.
        function reloadChannels() {
            if (! browseProvider) return;
            buildChannelsTable();
        }

        async function reloadBrowse() { reloadChannels(); await refreshGroups(); }
        async function reloadGroups() { await refreshGroups(); }

        function toggleAddGroup(show) {
            const row = $('gx-addgrouprow');
            const open = (show === undefined) ? row.hidden : show;
            row.hidden = !open;
            $('gx-addgroup-err').textContent = '';
            if (open) { $('gx-add-grouptitle').value = ''; $('gx-add-grouptitle').focus(); }
        }

        async function addGroup() {
            const t = $('gx-add-grouptitle').value.trim();
            if (!t) { $('gx-addgroup-err').textContent = 'Group name is required.'; return; }
            const { ok, data } = await J('/providers/' + browseProvider + '/groups', 'POST', { group_title: t });
            if (!ok) { $('gx-addgroup-err').textContent = data.message || 'Could not add group.'; return; }
            toggleAddGroup(false);
            await refreshGroups();
        }

        async function saveChannel(cell) {
            const { ok, data } = await J('/providers/' + browseProvider + '/channels/' + cell.getRow().getData().id, 'PATCH',
                { field: cell.getField(), value: cell.getValue() });
            if (!ok) { cell.restoreOldValue(); alert(data.message || 'Could not save that change.'); }
        }

        async function delChannel(cid) {
            if (!confirm('Delete this channel from the store?')) return;
            await J('/providers/' + browseProvider + '/channels/' + cid, 'DELETE');
            reloadChannels();
        }

        function closeBrowse() {
            $('gx-browse-pane').hidden = true;
            const gp = $('gx-guide-pane'); if (gp) gp.hidden = true;
            if (browseTable) { browseTable.destroy(); browseTable = null; }
            if (groupsTable) { groupsTable.destroy(); groupsTable = null; }
            if (guideTable) { try { guideTable.destroy(); } catch (e) {} guideTable = null; }
            browseProvider = null;
            browseGroupFilter = null;
        }

        // ---- guide (XMLTV) viewer: channels on the left, that channel's programmes on the right; no groups ----
        function openGuide(id, name) {
            $('gx-browse-pane').hidden = true;
            browseProvider = id;
            $('gx-guide-name').textContent = name || '';
            $('gx-guide-search').value = '';
            $('gx-guide-count').textContent = '';
            $('gx-prog-head').textContent = 'Select a channel to see its programmes';
            $('gx-prog-list').innerHTML = '';
            $('gx-guide-pane').hidden = false;
            if (guideTable) { try { guideTable.destroy(); } catch (e) {} guideTable = null; }
            guideTable = new Tabulator('#guide-channels', {
                layout: 'fitColumns', height: '56vh', placeholder: 'No guide data — refresh this provider first.',
                pagination: true, paginationMode: 'remote', paginationSize: 50, dataLoaderLoading: '',
                ajaxURL: '/providers/' + id + '/guide/channels',
                ajaxParams: () => ({ search: $('gx-guide-search').value || '' }),
                ajaxResponse: (u, p, r) => { $('gx-guide-count').textContent = (r.total ?? 0) + ' channels'; return r; },
                columns: [
                    { title: 'Logo', field: 'icon', width: 52, hozAlign: 'center', headerSort: false,
                      formatter: c => c.getValue() ? `<img class="gx-logo" src="${esc(c.getValue())}" onerror="this.style.display='none'">` : '' },
                    { title: 'Channel', field: 'display_name', widthGrow: 3 },
                    { title: 'tvg-id', field: 'tvg_id', widthGrow: 2 },
                    { title: 'Progs', field: 'programmes', width: 64, hozAlign: 'right' },
                ],
            });
            guideTable.on('rowClick', (e, row) => { const d = row.getData(); loadProgrammes(id, d.tvg_id, d.display_name); });
        }

        async function loadProgrammes(id, tvgId, name) {
            $('gx-prog-head').textContent = name || tvgId;
            $('gx-prog-list').innerHTML = '<div class="gx-prog-empty">Loading…</div>';

            // Same guard as the playlist editor's guide panel: fetch() throws on a network-level
            // failure, and without this the function aborted with the spinner left on screen.
            const fail = msg => {
                $('gx-prog-list').innerHTML = '<div class="gx-prog-empty">' + esc(msg)
                    + ' <button type="button" class="gx-prog-retry">Retry</button></div>';
                $('gx-prog-list').querySelector('.gx-prog-retry')
                    .addEventListener('click', () => loadProgrammes(id, tvgId, name));
            };

            let res;
            try {
                res = await J('/providers/' + id + '/guide/programmes?tvg_id=' + encodeURIComponent(tvgId));
            } catch (e) {
                return fail('Could not reach the server.');
            }
            if (! res.ok) { return fail('Could not load the guide (HTTP ' + res.status + ').'); }

            const data = res.data;
            const progs = (data && data.programmes) || [];
            if (!progs.length) { $('gx-prog-list').innerHTML = '<div class="gx-prog-empty">No upcoming programmes.</div>'; return; }
            const fmt = ts => { const d = new Date(ts * 1000); return d.toLocaleString([], { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' }); };
            $('gx-prog-list').innerHTML = progs.map(p => `
                <div class="gx-prog-item">
                    <div class="gx-prog-time">${fmt(p.start)}<span>–${new Date(p.stop * 1000).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })}</span></div>
                    <div class="gx-prog-body">
                        <div class="gx-prog-title">${esc(p.title)}${p.category ? ` <span class="gx-prog-cat">${esc(p.category)}</span>` : ''}</div>
                        ${p.sub_title ? `<div class="gx-prog-sub">${esc(p.sub_title)}</div>` : ''}
                        ${p.descr ? `<div class="gx-prog-desc">${esc(p.descr)}</div>` : ''}
                    </div>
                </div>`).join('');
        }

        function toggleAddChannel(show) {
            const row = $('gx-addrow');
            const open = (show === undefined) ? row.hidden : show;
            row.hidden = !open;
            $('gx-add-err').textContent = '';
            if (open) { $('gx-add-name').value = ''; $('gx-add-url').value = ''; $('gx-add-name').focus(); }
        }

        let ceId = null;
        function openEditChannel() {
            if (!browseTable) return;
            const sel = browseTable.getSelectedData();
            if (!sel || !sel.length) { alert('Select a channel row first (click it), then press Edit.'); return; }
            const r = sel[0];
            ceId = r.id;
            $('gx-ce-name').value = r.name || '';
            $('gx-ce-tvgname').value = r.tvg_name || '';
            $('gx-ce-logo').value = r.tvg_logo || '';
            $('gx-ce-url').value = r.url || '';
            const g = $('gx-ce-group'); g.innerHTML = '';
            const groups = browseGroups.slice();
            if (r.group_title && !groups.includes(r.group_title)) groups.unshift(r.group_title);
            groups.forEach(name => {
                const o = document.createElement('option'); o.value = name; o.textContent = name;
                if (name === r.group_title) o.selected = true; g.appendChild(o);
            });
            $('gx-ce-type').value = r.type || 'Live';
            $('gx-ce-err').textContent = '';
            cePreview();
            $('gx-chedit-overlay').classList.add('show');
        }
        function cePreview() {
            const u = $('gx-ce-logo').value.trim(), img = $('gx-ce-logo-img');
            if (u) { img.src = u; img.style.visibility = 'visible'; } else { img.removeAttribute('src'); img.style.visibility = 'hidden'; }
        }
        const closeEditChannel = () => $('gx-chedit-overlay').classList.remove('show');
        async function saveEditChannel() {
            if (ceId == null) return;
            const fields = {
                name: $('gx-ce-name').value, tvg_name: $('gx-ce-tvgname').value,
                tvg_logo: $('gx-ce-logo').value, group_title: $('gx-ce-group').value,
                type: $('gx-ce-type').value, url: $('gx-ce-url').value,
            };
            for (const [field, value] of Object.entries(fields)) {
                const { ok, data } = await J('/providers/' + browseProvider + '/channels/' + ceId, 'PATCH', { field, value });
                if (!ok) { $('gx-ce-err').textContent = data.message || ('Could not save ' + field + '.'); return; }
            }
            closeEditChannel();
            reloadChannels();
        }

        async function addChannel() {
            const name = $('gx-add-name').value.trim(), url = $('gx-add-url').value.trim();
            if (!name || !url) { $('gx-add-err').textContent = 'Name and URL are required.'; return; }
            const { ok, data } = await J('/providers/' + browseProvider + '/channels', 'POST',
                { name, url, group: $('gx-add-group').value });
            if (!ok) { $('gx-add-err').textContent = data.message || 'Could not add channel.'; return; }
            toggleAddChannel(false);
            reloadChannels();
        }

        function onInput(e) {
            if (!e.target) return;
            if (e.target.id === 'gx-browse-search' && browseTable) {
                clearTimeout(searchTimer);
                searchTimer = setTimeout(reloadChannels, 300);
            } else if (e.target.id === 'gx-group-search' && groupsTable) {
                const v = e.target.value.trim();
                if (v) groupsTable.setFilter('group_title', 'like', v);
                else groupsTable.clearFilter();
            }
        }

        return { init, onInput, reload, syncType, openAdd, openEdit, closeForm, save, toggle, saveCell, refresh, del, closeDelete, runDelete, openLog, closeLog, openBrowse, openGuide, closeBrowse, saveChannel, delChannel, toggleAddChannel, addChannel, reloadBrowse, reloadGroups, toggleAddGroup, addGroup, openEditChannel, cePreview, closeEditChannel, saveEditChannel };
    })();

    // Bind document-level listeners once; they call through window.GXP so the latest code always runs.
    if (!window.__GXP_BOUND) {
        window.__GXP_BOUND = true;
        document.addEventListener('input', e => window.GXP && window.GXP.onInput(e));
        document.addEventListener('livewire:navigated', () => window.GXP && window.GXP.init());
        document.addEventListener('DOMContentLoaded', () => window.GXP && window.GXP.init());
    }
    console.log('GXP controller {{ config('guidearr.version') }} loaded');
    window.GXP.init();
</script>
