<?php

namespace App\Console;

use App\Models\Setting;
use App\Support\Integrations\Integrations;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Schema;

class ScheduleRegistrar
{
    /** Backup run time from Settings > Backups (HH:MM, server timezone); falls back to 03:00 when missing or invalid. */
    public static function backupTime(): string
    {
        $time = null;
        try {
            $time = Schema::hasTable('settings') ? data_get((array) Setting::get('backup', []), 'time') : null;
        } catch (\Throwable) {
            // settings unavailable: use the default
        }

        $time = trim((string) $time);

        return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) ? $time : '03:00';
    }

    /** @return array<string,bool> enabled flags; all off while the settings table does not exist yet (fresh install) */
    private static function integrationFlags(): array
    {
        try {
            return Schema::hasTable('settings') ? Integrations::all() : array_fill_keys(Integrations::keys(), false);
        } catch (\Throwable) {
            return array_fill_keys(Integrations::keys(), false);
        }
    }

    /**
     * Entries of an integration that is switched off are not registered at all (the scheduler is rebuilt every
     * minute, so switching an integration on or off takes effect at once). Jobs and commands also re-check when they
     * run (log: 'skipped: integration disabled'), for work that was queued before the switch was turned off.
     */
    public static function register(Schedule $schedule): void
    {
        $on = self::integrationFlags();

        $syncSchedule = Schema::hasTable('settings') ? Setting::get('sync_schedule', []) : [];
        $timezone = date_default_timezone_get();
        $queue = config('integrations.sync.queue');

        if ($on[Integrations::SYNERGY]) {
            // Nightly domain/hosting/SSL sync
            $schedule->job(new \App\Jobs\SyncSynergyDomainsJob())
                ->dailyAt('02:30')
                ->name('scheduled-synergy-domain-job')
                ->description('Queue job: Sync Synergy domains');

            self::scheduleSyncTask($schedule, $syncSchedule['sync_domains'] ?? [], 'sync-domains', 'sync-domains', $timezone);
            self::scheduleSyncTask($schedule, $syncSchedule['sync_hosting_services'] ?? [], 'sync-hosting-services', 'sync-hosting-services', $timezone);
        }
        if ($on[Integrations::HALO]) {
            self::scheduleSyncTask($schedule, $syncSchedule['sync_halo_assets'] ?? [], 'sync-halo-assets', 'sync-halo-assets', $timezone);
        }
        if ($on[Integrations::ITGLUE]) {
            self::scheduleSyncTask($schedule, $syncSchedule['sync_itglue'] ?? [], 'sync-itglue', 'sync-itglue', $timezone);
        }
        if ($on[Integrations::MICROSOFT_PARTNER]) {
            self::scheduleSyncTask($schedule, $syncSchedule['sync_microsoft_partner'] ?? [], 'sync-microsoft-partner', 'sync-microsoft-partner', $timezone);
            self::scheduleSyncTask($schedule, $syncSchedule['sync_microsoft_365'] ?? [], 'sync-microsoft-365', 'sync-microsoft-365', $timezone);
        }

        if ($on[Integrations::BARRACUDA]) {
            self::scheduleSyncTask($schedule, $syncSchedule['sync_barracuda'] ?? [], 'sync-barracuda', 'sync-barracuda', $timezone);
        }

        // Halo / IT Glue local mirrors (queued; no-ops when the integration is not configured).
        // Pushes to Halo / IT Glue stay on the admin-configured sync_halo_assets / sync_itglue tasks above.
        if ($on[Integrations::HALO]) {
            $schedule->job(new \App\Jobs\SyncHaloClientsJob(), $queue)
                ->everySixHours()->name('scheduled-halo-clients')->onOneServer()
                ->description('Queue job: mirror Halo clients');
            $schedule->job(new \App\Jobs\SyncHaloAssetsJob(), $queue)
                ->hourly()->name('scheduled-halo-assets')->onOneServer()
                ->description('Queue job: incremental Halo domain asset mirror');
            // Daily full reconcile (also removes assets deleted remotely).
            $schedule->job(new \App\Jobs\SyncHaloAssetsJob(null, true), $queue)
                ->dailyAt('03:15')->name('scheduled-halo-assets-full')->onOneServer()
                ->description('Queue job: full Halo domain asset reconcile');
        }
        if ($on[Integrations::ITGLUE]) {
            $schedule->job(new \App\Jobs\SyncItGlueOrganizationsJob(), $queue)
                ->everySixHours()->name('scheduled-itglue-organizations')->onOneServer()
                ->description('Queue job: mirror IT Glue organisations');
        }

        // Pending Vocus orders and status changes: TCAS Get RESPONSE, respecting the per-service poll cool-down.
        if ($on[Integrations::VOCUS]) {
            $schedule->job(new \App\Jobs\PollVocusTransactionsJob(), $queue)
                ->everyTenMinutes()->name('scheduled-vocus-transaction-poll')->onOneServer()
                ->description('Queue job: poll pending Vocus transactions');
        }

        // Worker detection: the UI warns when this heartbeat goes stale.
        $schedule->job(new \App\Jobs\QueueHeartbeatJob(), $queue)
            ->everyMinute()->name('scheduled-queue-heartbeat')
            ->description('Queue job: worker heartbeat');

        // Fail orphaned / stalled sync runs even when nobody is looking at the UI.
        $schedule->call(fn () => \App\Models\SyncRun::recoverStale())
            ->everyFiveMinutes()->name('scheduled-sync-recover-stale')
            ->description('Fail orphaned or stalled sync runs');

        // Backup: only while Settings > Backups is enabled.
        if ($on[Integrations::BACKUPS]) {
            $schedule->command('domaindash:backup-run')
                ->dailyAt(self::backupTime())
                ->name('scheduled-backup-run')
                ->description('Command: run scheduled backup');
        }

        // Failed-job payloads can contain customer data: drop them after 30 days.
        $schedule->command('queue:prune-failed', ['--hours' => 720])
            ->dailyAt('03:45')
            ->name('scheduled-queue-prune-failed')
            ->description('Command: prune failed queue jobs older than 30 days');

        // Audit retention housekeeping
        $schedule->command('domaindash:audit-prune')
            ->dailyAt('03:30')
            ->name('scheduled-audit-prune')
            ->description('Command: prune audit logs');

        // Platform HTTPS certificate expiry (30/14/7/1 days) + failed renewals
        $schedule->command('domaindash:https-check')
            ->dailyAt('07:10')
            ->name('scheduled-https-check')
            ->description('Command: platform certificate expiry check');

        // Expiry notifications
        $schedule->command('domaindash:notify-expiring')
            ->hourly()
            ->name('scheduled-notify-expiring')
            ->description('Command: send expiry notifications');
    }

    private static function scheduleSyncTask(Schedule $schedule, array $taskConfig, string $taskName, string $taskArgument, string $timezone): void
    {
        $enabled = filter_var($taskConfig['enabled'] ?? false, FILTER_VALIDATE_BOOL);
        if (!$enabled) {
            return;
        }

        $frequency = $taskConfig['frequency'] ?? 'daily';
        $time = $taskConfig['time'] ?? '02:00';

        $event = match ($frequency) {
            'hourly' => $schedule->command('domaindash:sync-task', ['task' => $taskArgument])->hourlyAt((int) substr($time, 3, 2)),
            'weekly' => $schedule->command('domaindash:sync-task', ['task' => $taskArgument])->weeklyOn(1, $time),
            default => $schedule->command('domaindash:sync-task', ['task' => $taskArgument])->dailyAt($time),
        };

        $event->timezone($timezone)
            ->withoutOverlapping(30)
            ->name("scheduled-{$taskName}")
            ->description("Command: domaindash:sync-task {$taskArgument}");
    }
}
