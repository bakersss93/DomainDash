# Integration enable switches

Each optional integration has an **Enable** switch (Settings > the integration, Administrator only). The switches live in
one setting, `integrations` => `[key => bool]`, read through `App\Support\Integrations\Integrations`.

Keys: `halo`, `itglue`, `synergy`, `vocus`, `ip2whois`, `microsoft_partner`, `backups`. A missing key means off.

## API of the registry

```php
Integrations::enabled('vocus');          // flag
Integrations::set('vocus', true);        // persist one flag (the controller audits it)
Integrations::configured('vocus');       // anything entered? same checks the tiles used before the switches (backfill)
Integrations::ready('vocus');            // all required settings present (drives "Needs setup")
Integrations::skipIfDisabled('vocus', $run, 'JobName'); // jobs: skip the SyncRun + log, never a failure
```

## Where it is applied

| Layer | How |
| --- | --- |
| Routes | `integration:<key>` middleware (several keys allowed; `integration:{provider}` reads halo/itglue from the route). Disabled: JSON/API callers get 404 with a message, an Administrator opening a page (GET) is redirected to the integration's settings page, everyone else gets 404. |
| Navigation | `@integration('vocus') ... @endintegration` Blade directive (and `Integrations::all()` in the layout). |
| Sync | `SyncDispatcher` records a SyncRun marked `skipped: integration disabled` and dispatches nothing; every job re-checks with `skipIfDisabled`. |
| Scheduler | `ScheduleRegistrar` does not register the entries of a disabled integration (the scheduler is rebuilt every minute). |
| API | v1 route groups carry `integration:<key>`: domains, DNS, hosting, SSL, pricing = synergy; internet = vocus; tickets = halo. |
| Help | Client articles may declare `integration: vocus` in front matter; they are hidden while it is off. Integration set-up articles stay visible to staff. |
| Dashboards | Customer and System Status tiles of a disabled integration are not rendered (and the Synergy balance call is skipped). |

## Deploy

Migration `2026_12_11_000001_backfill_integration_switches` turns an integration on when it is configured and off
otherwise (HaloPSA URL + client ID, IT Glue / Synergy / IP2WHOIS API key, Vocus access key, Microsoft Partner
tenant + client ID + secret, Backups host). It never overwrites an existing `integrations` setting.

## Tests

`tests/TestCase.php` enables every integration before each test (inside the test transaction); tests of the switches
turn individual ones off with `Integrations::set()`.
