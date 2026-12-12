{{-- Needs $data['products']. --}}
<x-ui.table>
    <thead><tr><th>Product</th><th>Category</th><th>Health</th><th>Serial</th><th>Updated</th></tr></thead>
    <tbody>
        @forelse ($data['products'] as $p)
            @php [$stateLabel, $stateVariant] = $p->stateLabel(); @endphp
            <tr>
                <td><strong>{{ $p->name() }}</strong>@if ($p->is_trial) <x-ui.badge variant="info">Trial</x-ui.badge>@endif</td>
                <td>{{ $p->categoryLabel() ?? '-' }}</td>
                <td><x-ui.badge :variant="$stateVariant">{{ $stateLabel }}</x-ui.badge></td>
                <td class="ui-mono">{{ $p->serial ?? '-' }}</td>
                <td>{{ $p->last_updated?->diffForHumans() ?? '-' }}</td>
            </tr>
        @empty
            <x-ui.table-empty :colspan="5">No products have been read for this account yet.</x-ui.table-empty>
        @endforelse
    </tbody>
</x-ui.table>
