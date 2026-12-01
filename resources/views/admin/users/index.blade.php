@extends('layouts.app')

@section('content')
    <div class="ui-page">
        <x-ui.page-header title="Users" subtitle="Staff are your own team. Clients are the people who sign in to see their organisation's services.">
            <x-slot name="actions">
                <x-ui.button :href="route('admin.users.create', ['type' => $tab === 'clients' ? 'client' : 'staff'])" variant="primary">
                    <x-ui.icon name="plus" :size="16" /> {{ $tab === 'clients' ? 'New client user' : 'New staff user' }}
                </x-ui.button>
            </x-slot>
        </x-ui.page-header>

        <style>
            .dd-users-tabs a.dd-tabs__tab { text-decoration: none; display: inline-flex; align-items: center; gap: .5rem; }
            .dd-users-tabs .dd-tab-count { font-size: var(--dd-text-xs); font-weight: 600; padding: 0 .5rem; min-width: 1.5rem; text-align: center; border-radius: 999px; background: var(--dd-surface-muted); color: var(--dd-text-soft); }
            .dd-users-tabs [aria-selected='true'] .dd-tab-count { background: var(--dd-accent); color: var(--dd-accent-contrast, #fff); }
            .dd-users-filter { display: flex; flex-wrap: wrap; gap: .5rem; align-items: end; }
        </style>
        <nav class="dd-tabs dd-users-tabs" aria-label="User type">
            <a class="dd-tabs__tab" href="{{ route('admin.users', ['tab' => 'staff']) }}" aria-selected="{{ $tab === 'staff' ? 'true' : 'false' }}" @if ($tab === 'staff') aria-current="page" @endif>Staff <span class="dd-tab-count">{{ $counts['staff'] }}</span></a>
            <a class="dd-tabs__tab" href="{{ route('admin.users', ['tab' => 'clients']) }}" aria-selected="{{ $tab === 'clients' ? 'true' : 'false' }}" @if ($tab === 'clients') aria-current="page" @endif>Clients <span class="dd-tab-count">{{ $counts['clients'] }}</span></a>
        </nav>

        <div class="ui-toolbar">
            <form method="GET" action="{{ route('admin.users') }}" class="dd-users-filter">
                <input type="hidden" name="tab" value="{{ $tab }}">
                <div>
                    <label for="q">Search</label>
                    <input type="search" name="q" id="q" class="ui-input" value="{{ request('q') }}" placeholder="{{ $tab === 'clients' ? 'Name, email or organisation' : 'Name or email' }}">
                </div>
                <div>
                    <label for="role">Filter by role</label>
                    <div class="role-filter-wrapper">
                        <select name="role" id="role" class="role-filter-select" onchange="this.form.submit()">
                            <option value="">All roles</option>
                            @foreach ($roles as $r)
                                <option value="{{ $r->name }}" {{ request('role') === $r->name ? 'selected' : '' }}>{{ $r->name }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
                <x-ui.button type="submit" variant="secondary">Search</x-ui.button>
                @if (request('q') || request('role'))
                    <x-ui.button :href="route('admin.users', ['tab' => $tab])" variant="secondary">Clear</x-ui.button>
                @endif
            </form>
        </div>

        <x-ui.card :flush="true">
            <x-ui.table>
                <thead>
                <tr>
                    <th>First</th>
                    <th>Last</th>
                    <th>Email</th>
                    <th>Role</th>
                    @if ($tab === 'clients')<th style="white-space:normal;">Client Organisation</th>@endif
                    <th>Status</th>
                    <th>MFA</th>
                    <th style="text-align:right;">Actions</th>
                </tr>
                </thead>
                <tbody>
                @forelse($users as $user)
                    @php
                        $parts = explode(' ', $user->name ?? '', 2);
                        $first = $parts[0] ?? '';
                        $last  = $parts[1] ?? '';
                    @endphp
                    <tr>
                        <td>{{ $first }}</td>
                        <td>{{ $last }}</td>
                        <td>{{ $user->email }}@if ($tab === 'staff' && $user->clients->isNotEmpty()) <x-ui.badge variant="warning" title="This staff account still has client organisation links. Open Edit to remove them.">Org links</x-ui.badge>@endif</td>
                        <td>{{ $user->roles->pluck('name')->implode(', ') }}</td>
                        @if ($tab === 'clients')
                        <td>
                            {{ $user->clients->pluck('business_name')->implode(', ')
                                ?: $user->clients->pluck('name')->implode(', ')
                                ?: '—' }}
                        </td>
                        @endif
                        <td>
                            <x-ui.badge :variant="$user->is_active ? 'success' : 'neutral'">{{ $user->is_active ? 'Enabled' : 'Disabled' }}</x-ui.badge>
                        </td>
                        <td>
                            <x-ui.badge :variant="$user->two_factor_confirmed_at ? 'success' : 'warning'" :title="'MFA policy: '.ucfirst($user->mfa_preference ?? 'enabled')">{{ $user->two_factor_confirmed_at ? 'Configured' : 'Not configured' }}</x-ui.badge>
                        </td>
                        <td>
                            <div class="flex flex-nowrap items-center justify-end gap-1.5">
                                {{-- Password screen --}}
                                <x-ui.icon-button icon="key" label="Password / reset options" :href="route('admin.users.edit', ['user' => $user, 'password' => 1])" />

                                {{-- Reset MFA --}}
                                <form method="POST"
                                      action="{{ route('admin.users.mfa.reset', $user) }}"
                                      onsubmit="return confirm('Reset MFA for this user? They will need to re-enrol.');">
                                    @csrf
                                    <x-ui.icon-button icon="shield" label="Reset MFA" type="submit" />
                                </form>

                                {{-- Edit user --}}
                                <x-ui.icon-button icon="cog" label="Edit user" :href="route('admin.users.edit', $user)" />

                                {{-- Impersonate --}}
                                <form method="POST"
                                      action="{{ route('admin.users.impersonate', $user) }}">
                                    @csrf
                                    <x-ui.icon-button icon="user" label="Impersonate user" type="submit" />
                                </form>

                                {{-- Delete user --}}
                                <form method="POST"
                                      action="{{ route('admin.users.destroy', $user) }}"
                                      onsubmit="return confirm('Delete this user account permanently?');">
                                    @csrf
                                    @method('DELETE')
                                    <x-ui.icon-button icon="trash" label="Delete user" variant="danger" type="submit" />
                                </form>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="8" style="text-align:center;color:var(--dd-text-soft);">No {{ $tab === 'clients' ? 'client' : 'staff' }} users{{ request('q') || request('role') ? ' match this search' : ' yet' }}.</td></tr>
                @endforelse
                </tbody>
            </x-ui.table>

            @if ($users->hasPages())
                <div class="px-4 py-3">{{ $users->links() }}</div>
            @endif
        </x-ui.card>
    </div>
@endsection
