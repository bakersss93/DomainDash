@php
    use App\Services\Barracuda\BarracudaSettings;
    use App\Models\BarracudaRequest;
    $b = BarracudaSettings::all();
    $category = BarracudaSettings::ticketCategory();
    $halo = (array) \App\Models\Setting::get('halo', []);
    $mapped = collect((array) ($halo['ticket_type_mappings'] ?? []))->contains(fn ($m) => is_array($m) && (int) ($m['halo_ticket_type_id'] ?? 0) > 0 && strcasecmp(trim((string) ($m['service_category'] ?? '')), $category) === 0);
    $perms = \App\Services\Barracuda\BarracudaRequests::PERMISSIONS;
@endphp
<div class="dd-set-actions dd-set-actions--start dd-set-actions--mb">
    <x-ui.help-link article="integrations/barracuda-connection" variant="primary" />
</div>

<x-ui.card title="How requests work" description="Barracuda's API is read-only, so releasing a message, changing allow and block lists or changing filter policy cannot be done from here. Customers raise a request instead, which becomes a HaloPSA ticket for your team.">
    <ul class="ui-stack" style="margin:0;padding-left:1.1rem;">
        <li>Which customer can use which request is controlled by <strong>permissions</strong> on the Roles &amp; Permissions page (all four are <strong>off</strong> for the Customer role by default).</li>
        <li>Below you can switch a request type off for everyone.</li>
        <li>The ticket type comes from <strong>Settings &gt; HaloPSA &gt; Tickets</strong>: add a mapping whose service category is the one below.</li>
    </ul>
</x-ui.card>

<form method="POST" action="{{ route('admin.barracuda.settings.requests') }}">
    @csrf
    <x-ui.card title="Request types and ticket category">
        <div class="dd-set-form">
            <x-settings.input label="Ticket service category" name="ticket_category" :value="$b['ticket_category']" :wide="true" help="The HaloPSA ticket type mapping with this service category is used. Default: {{ BarracudaSettings::DEFAULT_TICKET_CATEGORY }}." />
            @foreach (BarracudaRequest::TYPES as $type => $label)
                <x-settings.check :label="$label" :name="'requests['.$type.']'" :checked="$b['requests'][$type] ?? false" :help="'Permission: '.$perms[$type]" />
            @endforeach
        </div>
        <x-slot name="footer">
            <span class="ui-card__hint">
                @if ($mapped)
                    A HaloPSA ticket type is mapped for "{{ $category }}".
                @else
                    No HaloPSA ticket type is mapped for "{{ $category }}" yet: requests will tell customers to contact you directly until you add one under Settings &gt; HaloPSA &gt; Tickets.
                @endif
            </span>
            <x-ui.button type="submit">Save request settings</x-ui.button>
        </x-slot>
    </x-ui.card>
</form>
