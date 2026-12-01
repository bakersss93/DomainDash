---
title: IP2WHOIS (WHOIS lookups)
summary: Add an IP2WHOIS API key so {company} can fetch WHOIS data for domains the registrar cannot describe.
category: integrations
order: 60
audience: integration
related: [synergy-wholesale]
---

Some domains (for example certain country domains) are not described fully by the registrar API. {company} can fall back to IP2WHOIS to fill in WHOIS details such as nameservers and registration dates for those domains.

**Where:** **Admin > Settings > IP2WHOIS > Connection** (card "IP2WHOIS API").

## Get a key

Create an account at IP2Location.io and use the **IP2WHOIS** API key from your account. The page itself says "Get your key from IP2Location.io under IP2WHOIS". Plan limits and pricing are set by IP2Location, so check their site.

## Enter it

1. Open **Admin > Settings** and select the **IP2WHOIS** tile.
2. Paste the **API key** and select **Save API key**. It is stored encrypted and never displayed again.

## Turn it on

1. Open **Admin > Settings > IP2WHOIS**.
2. At the top of the page, switch **Enable IP2WHOIS** on. Only an Administrator can do this, and the change is recorded in the audit log (`integration.enabled`).
3. On **Admin > Settings** the tile now shows **Enabled**. If it also shows **Needs setup**, the switch is on but required settings are still missing, so nothing works yet. Finish the Connection tab.

While the switch is off, no WHOIS lookups are made and the WHOIS sync button is hidden; domains keep the WHOIS data they already have. Your saved credentials and data are kept, so you can switch it back on at any time.

## Run a WHOIS sync

1. On the same page select **Sync WHOIS for selected domains**.
2. Choose the domains in the dialog and start the sync.

You can also sync a single domain from **Domains > Manage**: open a domain's details panel and select **WHOIS sync**.

The WHOIS details then appear on each domain's **Overview** page, and nameserver information is filled in where the registrar had none.

## Troubleshooting

- **Nothing happens or an error appears:** check the key and your IP2Location plan's quota.
- **No data for a domain:** some registries don't publish WHOIS data. Check **Admin > Audit Logs > Integration Outbound** (provider IP2WHOIS) for the response.
