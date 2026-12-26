<x-layouts::app :title="__('Schedules Direct matches')">
<meta name="csrf-token" content="{{ csrf_token() }}">
<style>
    .sdm { padding:.25rem; color:#e6e7ea; font-size:.82rem; }
    .sdm h1 { font-size:1.4rem; font-weight:800; letter-spacing:-.02em; margin-bottom:.3rem; }
    .sdm .muted { color:#9aa; }
    .sdm .bar { display:flex; flex-wrap:wrap; gap:.5rem; align-items:center; margin:.8rem 0; }
    .sdm input, .sdm select, .sdm textarea { background:#16171a; color:#e6e7ea; border:1px solid rgba(255,255,255,.14); border-radius:.4rem; padding:.35rem .5rem; }
    .sdm button { background:#f47521; color:#fff; border:none; border-radius:.4rem; padding:.4rem .8rem; font-weight:700; cursor:pointer; }
    .sdm button.sec { background:rgba(255,255,255,.08); color:#dde; font-weight:600; }
    .sdm table { width:100%; border-collapse:collapse; background:#16171a; border:1px solid rgba(255,255,255,.10); }
    .sdm th, .sdm td { text-align:left; padding:.3rem .5rem; border-bottom:1px solid rgba(255,255,255,.06); vertical-align:top; }
    .sdm th { background:#1c1d21; position:sticky; top:0; }
    .sdm .t-callsign, .sdm .t-exact { color:#6ee7b7; } .sdm .t-review { color:#fbbf24; } .sdm .t-manual { color:#93c5fd; } .sdm .t-none { color:#778; }
    .sdm .stat { background:rgba(255,255,255,.06); border-radius:.4rem; padding:.3rem .6rem; }
    .sdm .stat[data-show] { cursor:pointer; border:1px solid transparent; }
    .sdm .stat[data-show]:hover { border-color:rgba(255,255,255,.25); }
    .sdm .stat.on { border-color:#f47521; }
    .sdm .small { font-size:.72rem; }
</style>
<div class="sdm">
    <h1>Schedules Direct matches — {{ $provider->name }}</h1>
    <p class="muted">Channels of the playlists that use this provider as their guide. Matched channels get Schedules Direct listings; the rest keep their own provider's guide. Automatic matches are recalculated on every refresh and re-check. New listings are downloaded from Schedules Direct once a day, at the provider's refresh time; a re-check in between uses the data already downloaded. A choice you make here is kept as <span class="t-manual">manual</span> and never overwritten. <a href="{{ route('providers.index') }}" style="color:#f47521">Back to providers</a></p>

    <div class="bar" id="sdm-stats"></div>
    <div class="bar">
        <input id="sdm-q" placeholder="Filter by channel, group, tvg-id or station…" style="flex:1;min-width:16rem">
        <select id="sdm-show">
            <option value="all">All</option><option value="matched">Matched</option><option value="review">Needs review</option>
            <option value="manual">Manual</option><option value="none">Not matched</option>
        </select>
        <button onclick="SDM.recheck()">Re-check matches</button>
        <span id="sdm-msg" class="muted"></span>
    </div>
    <details style="margin-bottom:.8rem">
        <summary class="muted" style="cursor:pointer">Groups never matched (they keep their own guide, e.g. local channels)</summary>
        <div class="bar"><textarea id="sdm-exclude" rows="4" style="flex:1" placeholder="One group per line, e.g. US-LOCALS"></textarea>
        <button class="sec" onclick="SDM.saveExclude()">Save groups</button></div>
    </details>
    <datalist id="sdm-stations"></datalist>
    <table><thead><tr><th>Channel</th><th>Group</th><th>Schedules Direct station</th><th>How</th><th>Change</th></tr></thead>
        <tbody id="sdm-rows"><tr><td colspan="5" class="muted">Loading…</td></tr></tbody></table>
</div>
<script>
window.SDM = (function () {
    const base = @json(route('providers.sd.matches', $provider));
    const csrf = () => document.querySelector('meta[name=csrf-token]')?.content || '';
    const $ = id => document.getElementById(id);
    const esc = s => String(s ?? '').replace(/[&<>"']/g, m => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m]));
    let rows = [], stations = {}, byLabel = {};

    async function J(url, method = 'GET', body = null) {
        try {
            const r = await fetch(url, { method, headers: { 'X-CSRF-TOKEN': csrf(), 'Accept': 'application/json',
                ...(body ? { 'Content-Type': 'application/json' } : {}) }, body: body ? JSON.stringify(body) : null });
            let data = {}; try { data = await r.json(); } catch (e) {}
            return { ok: r.ok, data };
        } catch (e) { return { ok: false, data: { message: 'Network error — try again.' } }; }
    }
    const label = s => `${s.name} (${s.callsign}) · ${s.lineup} ${s.channel || ''} · #${s.station_id}`;

    async function load() {
        const { ok, data } = await J(base + '/data');
        if (!ok) { $('sdm-rows').innerHTML = `<tr><td colspan="5" class="t-none">${esc(data.message || 'Could not load matches.')}</td></tr>`; return; }
        rows = data.rows || []; stations = {}; byLabel = {};
        (data.stations || []).forEach(s => { stations[s.station_id] = s; byLabel[label(s)] = s.station_id; });
        $('sdm-stations').innerHTML = Object.keys(byLabel).map(l => `<option value="${esc(l)}">`).join('');
        $('sdm-exclude').value = data.exclude_groups || '';
        render();
    }

    function render() {
        const q = $('sdm-q').value.trim().toLowerCase(), show = $('sdm-show').value;
        const count = { matched: 0, review: 0, manual: 0, none: 0 };
        rows.forEach(r => { const k = !r.tier ? 'none' : (r.tier === 'manual' ? 'manual' : (r.tier === 'review' ? 'review' : 'matched')); count[k]++; if (k === 'review') count.matched++; });
        // Each block filters the list below (click again, or "guide IDs", for all).
        const stat = (key, cls, text) => `<span class="stat ${cls}${show === key ? ' on' : ''}" data-show="${key}" title="Show only these">${text}</span>`;
        $('sdm-stats').innerHTML = stat('all', '', `${rows.length} guide IDs`) + stat('matched', 't-exact', `${count.matched} matched`)
            + stat('review', 't-review', `${count.review} need review`) + stat('manual', 't-manual', `${count.manual} manual`) + stat('none', 't-none', `${count.none} not matched`);
        const out = [];
        for (const r of rows) {
            const st = r.station_id ? stations[r.station_id] : null;
            const k = !r.tier ? 'none' : r.tier;
            if (show === 'matched' && !(r.tier && r.tier !== 'manual')) continue;
            if (show === 'review' && r.tier !== 'review') continue;
            if (show === 'manual' && r.tier !== 'manual') continue;
            if (show === 'none' && r.tier) continue;
            const hay = `${r.name} ${r.group} ${r.tvg_id} ${st ? label(st) : ''}`.toLowerCase();
            if (q && !hay.includes(q)) continue;
            if (out.length >= 500) { out.push(`<tr><td colspan="5" class="muted">Showing the first 500 — filter to narrow.</td></tr>`); break; }
            const how = r.pending ? 'automatic: re-checking…' : (r.tier === 'manual' ? (r.station_id ? 'manual' : 'manual: own guide') : (r.tier ? `${r.tier}${r.tier === 'review' ? ' ' + Number(r.score).toFixed(2) : ''}` : 'not matched'));
            out.push(`<tr><td>${esc(r.name)}<div class="small muted">${esc(r.tvg_id)}${r.copies > 1 ? ' · ' + r.copies + ' copies' : ''}</div></td>
                <td>${esc(r.group)}</td><td>${st ? esc(label(st)) : '<span class="t-none">—</span>'}</td><td class="t-${esc(k.split(' ')[0])}">${esc(how)}</td>
                <td><input list="sdm-stations" data-tvg="${esc(r.tvg_id)}" placeholder="Search a station…" style="width:15rem">
                <button class="sec" data-act="station" data-tvg="${esc(r.tvg_id)}">Set</button>
                <button class="sec" data-act="none" data-tvg="${esc(r.tvg_id)}" title="Never use Schedules Direct for this channel">Own guide</button>
                ${r.tier === 'manual' ? `<button class="sec" data-act="auto" data-tvg="${esc(r.tvg_id)}">Auto</button>` : ''}</td></tr>`);
        }
        $('sdm-rows').innerHTML = out.join('') || '<tr><td colspan="5" class="muted">Nothing matches the filter.</td></tr>';
    }

    async function act(tvg, mode, input) {
        let station_id = null;
        if (mode === 'station') {
            station_id = byLabel[(input?.value || '').trim()] || null;
            if (!station_id) { $('sdm-msg').textContent = 'Pick a station from the list first.'; return; }
        }
        const { ok, data } = await J(base, 'POST', { tvg_id: tvg, mode, station_id });
        $('sdm-msg').textContent = data.message || (ok ? 'Saved.' : 'Could not save.');
        if (ok) {
            const r = rows.find(x => x.tvg_id === tvg);
            if (r && mode === 'auto') { r.tier = null; r.station_id = null; r.score = null; r.pending = true; }
            else if (r) { r.tier = 'manual'; r.station_id = station_id; r.score = null; r.pending = false; }
            render();
        }
    }

    // On the table itself, not document: returning to this page (wire:navigate) re-runs this script,
    // and document-level listeners piled up, sending one request per visit for every click.
    $('sdm-rows').addEventListener('click', e => {
        const b = e.target.closest('button[data-act]');
        if (b) act(b.dataset.tvg, b.dataset.act, b.parentElement.querySelector('input'));
    });
    $('sdm-stats').addEventListener('click', e => {
        const s = e.target.closest('[data-show]'); if (!s) return;
        $('sdm-show').value = $('sdm-show').value === s.dataset.show ? 'all' : s.dataset.show;
        render();
    });
    $('sdm-q').addEventListener('input', render);
    $('sdm-show').addEventListener('change', render);

    load();

    return {
        async recheck() {
            const { ok, data } = await J(base + '/recheck', 'POST');
            $('sdm-msg').textContent = ok ? 'Re-check queued — the provider log shows progress; reload this page when it finishes.' : (data.message || 'Could not queue.');
        },
        async saveExclude() {
            const { ok, data } = await J(base + '/settings', 'POST', { exclude_groups: $('sdm-exclude').value });
            $('sdm-msg').textContent = data.message || (ok ? 'Saved.' : 'Could not save.');
        },
    };
})();
</script>
</x-layouts::app>
