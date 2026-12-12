@php
    $sched = $settings['sync_schedule'] ?? [];
    $frequencies = ['hourly' => 'Hourly', 'daily' => 'Daily', 'weekly' => 'Weekly'];
    $jobs = [
        'sync_domains' => ['Sync domains from Synergy', 'synergy'],
        'sync_hosting_services' => ['Sync hosting services', 'synergy'],
        'sync_halo_assets' => ['Sync enabled asset types (domains, internet, hosting, SSL) to and from HaloPSA', 'halo'],
        'sync_itglue' => ['Sync enabled asset types (domains, internet, hosting, SSL) to IT Glue', 'itglue'],
        'sync_microsoft_partner' => ['Sync Microsoft partner customer tenants (Settings > Microsoft Partner)', 'microsoft_partner'],
        'sync_microsoft_365' => ['Sync Microsoft 365 licences and licensed users of mapped client tenants (Services > Microsoft 365)', 'microsoft_partner'],
        'sync_barracuda' => ['Sync Barracuda accounts, product health, alerts and reports of mapped clients (Services > Barracuda)', 'barracuda'],
    ];
    // Rows of a switched-off integration are hidden; their stored values are untouched (a partial save only merges posted keys).
    $hiddenIntegrations = [];
    foreach ($jobs as $k => [$l, $integ]) {
        if (! \App\Support\Integrations\Integrations::enabled($integ)) {
            $hiddenIntegrations[$integ] = true;
            unset($jobs[$k]);
        }
    }
@endphp
<x-settings.form-card area="sync" tab="schedule" title="Scheduled syncs" :description="'Server timezone: '.date_default_timezone_get().'. Cron must run php artisan schedule:run every minute.'" save="Save schedule">
    <div class="dd-set-sched">
        @foreach ($jobs as $key => [$label])
            <div class="dd-set-sched__row">
                <x-settings.check :label="$label" :name="'sync_schedule['.$key.'][enabled]'" :checked="!empty($sched[$key]['enabled'])" />
                <x-settings.select label="Frequency" :name="'sync_schedule['.$key.'][frequency]'" :options="$frequencies" :value="$sched[$key]['frequency'] ?? 'daily'" />
                <x-settings.input label="Run time" :name="'sync_schedule['.$key.'][time]'" :value="$sched[$key]['time'] ?? '02:00'" placeholder="HH:MM" maxlength="5" pattern="^([01]\d|2[0-3]):[0-5]\d$" title="24-hour HH:MM" />
            </div>
        @endforeach
    </div>
    @if ($hiddenIntegrations)
        <p class="dd-set-help" data-sched-hidden-note>Hidden because the integration is turned off:
            @foreach (array_keys($hiddenIntegrations) as $integ)<a href="{{ \App\Support\Settings\SettingsAreas::href(\App\Support\Integrations\Integrations::area($integ)) }}">{{ \App\Support\Integrations\Integrations::name($integ) }}</a>@if (! $loop->last), @endif @endforeach.
            Their saved schedules are kept.</p>
    @endif
    <p class="dd-set-help">Hourly uses the minutes of the run time; weekly runs every Monday.</p>
</x-settings.form-card>
