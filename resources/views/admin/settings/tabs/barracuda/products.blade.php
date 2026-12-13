@php
    $newCount = \App\Models\BarracudaProductType::query()->where('source', \App\Models\BarracudaProductType::DISCOVERED)->whereNull('reviewed_at')->count();
@endphp
<div class="dd-set-actions dd-set-actions--start dd-set-actions--mb">
    <x-ui.help-link article="integrations/barracuda-connection" variant="primary" />
</div>

@if ($newCount > 0)
    <x-ui.alert variant="warning" title="{{ $newCount }} new {{ \Illuminate\Support\Str::plural('product code', $newCount) }} found">Barracuda returned {{ $newCount === 1 ? 'a code' : 'codes' }} that {{ $newCount === 1 ? 'was' : 'were' }} not in this list. {{ $newCount === 1 ? 'It is' : 'They are' }} shown, named after the code, until you edit and save {{ $newCount === 1 ? 'it' : 'them' }}.</x-ui.alert>
@endif

<x-ui.card title="Barracuda products" description="Names and visibility of the product codes Barracuda reports. Switch a product off if you do not use it: it is hidden from staff and client pages, billing and the dashboard (its synced data is kept, so switching it back on shows it again). Alerts are not product specific and are never affected.">
    <x-ui.mapping-table
        id="barracuda-products-map"
        url="{{ route('admin.barracuda.products.index') }}"
        :searchable="true"
        :columns="[
            ['key' => 'code', 'label' => 'Code'],
            ['key' => 'name', 'label' => 'Name'],
            ['key' => 'category', 'label' => 'Category', 'muted' => true],
            ['key' => 'enabled', 'label' => 'Enabled', 'toggle' => true],
            ['key' => 'billing_hint', 'label' => 'Billing hint', 'muted' => true],
            ['key' => 'seen', 'label' => 'Seen on', 'muted' => true],
        ]"
        :fields="[
            ['key' => 'code', 'label' => 'Code', 'type' => 'text', 'required' => true, 'locked' => true, 'placeholder' => 'e.g. EGD', 'help' => 'Exactly as Barracuda returns it (capital letters, digits, underscore). It cannot be changed after it is added.'],
            ['key' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true, 'help' => 'Shown to staff and clients, for example Email Gateway Defense.'],
            ['key' => 'category', 'label' => 'Category', 'type' => 'text', 'help' => 'Optional. Leave empty to use the category Barracuda reports for the product.'],
            ['key' => 'enabled', 'label' => 'Enabled', 'type' => 'checkbox', 'default' => true, 'help' => 'Off hides the product everywhere and leaves it out of billing checks.'],
            ['key' => 'billing_hint', 'label' => 'HaloPSA line description hint', 'type' => 'text', 'placeholder' => 'e.g. Email Gateway', 'help' => 'Recurring invoice lines whose description contains this text are suggested first when linking.'],
            ['key' => 'notes', 'label' => 'Notes', 'type' => 'text', 'help' => 'Optional, for staff only.'],
            ['key' => 'sort_order', 'label' => 'Sort order', 'type' => 'text', 'help' => 'Optional number; lower comes first.'],
        ]"
        :labels="['title' => 'Product', 'add' => 'Add product', 'empty' => 'No products yet.', 'entity' => 'product']" />
</x-ui.card>
