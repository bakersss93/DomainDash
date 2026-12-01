{{-- Users x licences. $users (filtered), $subscriptions, $names, $searchUrl (form action), $q, $filter. --}}
@php
    $held = $users->flatMap(fn ($u) => (array) $u->sku_ids)->unique();
    $columns = $subscriptions->filter(fn ($s) => $held->contains($s->sku_id))->values();
    $unknown = $held->diff($subscriptions->pluck('sku_id'))->values();
@endphp
<form method="GET" action="{{ $searchUrl }}" class="ui-toolbar" style="margin-bottom:12px;">
    @foreach ($extraQuery ?? [] as $k => $v)<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endforeach
    <label for="m365-q" class="sr-only">Search users</label>
    <input id="m365-q" type="search" name="q" value="{{ $q }}" class="dd-input" style="flex:0 1 18rem;" placeholder="Search name or sign-in name" maxlength="100">
    <label for="m365-filter" class="sr-only">Filter users</label>
    <select id="m365-filter" name="filter" class="dd-input" style="flex:0 1 16rem;">
        <option value="">All licensed users</option>
        <option value="disabled" @selected($filter === 'disabled')>Disabled accounts still licensed</option>
        <option value="multiple" @selected($filter === 'multiple')>More than one licence</option>
    </select>
    <x-ui.button type="submit" variant="secondary">Filter</x-ui.button>
</form>
<x-ui.table :compact="true">
    <thead>
        <tr>
            <th>User</th>
            <th>Account</th>
            @foreach ($columns as $c)<th style="text-align:center;" title="{{ $c->sku_part_number }}">{{ $c->displayName() }}</th>@endforeach
            @if ($unknown->isNotEmpty())<th>Other licences</th>@endif
        </tr>
    </thead>
    <tbody>
        @forelse ($users as $u)
            <tr>
                <td><strong>{{ $u->display_name ?: '-' }}</strong><div class="ui-muted" style="font-size:12px;">{{ $u->user_principal_name }}</div></td>
                <td>@if ($u->account_enabled)<x-ui.badge variant="success">Enabled</x-ui.badge>@else<x-ui.badge variant="danger">Disabled</x-ui.badge>@endif</td>
                @foreach ($columns as $c)
                    <td style="text-align:center;">@if (in_array($c->sku_id, (array) $u->sku_ids, true))<span aria-label="Has {{ $c->displayName() }}" title="Has {{ $c->displayName() }}">&#10003;</span>@else<span class="ui-muted" aria-hidden="true">&middot;</span>@endif</td>
                @endforeach
                @if ($unknown->isNotEmpty())<td class="ui-muted" style="font-size:12px;">{{ collect((array) $u->sku_ids)->intersect($unknown)->count() ?: '' }}</td>@endif
            </tr>
        @empty
            <tr><td colspan="{{ 2 + $columns->count() + ($unknown->isNotEmpty() ? 1 : 0) }}" class="ui-muted" style="text-align:center;padding:2rem;">No users match.</td></tr>
        @endforelse
    </tbody>
</x-ui.table>
