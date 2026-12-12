<div class="ui-stat-grid" style="margin-bottom:1.5rem;">
    <x-ui.stat label="Packages" :value="$summary['packages']" />
    <x-ui.stat label="Licences purchased" :value="number_format($summary['total'])" />
    <x-ui.stat label="Assigned" :value="number_format($summary['assigned'])" />
    <x-ui.stat label="Available" :value="number_format($summary['available'])" :variant="$summary['available'] > 0 ? 'warning' : null" hint="Bought but not assigned" />
    <x-ui.stat label="Disabled users licensed" :value="$summary['disabled_licensed']" :variant="$summary['disabled_licensed'] > 0 ? 'warning' : null" />
</div>
