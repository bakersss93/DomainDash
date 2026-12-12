@php
    $s = \App\Services\Barracuda\BarracudaBilling::settings();
    $products = collect((array) config('barracuda.products'))->except('Unknown');
@endphp
<div class="dd-set-actions dd-set-actions--start dd-set-actions--mb">
    <x-ui.help-link article="integrations/barracuda-connection" variant="primary" />
</div>

<x-ui.card title="About Barracuda billing" description="Staff can link each client's Barracuda product to a HaloPSA recurring invoice line on Services > Barracuda > the client (permission barracuda.billing). Customers never see this.">
    <p class="dd-set-help">BarracudaONE does not report seat or licence counts, so by default only the link and its status are compared (linked, not linked, line inactive, billed but product not active). If a Value report carries a user or mailbox count it is shown and can be sent to HaloPSA after confirmation.</p>
</x-ui.card>

<form method="POST" action="{{ route('admin.barracuda.settings.billing') }}">
    @csrf
    <x-ui.card title="Billing defaults">
        <div class="dd-set-form">
            <x-settings.check label="Flag active products that are not billed" name="flag_unbilled" :checked="$s['flag_unbilled']" help="Shows a warning on the client and the list for an active product with no HaloPSA line." />
            @foreach ($products as $code => [$name])
                <x-settings.input :label="$name.' ('.$code.'): line description hint'" :name="'hints['.$code.']'" :value="$s['hints'][$code] ?? ''" placeholder="e.g. Email Gateway" help="Lines whose description contains this text are suggested first when linking." />
            @endforeach
        </div>
        <x-slot name="footer">
            <x-ui.button type="submit">Save billing settings</x-ui.button>
        </x-slot>
    </x-ui.card>
</form>
