{{-- One Barracuda account row (BarracudaONE or Email Gateway Defense). Rendered on the page and again (JSON) after Confirm / Map / Change / Clear so the row
     updates in place. Needs $a (account), $kind ('one'|'egd'), $suggester and $unmappedClients. --}}
@php
    $mapped = $a->client;
    $suggestion = $mapped ? null : $suggester->suggest($a->name, $unmappedClients);
    $mapRoute = $kind === 'egd' ? 'admin.barracuda.egd.map' : 'admin.barracuda.map';
    $clearRoute = $kind === 'egd' ? 'admin.barracuda.egd.clear' : 'admin.barracuda.clear';
    $listId = 'barracuda-clients-'.$kind;
@endphp
<tr data-barracuda-row="{{ $kind }}-{{ $a->id }}" data-row-id="{{ $a->id }}">
    <td>
        <strong>{{ $a->name ?? 'Account '.$a->account_id }}</strong>
        @if (! $a->listed) <x-ui.badge variant="warning">Not in last sync</x-ui.badge> @endif
        <div class="dd-set-help ui-mono">{{ $a->account_id }}@if ($kind === 'egd' && $a->status) &middot; {{ $a->status }}@endif</div>
    </td>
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
        <div class="ui-cluster">
            @if ($suggestion)
                <form data-barracuda-ajax method="POST" action="{{ route($mapRoute, $a) }}">@csrf
                    <input type="hidden" name="client" value="{{ $suggestion['client']->id }}">
                    <x-ui.button type="submit" size="sm">Confirm suggestion</x-ui.button>
                </form>
            @endif
            <form data-barracuda-ajax method="POST" action="{{ route($mapRoute, $a) }}" class="ui-cluster ui-cluster--nowrap">@csrf
                <input type="text" name="client" list="{{ $listId }}" class="ui-input ui-input--grow" placeholder="{{ $mapped ? 'Change client' : 'Choose client' }}" aria-label="Client for {{ $a->name }}" autocomplete="off">
                <x-ui.button type="submit" variant="secondary" size="sm">{{ $mapped ? 'Change' : 'Map' }}</x-ui.button>
            </form>
            @if ($mapped)
                <form data-barracuda-ajax data-confirm="Remove this mapping? The client loses access to this Barracuda data." method="POST" action="{{ route($clearRoute, $a) }}">@csrf @method('DELETE')
                    <x-ui.button type="submit" variant="danger" size="sm">Clear</x-ui.button>
                </form>
            @endif
        </div>
    </td>
</tr>
