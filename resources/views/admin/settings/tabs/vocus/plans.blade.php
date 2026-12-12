@php $__lbl = 'display:block;font-size:12px;font-weight:500;margin-bottom:4px;color:var(--dd-text-soft);'; @endphp
<x-ui.card title="Plans" description="Plan catalogue, speed tiers, account plan mapping and the HaloPSA item each plan bills as. Changes save immediately.">
    <x-slot name="actions">
        <button type="button" id="vo-import-open" class="ui-btn ui-btn--secondary ui-btn--sm">Import Vocus plan sheet</button>
        <button type="button" id="vo-add-plan" class="ui-btn ui-btn--primary ui-btn--sm">Add plan</button>
    </x-slot>

    <p class="dd-set-note">One row per Vocus Plan ID (the PlanID sent to Vocus). Prices are AUD per month and can differ by technology. The cost and sell price are copied onto each service when it is ordered; clients only ever see the sell price. Inactive plans are not offered on order forms; existing services keep their plan.</p>

    <div style="display:flex;gap:12px;flex-wrap:wrap;align-items:flex-end;margin:12px 0;padding:12px;border:1px solid var(--dd-border);border-radius:8px;">
        <div style="min-width:200px;">
            <label for="vo-mapping" style="{{ $__lbl }}">Account mapping</label>
            <select id="vo-mapping" class="dd-input" style="width:100%;" aria-describedby="vo-mapping-hint"></select>
        </div>
        <p id="vo-mapping-hint" style="flex:1;min-width:220px;font-size:12px;color:var(--dd-text-soft);margin:0;">Order and transfer forms offer only plans on this mapping (plans with no mapping are always offered). Saves when changed.</p>
    </div>
    <p id="vo-mapping-msg" role="alert" style="font-size:12px;margin:0 0 8px;min-height:1em;"></p>

    <section id="vo-import" hidden aria-labelledby="vo-import-title" style="margin-bottom:16px;padding:12px;border:1px solid var(--dd-border);border-radius:8px;">
        <h3 id="vo-import-title" style="font-size:14px;font-weight:600;margin:0 0 6px;">Import Vocus plan sheet</h3>
        <p style="font-size:12px;color:var(--dd-text-soft);margin:0 0 10px;">Upload the Vocus "RC Bundles PlanID" sheet (.xlsx or .csv, up to 2 MB). Only the left table is read (PlanID, ProductID, Technology, Mapping, LineSpeed). Existing plans only get technology, mapping and speed updated; their name, prices and active flag are never changed. New plans are added inactive with prices of $0.00 for you to price and activate.</p>
        <div style="display:flex;gap:12px;flex-wrap:wrap;align-items:flex-end;">
            <div><label for="vo-import-file" style="{{ $__lbl }}">Sheet</label><input id="vo-import-file" type="file" accept=".xlsx,.csv" class="dd-input"></div>
            <label style="display:flex;align-items:center;gap:8px;font-size:13px;"><input id="vo-import-only" type="checkbox"> <span id="vo-import-only-label">Only import Default Map rows</span></label>
            <button type="button" id="vo-import-preview" class="ui-btn ui-btn--secondary ui-btn--sm">Preview</button>
        </div>
        <div id="vo-import-result" hidden style="margin-top:12px;">
            <p id="vo-import-counts" style="font-size:13px;font-weight:500;margin:0 0 8px;"></p>
            <div style="overflow-x:auto;"><table class="dd-services-table" style="width:100%;font-size:12px;"><thead><tr><th>Change</th><th>Plan ID</th><th>Technology</th><th>Mapping</th><th>Line speed</th><th>Mbps</th></tr></thead><tbody id="vo-import-sample"></tbody></table></div>
            <ul id="vo-import-warnings" style="font-size:12px;color:var(--dd-text-soft);margin:8px 0 0;padding-left:18px;"></ul>
            <div style="display:flex;gap:8px;margin-top:10px;">
                <button type="button" id="vo-import-apply" class="ui-btn ui-btn--primary ui-btn--sm">Apply import</button>
                <button type="button" id="vo-import-cancel" class="ui-btn ui-btn--ghost ui-btn--sm">Cancel</button>
            </div>
        </div>
        <p id="vo-import-msg" role="alert" style="font-size:12px;margin:10px 0 0;min-height:1em;"></p>
    </section>

    <div class="dd-mt__toolbar" style="margin-bottom:8px;">
        <div class="dd-mt__toolbar-left" style="align-items:flex-end;">
            <div><label for="vo-f-q" style="{{ $__lbl }}">Search</label><input id="vo-f-q" type="search" class="dd-input" style="min-width:12rem;" placeholder="Plan ID, name or Halo item" autocomplete="off"></div>
            <div><label for="vo-f-tech" style="{{ $__lbl }}">Technology</label><select id="vo-f-tech" class="dd-input"></select></div>
            <div><label for="vo-f-map" style="{{ $__lbl }}">Mapping</label><select id="vo-f-map" class="dd-input"></select></div>
            <div><label for="vo-f-active" style="{{ $__lbl }}">Status</label><select id="vo-f-active" class="dd-input"><option value="">All</option><option value="1">Active</option><option value="0">Inactive</option></select></div>
        </div>
    </div>

    <div id="vo-bulk" role="region" aria-label="Bulk actions for selected plans" hidden style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;padding:8px 12px;margin-bottom:8px;border:1px solid var(--dd-accent);background:var(--dd-accent-soft);border-radius:8px;">
        <strong id="vo-bulk-count" aria-live="polite" style="font-size:13px;"></strong>
        <button type="button" class="ui-btn ui-btn--secondary ui-btn--sm" data-bulk="activate">Activate</button>
        <button type="button" class="ui-btn ui-btn--secondary ui-btn--sm" data-bulk="deactivate">Deactivate</button>
        <button type="button" class="ui-btn ui-btn--secondary ui-btn--sm" data-bulk="set_technology">Set technology...</button>
        <button type="button" class="ui-btn ui-btn--secondary ui-btn--sm" data-bulk="set_mapping">Set mapping...</button>
        <button type="button" class="ui-btn ui-btn--secondary ui-btn--sm" data-bulk="set_halo_item">Set HaloPSA item...</button>
        <button type="button" class="ui-btn ui-btn--secondary ui-btn--sm" data-bulk="unlink_halo_item">Unlink HaloPSA item</button>
        <button type="button" class="ui-btn ui-btn--secondary ui-btn--sm" data-bulk="refresh_halo_prices">Refresh prices from HaloPSA</button>
        <button type="button" id="vo-bulk-all" class="ui-btn ui-btn--ghost ui-btn--sm" hidden></button>
        <button type="button" id="vo-bulk-clear" class="ui-btn ui-btn--ghost ui-btn--sm" style="margin-left:auto;">Clear selection</button>
    </div>
    <p id="vo-plan-msg" role="status" aria-live="polite" class="dd-mt__live" style="margin:0 0 6px;"></p>

    <div class="ui-table-wrap" style="max-width:100%;">
        <table class="ui-table ui-table--compact" style="min-width:56rem;">
            <thead><tr id="vo-plan-head"></tr></thead>
            <tbody id="vo-plan-rows"></tbody>
        </table>
    </div>
    <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;margin-top:8px;">
        <p id="vo-f-count" style="font-size:12px;color:var(--dd-text-soft);margin:0;" aria-live="polite"></p>
        <div class="dd-mt__pager"><span id="vo-page-range" class="dd-mt__range"></span>
            <button type="button" id="vo-page-prev" class="ui-btn ui-btn--ghost ui-btn--sm" aria-label="Previous page">Prev</button>
            <button type="button" id="vo-page-next" class="ui-btn ui-btn--ghost ui-btn--sm" aria-label="Next page">Next</button></div>
    </div>

    <details style="border-top:1px solid var(--dd-border);margin-top:16px;padding-top:12px;">
        <summary style="font-size:14px;font-weight:600;cursor:pointer;">Named tier speeds</summary>
        <p style="font-size:12px;color:var(--dd-text-soft);margin:8px 0;">Vocus names some tiers instead of giving a speed (Home Fast ...). These defaults follow NBN's published tiers and can be edited. Leave both blank when the speed is not known. Applied to the sheet import and to plans saved with a named speed tier and no Mbps.</p>
        <div id="vo-tiers" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:10px;"></div>
        <p id="vo-tier-msg" role="alert" style="font-size:12px;margin:10px 0 0;min-height:1em;"></p>
        <button type="button" id="vo-tier-save" class="ui-btn ui-btn--secondary ui-btn--sm" style="margin-top:6px;">Save tier speeds</button>
    </details>
</x-ui.card>

{{-- Edit / add plan dialog --}}
<x-ui.modal id="vocus-plan-modal" title="Edit plan" size="lg">
    <form id="vo-plan-form" novalidate class="vo-plan-form">
        <fieldset class="vo-section">
            <legend class="vo-section__title">Plan</legend>
            <div class="ui-form-grid">
                <x-ui.field label="Plan ID" id="vo-p-id" required help="The PlanID sent to Vocus. Letters, digits, dot, dash, underscore." maxlength="30" class="vo-mono" />
                <x-ui.field label="Display name" id="vo-p-name" required help="Shown on order forms and invoices." maxlength="100" />
                <div class="ui-field is-full">
                    <label class="vo-check"><input id="vo-p-active" type="checkbox" checked> <span>Active (offered on order forms)</span></label>
                    <p class="ui-help">Inactive plans are hidden from new orders. Existing services keep their plan.</p>
                </div>
            </div>
        </fieldset>

        <fieldset class="vo-section">
            <legend class="vo-section__title">Network</legend>
            <div class="ui-form-grid">
                <x-ui.field label="Technology" as="select" id="vo-p-tech" help="Blank = offered for every technology."></x-ui.field>
                <x-ui.field label="Mapping" as="select" id="vo-p-map" help="Blank = offered for every account mapping."></x-ui.field>
                <x-ui.field label="Speed tier" id="vo-p-speed" maxlength="40" placeholder="e.g. 100/20 or Home Fast" help="Fills a blank download / upload from the text or a named tier." />
                <div class="ui-field">
                    <span class="ui-label" id="vo-p-mbps-label">Download / upload Mbps</span>
                    <div class="vo-pair" role="group" aria-labelledby="vo-p-mbps-label">
                        <input id="vo-p-dl" class="ui-input" inputmode="numeric" placeholder="Down" aria-label="Download Mbps">
                        <input id="vo-p-ul" class="ui-input" inputmode="numeric" placeholder="Up" aria-label="Upload Mbps">
                    </div>
                    <p class="ui-help">1 to 10000. Used to hide plans a copper line cannot carry.</p>
                </div>
                <fieldset class="ui-field is-full vo-scopes">
                    <legend class="ui-label">Applies to scopes</legend>
                    <div id="vo-p-scopes" class="vo-scope-list"></div>
                    <p class="ui-help">None ticked = all scopes.</p>
                </fieldset>
            </div>
        </fieldset>

        <fieldset class="vo-section">
            <legend class="vo-section__title">Billing</legend>
            <div class="ui-field">
                <span class="ui-label" id="vo-p-halo-label">HaloPSA item</span>
                <div class="vo-halo" aria-labelledby="vo-p-halo-label">
                    <div class="vo-halo__item">
                        <strong id="vo-p-halo-name">Not linked</strong>
                        <span id="vo-p-halo-code" class="vo-halo__code"></span>
                    </div>
                    <div class="vo-halo__actions">
                        <button type="button" id="vo-p-halo-btn" class="ui-btn ui-btn--secondary ui-btn--sm">Choose item</button>
                        <button type="button" id="vo-p-halo-unlink" class="ui-btn ui-btn--ghost ui-btn--sm" hidden>Unlink</button>
                    </div>
                </div>
                <p class="ui-help" id="vo-p-halo-help">The item this plan bills as. One item can serve many plans and technologies. Linking copies the item's cost and sell price.</p>
            </div>
            <div class="ui-form-grid" style="margin-top:1rem;">
                <x-ui.field label="Cost (AUD / month)" id="vo-p-cost" inputmode="decimal" placeholder="0.00" required />
                <x-ui.field label="Sell (AUD / month)" id="vo-p-sell" inputmode="decimal" placeholder="0.00" required />
                <div class="is-full vo-priceline">
                    <p id="vo-p-price-help" class="ui-help">Copied onto each service when it is ordered. Clients only see the sell price.</p>
                    <button type="button" id="vo-p-refresh" class="ui-btn ui-btn--ghost ui-btn--sm" hidden>Refresh prices from HaloPSA</button>
                </div>
            </div>
        </fieldset>
        <p id="vo-plan-form-msg" role="alert" class="vo-msg"></p>
        <p id="vo-plan-form-help" class="vo-msg" hidden><a id="vo-plan-form-help-link" href="#" target="_blank" rel="noopener">Open the HaloPSA connection guide</a></p>
    </form>
    <x-slot:footer>
        <button type="button" id="vo-plan-delete" class="ui-btn ui-btn--ghost" style="margin-right:auto;" hidden>Delete</button>
        <button type="button" class="ui-btn ui-btn--ghost" data-modal-close>Cancel</button>
        <button type="submit" form="vo-plan-form" id="vo-plan-save" class="ui-btn ui-btn--primary">Save changes</button>
    </x-slot:footer>
</x-ui.modal>

{{-- Bulk confirmation --}}
<x-ui.modal id="vocus-bulk-modal" title="Update selected plans">
    <div style="padding:16px 20px;">
        <p id="vo-bulk-text" style="font-size:13px;margin:0 0 10px;"></p>
        <div id="vo-bulk-halo-wrap" hidden>
            <span class="ui-label">HaloPSA item</span>
            <div class="vo-halo"><div class="vo-halo__item"><strong id="vo-bulk-halo-name">No item chosen</strong><span id="vo-bulk-halo-code" class="vo-halo__code"></span></div>
                <div class="vo-halo__actions"><button type="button" id="vo-bulk-halo-btn" class="ui-btn ui-btn--secondary ui-btn--sm">Choose item</button></div></div>
            <p class="ui-help">Applied to every selected plan, whatever its technology. Each plan takes the item's cost and sell price; billing for their services is re-queued in the background.</p>
        </div>
        <p id="vo-bulk-help" hidden style="font-size:12px;margin:8px 0 0;"><a id="vo-bulk-help-link" href="#" target="_blank" rel="noopener">Open the HaloPSA connection guide</a></p>
        <div id="vo-bulk-value-wrap" hidden><label for="vo-bulk-value" style="{{ $__lbl }}" id="vo-bulk-value-label">Value</label><select id="vo-bulk-value" class="dd-input" style="width:100%;"></select></div>
        <p id="vo-bulk-msg" role="alert" style="font-size:12px;margin:10px 0 0;min-height:1em;"></p>
    </div>
    <x-slot:footer>
        <button type="button" class="ui-btn ui-btn--ghost" data-modal-close>Cancel</button>
        <button type="button" id="vo-bulk-confirm" class="ui-btn ui-btn--primary">Apply</button>
    </x-slot:footer>
</x-ui.modal>
