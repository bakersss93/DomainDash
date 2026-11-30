---
title: Turning integrations on and off
summary: Each integration has an Enable switch. What it hides, what it stops, and what the Settings tiles mean.
category: platform
order: 5
audience: integration
related: [sync-scheduler, users-roles-permissions-mfa]
---

{company} works with several outside services. Each one has its own **Enable** switch at the top of its settings page, so you only see and run what you actually use. The switches are for Administrators only, and every change is written to the audit log as `integration.enabled` or `integration.disabled`.

**Where:** **Admin > Settings**, open the integration's tile, switch **Enable ...** on or off.

## The switches

| Integration | When it is off |
| --- | --- |
| HaloPSA | Support > Tickets disappears for staff and customers (tickets come from Halo), Halo mapping and billing screens are hidden, Halo syncs and billing pushes do not run. Support > Help stays. |
| IT Glue | The IT Glue organisation picker, sync buttons and syncs are hidden or stopped. |
| Synergy Wholesale | Domains (and DNS), Hosting, SSL and Domain Pricing disappear for staff and customers, and their syncs stop. Switching it off needs an extra confirmation tick because it is most of the product. |
| Vocus Wholesale | Services > Internet disappears for staff and customers, Vocus syncs and polling stop, the internet tiles leave the dashboards. |
| IP2WHOIS | No WHOIS lookups are made; domains keep the WHOIS data they already have. |
| Microsoft Partner | Services > Microsoft 365 disappears for staff and customers, tenant mapping and partner syncs stop. Client Microsoft **sign-in** is separate (see below). |
| Backups | The scheduled backup does not run. |

Turning an integration off never deletes anything: credentials, mappings and synced data are kept, and switching it back on brings everything back. The API answers `404` with a message for endpoints of an integration that is off.

## Reading the Settings tiles

Every tile on **Admin > Settings** has its status in the same top-right spot.

- **Enabled** (green) or **Disabled** (grey) is the switch. For **Email** it means SMTP is configured, for **Platform HTTPS** that a valid certificate is active, for **Single sign-on** that a staff connection or client Microsoft sign-in is on.
- **Needs setup** under **Enabled** means the switch is on but required settings are missing, so the integration is on and not working yet. Open the tile and finish the Connection tab.

## Single sign-on is separate

Staff SAML connections and client Microsoft sign-in have their own enable settings on **Admin > Settings > Single sign-on**. They do not depend on the Microsoft Partner switch: you can sign in with Microsoft without the partner integration, and the other way round.

## Existing installations

When this feature was introduced, every integration that was already configured was switched on and the rest were switched off, so nothing that was in use disappeared.
