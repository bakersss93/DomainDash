@php
    use App\Models\BarracudaAccount;
    use App\Models\BarracudaEgdAccount;
    $filter = in_array(request('filter'), ['all', 'unmapped', 'mapped'], true) ? request('filter') : 'all';
    $q = trim((string) request('q', ''));
    $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q).'%';

    $query = BarracudaAccount::query()->with('client:id,business_name')->orderBy('name');
    if ($filter === 'mapped') { $query->whereNotNull('client_id'); } elseif ($filter === 'unmapped') { $query->whereNull('client_id'); }
    if ($q !== '') { $query->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('account_id', 'like', $like)); }
    $accounts = $query->paginate(50, ['*'], 'page')->appends(['tab' => 'accounts', 'filter' => $filter, 'q' => $q]);

    $total = BarracudaAccount::count();
    $mappedCount = BarracudaAccount::whereNotNull('client_id')->count();
    $allClients = \App\Models\Client::query()->orderBy('business_name')->get(['id', 'business_name']);
    $unmappedClients = $allClients->whereNotIn('id', BarracudaAccount::whereNotNull('client_id')->pluck('client_id'))->values();
    $suggester = app(\App\Services\Barracuda\BarracudaSuggester::class);

    $egdOn = \App\Services\Barracuda\BarracudaSettings::egdConfigured();
    $egdAccounts = $egdOn ? BarracudaEgdAccount::query()->with('client:id,business_name')->orderBy('name')->limit(200)->get() : collect();
    $egdUnmapped = $allClients->whereNotIn('id', BarracudaEgdAccount::whereNotNull('client_id')->pluck('client_id'))->values();
@endphp
@if (session('barracuda_error'))
    <x-ui.alert variant="danger" title="Barracuda">{{ session('barracuda_error') }} <x-ui.error-help /></x-ui.alert>
@endif

<div class="dd-set-actions dd-set-actions--start dd-set-actions--mb">
    <x-ui.help-link article="integrations/barracuda-connection" variant="primary" />
</div>

<x-ui.setup-steps title="How mapping works" summary="Show how mapping works" :open="$mappedCount === 0">
    <li><strong>Sync now</strong> reads your Barracuda child accounts (needs the Connection tab to be saved and tested).</li>
    <li>For each unmapped account DomainDash shows a <strong>Suggested</strong> client with a similar name. Suggestions are never applied automatically.</li>
    <li>Select <strong>Confirm suggestion</strong>, or type a client and select <strong>Map</strong> (<strong>Change</strong> if one is already set). <strong>Clear</strong> removes a mapping.</li>
    <li>One Barracuda account maps to one client. Only mapped accounts are read and shown, and the client's users only ever see their own account.</li>
    <li>Changes are written to the audit log. An account that drops out of Barracuda's list is flagged <strong>Not in last sync</strong>; its mapping is kept.</li>
</x-ui.setup-steps>

<x-ui.card title="Barracuda accounts" :description="$total.' accounts synced, '.$mappedCount.' mapped to a DomainDash client.'">
    <x-slot name="actions">
        <form method="POST" action="{{ route('admin.barracuda.settings.sync') }}">@csrf
            <x-ui.button type="submit" :disabled="! \App\Services\Barracuda\BarracudaSettings::configured()">Sync now</x-ui.button>
        </form>
    </x-slot>
    <form method="GET" action="{{ route('admin.settings.area', 'barracuda') }}" class="dd-set-actions dd-set-actions--start dd-set-actions--mb">
        <input type="hidden" name="tab" value="accounts">
        <input type="search" name="q" value="{{ $q }}" class="ui-input ui-input--search" placeholder="Search name or account ID" aria-label="Search Barracuda accounts">
        <select name="filter" class="ui-input ui-input--select" aria-label="Filter">
            @foreach (['all' => 'All accounts', 'unmapped' => 'Not mapped', 'mapped' => 'Mapped'] as $v => $l)
                <option value="{{ $v }}" @selected($filter === $v)>{{ $l }}</option>
            @endforeach
        </select>
        <x-ui.button type="submit" variant="secondary">Filter</x-ui.button>
    </form>

    @if ($total === 0)
        <x-ui.empty-state title="No Barracuda accounts yet" text="Configure the connection, then use Sync now." />
    @else
        <datalist id="barracuda-clients-one">
            @foreach ($allClients as $c)<option value="{{ $c->business_name }} (#{{ $c->id }})"></option>@endforeach
        </datalist>
        <x-ui.table>
            <thead><tr><th>Barracuda account</th><th>DomainDash client</th><th>Action</th></tr></thead>
            <tbody>
                @forelse ($accounts as $a)
                    @include('admin.settings.tabs.barracuda._account-row', ['a' => $a, 'kind' => 'one'])
                @empty
                    <x-ui.table-empty :colspan="3">No accounts match.</x-ui.table-empty>
                @endforelse
            </tbody>
        </x-ui.table>
        <div class="ui-pagination">{{ $accounts->links() }}</div>
    @endif
</x-ui.card>

@if ($egdOn)
    <x-ui.card title="Email Gateway Defense accounts (beta API)" description="Accounts with the same ID as a mapped BarracudaONE account are used automatically. Map an account here only when the IDs differ.">
        @if ($egdAccounts->isEmpty())
            <x-ui.empty-state title="No Email Gateway Defense accounts yet" text="Use Sync now on this page once the API settings are saved." />
        @else
            <datalist id="barracuda-clients-egd">
                @foreach ($egdUnmapped as $c)<option value="{{ $c->business_name }} (#{{ $c->id }})"></option>@endforeach
            </datalist>
            <x-ui.table>
                <thead><tr><th>Email Gateway Defense account</th><th>DomainDash client</th><th>Action</th></tr></thead>
                <tbody>
                    @foreach ($egdAccounts as $a)
                        @include('admin.settings.tabs.barracuda._account-row', ['a' => $a, 'kind' => 'egd', 'unmappedClients' => $egdUnmapped])
                    @endforeach
                </tbody>
            </x-ui.table>
        @endif
    </x-ui.card>
@endif

<div id="barracuda-toast" role="status" aria-live="polite" class="ui-alert ui-toast"></div>
<script>
(function () {
    const token = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const toast = document.getElementById('barracuda-toast');
    let timer = null;
    function say(text, ok) {
        toast.textContent = text;
        toast.className = 'ui-alert ui-toast ' + (ok ? 'ui-alert--success' : 'ui-alert--danger');
        toast.style.display = 'block';
        clearTimeout(timer);
        timer = setTimeout(function () { toast.style.display = 'none'; }, 5000);
    }
    document.addEventListener('submit', async function (e) {
        const form = e.target.closest('form[data-barracuda-ajax]');
        if (!form) return;
        e.preventDefault();
        if (form.dataset.confirm && !window.confirm(form.dataset.confirm)) return;
        const kind = form.closest('tr')?.dataset.barracudaRow?.split('-')[0] || 'one';
        const body = new FormData(form);
        document.querySelectorAll('[data-barracuda-row^="' + kind + '-"]').forEach(function (tr) { body.append('rows[]', tr.dataset.rowId); });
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
                const tr = document.querySelector('[data-barracuda-row="' + data.kind + '-' + id + '"]');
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
