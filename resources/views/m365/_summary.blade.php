<div class="ui-stats" style="display:grid;gap:12px;grid-template-columns:repeat(auto-fit,minmax(11rem,1fr));margin-bottom:1rem;">
    <x-ui.stat label="Packages" :value="$summary['packages']" />
    <x-ui.stat label="Licences purchased" :value="number_format($summary['total'])" />
    <x-ui.stat label="Assigned" :value="number_format($summary['assigned'])" />
    <x-ui.stat label="Available" :value="number_format($summary['available'])" :variant="$summary['available'] > 0 ? 'warning' : null" hint="Bought but not assigned" />
    <x-ui.stat label="Disabled users licensed" :value="$summary['disabled_licensed']" :variant="$summary['disabled_licensed'] > 0 ? 'warning' : null" />
</div>
