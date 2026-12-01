{{-- One customer-tenant row. Rendered on the page and again (JSON) after Confirm / Map / Change / Clear so the row
     updates in place without reloading the page. Needs $t, $suggester and $unmappedClients. --}}
    @php
        $mapped = $t->client;
        $suggestion = $mapped ? null : $suggester->suggest($t, $unmappedClients);
    @endphp
    <tr data-partner-row="{{ $t->id }}">
        <td>
            <strong>{{ $t->display_name ?? 'Unnamed tenant' }}</strong>
            @if ($t->relationship_status === 'not_seen') <x-ui.badge variant="warning">Not in last sync</x-ui.badge> @endif
            <div class="dd-set-help" style="font-family:monospace;">{{ $t->tenant_id }}</div>
        </td>
        <td>{{ $t->default_domain ?? '-' }}</td>
        <td>
            @if ($mapped)
                <x-ui.badge variant="success">Mapped</x-ui.badge>
                <a href="{{ route('admin.clients.edit', $mapped) }}">{{ $mapped->business_name }}</a>
            @elseif ($suggestion)
                <x-ui.badge variant="info">Suggested</x-ui.badge>
                {{ $suggestion['client']->business_name }}
                <div class="dd-set-help">{{ $suggestion['reason'] }}</div>
            @else
                <span class="dd-set-help">No suggestion</span>
            @endif
        </td>
        <td>
            <div style="display:flex;flex-wrap:wrap;gap:6px;align-items:center;">
                @if ($suggestion)
                    <form data-partner-ajax method="POST" action="{{ route('admin.partner.map', $t) }}">@csrf
                        <input type="hidden" name="client" value="{{ $suggestion['client']->id }}">
                        <x-ui.button type="submit" size="sm">Confirm suggestion</x-ui.button>
                    </form>
                @endif
                <form data-partner-ajax method="POST" action="{{ route('admin.partner.map', $t) }}" style="display:flex;gap:6px;">@csrf
                    <input type="text" name="client" list="partner-clients" class="ui-input" style="min-width:180px;" placeholder="{{ $mapped ? 'Change client' : 'Choose client' }}" aria-label="Client for {{ $t->display_name }}" autocomplete="off">
                    <x-ui.button type="submit" variant="secondary" size="sm">{{ $mapped ? 'Change' : 'Map' }}</x-ui.button>
                </form>
                @if ($mapped)
                    <form data-partner-ajax data-confirm="Remove this mapping? The client's users will be signed out." method="POST" action="{{ route('admin.partner.clear', $t) }}">@csrf @method('DELETE')
                        <x-ui.button type="submit" variant="danger" size="sm">Clear</x-ui.button>
                    </form>
                @endif
            </div>
        </td>
    </tr>
