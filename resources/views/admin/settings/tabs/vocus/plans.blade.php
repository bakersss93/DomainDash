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
    <form id="vo-plan-form" novalidate style="padding:16px 20px;">
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:10px;">
            <div><label for="vo-p-id" style="{{ $__lbl }}">Plan ID</label><input id="vo-p-id" class="dd-input" style="width:100%;font-family:monospace;" maxlength="30" required></div>
            <div><label for="vo-p-name" style="{{ $__lbl }}">Display name</label><input id="vo-p-name" class="dd-input" style="width:100%;" maxlength="100" required></div>
            <div><label for="vo-p-tech" style="{{ $__lbl }}">Technology</label><select id="vo-p-tech" class="dd-input" style="width:100%;"></select></div>
            <div><label for="vo-p-map" style="{{ $__lbl }}">Mapping</label><select id="vo-p-map" class="dd-input" style="width:100%;"></select></div>
            <div><label for="vo-p-speed" style="{{ $__lbl }}">Speed tier</label><input id="vo-p-speed" class="dd-input" style="width:100%;" maxlength="40" placeholder="e.g. 100/20 or Home Fast"></div>
            <div><label for="vo-p-dl" style="{{ $__lbl }}">Download Mbps</label><input id="vo-p-dl" class="dd-input" style="width:100%;" inputmode="numeric" placeholder="e.g. 100" aria-describedby="vo-p-speed-hint"></div>
            <div><label for="vo-p-ul" style="{{ $__lbl }}">Upload Mbps</label><input id="vo-p-ul" class="dd-input" style="width:100%;" inputmode="numeric" placeholder="e.g. 20"></div>
            <div><label for="vo-p-cost" style="{{ $__lbl }}">Cost (AUD / month)</label><input id="vo-p-cost" class="dd-input" style="width:100%;" inputmode="decimal" placeholder="0.00" required></div>
            <div><label for="vo-p-sell" style="{{ $__lbl }}">Sell (AUD / month)</label><input id="vo-p-sell" class="dd-input" style="width:100%;" inputmode="decimal" placeholder="0.00" required></div>
        </div>
        <p id="vo-p-speed-hint" style="font-size:12px;color:var(--dd-text-soft);margin:8px 0 0;">Technology and mapping filter which plans the order forms offer (blank = offered for every technology / mapping). Download and upload Mbps (1 to 10000) are used to hide and refuse plans a copper line (FTTN, FTTB, FTTC) cannot carry. Left blank they are filled from a speed tier like "100/20" or a named tier; a plan with no speed is never restricted.</p>
        <div style="margin-top:12px;"><span style="{{ $__lbl }}">HaloPSA item</span>
            <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;"><span id="vo-p-halo" style="font-size:13px;"></span><button type="button" id="vo-p-halo-btn" class="ui-btn ui-btn--ghost ui-btn--sm" data-modal-open="halo-item-modal"></button></div></div>
        <fieldset style="border:0;margin:12px 0 0;padding:0;">
            <legend style="{{ $__lbl }}">Applies to scopes (none ticked = all scopes)</legend>
            <div id="vo-p-scopes" style="display:flex;gap:16px;flex-wrap:wrap;"></div>
        </fieldset>
        <label style="display:flex;align-items:center;gap:8px;margin-top:12px;font-size:13px;"><input id="vo-p-active" type="checkbox" checked> Active (offered on order forms)</label>
        <p id="vo-plan-form-msg" role="alert" style="font-size:12px;margin:10px 0 0;min-height:1em;"></p>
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
        <div id="vo-bulk-value-wrap" hidden><label for="vo-bulk-value" style="{{ $__lbl }}" id="vo-bulk-value-label">Value</label><select id="vo-bulk-value" class="dd-input" style="width:100%;"></select></div>
        <p id="vo-bulk-msg" role="alert" style="font-size:12px;margin:10px 0 0;min-height:1em;"></p>
    </div>
    <x-slot:footer>
        <button type="button" class="ui-btn ui-btn--ghost" data-modal-close>Cancel</button>
        <button type="button" id="vo-bulk-confirm" class="ui-btn ui-btn--primary">Apply</button>
    </x-slot:footer>
</x-ui.modal>
