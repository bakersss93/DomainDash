@php
    $filter = in_array(request('filter'), ['all', 'unmapped', 'mapped'], true) ? request('filter') : 'all';
    $q = trim((string) request('q', ''));

    $query = \App\Models\PartnerCustomerTenant::query()->with('client:id,business_name,microsoft_tenant_id')->orderBy('display_name');
    if ($filter === 'mapped') {
        $query->whereHas('client');
    } elseif ($filter === 'unmapped') {
        $query->whereDoesntHave('client');
    }
    if ($q !== '') {
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q).'%';
        $query->where(fn ($w) => $w->where('display_name', 'like', $like)->orWhere('default_domain', 'like', $like)->orWhere('tenant_id', 'like', $like));
    }
    $tenants = $query->paginate(50)->appends(['tab' => 'customers', 'filter' => $filter, 'q' => $q]);

    $total = \App\Models\PartnerCustomerTenant::count();
    $mappedCount = \App\Models\PartnerCustomerTenant::whereHas('client')->count();
    $allClients = \App\Models\Client::query()->orderBy('business_name')->get(['id', 'business_name', 'microsoft_tenant_id']);
    $suggester = app(\App\Services\Microsoft\Partner\PartnerTenantSuggester::class);
    $unmappedClients = $allClients->filter(fn ($c) => trim((string) $c->microsoft_tenant_id) === '')->values();
@endphp
@if (session('partner_error'))
    <x-ui.alert variant="danger" title="Microsoft Partner">{{ session('partner_error') }} <x-ui.error-help /></x-ui.alert>
@endif

<div class="dd-set-actions" style="justify-content:flex-start;margin-bottom:12px;">
    <x-ui.help-link article="integrations/microsoft-partner-connection" variant="primary" />
</div>

<x-ui.setup-steps title="How mapping works" summary="Show how mapping works" :open="$mappedCount === 0">
    <li><strong>Sync now</strong> reads your customer tenants from Microsoft (needs the Connection tab to be saved and tested).</li>
    <li>For each unmapped tenant DomainDash shows a <strong>Suggested</strong> client, found from the tenant's default domain (matching a client's domains or email domains) or a similar name. Suggestions are never applied automatically.</li>
    <li>Select <strong>Confirm suggestion</strong>, or type a client and select <strong>Map</strong> (<strong>Change</strong> if one is already set). <strong>Clear</strong> removes a mapping.</li>
    <li>One tenant maps to one client. Mapping fills the client's <strong>Allowed Microsoft tenant ID</strong>, which keeps that client's users to their own Microsoft tenant for Sign in with Microsoft and Microsoft 365 licensing.</li>
    <li>Any change signs the client's users out straight away and is written to the audit log. A tenant that drops out of Microsoft's list is flagged <strong>Not in last sync</strong>; its mapping is kept.</li>
    <li>You can skip this tab and type a tenant ID by hand on the client's edit page instead.</li>
</x-ui.setup-steps>

<x-ui.card title="Customer tenants" :description="$total.' tenants synced, '.$mappedCount.' mapped to a DomainDash client. Mapping a tenant lets that client\'s users sign in with Microsoft from that tenant only. Changing a mapping signs the client\'s users out.'">
    <x-slot name="actions">
        <form method="POST" action="{{ route('admin.partner.sync') }}">@csrf
            <x-ui.button type="submit" :disabled="! \App\Services\Microsoft\Partner\PartnerSettings::configured()">Sync now</x-ui.button>
        </form>
    </x-slot>
    <form method="GET" action="{{ route('admin.settings.area', 'microsoft-partner') }}" class="dd-set-actions" style="justify-content:flex-start;flex-wrap:wrap;gap:8px;margin-bottom:12px;">
        <input type="hidden" name="tab" value="customers">
        <input type="search" name="q" value="{{ $q }}" class="ui-input" style="max-width:260px;" placeholder="Search name, domain or tenant ID" aria-label="Search customer tenants">
        <select name="filter" class="ui-input" style="max-width:160px;" aria-label="Filter">
            @foreach (['all' => 'All tenants', 'unmapped' => 'Not mapped', 'mapped' => 'Mapped'] as $v => $l)
                <option value="{{ $v }}" @selected($filter === $v)>{{ $l }}</option>
            @endforeach
        </select>
        <x-ui.button type="submit" variant="secondary">Filter</x-ui.button>
    </form>

    @if ($total === 0)
        <x-ui.empty-state title="No customer tenants yet" description="Configure the connection, then use Sync now." />
    @else
        <datalist id="partner-clients">
            @foreach ($allClients as $c)
                <option value="{{ $c->business_name }} (#{{ $c->id }})"></option>
            @endforeach
        </datalist>

        <x-ui.table>
            <thead>
                <tr><th>Customer tenant</th><th>Default domain</th><th>DomainDash client</th><th>Action</th></tr>
            </thead>
            <tbody>
                @forelse ($tenants as $t)
                    @include('admin.settings.tabs.microsoft-partner._tenant-row')
                @empty
                    <tr><td colspan="4" class="dd-set-help">No tenants match.</td></tr>
                @endforelse
            </tbody>
        </x-ui.table>
        <div style="margin-top:12px;">{{ $tenants->links() }}</div>
    @endif
</x-ui.card>

<div id="partner-toast" role="status" aria-live="polite" style="position:fixed;bottom:20px;right:20px;z-index:60;display:none;max-width:420px;" class="ui-alert"></div>
<script>
(function () {
    const token = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const toast = document.getElementById('partner-toast');
    let timer = null;
    function say(text, ok) {
        toast.textContent = text;
        toast.className = 'ui-alert ' + (ok ? 'ui-alert--success' : 'ui-alert--danger');
        toast.style.display = 'block';
        clearTimeout(timer);
        timer = setTimeout(function () { toast.style.display = 'none'; }, 5000);
    }
    document.addEventListener('submit', async function (e) {
        const form = e.target.closest('form[data-partner-ajax]');
        if (!form) return;
        e.preventDefault();
        if (form.dataset.confirm && !window.confirm(form.dataset.confirm)) return;
        const body = new FormData(form);
        document.querySelectorAll('[data-partner-row]').forEach(function (tr) { body.append('rows[]', tr.dataset.partnerRow); });
        const buttons = form.querySelectorAll('button');
        buttons.forEach(function (b) { b.disabled = true; });
        try {
            const res = await fetch(form.action, { method: 'POST', body: body, headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': token, 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
            const data = await res.json().catch(function () { return {}; });
            if (!res.ok || !data.ok) {
                say(data.message || 'That did not work. Reload the page and try again.', false);
                buttons.forEach(function (b) { b.disabled = false; });
                return;
            }
            Object.entries(data.rows || {}).forEach(function ([id, html]) {
                const tr = document.querySelector('[data-partner-row="' + id + '"]');
                if (!tr) return;
                const tpl = document.createElement('template');
                tpl.innerHTML = html.trim();
                if (tpl.content.firstElementChild) tr.replaceWith(tpl.content.firstElementChild);
            });
            say(data.message, true);
        } catch (err) {
            say('That did not work. Reload the page and try again.', false);
            buttons.forEach(function (b) { b.disabled = false; });
        }
    });
})();
</script>
