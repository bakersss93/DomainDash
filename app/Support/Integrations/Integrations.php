<?php

namespace App\Support\Integrations;

use App\Models\Setting;
use App\Services\Backup\BackupService;
use App\Services\Barracuda\BarracudaSettings;
use App\Services\Halo\HaloPsaClient;
use App\Services\ItGlue\ItGlueClient;
use App\Services\Microsoft\Partner\PartnerSettings;
use App\Services\Vocus\VocusWsmClient;

/**
 * Registry of the platform's optional integrations and their ENABLE switch.
 *
 * Flags live in one settings row: key `integrations` => [key => bool]. A missing key means "off": an integration is
 * only on once an Administrator turned it on (or the deploy backfill found it already configured). Everything that
 * hides or stops work when an integration is off asks Integrations::enabled($key) - the `integration:<key>` route
 * middleware, the @integration Blade directive, SyncDispatcher / ScheduleRegistrar / the jobs and the v1 API.
 *
 * Enabled is separate from configured: credentials stay stored when an integration is switched off, and an enabled
 * integration whose required settings are incomplete is reported as "needs setup" (see needsSetup()).
 */
final class Integrations
{
    public const SETTING_KEY = 'integrations';

    /** Run-log text for work that did not start because its integration is switched off. */
    public const SKIPPED = 'skipped: integration disabled';

    public const HALO = 'halo';
    public const ITGLUE = 'itglue';
    public const SYNERGY = 'synergy';
    public const VOCUS = 'vocus';
    public const IP2WHOIS = 'ip2whois';
    public const MICROSOFT_PARTNER = 'microsoft_partner';
    public const BACKUPS = 'backups';
    public const BARRACUDA = 'barracuda';

    /**
     * name: label in the UI; area: Settings area slug (SettingsAreas); product: what disappears when it is off.
     *
     * @var array<string,array{name:string,area:string,product:string}>
     */
    private const DEFINITIONS = [
        self::HALO => ['name' => 'HaloPSA', 'area' => 'halopsa', 'product' => 'Support tickets, Halo billing pushes, asset mapping and Halo syncs'],
        self::ITGLUE => ['name' => 'IT Glue', 'area' => 'itglue', 'product' => 'IT Glue organisation mapping, syncs and documentation pushes'],
        self::SYNERGY => ['name' => 'Synergy Wholesale', 'area' => 'synergy', 'product' => 'Domains, DNS, Hosting, SSL and domain pricing'],
        self::VOCUS => ['name' => 'Vocus Wholesale', 'area' => 'vocus', 'product' => 'Internet services, ordering, Vocus syncs and polling'],
        self::IP2WHOIS => ['name' => 'IP2WHOIS', 'area' => 'ip2whois', 'product' => 'WHOIS lookups for domains the registrar cannot describe'],
        self::MICROSOFT_PARTNER => ['name' => 'Microsoft Partner', 'area' => 'microsoft-partner', 'product' => 'Microsoft 365 licensing, customer tenant mapping and partner syncs'],
        self::BARRACUDA => ['name' => 'BarracudaONE', 'area' => 'barracuda', 'product' => 'Barracuda email security and product health pages, Barracuda syncs and customer email-security requests'],
        self::BACKUPS => ['name' => 'Backups', 'area' => 'backups', 'product' => 'The scheduled backup run'],
    ];

    /** @return string[] */
    public static function keys(): array
    {
        return array_keys(self::DEFINITIONS);
    }

    public static function exists(string $key): bool
    {
        return isset(self::DEFINITIONS[$key]);
    }

    public static function name(string $key): string
    {
        return self::definition($key)['name'];
    }

    /** Settings area slug (/admin/settings/{area}) of the integration. */
    public static function area(string $key): string
    {
        return self::definition($key)['area'];
    }

    /** One line: what is hidden / stops while the integration is off. */
    public static function product(string $key): string
    {
        return self::definition($key)['product'];
    }

    /** Integration key behind a Settings area slug, or null (Branding, Email, ...). */
    public static function forArea(string $area): ?string
    {
        foreach (self::DEFINITIONS as $key => $def) {
            if ($def['area'] === $area) {
                return $key;
            }
        }

        return null;
    }

    /** @return array<string,bool> every key with its flag (missing = off) */
    public static function all(): array
    {
        $stored = (array) Setting::get(self::SETTING_KEY, []);
        $out = [];
        foreach (self::keys() as $key) {
            $out[$key] = filter_var($stored[$key] ?? false, FILTER_VALIDATE_BOOL);
        }

        return $out;
    }

    public static function enabled(string $key): bool
    {
        self::definition($key);

        return self::all()[$key];
    }

    public static function disabled(string $key): bool
    {
        return ! self::enabled($key);
    }

    /** Persist one flag (callers audit; see IntegrationSwitchController). */
    public static function set(string $key, bool $enabled): void
    {
        self::definition($key);
        Setting::put(self::SETTING_KEY, array_merge(self::all(), [$key => $enabled]));
    }

    /** Replace every flag at once (deploy backfill, tests). Unknown keys are ignored. */
    public static function replace(array $flags): void
    {
        $out = [];
        foreach (self::keys() as $key) {
            $out[$key] = (bool) ($flags[$key] ?? false);
        }
        Setting::put(self::SETTING_KEY, $out);
    }

    /**
     * Has anything been entered for this integration? The same checks the Settings tiles used before the enable
     * switch existed; the deploy backfill uses them so nothing already in use disappears.
     */
    public static function configured(string $key): bool
    {
        return match ($key) {
            self::HALO => self::filled('halo', 'base_url') && self::filled('halo', 'client_id'),
            self::ITGLUE => self::filled('itglue', 'api_key'),
            self::SYNERGY => self::filled('synergy', 'api_key'),
            self::VOCUS => self::filled('vocus', 'access_key'),
            self::IP2WHOIS => self::filled('ip2whois', 'api_key'),
            self::MICROSOFT_PARTNER => PartnerSettings::configured(),
            self::BACKUPS => self::filled('backup', 'host'),
            self::BARRACUDA => self::filled('barracuda', 'client_id'),
            default => throw new \InvalidArgumentException("Unknown integration [{$key}]."),
        };
    }

    /** Are all required settings present, i.e. can the integration actually work right now? */
    public static function ready(string $key): bool
    {
        return match ($key) {
            self::HALO => HaloPsaClient::isConfigured(),
            self::ITGLUE => ItGlueClient::isConfigured(),
            self::SYNERGY => self::filled('synergy', 'api_key') && self::filled('synergy', 'reseller_id'),
            self::VOCUS => VocusWsmClient::isConfigured(),
            self::IP2WHOIS => self::filled('ip2whois', 'api_key'),
            self::MICROSOFT_PARTNER => PartnerSettings::configured(),
            self::BACKUPS => BackupService::isConfigured(),
            self::BARRACUDA => BarracudaSettings::configured(),
            default => throw new \InvalidArgumentException("Unknown integration [{$key}]."),
        };
    }

    /** On, but required settings are incomplete: it is switched on and not working. */
    public static function needsSetup(string $key): bool
    {
        return self::enabled($key) && ! self::ready($key);
    }

    /** Flags for an existing deployment: on when configured, off otherwise (deploy backfill). @return array<string,bool> */
    public static function backfillFlags(): array
    {
        $out = [];
        foreach (self::keys() as $key) {
            try {
                $out[$key] = self::configured($key);
            } catch (\Throwable) {
                $out[$key] = false;
            }
        }

        return $out;
    }

    /**
     * Early-return guard for jobs and scheduled work: when the integration is off, mark the run (if any) as skipped
     * with 'skipped: integration disabled' and log one info line (never a failure) and return true.
     */
    public static function skipIfDisabled(string $key, ?\App\Models\SyncRun $run = null, string $what = ''): bool
    {
        if (self::enabled($key)) {
            return false;
        }

        $run?->skip(self::skippedMessage($key));
        \Illuminate\Support\Facades\Log::info(self::skippedMessage($key), array_filter(['integration' => $key, 'work' => $what, 'run' => $run?->id]));

        return true;
    }

    /** Skip note for a SyncRun / log line, naming the integration. */
    public static function skippedMessage(string $key): string
    {
        return self::SKIPPED . ' (' . self::name($key) . ')';
    }

    /** @return array{name:string,area:string,product:string} */
    private static function definition(string $key): array
    {
        return self::DEFINITIONS[$key] ?? throw new \InvalidArgumentException("Unknown integration [{$key}].");
    }

    private static function filled(string $setting, string $field): bool
    {
        return ! empty(((array) Setting::get($setting, []))[$field] ?? null);
    }
}
