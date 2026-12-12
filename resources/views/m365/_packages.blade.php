{{-- Licence packages table. Staff pass $billing (per sku) and $canBilling; customers never do. --}}
@php
    $showBilling = ! empty($canBilling);
    $healthVariant = ['enabled' => 'success', 'warning' => 'warning', 'suspended' => 'danger'];
@endphp
<x-ui.table>
    <thead>
        <tr>
            <th>Package</th>
            <th>Status</th>
            <th class="is-numeric">Purchased</th>
            <th class="is-numeric">Assigned</th>
            <th class="is-numeric">Available</th>
            @if ($showBilling)
                <th class="is-numeric">Billed in HaloPSA</th>
                <th>Billing</th>
            @endif
        </tr>
    </thead>
    <tbody>
        @forelse ($subscriptions as $s)
            @php
                $health = $s->health();
                $cmp = $showBilling ? ($billing[$s->sku_id] ?? null) : null;
                $link = $showBilling ? ($links[$s->sku_id] ?? null) : null;
            @endphp
            <tr>
                <td>
                    <strong>{{ $s->displayName() }}</strong>
                    <div class="ui-muted" style="font-size:12px;font-family:monospace;">{{ $s->sku_part_number }}</div>
                </td>
                <td>
                    <x-ui.badge :variant="$healthVariant[$health] ?? 'neutral'">{{ ucfirst($health) }}</x-ui.badge>
                    @if ($s->prepaid_suspended > 0)<div class="ui-muted" style="font-size:12px;">{{ $s->prepaid_suspended }} suspended</div>@endif
                    @if ($s->prepaid_warning > 0)<div class="ui-muted" style="font-size:12px;">{{ $s->prepaid_warning }} in warning (expiring)</div>@endif
                </td>
                @if ($s->isPool())
                    <td colspan="3" class="is-numeric ui-muted">Free or trial pool ({{ number_format($s->total()) }} seats), {{ number_format($s->assigned()) }} assigned</td>
                @else
                    <td class="is-numeric">{{ number_format($s->total()) }}</td>
                    <td class="is-numeric">{{ number_format($s->assigned()) }}@if ($s->assigned() > $s->total()) <x-ui.badge variant="danger" :dot="false">over</x-ui.badge>@endif</td>
                    <td class="is-numeric">{{ number_format($s->available()) }}</td>
                @endif
                @if ($showBilling)
                    <td class="is-numeric">
                        @if ($cmp && $cmp['billed'] !== null) {{ number_format($cmp['billed']) }} @else <span class="ui-muted">-</span> @endif
                    </td>
                    <td style="min-width:16rem;">
                        @if ($s->isPool() || $s->total() === 0)
                            <span class="ui-muted">Not billed</span>
                        @elseif ($link)
                            @switch($cmp['status'])
                                @case('match') <x-ui.badge variant="success">Matches purchased</x-ui.badge> @break
                                @case('mismatch') <x-ui.badge variant="danger">Billed {{ $cmp['billed'] }} vs purchased {{ $cmp['purchased'] }}</x-ui.badge> @break
                                @default <x-ui.badge variant="neutral">Not read yet</x-ui.badge>
                            @endswitch
                            @if (($cmp['assigned_over_billed'] ?? false)) <x-ui.badge variant="warning">Assigned {{ $cmp['assigned'] }} is above billed</x-ui.badge>@endif
                            <div class="ui-muted" style="font-size:12px;">{{ $link->halo_recurring_invoice_name }}: {{ $link->halo_line_label }}</div>
                            @if ($link->billing_error)<div style="font-size:12px;color:var(--dd-danger-text);">{{ $link->billing_error }}</div>@endif
                            <div class="flex flex-wrap items-center gap-2" style="margin-top:0.375rem;">
                                @if ($cmp['status'] === 'mismatch')
                                    <form method="POST" action="{{ route('admin.m365.billing.push', [$client, $s->sku_id]) }}"
                                          onsubmit="return confirm('Update the HaloPSA recurring invoice line to {{ (int) $s->total() }} licences? This changes what the client is billed on its next invoice.');">
                                        @csrf <input type="hidden" name="confirm" value="1">
                                        <x-ui.button type="submit" size="sm" variant="secondary">Set HaloPSA to {{ $s->total() }}</x-ui.button>
                                    </form>
                                @endif
                                <form method="POST" action="{{ route('admin.m365.billing.unlink', [$client, $s->sku_id]) }}" onsubmit="return confirm('Remove this billing link?');">
                                    @csrf @method('DELETE')
                                    <x-ui.button type="submit" size="sm" variant="ghost">Unlink</x-ui.button>
                                </form>
                            </div>
                        @else
                            <x-ui.badge variant="neutral">Not linked</x-ui.badge>
                            @if (! $haloProblem)
                                <x-ui.button size="sm" variant="secondary" data-m365-link="{{ $s->sku_id }}" data-name="{{ $s->displayName() }}">Link to HaloPSA</x-ui.button>
                            @endif
                        @endif
                    </td>
                @endif
            </tr>
        @empty
            <tr><td colspan="{{ $showBilling ? 7 : 5 }}" class="ui-muted" style="text-align:center;padding:2rem;">No licence packages have been read yet.</td></tr>
        @endforelse
    </tbody>
</x-ui.table>
