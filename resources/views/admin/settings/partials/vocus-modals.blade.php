@php
    $__vo = [
        'realms'     => \App\Services\Vocus\VocusOptions::realms(),
        'enabled'    => \App\Services\Vocus\VocusOptions::enabledScopes(),
        'scopes'     => \App\Services\Vocus\VocusOptions::SCOPES,
        'plans'      => \App\Models\VocusPlan::orderBy('name')->get()->map->toFormArray()->values(),
        'mapping'    => \App\Services\Vocus\VocusOptions::planMapping(),
        'mappings'   => \App\Services\Vocus\VocusOptions::PLAN_MAPPINGS,
        'technologies' => \App\Services\Vocus\VocusOptions::PLAN_TECHNOLOGIES,
        'tiers'      => array_map(fn ($t) => ['download' => $t[0] ?? null, 'upload' => $t[1] ?? null], \App\Services\Vocus\VocusOptions::namedTiers()),
        'urls'       => [
            'realms' => route('admin.settings.vocus.realms'),
            'scopes' => route('admin.settings.vocus.scopes'),
            'plans'  => route('admin.settings.vocus.plans.store'),
            'plan'   => url('/admin/settings/vocus/plans'),
            'bulk'   => route('admin.settings.vocus.plans.bulk'),
            'mapping' => route('admin.settings.vocus.plan-mapping'),
            'tiers'  => route('admin.settings.vocus.named-tiers'),
            'importPreview' => route('admin.settings.vocus.plans.import.preview'),
            'importApply'   => route('admin.settings.vocus.plans.import.apply'),
            'haloItems'     => route('admin.settings.halo.items'),
        ],
        'haloConfigured' => \App\Services\Halo\HaloPsaClient::isConfigured(),
    ];
    $__lbl = 'display:block;font-size:12px;font-weight:500;margin-bottom:4px;color:var(--dd-text-soft);';
@endphp
<script @nonce type="application/json" id="vocus-ordering-data">@json($__vo)</script>

{{-- PPPoE realms are a mapping table now (Settings > Vocus > Ordering, MappingController vocus.realms). --}}

{{-- Service scopes --}}
<x-ui.modal id="vocus-scopes-modal" title="Service scopes">
    <div style="padding:16px 20px;">
        <p style="font-size:13px;color:var(--dd-text-soft);margin:0 0 12px;">Only enabled scopes appear on the order and transfer forms. At least one must stay enabled.</p>
        <div id="vo-scope-list" style="display:flex;flex-direction:column;gap:8px;"></div>
        <p id="vo-scope-msg" role="alert" style="font-size:12px;margin:10px 0 0;min-height:1em;"></p>
    </div>
    <x-slot:footer>
        <button type="button" class="ui-btn ui-btn--ghost" data-modal-close>Close</button>
        <button type="button" id="vo-scope-save" class="ui-btn ui-btn--primary">Save scopes</button>
    </x-slot:footer>
</x-ui.modal>

{{-- Halo item picker (opened from a plan row) --}}
<x-ui.modal id="halo-item-modal" title="Link HaloPSA item">
    <div style="padding:16px 20px;">
        <p id="hi-plan" style="font-size:13px;color:var(--dd-text-soft);margin:0 0 10px;"></p>
        <p id="hi-current" style="font-size:13px;margin:0 0 10px;"></p>
        <div style="display:flex;gap:12px;flex-wrap:wrap;align-items:flex-end;margin-bottom:8px;">
            <div style="flex:1;min-width:200px;">
                <label for="hi-q" style="{{ $__lbl }}">Search items</label>
                <input id="hi-q" type="search" class="dd-input" style="width:100%;" placeholder="Name or code" autocomplete="off" maxlength="100" role="combobox" aria-expanded="true" aria-controls="hi-list" aria-autocomplete="list">
            </div>
            <label style="display:flex;align-items:center;gap:6px;font-size:12px;margin-bottom:6px;"><input id="hi-inactive" type="checkbox"> Include inactive</label>
        </div>
        <p id="hi-status" role="status" aria-live="polite" style="font-size:12px;color:var(--dd-text-soft);margin:0 0 6px;min-height:1em;"></p>
        <ul id="hi-list" role="listbox" aria-label="HaloPSA items" style="list-style:none;margin:0;padding:0;max-height:320px;overflow:auto;border:1px solid var(--dd-border);border-radius:8px;"></ul>
        <div style="margin-top:8px;"><button type="button" id="hi-more" class="ui-btn ui-btn--ghost ui-btn--sm" hidden>Load more</button></div>
        <p id="hi-msg" role="alert" style="font-size:12px;margin:10px 0 0;min-height:1em;"></p>
        <p id="hi-help" hidden style="font-size:12px;margin:4px 0 0;"><a id="hi-help-link" href="#" target="_blank" rel="noopener">Open the HaloPSA connection guide</a></p>
    </div>
    <x-slot:footer>
        <button type="button" class="ui-btn ui-btn--ghost" data-modal-close>Cancel</button>
    </x-slot:footer>
</x-ui.modal>

<script @nonce>
(function () {
    var data = JSON.parse(document.getElementById('vocus-ordering-data').textContent);
    var csrf = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';

    function el(tag, text, attrs) {
        var n = document.createElement(tag);
        if (text !== undefined && text !== null) { n.textContent = String(text); }
        Object.keys(attrs || {}).forEach(function (k) { n.setAttribute(k, attrs[k]); });
        return n;
    }
    function say(node, text, ok) {
        node.textContent = text || '';
        node.style.color = ok ? 'var(--dd-status-success-fg)' : 'var(--dd-danger-text)';
    }
    function api(method, url, body) {
        return fetch(url, {
            method: method,
            headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
            body: body === undefined ? undefined : JSON.stringify(body),
        }).then(function (r) {
            return r.json().catch(function () { return {}; }).then(function (j) { return { ok: r.ok, status: r.status, json: j }; });
        });
    }
    function firstError(j, status) {
        if (j && j.errors) { var f = Object.keys(j.errors).map(function (k) { return j.errors[k]; }).reduce(function (a, b) { return a.concat(b); }, [])[0]; if (f) { return f; } }
        return (j && (j.message || j.error)) || ('Request failed (HTTP ' + status + ').');
    }

    // ---- scopes
    var scopeList = document.getElementById('vo-scope-list');
    var scopeMsg = document.getElementById('vo-scope-msg');
    Object.keys(data.scopes).forEach(function (key) {
        var label = el('label', null, { style: 'display:flex;align-items:center;gap:8px;font-size:14px;' });
        var cb = el('input', null, { type: 'checkbox', value: key, 'data-scope': key });
        cb.checked = data.enabled.indexOf(key) !== -1;
        label.appendChild(cb);
        label.appendChild(el('span', key + ' - ' + data.scopes[key]));
        scopeList.appendChild(label);
    });
    document.getElementById('vo-scope-save').addEventListener('click', function () {
        var chosen = Array.prototype.map.call(scopeList.querySelectorAll('input:checked'), function (c) { return c.value; });
        if (!chosen.length) { say(scopeMsg, 'Enable at least one service scope.'); return; }
        api('PUT', data.urls.scopes, { scopes: chosen }).then(function (r) {
            say(scopeMsg, r.ok ? 'Scopes saved.' : firstError(r.json, r.status), r.ok);
        }).catch(function () { say(scopeMsg, 'Could not reach the server.'); });
    });

    // ---- plans (on-page table, modal editor, bulk actions)
    function $(id) { return document.getElementById(id); }
    var plans = data.plans.slice();
    var rows = $('vo-plan-rows');
    var planMsg = $('vo-plan-msg'), formMsg = $('vo-plan-form-msg');
    var editing = null;
    var scopeBox = $('vo-p-scopes');
    var mapLabel = function (k) { return k ? (data.mappings[k] || k) : '-'; };
    var sort = { key: 'name', dir: 1 }, page = 1, PER = 15;
    var selected = {}; // plan id -> true (kept across filters and pages)
    var lastOpener = null;
    function openModal(id, opener) { var m = $(id); lastOpener = opener || null; m.__returnFocus = opener || null; m.style.display = 'flex'; var d = m.querySelector('[role="dialog"]'); if (d) { d.focus(); } }
    function closeModal(id) { var m = $(id); m.style.display = 'none'; if (m.__returnFocus && m.__returnFocus.focus) { m.__returnFocus.focus(); } }
    Object.keys(data.scopes).forEach(function (key) {
        var label = el('label', null, { style: 'display:flex;align-items:center;gap:6px;font-size:13px;' });
        label.appendChild(el('input', null, { type: 'checkbox', value: key }));
        label.appendChild(el('span', key));
        scopeBox.appendChild(label);
    });
    function fillSelect(sel, items, blankLabel) {
        sel.textContent = '';
        if (blankLabel !== null) { sel.appendChild(el('option', blankLabel, { value: '' })); }
        items.forEach(function (it) { sel.appendChild(el('option', it[1], { value: it[0] })); });
    }
    var techItems = data.technologies.map(function (t) { return [t, t]; });
    var mapItems = Object.keys(data.mappings).map(function (k) { return [k, data.mappings[k]]; });
    fillSelect($('vo-f-tech'), techItems, 'All technologies');
    fillSelect($('vo-f-map'), mapItems, 'All mappings');
    fillSelect($('vo-p-tech'), techItems, 'Any technology');
    fillSelect($('vo-p-map'), mapItems, 'Any mapping');

    // account mapping
    var mappingSel = $('vo-mapping'), mappingMsg = $('vo-mapping-msg');
    mapItems.forEach(function (it) { mappingSel.appendChild(el('option', it[1], { value: it[0] })); });
    mappingSel.value = data.mapping;
    function importLabel() { $('vo-import-only-label').textContent = 'Only import ' + data.mappings[data.mapping] + ' rows (the account mapping)'; }
    importLabel();
    mappingSel.addEventListener('change', function () {
        api('PUT', data.urls.mapping, { plan_mapping: mappingSel.value }).then(function (r) {
            if (r.ok) { data.mapping = r.json.plan_mapping; importLabel(); say(mappingMsg, 'Account mapping saved: ' + data.mappings[data.mapping] + '.', true); }
            else { mappingSel.value = data.mapping; say(mappingMsg, firstError(r.json, r.status)); }
        }).catch(function () { mappingSel.value = data.mapping; say(mappingMsg, 'Could not reach the server.'); });
    });

    function money(v) { return '$' + Number(v).toFixed(2); }
    var columns = [
        ['plan_id', 'Plan ID'], ['name', 'Name'], ['technology', 'Technology'], ['speed_tier', 'Speed'], ['mapping', 'Mapping'],
        ['halo_item_name', 'Halo item'], ['cost_price', 'Cost'], ['sell_price', 'Sell'], ['active', 'Status'],
    ];
    function sortValue(p, key) {
        if (key === 'cost_price' || key === 'sell_price') { return Number(p[key]); }
        if (key === 'speed_tier') { return p.download_mbps || 0; }
        if (key === 'active') { return p.active ? 1 : 0; }
        if (key === 'halo_item_name') { return (p.halo_item_name || '~').toLowerCase(); }
        return (p[key] || '').toString().toLowerCase();
    }
    var headCb = null;
    function drawHead() {
        var head = $('vo-plan-head');
        head.textContent = '';
        var th0 = el('th', null, { scope: 'col', style: 'width:2.5rem;' });
        headCb = el('input', null, { type: 'checkbox', 'aria-label': 'Select all plans on this page' });
        headCb.addEventListener('change', function () {
            pageRows().forEach(function (p) { if (headCb.checked) { selected[p.id] = true; } else { delete selected[p.id]; } });
            drawPlans();
        });
        th0.appendChild(headCb); head.appendChild(th0);
        columns.forEach(function (c) {
            var th = el('th', null, { scope: 'col', 'aria-sort': sort.key === c[0] ? (sort.dir === 1 ? 'ascending' : 'descending') : 'none' });
            if (c[0] === 'cost_price' || c[0] === 'sell_price') { th.style.textAlign = 'right'; }
            var b = el('button', c[1] + (sort.key === c[0] ? (sort.dir === 1 ? ' ▲' : ' ▼') : ''), { type: 'button', 'class': 'ui-btn ui-btn--ghost ui-btn--sm', style: 'font-weight:inherit;padding:0 2px;text-transform:inherit;letter-spacing:inherit;' });
            b.addEventListener('click', function () { sort = { key: c[0], dir: sort.key === c[0] ? -sort.dir : 1 }; page = 1; drawPlans(); });
            th.appendChild(b); head.appendChild(th);
        });
        head.appendChild(el('th', 'Actions', { scope: 'col', 'class': 'dd-mt__actions-col' }));
    }
    // speed tier multi-select: options come from the plans themselves; empty selection = any
    var tierSel = {}, tierSig = '';
    function hasSpeed(p) { return !!(p.speed_tier || p.download_mbps || p.upload_mbps); }
    function tierOptions() {
        var m = {};
        plans.forEach(function (p) { if (p.speed_tier) { var o = m[p.speed_tier] = m[p.speed_tier] || { v: p.speed_tier, d: Infinity, u: 0 }; if (p.download_mbps && p.download_mbps < o.d) { o.d = p.download_mbps; o.u = p.upload_mbps || 0; } } });
        var list = Object.keys(m).map(function (k) { return m[k]; }).sort(function (a, b) { return (a.d - b.d) || (a.u - b.u) || a.v.localeCompare(b.v, undefined, { numeric: true }); });
        return list.map(function (o) { return o.v; });
    }
    function drawTierFilter() {
        var opts = tierOptions().concat(plans.some(function (p) { return !hasSpeed(p); }) ? ['\u0000none'] : []);
        Object.keys(tierSel).forEach(function (k) { if (opts.indexOf(k) === -1) { delete tierSel[k]; } });
        var sig = opts.join('|');
        var chosen = Object.keys(tierSel);
        $('vo-f-tier-sum').textContent = chosen.length ? (chosen.length <= 2 ? chosen.map(function (k) { return k === '\u0000none' ? 'No speed set' : k; }).join(', ') : chosen.length + ' tiers') : 'Any';
        if (sig === tierSig) { return; }
        tierSig = sig;
        var box = $('vo-f-tier-list'); box.textContent = '';
        opts.forEach(function (k) {
            var lab = el('label'); var cb = el('input', null, { type: 'checkbox', value: k });
            cb.checked = !!tierSel[k];
            cb.addEventListener('change', function () { if (cb.checked) { tierSel[k] = true; } else { delete tierSel[k]; } page = 1; drawPlans(); });
            lab.appendChild(cb); lab.appendChild(el('span', k === '\u0000none' ? 'No speed set' : k)); box.appendChild(lab);
        });
    }
    $('vo-f-tier-clear').addEventListener('click', function () { tierSel = {}; tierSig = ''; page = 1; drawPlans(); });
    document.addEventListener('click', function (e) { var d = $('vo-f-tier'); if (d.open && !d.contains(e.target)) { d.open = false; } });
    $('vo-f-tier').addEventListener('keydown', function (e) { if (e.key === 'Escape' && this.open) { this.open = false; e.stopPropagation(); this.querySelector('summary').focus(); } });
    function filtered() {
        var tiers = Object.keys(tierSel);
        var q = $('vo-f-q').value.trim().toLowerCase(), t = $('vo-f-tech').value, m = $('vo-f-map').value, a = $('vo-f-active').value;
        return plans.filter(function (p) {
            return (!t || p.technology === t) && (!m || p.mapping === m) && (!tiers.length || (p.speed_tier ? !!tierSel[p.speed_tier] : (!hasSpeed(p) && !!tierSel['\u0000none']))) && (a === '' || (p.active ? '1' : '0') === a)
                && (!q || p.plan_id.toLowerCase().indexOf(q) !== -1 || p.name.toLowerCase().indexOf(q) !== -1 || (p.halo_item_name || '').toLowerCase().indexOf(q) !== -1);
        }).sort(function (a, b) {
            var x = sortValue(a, sort.key), y = sortValue(b, sort.key);
            return (x < y ? -1 : x > y ? 1 : a.plan_id.localeCompare(b.plan_id)) * sort.dir;
        });
    }
    function pageRows() { var l = filtered(); var pages = Math.max(1, Math.ceil(l.length / PER)); if (page > pages) { page = pages; } return l.slice((page - 1) * PER, page * PER); }
    function selIds() { return Object.keys(selected).map(Number).filter(function (id) { return plans.some(function (p) { return p.id === id; }); }); }
    function drawBulk(list) {
        var ids = selIds(), bar = $('vo-bulk');
        bar.hidden = ids.length === 0;
        bar.style.display = ids.length ? 'flex' : 'none';
        var hidden = ids.filter(function (id) { return !list.some(function (p) { return p.id === id; }); }).length;
        $('vo-bulk-edit').textContent = 'Edit selected (' + ids.length + ')';
        $('vo-bulk-count').textContent = ids.length + ' selected' + (hidden ? ' (' + hidden + ' hidden by filters)' : '');
        var all = $('vo-bulk-all');
        var notSel = list.filter(function (p) { return !selected[p.id]; }).length;
        all.hidden = notSel === 0;
        all.textContent = 'Select all ' + list.length + ' matching';
    }
    function drawPlans() {
        drawHead(); drawTierFilter();
        rows.textContent = '';
        var list = filtered();
        var pages = Math.max(1, Math.ceil(list.length / PER)); if (page > pages) { page = pages; }
        var shown = list.slice((page - 1) * PER, page * PER);
        $('vo-f-count').textContent = list.length + ' of ' + plans.length + ' plans';
        $('vo-page-range').textContent = list.length ? ((page - 1) * PER + 1) + '-' + Math.min(page * PER, list.length) + ' of ' + list.length : '0 of 0';
        $('vo-page-prev').disabled = page <= 1; $('vo-page-next').disabled = page >= pages;
        if (!shown.length) {
            var tr = el('tr'); var td = el('td', plans.length ? 'No plans match the filters.' : 'No plans yet. Add one or import the Vocus sheet.', { colspan: '11', style: 'text-align:center;padding:16px;color:var(--dd-text-soft);' });
            tr.appendChild(td); rows.appendChild(tr);
        }
        shown.forEach(function (p) {
            var tr = el('tr', null, { 'class': 'dd-mt__row' + (p.active ? '' : ' dd-mt__row--off'), 'data-plan': p.id });
            var c0 = el('td');
            var cb = el('input', null, { type: 'checkbox', 'aria-label': 'Select plan ' + p.plan_id });
            cb.checked = !!selected[p.id];
            cb.addEventListener('change', function () { if (cb.checked) { selected[p.id] = true; } else { delete selected[p.id]; } syncSel(); });
            c0.appendChild(cb); tr.appendChild(c0);
            tr.appendChild(el('td', p.plan_id, { style: 'font-family:monospace;white-space:nowrap;' }));
            tr.appendChild(el('td', p.name));
            tr.appendChild(el('td', p.technology || 'Any'));
            var sp = el('td', null, { style: 'white-space:nowrap;' }); sp.appendChild(el('span', p.speed_tier || '-'));
            if (p.download_mbps || p.upload_mbps) { sp.appendChild(el('div', '↓' + (p.download_mbps || '?') + ' / ↑' + (p.upload_mbps || '?') + ' Mbps', { 'class': 'dd-mt__muted', style: 'font-size:11px;' })); }
            tr.appendChild(sp);
            tr.appendChild(el('td', mapLabel(p.mapping), { style: 'white-space:nowrap;' }));
            tr.appendChild(el('td', p.halo_item_id ? (p.halo_item_name || ('Item #' + p.halo_item_id)) : 'Not linked', p.halo_item_id ? {} : { 'class': 'dd-mt__muted' }));
            tr.appendChild(el('td', money(p.cost_price), { style: 'text-align:right;' }));
            tr.appendChild(el('td', money(p.sell_price), { style: 'text-align:right;' }));
            var st = el('td'); st.appendChild(el('span', p.active ? 'Active' : 'Inactive', { 'class': 'ui-badge ' + (p.active ? 'ui-badge--success' : 'ui-badge--neutral') })); tr.appendChild(st);
            var actions = el('td', null, { 'class': 'dd-mt__actions-cell' });
            var ed = el('button', 'Edit', { type: 'button', 'class': 'ui-btn ui-btn--ghost ui-btn--sm', 'aria-label': 'Edit plan ' + p.plan_id });
            ed.addEventListener('click', function () { startEdit(p, ed); });
            actions.appendChild(ed); tr.appendChild(actions);
            rows.appendChild(tr);
        });
        syncSel(list, shown);
    }
    function syncSel(list, shown) {
        list = list || filtered(); shown = shown || pageRows();
        var n = shown.filter(function (p) { return selected[p.id]; }).length;
        if (headCb) { headCb.checked = shown.length > 0 && n === shown.length; headCb.indeterminate = n > 0 && n < shown.length; }
        drawBulk(list);
    }
    ['vo-f-q', 'vo-f-tech', 'vo-f-map', 'vo-f-active'].forEach(function (id) { $(id).addEventListener(id === 'vo-f-q' ? 'input' : 'change', function () { page = 1; drawPlans(); }); });
    $('vo-page-prev').addEventListener('click', function () { page -= 1; drawPlans(); });
    $('vo-page-next').addEventListener('click', function () { page += 1; drawPlans(); });
    $('vo-bulk-all').addEventListener('click', function () { filtered().forEach(function (p) { selected[p.id] = true; }); drawPlans(); });
    $('vo-bulk-clear').addEventListener('click', function () { selected = {}; drawPlans(); });

    // edit / add dialog
    var pendingItem = null; // item chosen while adding a plan (linked once the plan is saved)
    function itemPrices(it) {
        var rec = !!it.recurring;
        var sell = rec && it.recurring_price ? it.recurring_price : it.price;
        var cost = rec && it.recurring_cost ? it.recurring_cost : it.cost;
        return { sell: sell === null || sell === undefined ? null : Number(sell).toFixed(2), cost: cost === null || cost === undefined ? null : Number(cost).toFixed(2) };
    }
    function showHelp(link, wrap, j) {
        if (wrap) { wrap.hidden = !(j && j.help_url); }
        if (link && j && j.help_url) { link.href = j.help_url; }
    }
    function resetForm() {
        editing = null; pendingItem = null;
        ['vo-p-id', 'vo-p-name', 'vo-p-speed', 'vo-p-dl', 'vo-p-ul', 'vo-p-cost', 'vo-p-sell'].forEach(function (id) { $(id).value = ''; });
        $('vo-p-tech').value = ''; $('vo-p-map').value = '';
        $('vo-p-active').checked = true;
        Array.prototype.forEach.call(scopeBox.querySelectorAll('input'), function (c) { c.checked = false; });
        $('vo-plan-delete').hidden = true;
        renderBilling(null);
        say(formMsg, ''); $('vo-plan-form-help').hidden = true;
    }
    /** Billing block: the item (saved link or pending choice) and whether the prices are Halo's or manual. */
    function renderBilling(p) {
        var item = p && p.halo_item_id ? { id: p.halo_item_id, name: p.halo_item_name || ('Item #' + p.halo_item_id), code: p.halo_item_code || '' } : (pendingItem ? { id: pendingItem.id, name: pendingItem.name, code: pendingItem.code || '' } : null);
        $('vo-p-halo-name').textContent = item ? item.name : 'Not linked';
        $('vo-p-halo-code').textContent = item ? (item.code ? 'Code ' + item.code : 'Item #' + item.id) : 'Prices are entered by hand below.';
        $('vo-p-halo-btn').textContent = item ? 'Change item' : 'Choose item';
        $('vo-p-halo-unlink').hidden = !item;
        var ro = !!item;
        $('vo-p-cost').readOnly = ro; $('vo-p-sell').readOnly = ro;
        $('vo-p-refresh').hidden = !(p && p.halo_item_id);
        $('vo-p-price-help').textContent = ro
            ? ('From HaloPSA' + (p && p.halo_prices_at_human ? ', updated ' + p.halo_prices_at_human : (pendingItem ? ' (copied when you save)' : '')) + '. Change them in HaloPSA, then refresh. Stored here so ordering and billing keep working offline.')
            : 'Copied onto each service when it is ordered. Clients only see the sell price.';
    }
    function haloLine(p) { renderBilling(p); }
    $('vo-add-plan').addEventListener('click', function (e) {
        resetForm(); $('vocus-plan-modal-title').textContent = 'Add plan'; $('vo-plan-save').textContent = 'Add plan';
        openModal('vocus-plan-modal', e.currentTarget); $('vo-p-id').focus();
    });
    function startEdit(p, opener) {
        resetForm(); editing = p.id;
        $('vo-p-id').value = p.plan_id; $('vo-p-name').value = p.name; $('vo-p-speed').value = p.speed_tier || '';
        $('vo-p-tech').value = p.technology || ''; $('vo-p-map').value = p.mapping || '';
        $('vo-p-dl').value = p.download_mbps || ''; $('vo-p-ul').value = p.upload_mbps || '';
        $('vo-p-cost').value = p.cost_price; $('vo-p-sell').value = p.sell_price; $('vo-p-active').checked = !!p.active;
        Array.prototype.forEach.call(scopeBox.querySelectorAll('input'), function (c) { c.checked = p.scopes.indexOf(c.value) !== -1; });
        $('vocus-plan-modal-title').textContent = 'Edit plan ' + p.plan_id; $('vo-plan-save').textContent = 'Save changes';
        $('vo-plan-delete').hidden = false; haloLine(p);
        openModal('vocus-plan-modal', opener); $('vo-p-name').focus();
    }
    $('vo-plan-delete').addEventListener('click', function () {
        var p = plans.filter(function (x) { return x.id === editing; })[0];
        if (!p || !window.confirm('Delete plan ' + p.plan_id + '? Existing services keep their recorded plan and prices.')) { return; }
        api('DELETE', data.urls.plan + '/' + p.id).then(function (r) {
            if (r.ok) { plans = plans.filter(function (x) { return x.id !== p.id; }); delete selected[p.id]; closeModal('vocus-plan-modal'); drawPlans(); say(planMsg, 'Plan deleted.', true); }
            else { say(formMsg, firstError(r.json, r.status)); }
        }).catch(function () { say(formMsg, 'Could not reach the server.'); });
    });
    $('vo-plan-form').addEventListener('submit', function (e) {
        e.preventDefault();
        var body = {
            plan_id: $('vo-p-id').value.trim(), name: $('vo-p-name').value.trim(), speed_tier: $('vo-p-speed').value.trim(),
            technology: $('vo-p-tech').value || null, mapping: $('vo-p-map').value || null,
            download_mbps: $('vo-p-dl').value.trim() || null, upload_mbps: $('vo-p-ul').value.trim() || null,
            cost_price: $('vo-p-cost').value.trim(), sell_price: $('vo-p-sell').value.trim(), active: $('vo-p-active').checked,
            scopes: Array.prototype.map.call(scopeBox.querySelectorAll('input:checked'), function (c) { return c.value; }),
        };
        say(formMsg, ''); $('vo-plan-form-help').hidden = true;
        var req = editing === null ? api('POST', data.urls.plans, body) : api('PUT', data.urls.plan + '/' + editing, body);
        req.then(function (r) {
            if (!r.ok) { say(formMsg, firstError(r.json, r.status)); return; }
            var saved = r.json.plan;
            plans = plans.filter(function (x) { return x.id !== saved.id; }).concat([saved]);
            var item = editing === null ? pendingItem : null;
            if (!item) { closeModal('vocus-plan-modal'); drawPlans(); say(planMsg, 'Plan ' + saved.plan_id + ' saved.', true); return; }
            editing = saved.id; drawPlans();
            return api('PUT', data.urls.plan + '/' + saved.id + '/halo-item', { halo_item_id: item.id, halo_item_hint: item.name }).then(function (r2) {
                if (!r2.ok) { pendingItem = null; renderBilling(saved); say(formMsg, 'The plan was saved but linking the HaloPSA item failed: ' + firstError(r2.json, r2.status)); showHelp($('vo-plan-form-help-link'), $('vo-plan-form-help'), r2.json); return; }
                plans = plans.map(function (x) { return x.id === r2.json.plan.id ? r2.json.plan : x; });
                closeModal('vocus-plan-modal'); drawPlans(); say(planMsg, 'Plan ' + saved.plan_id + ' saved and linked to ' + item.name + '.', true);
            });
        }).catch(function () { say(formMsg, 'Could not reach the server.'); });
    });

    // "Edit selected": one dialog, only ticked fields are applied
    var bulkItem = null, bstep = 1;
    var tickIds = { name: 'vo-b-name-on', technology: 'vo-b-tech-on', mapping: 'vo-b-map-on', halo: 'vo-b-halo-on', active: 'vo-b-active-on', refresh_prices: 'vo-b-refresh-on' };
    var tickLabel = { name: 'display name', technology: 'technology', mapping: 'mapping', halo: 'HaloPSA item', active: 'status', refresh_prices: 'prices from HaloPSA' };
    function ticked() { return Object.keys(tickIds).filter(function (k) { return $(tickIds[k]).checked; }); }
    function radio(name) { var r = document.querySelector('input[name="' + name + '"]:checked'); return r ? r.value : null; }
    function bulkSummaryParts() {
        return ticked().map(function (k) {
            if (k === 'name') { return 'display name: "' + $('vo-b-name').value.trim() + '"'; }
            if (k === 'technology') { return 'technology: ' + ($('vo-b-tech').value || 'any'); }
            if (k === 'mapping') { return 'mapping: ' + ($('vo-b-map').value ? mapLabel($('vo-b-map').value) : 'any'); }
            if (k === 'halo') { return radio('vo-b-halo-mode') === 'unlink' ? 'unlink the HaloPSA item' : 'HaloPSA item: ' + (bulkItem ? bulkItem.name : '(none chosen)'); }
            if (k === 'active') { return radio('vo-b-active') === '1' ? 'activate' : 'deactivate'; }
            return 'refresh prices from HaloPSA';
        });
    }
    function bulkSync() {
        var t = ticked(), n = selIds().length;
        Object.keys(tickIds).forEach(function (k) {
            var on = $(tickIds[k]).checked, row = $(tickIds[k]).closest('.vo-brow');
            row.classList.toggle('is-on', on);
            if (k === 'name') { $('vo-b-name').disabled = !on; }
            if (k === 'technology') { $('vo-b-tech').disabled = !on; }
            if (k === 'mapping') { $('vo-b-map').disabled = !on; }
            if (k === 'halo') { $('vo-b-halo-fs').disabled = !on; }
            if (k === 'active') { $('vo-b-active-fs').disabled = !on; }
        });
        $('vo-bulk-summary').textContent = t.length ? 'Will change: ' + t.map(function (k) { return tickLabel[k]; }).join(', ') + ' for ' + n + ' plan' + (n === 1 ? '' : 's') : 'Nothing ticked yet.';
        $('vo-bulk-review').disabled = !t.length;
    }
    function bulkStep(n) {
        bstep = n; $('vo-bulk-step1').hidden = n !== 1; $('vo-bulk-step2').hidden = n !== 2;
        $('vo-bulk-review').hidden = n !== 1; $('vo-bulk-confirm').hidden = n !== 2; $('vo-bulk-back').hidden = n !== 2; $('vo-bulk-cancel').hidden = n !== 1;
    }
    $('vo-bulk-edit').addEventListener('click', function () {
        var n = selIds().length; if (!n) { return; }
        fillSelect($('vo-b-tech'), techItems, 'Any technology'); fillSelect($('vo-b-map'), mapItems, 'Any mapping');
        $('vo-b-name').value = ''; bulkItem = null;
        Object.keys(tickIds).forEach(function (k) { $(tickIds[k]).checked = false; });
        document.querySelector('input[name="vo-b-halo-mode"][value="link"]').checked = true;
        document.querySelector('input[name="vo-b-active"][value="1"]').checked = true;
        $('vo-bulk-halo-name').textContent = 'No item chosen'; $('vo-bulk-halo-code').textContent = ''; $('vo-bulk-halo-btn').textContent = 'Choose item';
        $('vo-bulk-intro').innerHTML = 'Editing <strong>' + n + ' selected plan' + (n === 1 ? '' : 's') + '</strong>. Tick <strong>Change</strong> next to each field you want to set; unticked fields are left as they are.';
        say($('vo-bulk-msg'), ''); $('vo-bulk-help').hidden = true; bulkStep(1); bulkSync();
        openModal('vocus-bulk-modal', this);
    });
    Array.prototype.forEach.call(document.querySelectorAll('#vo-bulk-form input, #vo-bulk-form select'), function (c) { c.addEventListener('change', bulkSync); c.addEventListener('input', bulkSync); });
    $('vo-bulk-halo-btn').addEventListener('click', function () { openItemPicker('bulk', null, this); });
    $('vo-bulk-review').addEventListener('click', function () {
        var t = ticked(), n = selIds().length;
        if (t.indexOf('name') !== -1 && !$('vo-b-name').value.trim()) { say($('vo-bulk-msg'), 'Enter a display name, or untick it.'); $('vo-b-name').focus(); return; }
        if (t.indexOf('halo') !== -1 && radio('vo-b-halo-mode') === 'link' && !bulkItem) { say($('vo-bulk-msg'), 'Choose a HaloPSA item, or switch to Unlink.'); return; }
        say($('vo-bulk-msg'), '');
        var ul = $('vo-bulk-confirm-list'); ul.textContent = '';
        bulkSummaryParts().forEach(function (x) { ul.appendChild(el('li', x)); });
        $('vo-bulk-confirm-title').textContent = 'Apply to ' + n + ' plan' + (n === 1 ? '' : 's') + '? This saves immediately.';
        bulkStep(2); $('vo-bulk-confirm').focus();
    });
    $('vo-bulk-back').addEventListener('click', function () { bulkStep(1); });
    $('vo-bulk-confirm').addEventListener('click', function () {
        var btn = this; btn.disabled = true; var t = ticked(), ch = {};
        if (t.indexOf('name') !== -1) { ch.name = $('vo-b-name').value.trim(); }
        if (t.indexOf('technology') !== -1) { ch.technology = $('vo-b-tech').value; }
        if (t.indexOf('mapping') !== -1) { ch.mapping = $('vo-b-map').value; }
        if (t.indexOf('active') !== -1) { ch.active = radio('vo-b-active') === '1'; }
        if (t.indexOf('refresh_prices') !== -1) { ch.refresh_prices = true; }
        if (t.indexOf('halo') !== -1) {
            ch.halo_mode = radio('vo-b-halo-mode');
            if (ch.halo_mode === 'link') { ch.halo_item_id = bulkItem.id; ch.halo_item_hint = bulkItem.name; }
        }
        api('POST', data.urls.bulk, { ids: selIds(), changes: ch }).then(function (r) {
            btn.disabled = false;
            if (!r.ok) { bulkStep(1); say($('vo-bulk-msg'), firstError(r.json, r.status)); showHelp($('vo-bulk-help-link'), $('vo-bulk-help'), r.json); return; }
            var byId = {}; r.json.plans.forEach(function (p) { byId[p.id] = p; });
            plans = plans.map(function (p) { return byId[p.id] || p; });
            closeModal('vocus-bulk-modal'); selected = {}; drawPlans();
            say(planMsg, r.json.changed + ' of ' + r.json.plans.length + ' selected plan(s) updated.' + (ch.halo_mode ? ' Billing for their services is being re-queued in the background.' : ''), true);
        }).catch(function () { btn.disabled = false; say($('vo-bulk-msg'), 'Could not reach the server.'); });
    });
    drawPlans();

    // ---- Halo item picker (debounced server-side search, one item may serve many plans)
    var hi = { mode: 'plan', plan: null, page: 1, seq: 0, timer: null, ctrl: null, rows: [], active: -1, more: false };
    var hiList = $('hi-list'), hiStatus = $('hi-status'), hiMsg = $('hi-msg');
    function hiMoney(v) { return v === null || v === undefined ? '-' : '$' + Number(v).toFixed(2); }
    function hiDraw(append) {
        if (!append) { hiList.textContent = ''; }
        var start = append ? hiList.children.length : 0;
        hi.rows.slice(start).forEach(function (it, n) {
            var idx = start + n;
            var li = el('li', null, { role: 'option', id: 'hi-opt-' + idx, 'aria-selected': 'false', style: 'padding:8px 12px;border-bottom:1px solid var(--dd-border);cursor:pointer;' });
            var top = el('div', null, { style: 'display:flex;justify-content:space-between;gap:8px;' });
            top.appendChild(el('strong', it.name, { style: 'font-size:13px;' }));
            top.appendChild(el('span', hiMoney(it.recurring && it.recurring_price ? it.recurring_price : it.price), { style: 'font-size:13px;white-space:nowrap;' }));
            li.appendChild(top);
            var meta = [];
            if (it.code) { meta.push('Code ' + it.code); }
            if (it.group) { meta.push(it.group); }
            meta.push(it.recurring ? 'Recurring item' : 'One-off item');
            if (it.cost !== null && it.cost !== undefined) { meta.push('Cost ' + hiMoney(it.cost)); }
            if (it.inactive) { meta.push('Inactive'); }
            li.appendChild(el('div', meta.join(' - '), { style: 'font-size:12px;color:var(--dd-text-soft);' }));
            li.addEventListener('click', function () { hiPick(it); });
            hiList.appendChild(li);
        });
        $('hi-more').hidden = !hi.more;
    }
    function hiHighlight(i) {
        var opts = hiList.children;
        if (!opts.length) { return; }
        hi.active = (i + opts.length) % opts.length;
        Array.prototype.forEach.call(opts, function (o, n) {
            o.setAttribute('aria-selected', n === hi.active ? 'true' : 'false');
            o.style.background = n === hi.active ? 'var(--dd-surface-soft)' : '';
        });
        opts[hi.active].scrollIntoView({ block: 'nearest' });
        $('hi-q').setAttribute('aria-activedescendant', opts[hi.active].id);
    }
    function hiLoad(append) {
        if (!data.haloConfigured) { say(hiMsg, 'HaloPSA is not configured. Set it up in Settings → HaloPSA first.'); return; }
        if (hi.ctrl) { hi.ctrl.abort(); }
        hi.ctrl = typeof AbortController === 'function' ? new AbortController() : null;
        var seq = ++hi.seq;
        if (!append) { hi.page = 1; }
        var url = data.urls.haloItems + '?q=' + encodeURIComponent($('hi-q').value.trim()) + '&page=' + hi.page + ($('hi-inactive').checked ? '&include_inactive=1' : '');
        hiStatus.textContent = 'Searching...';
        say(hiMsg, '');
        fetch(url, { headers: { 'Accept': 'application/json' }, signal: hi.ctrl ? hi.ctrl.signal : undefined })
            .then(function (r) { return r.json().catch(function () { return {}; }).then(function (j) { return { ok: r.ok, status: r.status, json: j }; }); })
            .then(function (r) {
                if (seq !== hi.seq) { return; }
                if (!r.ok) { hiStatus.textContent = ''; say(hiMsg, firstError(r.json, r.status)); return; }
                hi.rows = append ? hi.rows.concat(r.json.items) : r.json.items;
                hi.more = !!r.json.has_more;
                hiDraw(append);
                hiStatus.textContent = hi.rows.length ? (hi.rows.length + ' of ' + r.json.total + ' items') : 'No items match.';
                if (!append) { hi.active = -1; }
            })
            .catch(function (e) { if (e && e.name === 'AbortError') { return; } if (seq === hi.seq) { hiStatus.textContent = ''; say(hiMsg, 'Could not reach the server.'); } });
    }
    function openItemPicker(mode, plan, opener) {
        hi.mode = mode; hi.plan = plan; hi.rows = []; hiList.textContent = ''; $('hi-q').value = ''; say(hiMsg, ''); $('hi-help').hidden = true;
        var cur = mode === 'plan' ? plan : null;
        $('hi-plan').textContent = mode === 'bulk' ? 'Choose the item every selected plan will bill as.' : (plan ? 'Plan ' + plan.plan_id + ' - ' + plan.name + '. ' : '') + 'Several plans (and technologies) can use the same item.';
        $('hi-current').textContent = cur && cur.halo_item_id ? 'Currently linked: ' + (cur.halo_item_name || ('Item #' + cur.halo_item_id)) : '';
        openModal('halo-item-modal', opener || null);
        hiLoad(false);
        setTimeout(function () { $('hi-q').focus(); }, 0);
    }
    function applyPlan(saved) {
        plans = plans.map(function (x) { return x.id === saved.id ? saved : x; });
        drawPlans();
        if (editing === saved.id) { renderBilling(saved); $('vo-p-cost').value = saved.cost_price; $('vo-p-sell').value = saved.sell_price; }
    }
    function hiSave(id, hint, doneText) {
        api('PUT', data.urls.plan + '/' + hi.plan.id + '/halo-item', { halo_item_id: id, halo_item_hint: hint || null }).then(function (r) {
            if (!r.ok) { say(hiMsg, firstError(r.json, r.status)); showHelp($('hi-help-link'), $('hi-help'), r.json); return; }
            applyPlan(r.json.plan);
            closeModal('halo-item-modal');
            say(planMsg, doneText + (r.json.queued_services ? ' ' + r.json.queued_services + ' service(s) queued for a Halo update.' : ''), true);
        }).catch(function () { say(hiMsg, 'Could not reach the server.'); });
    }
    $('vo-p-halo-btn').addEventListener('click', function () {
        var p = plans.filter(function (x) { return x.id === editing; })[0];
        openItemPicker(p ? 'plan' : 'pending', p || null, this);
    });
    $('vo-p-halo-unlink').addEventListener('click', function () {
        var p = plans.filter(function (x) { return x.id === editing; })[0];
        if (!p) { pendingItem = null; $('vo-p-cost').value = ''; $('vo-p-sell').value = ''; renderBilling(null); return; }
        api('PUT', data.urls.plan + '/' + p.id + '/halo-item', { halo_item_id: null }).then(function (r) {
            if (!r.ok) { say(formMsg, firstError(r.json, r.status)); return; }
            applyPlan(r.json.plan); say(planMsg, 'Halo item unlinked. Prices are now edited by hand.', true);
        }).catch(function () { say(formMsg, 'Could not reach the server.'); });
    });
    $('vo-p-refresh').addEventListener('click', function () {
        var btn = this, p = plans.filter(function (x) { return x.id === editing; })[0]; if (!p) { return; }
        btn.disabled = true; say(formMsg, '');
        api('POST', data.urls.plan + '/' + p.id + '/halo-prices').then(function (r) {
            btn.disabled = false;
            if (!r.ok) { say(formMsg, firstError(r.json, r.status)); showHelp($('vo-plan-form-help-link'), $('vo-plan-form-help'), r.json); return; }
            applyPlan(r.json.plan); say(formMsg, r.json.updated ? 'Prices refreshed from HaloPSA.' : 'Prices are already up to date.', true);
        }).catch(function () { btn.disabled = false; say(formMsg, 'Could not reach the server.'); });
    });
    function hiPick(it) {
        if (hi.mode === 'plan') { hiSave(it.id, it.name, 'Plan linked to Halo item "' + it.name + '". Cost and sell price copied from HaloPSA.'); return; }
        if (hi.mode === 'bulk') { bulkItem = it; $('vo-bulk-halo-name').textContent = it.name; $('vo-bulk-halo-code').textContent = it.code ? 'Code ' + it.code : 'Item #' + it.id; $('vo-bulk-halo-btn').textContent = 'Change item'; bulkSync(); closeModal('halo-item-modal'); return; }
        pendingItem = it; var pr = itemPrices(it);
        if (pr.cost !== null) { $('vo-p-cost').value = pr.cost; } if (pr.sell !== null) { $('vo-p-sell').value = pr.sell; }
        renderBilling(null); closeModal('halo-item-modal');
    }
    $('hi-q').addEventListener('input', function () { clearTimeout(hi.timer); hi.timer = setTimeout(function () { hiLoad(false); }, 250); });
    $('hi-inactive').addEventListener('change', function () { hiLoad(false); });
    $('hi-more').addEventListener('click', function () { hi.page += 1; hiLoad(true); });
    $('hi-q').addEventListener('keydown', function (e) {
        if (e.key === 'ArrowDown') { e.preventDefault(); hiHighlight(hi.active + 1); }
        else if (e.key === 'ArrowUp') { e.preventDefault(); hiHighlight(hi.active - 1); }
        else if (e.key === 'Enter') { e.preventDefault(); if (hi.rows[hi.active]) { hiPick(hi.rows[hi.active]); } }
    });

    // ---- named tiers
    var tierBox = $('vo-tiers'), tierMsg = $('vo-tier-msg');
    Object.keys(data.tiers).forEach(function (name, i) {
        var t = data.tiers[name];
        var wrap = el('div', null, { style: 'display:flex;align-items:flex-end;gap:6px;' });
        var lab = el('div', null, { style: 'flex:1;min-width:110px;' });
        lab.appendChild(el('span', name, { style: 'display:block;font-size:12px;font-weight:500;color:var(--dd-text-soft);margin-bottom:4px;' }));
        var d = el('input', null, { 'class': 'dd-input', style: 'width:80px;', inputmode: 'numeric', 'data-tier': name, 'data-dir': 'download', 'aria-label': name + ' download Mbps', placeholder: 'down' });
        var u = el('input', null, { 'class': 'dd-input', style: 'width:80px;', inputmode: 'numeric', 'data-tier': name, 'data-dir': 'upload', 'aria-label': name + ' upload Mbps', placeholder: 'up' });
        d.value = t.download || ''; u.value = t.upload || '';
        wrap.appendChild(lab); wrap.appendChild(d); wrap.appendChild(u);
        tierBox.appendChild(wrap);
    });
    $('vo-tier-save').addEventListener('click', function () {
        var body = { tiers: {} };
        Array.prototype.forEach.call(tierBox.querySelectorAll('input'), function (inp) {
            var n = inp.getAttribute('data-tier');
            body.tiers[n] = body.tiers[n] || {};
            body.tiers[n][inp.getAttribute('data-dir')] = inp.value.trim();
        });
        api('PUT', data.urls.tiers, body).then(function (r) {
            say(tierMsg, r.ok ? 'Tier speeds saved.' : firstError(r.json, r.status), r.ok);
        }).catch(function () { say(tierMsg, 'Could not reach the server.'); });
    });

    // ---- sheet import (preview, then apply)
    var imp = { token: null }, impMsg = $('vo-import-msg');
    function impReset() { imp.token = null; $('vo-import-result').hidden = true; $('vo-import-file').value = ''; }
    $('vo-import-open').addEventListener('click', function () {
        var box = $('vo-import'); box.hidden = !box.hidden;
        if (!box.hidden) { $('vo-import-only').checked = data.mapping === 'DEFAULT_MAP'; $('vo-import-file').focus(); }
    });
    $('vo-import-cancel').addEventListener('click', function () { impReset(); say(impMsg, ''); });
    function upload(url, form) {
        return fetch(url, { method: 'POST', headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf }, body: form })
            .then(function (r) { return r.json().catch(function () { return {}; }).then(function (j) { return { ok: r.ok, status: r.status, json: j }; }); });
    }
    function showPreview(j) {
        imp.token = j.token;
        var c = j.counts;
        $('vo-import-counts').textContent = j.total_rows + ' rows in the sheet: ' + c['new'] + ' new, ' + c.updated + ' updated, ' + c.unchanged + ' unchanged' + (c.skipped ? ', ' + c.skipped + ' skipped (other mapping)' : '') + '.';
        var body = $('vo-import-sample'); body.textContent = '';
        [['new', 'New'], ['updated', 'Updated']].forEach(function (g) {
            (j.sample[g[0]] || []).forEach(function (r) {
                var tr = el('tr');
                [g[1], r.plan_id, r.technology, mapLabel(r.mapping), r.speed_tier || '-', (r.download || r.upload) ? ((r.download || '?') + ' / ' + (r.upload || '?')) : 'unknown'].forEach(function (v, i) { tr.appendChild(el('td', v, i === 1 ? { style: 'font-family:monospace;' } : {})); });
                body.appendChild(tr);
            });
        });
        if (!body.children.length) { var tr0 = el('tr'); tr0.appendChild(el('td', 'Nothing to add or change.', { colspan: '6', style: 'color:var(--dd-text-soft);' })); body.appendChild(tr0); }
        var w = $('vo-import-warnings'); w.textContent = '';
        (j.warnings || []).slice(0, 10).forEach(function (m) { w.appendChild(el('li', m)); });
        if ((j.warnings || []).length > 10) { w.appendChild(el('li', '... and ' + (j.warnings.length - 10) + ' more.')); }
        $('vo-import-apply').disabled = (c['new'] + c.updated) === 0;
        $('vo-import-result').hidden = false;
    }
    function previewImport() {
        var form = new FormData(), f = $('vo-import-file').files[0];
        if (f) { form.append('file', f); } else if (imp.token) { form.append('token', imp.token); } else { say(impMsg, 'Choose an .xlsx or .csv sheet first.'); return; }
        form.append('only_mapping', $('vo-import-only').checked ? '1' : '0');
        say(impMsg, 'Reading the sheet...', true);
        upload(data.urls.importPreview, form).then(function (r) {
            if (!r.ok) { $('vo-import-result').hidden = true; say(impMsg, firstError(r.json, r.status)); return; }
            say(impMsg, ''); showPreview(r.json);
            $('vo-import-file').value = ''; // later option changes re-preview from the cached rows
        }).catch(function () { say(impMsg, 'Could not reach the server.'); });
    }
    $('vo-import-preview').addEventListener('click', previewImport);
    $('vo-import-only').addEventListener('change', function () { if (imp.token) { previewImport(); } });
    $('vo-import-apply').addEventListener('click', function () {
        if (!imp.token) { return; }
        api('POST', data.urls.importApply, { token: imp.token, only_mapping: $('vo-import-only').checked }).then(function (r) {
            if (!r.ok) { say(impMsg, firstError(r.json, r.status)); return; }
            plans = r.json.plans; drawPlans(); impReset();
            var c = r.json.counts;
            say(impMsg, 'Import applied: ' + c['new'] + ' added (inactive, $0.00: set prices and activate them), ' + c.updated + ' updated, ' + c.unchanged + ' unchanged.', true);
        }).catch(function () { say(impMsg, 'Could not reach the server.'); });
    });
})();
</script>
