<x-layouts::app :title="__('Combined guide')">
<meta name="csrf-token" content="{{ csrf_token() }}">
<style>
    .cge { padding:.25rem; color:#e6e7ea; font-size:.82rem; }
    .cge h1 { font-size:1.4rem; font-weight:800; letter-spacing:-.02em; margin-bottom:.3rem; }
    .cge h2 { font-size:1rem; font-weight:700; margin:1rem 0 .4rem; }
    .cge .muted { color:#9aa; }
    .cge .bar { display:flex; flex-wrap:wrap; gap:.5rem; align-items:center; margin:.6rem 0; }
    .cge input, .cge select, .cge textarea { background:#16171a; color:#e6e7ea; border:1px solid rgba(255,255,255,.14); border-radius:.4rem; padding:.35rem .5rem; }
    .cge button { background:#f47521; color:#fff; border:none; border-radius:.4rem; padding:.4rem .8rem; font-weight:700; cursor:pointer; }
    .cge button.sec { background:rgba(255,255,255,.08); color:#dde; font-weight:600; }
    .cge table { width:100%; border-collapse:collapse; background:#16171a; border:1px solid rgba(255,255,255,.10); }
    .cge th, .cge td { text-align:left; padding:.3rem .5rem; border-bottom:1px solid rgba(255,255,255,.06); vertical-align:top; }
    .cge th { background:#1c1d21; position:sticky; top:0; }
    .cge .t-callsign, .cge .t-exact, .cge .t-id { color:#6ee7b7; } .cge .t-name { color:#a7f3d0; } .cge .t-review { color:#fbbf24; }
    .cge .t-manual { color:#93c5fd; } .cge .t-none { color:#778; }
    .cge .stat { background:rgba(255,255,255,.06); border-radius:.4rem; padding:.3rem .6rem; }
    .cge .stat[data-show] { cursor:pointer; border:1px solid transparent; }
    .cge .stat[data-show]:hover { border-color:rgba(255,255,255,.25); }
    .cge .stat.on { border-color:#f47521; }
    .cge .small { font-size:.72rem; }
    .cge details.gpick summary { cursor:pointer; color:#cbd; }
    .cge .glist { max-height:16rem; overflow:auto; margin-top:.3rem; padding:.3rem .4rem; background:#111214; border:1px solid rgba(255,255,255,.10); border-radius:.4rem; min-width:16rem; }
    .cge .glist label { display:flex; gap:.4rem; align-items:center; padding:.1rem 0; white-space:nowrap; }
    .cge .glist .gone { color:#fbbf24; }
</style>
<div class="cge">
    <h1>Combined guide — {{ $provider->name }}</h1>
    <p class="muted">One guide for the playlists that use this provider as their guide. Each channel takes its listings from the first source below that matches it; anything no source matches keeps its own provider's guide. A choice you make on a channel is kept as <span class="t-manual">manual</span> and never overwritten. Every change rebuilds the guide from data already downloaded. <a href="{{ route('providers.index') }}" style="color:#f47521">Back to providers</a></p>

    <div class="bar"><strong>Built for provider</strong>
        <select id="cge-base"></select>
        <span class="muted small">Its channels are matched and its groups are listed below. Channels of playlists using this guide from other providers are included too.</span></div>

    <h2>Sources, in order</h2>
    <p class="muted small">Guide XML providers (Samsung TV Plus, Pluto, xmltvfr…) match by tvg-id, then by channel name. Optional rules limit a source to some groups or to channel names starting with a prefix (for example <code>FR</code>). Add the source as a Guide XML provider first.</p>
    <table><thead><tr><th>#</th><th>Source</th><th>Only these groups (none ticked = all)</th><th>Only names starting with</th><th>Match by tvg-id</th><th></th></tr></thead>
        <tbody id="cge-sources"></tbody></table>
    <div class="bar">
        <select id="cge-add"></select><button class="sec" id="cge-add-btn">Add source</button>
        <button id="cge-save-sources">Save sources</button>
    </div>

    <details style="margin:.6rem 0">
        <summary class="muted" style="cursor:pointer">Groups never matched (they keep their own guide, e.g. local channels): <span id="cge-exclude-sum"></span></summary>
        <div class="bar" style="align-items:flex-start"><div class="glist" id="cge-exclude"></div>
        <button class="sec" id="cge-save-exclude">Save groups</button></div>
    </details>

    <h2>Channels</h2>
    <div class="bar" id="cge-stats"></div>
    <div class="bar">
        <input id="cge-q" placeholder="Filter by channel, group, tvg-id or source…" style="flex:1;min-width:16rem">
        <select id="cge-show">
            <option value="all">All</option><option value="matched">Matched</option><option value="review">Needs review</option>
            <option value="manual">Manual</option><option value="none">Own guide</option>
        </select>
        <button id="cge-recheck">Rebuild now</button>
        <span id="cge-msg" class="muted"></span>
    </div>
    <div id="cge-lists"></div>
    <table><thead><tr><th>Channel</th><th>Group</th><th>Listings from</th><th>How</th><th>Change</th></tr></thead>
        <tbody id="cge-rows"><tr><td colspan="5" class="muted">Loading…</td></tr></tbody></table>
</div>
<script>
(function () {
    const base = @json(route('providers.combined', $provider));
    const csrf = () => document.querySelector('meta[name=csrf-token]')?.content || '';
    const $ = id => document.getElementById(id);
    const esc = s => String(s ?? '').replace(/[&<>"']/g, m => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m]));
    let rows = [], sources = [], candidates = [], options = {}, byLabel = {}, showKey = 'all', groups = [], excluded = [];

    // A checklist of the playlist's groups. A saved group the playlist no longer has stays listed
    // (ticked, flagged) so it can be unticked rather than lingering unseen.
    function groupList(chosen) {
        const known = new Set(groups.map(g => g.name));
        const extra = chosen.filter(g => !known.has(g)).map(g => ({ name: g, count: 0, gone: true }));
        return [...groups, ...extra].map(g => `<label${g.gone ? ' class="gone" title="Not in the playlist any more"' : ''}><input type="checkbox" data-g value="${esc(g.name)}" ${chosen.includes(g.name) ? 'checked' : ''}> ${esc(g.name)} <span class="muted small">${g.gone ? 'not in playlist' : g.count}</span></label>`).join('')
            || '<span class="muted">The playlist has no groups.</span>';
    }
    const ticked = el => [...el.querySelectorAll('input[data-g]:checked')].map(i => i.value);
    const groupSummary = (list, none) => list.length ? `${list.length} group${list.length > 1 ? 's' : ''}: ${list.slice(0, 3).join(', ')}${list.length > 3 ? '…' : ''}` : none;

    async function J(url, method = 'GET', body = null) {
        try {
            const r = await fetch(url, { method, headers: { 'X-CSRF-TOKEN': csrf(), 'Accept': 'application/json',
                ...(body ? { 'Content-Type': 'application/json' } : {}) }, body: body ? JSON.stringify(body) : null });
            let data = {}; try { data = await r.json(); } catch (e) {}
            return { ok: r.ok, data };
        } catch (e) { return { ok: false, data: { message: 'Network error — try again.' } }; }
    }
    const say = (ok, data, fallback) => { $('cge-msg').textContent = data.message || (ok ? fallback : 'Could not save.'); };
    const srcName = id => (sources.find(s => s.id === id) || {}).name || ('#' + id);

    async function load() {
        const { ok, data } = await J(base + '/data');
        if (!ok) { $('cge-rows').innerHTML = `<tr><td colspan="5" class="t-none">${esc(data.message || 'Could not load the guide.')}</td></tr>`; return; }
        rows = data.rows || []; sources = data.sources || []; candidates = data.candidates || []; options = data.options || {};
        byLabel = {};
        $('cge-lists').innerHTML = Object.entries(options).map(([src, opts]) =>
            `<datalist id="cge-list-${esc(src)}">` + Object.entries(opts).map(([ref, label]) => {
                byLabel[src + '|' + label] = ref; return `<option value="${esc(label)}">`; }).join('') + '</datalist>').join('');
        groups = data.groups || [];
        const bases = data.bases || [];
        $('cge-base').innerHTML = (data.base_provider_id ? '' : '<option value="">Choose a provider…</option>')
            + bases.map(b => `<option value="${b.id}" ${b.id === data.base_provider_id ? 'selected' : ''}>${esc(b.name)} (${esc(b.type)})</option>`).join('');
        excluded = (data.exclude_groups || '').split(/\n/).map(x => x.trim()).filter(Boolean);
        $('cge-exclude').innerHTML = groupList(excluded);
        $('cge-exclude-sum').textContent = groupSummary(excluded, 'none');
        renderSources(); render();
    }

    function renderSources() {
        $('cge-sources').innerHTML = sources.map((s, i) => `<tr data-i="${i}">
            <td>${i + 1}</td><td>${esc(s.name)}<div class="small muted">${esc(s.type === 'schedulesdirect' ? 'Schedules Direct' : 'Guide XML')}</div></td>
            <td><details class="gpick"><summary>${esc(groupSummary(s.groups || [], 'All groups'))}</summary><div class="glist" data-k="groups">${groupList(s.groups || [])}</div></details></td>
            <td><input data-k="prefix" value="${esc(s.prefix || '')}" style="width:6rem"></td>
            <td><input type="checkbox" data-k="by_id" ${s.by_id ? 'checked' : ''} ${s.type === 'schedulesdirect' ? 'disabled' : ''}></td>
            <td><button class="sec" data-mv="-1">↑</button> <button class="sec" data-mv="1">↓</button> <button class="sec" data-rm="1">Remove</button></td></tr>`).join('')
            || '<tr><td colspan="6" class="muted">No sources yet: every channel keeps its own guide. Add one below.</td></tr>';
        const used = new Set(sources.map(s => s.id));
        const free = candidates.filter(c => !used.has(c.id));
        $('cge-add').innerHTML = free.length ? free.map(c => `<option value="${c.id}">${esc(c.name)} (${esc(c.type === 'schedulesdirect' ? 'Schedules Direct' : 'Guide XML')})</option>`).join('')
            : '<option value="">No more Guide XML or Schedules Direct providers</option>';
    }

    function readSources() {
        document.querySelectorAll('#cge-sources tr[data-i]').forEach(tr => {
            const s = sources[+tr.dataset.i];
            s.groups = ticked(tr.querySelector('[data-k=groups]'));
            s.prefix = tr.querySelector('[data-k=prefix]').value.trim();
            s.by_id = tr.querySelector('[data-k=by_id]').checked;
        });
    }

    // Ticking a group updates that row's summary at once (saved with "Save sources").
    $('cge-sources').addEventListener('change', e => {
        if (!e.target.matches('input[data-g]')) return;
        const d = e.target.closest('details.gpick');
        d.querySelector('summary').textContent = groupSummary(ticked(d), 'All groups');
    });
    $('cge-exclude').addEventListener('change', () => { $('cge-exclude-sum').textContent = groupSummary(ticked($('cge-exclude')), 'none'); });
    $('cge-sources').addEventListener('click', e => {
        if (e.target.closest('details.gpick')) return;   // opening a checklist is not a row action
        const tr = e.target.closest('tr[data-i]'); if (!tr) return;
        readSources();
        const i = +tr.dataset.i;
        if (e.target.dataset.rm) sources.splice(i, 1);
        if (e.target.dataset.mv) { const j = i + +e.target.dataset.mv; if (j >= 0 && j < sources.length) [sources[i], sources[j]] = [sources[j], sources[i]]; }
        renderSources();
    });
    $('cge-add-btn').addEventListener('click', () => {
        const id = +$('cge-add').value; const c = candidates.find(x => x.id === id); if (!c) return;
        readSources(); sources.push({ id, name: c.name, type: c.type, groups: [], prefix: '', by_id: true }); renderSources();
    });
    $('cge-save-sources').addEventListener('click', async () => {
        readSources();
        const { ok, data } = await J(base + '/sources', 'POST', { sources: sources.map(s => ({ id: s.id, groups: (s.groups || []).join('\n'), prefix: s.prefix || '', by_id: !!s.by_id })) });
        say(ok, data, 'Saved.'); if (ok) load();
    });
    $('cge-save-exclude').addEventListener('click', async () => {
        const { ok, data } = await J(base + '/settings', 'POST', { exclude_groups: ticked($('cge-exclude')).join('\n') }); say(ok, data, 'Saved.');
    });
    $('cge-base').addEventListener('change', async () => {
        if (!$('cge-base').value) return;
        const { ok, data } = await J(base + '/base', 'POST', { provider_id: +$('cge-base').value });
        say(ok, data, 'Saved.'); if (ok) load();
    });
    $('cge-recheck').addEventListener('click', async () => { const { ok, data } = await J(base + '/recheck', 'POST'); say(ok, data, 'Queued.'); });

    function render() {
        const q = $('cge-q').value.trim().toLowerCase(), show = showKey;
        const per = {}; let review = 0, manual = 0, own = 0;
        rows.forEach(r => {
            if (r.tier === 'manual') manual++;
            if (r.tier === 'review') review++;
            if (r.src) per[srcName(r.src)] = (per[srcName(r.src)] || 0) + 1; else own++;
        });
        // Each block filters the list below (click again, or "guide IDs", for all).
        const stat = (key, cls, text) => `<span class="stat ${cls}${show === key ? ' on' : ''}" data-show="${esc(key)}" title="Show only these">${text}</span>`;
        const perSrc = {};
        rows.forEach(r => { if (r.src) perSrc[r.src] = (perSrc[r.src] || 0) + 1; });
        $('cge-stats').innerHTML = stat('all', '', `${rows.length} guide IDs`)
            + Object.entries(perSrc).map(([id, c]) => stat('src:' + id, 't-exact', `${esc(srcName(+id))} ${c}`)).join('')
            + stat('none', 't-none', `own guide ${own}`) + stat('review', 't-review', `${review} need review`) + stat('manual', 't-manual', `${manual} manual`);
        const srcOpts = sources.filter(s => options[s.id]).map(s => `<option value="${s.id}">${esc(s.name)}</option>`).join('');
        const out = [];
        for (const r of rows) {
            if (show === 'matched' && !(r.src && r.tier !== 'manual')) continue;
            if (show === 'review' && r.tier !== 'review') continue;
            if (show === 'manual' && r.tier !== 'manual') continue;
            if (show === 'none' && r.src) continue;
            if (show.startsWith('src:') && r.src !== +show.slice(4)) continue;
            const label = r.src ? `${srcName(r.src)}: ${(options[r.src] || {})[r.ref] || r.ref}` : '';
            if (q && !`${r.name} ${r.group} ${r.tvg_id} ${label}`.toLowerCase().includes(q)) continue;
            if (out.length >= 500) { out.push('<tr><td colspan="5" class="muted">Showing the first 500 — filter to narrow.</td></tr>'); break; }
            const how = r.pending ? 'automatic: rebuilding…' : r.tier === 'manual' ? (r.src ? 'manual' : 'manual: own guide')
                : r.tier ? r.tier + (r.tier === 'review' ? ' ' + Number(r.score).toFixed(2) : '') : 'own guide';
            const k = r.pending ? 'none' : (r.tier || 'none');
            out.push(`<tr><td>${esc(r.name)}<div class="small muted">${esc(r.tvg_id)}${r.copies > 1 ? ' · ' + r.copies + ' copies' : ''}</div></td>
                <td>${esc(r.group)}</td><td>${label ? esc(label) : '<span class="t-none">its own provider</span>'}</td><td class="t-${esc(k)}">${esc(how)}</td>
                <td>${srcOpts ? `<select data-src>${srcOpts}</select> <input data-ref placeholder="Search a channel…" style="width:13rem">
                <button class="sec" data-act="pin" data-tvg="${esc(r.tvg_id)}">Set</button>` : ''}
                <button class="sec" data-act="none" data-tvg="${esc(r.tvg_id)}" title="Always use this channel's own guide">Own guide</button>
                ${r.tier === 'manual' ? `<button class="sec" data-act="auto" data-tvg="${esc(r.tvg_id)}">Auto</button>` : ''}</td></tr>`);
        }
        $('cge-rows').innerHTML = out.join('') || '<tr><td colspan="5" class="muted">Nothing matches the filter.</td></tr>';
        document.querySelectorAll('#cge-rows tr').forEach(tr => {
            const sel = tr.querySelector('[data-src]'), inp = tr.querySelector('[data-ref]');
            if (sel && inp) { const set = () => inp.setAttribute('list', 'cge-list-' + sel.value); set(); sel.addEventListener('change', set); }
        });
    }

    // Bound to the table, not document: returning here with wire:navigate re-runs this script.
    $('cge-rows').addEventListener('click', async e => {
        const b = e.target.closest('button[data-act]'); if (!b) return;
        const tr = b.closest('tr'), mode = b.dataset.act, tvg = b.dataset.tvg;
        let src = null, ref = null;
        if (mode === 'pin') {
            src = +tr.querySelector('[data-src]').value;
            ref = byLabel[src + '|' + tr.querySelector('[data-ref]').value.trim()] || null;
            if (!ref) { $('cge-msg').textContent = 'Pick a channel from the list first.'; return; }
        }
        const { ok, data } = await J(base, 'POST', { tvg_id: tvg, mode, src, ref });
        say(ok, data, 'Saved.');
        if (!ok) return;
        const r = rows.find(x => x.tvg_id === tvg);
        if (r && mode === 'auto') Object.assign(r, { tier: null, src: null, ref: null, score: null, pending: true });
        else if (r) Object.assign(r, { tier: 'manual', src, ref, score: null, pending: false });
        render();
    });
    $('cge-stats').addEventListener('click', e => {
        const s = e.target.closest('[data-show]'); if (!s) return;
        showKey = showKey === s.dataset.show ? 'all' : s.dataset.show;
        $('cge-show').value = [...$('cge-show').options].some(o => o.value === showKey) ? showKey : 'all';
        render();
    });
    $('cge-q').addEventListener('input', render);
    $('cge-show').addEventListener('change', () => { showKey = $('cge-show').value; render(); });
    load();
})();
</script>
</x-layouts::app>
