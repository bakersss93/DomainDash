# Microsoft Partner connection (CSP / GDAP customer tenants)

Settings > Microsoft Partner lets an MSP read its list of Microsoft customer tenants and map each one to a DomainDash client. The mapping fills `clients.microsoft_tenant_id`, which is what locks a client's users to their own Microsoft tenant for client Microsoft sign-in (see `microsoft-sign-in.md`). It is read-only towards Microsoft and works for any MSP that is a Microsoft partner.

## 1. Which Graph endpoint and permission

Both are verified against Microsoft Learn (Graph v1.0, application permission, client credentials):

| Source (setting) | Endpoint | Least-privileged application permission | Returns |
|---|---|---|---|
| Delegated admin customers (default) | `GET /tenantRelationships/delegatedAdminCustomers` | `DelegatedAdminRelationship.Read.All` | `id` (the customer tenant ID), `displayName` |
| Contracts | `GET /contracts` | `Directory.Read.All` | `customerId` (tenant ID), `defaultDomainName`, `displayName` |
| Both | both calls, merged by tenant ID | both permissions | name plus default domain |

Recommendation: start with the default (narrow permission). `Directory.Read.All` is a broad directory permission, so use the Contracts source only if you want the customer's default domain, which improves automatic suggestions (the delegated endpoint gives no domain). `/contracts` only lists customers of a legacy reseller (CSP) relationship; `delegatedAdminCustomers` lists GDAP customers. If you have both kinds pick "Both".

## 2. Register the app in YOUR partner tenant

1. Entra admin centre of the partner tenant > App registrations > New registration. Name it for example "DomainDash partner sync". Supported account types: **Multiple Entra ID tenants** with **Allow all tenants** (Microsoft's newer name for "Accounts in any organizational directory"; required for Microsoft 365 licensing, which reads each customer tenant through GDAP). "Allow only certain tenants (Preview)" also works if you add every client tenant ID to it as you onboard clients. Add the redirect URI later from the Licensing tab (platform **Web**); tenant listing alone does not need one.
2. Copy the Directory (tenant) ID and the Application (client) ID.
3. Certificates and secrets > New client secret. Copy the secret VALUE (not the secret ID) now; it is shown once. Note the expiry date and rotate before it.
4. API permissions > Add a permission > Microsoft Graph > Application permissions > add `DelegatedAdminRelationship.Read.All` (and `Directory.Read.All` only if you chose Contracts/Both).
5. Click Grant admin consent for the partner tenant. A Global Administrator must do this; without it Microsoft answers 403.

## 3. Configure DomainDash

Settings > Microsoft Partner > Connection: enter the partner tenant ID, application ID and secret, choose the source, Save. The secret is stored encrypted, never shown again (the field shows `********`) and left unchanged when you save with the field untouched or blank. Use Test connection to confirm a token is issued and the list is readable, then Sync now.

Sync runs on the queue worker like the other integrations (Sync scheduler shows runs and worker health). To refresh automatically enable "Sync Microsoft partner customer tenants" under Settings > Sync scheduler.

## 4. Mapping tenants to clients

Settings > Microsoft Partner > Customer tenants lists every tenant. For unmapped tenants DomainDash suggests a client:

1. Domain match: the tenant's default domain equals a domain managed for the client, or the e-mail domain of the client or its users (free mail providers such as gmail.com are ignored).
2. Name similarity: the tenant display name or `*.onmicrosoft.com` prefix resembles the client's business name (legal suffixes like Pty Ltd are ignored; threshold 82%).

Suggestions are never applied automatically. An administrator confirms the suggestion, picks another client, changes or clears a mapping. Rules:

- One tenant maps to one client, and a client has one tenant. Mapping a tenant that belongs to another client moves it; mapping a client that already has a tenant replaces that tenant.
- Any change signs out the affected client's users (their sessions were issued under the old trust) and is audited (`client.sso_settings.changed` plus `partner.mapping.confirmed` / `partner.mapping.cleared`).
- The client's edit page shows the mapped partner customer. Tenants that drop out of Microsoft's list are flagged "Not in last sync" but their mapping is kept.

## 5. Security notes

- Fixed hosts only: `login.microsoftonline.com` (token) and `graph.microsoft.com` (data). Redirects are never followed. `@odata.nextLink` is followed only when it is https on exactly `graph.microsoft.com` (default port, no credentials); anything else stops the sync.
- Tenant and application IDs must be GUIDs before they reach a URL.
- The access token is cached encrypted until shortly before expiry; rotating the secret invalidates the cache. Secrets never reach the audit log, logs or error messages (Microsoft errors are reduced to the AADSTS code or Graph error code plus a fixed hint).
- Screens and endpoints are Administrator only.
- Audit events: `partner.settings.updated`, `partner.sync.started|completed|failed|test_ok|test_failed`, `partner.mapping.confirmed|cleared`.

## 6. Troubleshooting

| Message | Cause |
|---|---|
| AADSTS7000215 | Wrong secret (use the VALUE, not the ID) |
| AADSTS7000222 | Secret expired |
| AADSTS700016 / AADSTS90002 | Application ID or tenant ID not found |
| HTTP 403 Authorization_RequestDenied | Permission missing or admin consent not granted |
| Empty list | The partner has no customers of that relationship type; try "Both" |

## 7. Microsoft 365 licensing (delegated "app + user", per-customer consent)

Settings > Microsoft Partner > Licensing extends the same app so Services > Microsoft 365 can show each client's licence packages and licensed users (`GET /subscribedSkus`, `GET /users?$select=id,displayName,userPrincipalName,accountEnabled,assignedLicenses`). It is read-only and uses **delegated** permissions, because under GDAP application-only access to customer tenants is not supported for partner-developed apps.

### What Microsoft Learn says (verified Nov 2026)

- Partner apps that call customer tenants must be **multi-tenant** and registered in the partner tenant. Under GDAP the old pre-consent through the AdminAgents group no longer exists: "either the customer or an admin with an on-behalf-of relationship to the customer consents to allow the partner-managed applications to use their tenant". Explicit application-only consent is not supported; **app + user** is, and consent is needed in **every** customer tenant. (learn.microsoft.com/partner-center/developer/gdap-and-secure-application-model, learn.microsoft.com/partner-center/customers/gdap-faq)
- Token flow: the partner user signs in once against the partner tenant. The stored refresh token is then redeemed against the **customer tenant's** token endpoint ("you take the initially generated token and exchange it for a token that's generated against the customer tenant ... possible because of the GDAP relationship/roles and the application consent"). Each redemption returns a new refresh token with a 90-day lifetime, so the latest one must be stored. The sign-in must use MFA. (same page; learn.microsoft.com/graph/auth-cloudsolutionprovider describes the same pattern with `/{customer tenant}/oauth2/token`; DomainDash uses the v2.0 endpoint with scope `https://graph.microsoft.com/.default offline_access`.) Calling Graph from a partner app is supported for directory resources such as users and organization, which covers `/users` and `/subscribedSkus`.
- Who can consent: the Partner Center consent API needs a GDAP relationship role of **Application Administrator** or **Cloud Application Administrator** (the partner user must also be in AdminAgents). Manually, an admin in the customer tenant (or the partner with one of those roles) opens `https://login.microsoftonline.com/{customertenant}/adminconsent?client_id={appid}`. DomainDash uses this tenant-wide admin consent URL.
- Role for reading: **Global Reader** in the GDAP relationship (see plan: `subscribedSkus` delegated needs a directory read role such as Global Reader or Directory Readers).

### Entra changes to the app

1. Authentication > Supported account types: **Multitenant**.
2. Authentication > Web redirect URI: the value shown on the Licensing tab (`{APP_URL}/admin/settings/microsoft-partner/callback`, https when HTTPS is configured). The same URI receives the sign-in answer and the admin consent answer.
3. API permissions > Microsoft Graph > **Delegated**: `LicenseAssignment.Read.All`, `User.Read.All`, `offline_access`, `openid`, `profile`; grant admin consent in the partner tenant.

### Flow in DomainDash

- **Authorise**: authorization code + PKCE (S256) against `login.microsoftonline.com/{partnerTenantId}`, `prompt=select_account`. `state` and the PKCE verifier live in the server session, are bound to the flow kind and are single use (10 minute lifetime). The ID token (received from the token endpoint over TLS) is checked for tenant (must be the partner tenant), audience and nonce. The refresh token is stored in the encrypted setting `microsoft_partner_auth` together with "authorised as" name/UPN and date. **Re-authorise** replaces it; **Disconnect** deletes it.
- **Per tenant**: `POST https://login.microsoftonline.com/{customerTenantId}/oauth2/v2.0/token` with `grant_type=refresh_token`, the app credentials and scope `https://graph.microsoft.com/.default offline_access`. A returned refresh token replaces the stored one (rotation, under a lock). Access tokens are cached encrypted per tenant until shortly before expiry.
- **Consent**: **Grant consent** (Administrator) redirects to the admin consent URL for the client's tenant with a single-use `state`; the callback requires `admin_consent=True`, a GUID `tenant` equal to the requested tenant, and records "granted". Microsoft consent errors during a sync (AADSTS65001, 90094, 700016, 500011) mark the tenant "consent missing".
- **Sync** (queue job `SyncM365LicensingJob`, optional schedule "Sync Microsoft 365 licences", "Sync now" per client and for all): per mapped client; pagination follows `@odata.nextLink` only on https `graph.microsoft.com`; no redirects; 30 s timeouts. Errors are recorded per client (`m365_tenant_states`): consent missing, no GDAP role (AADSTS50020 or Graph 403), MFA required, re-authorise required, throttled (429 with `Retry-After`), and never stop the other tenants.
- **Snapshots**: `m365_subscriptions`, `m365_user_licenses` (only users that hold a licence), `m365_tenant_states`, `m365_billing_links`. Clearing or changing a client's tenant mapping deletes its snapshots, consent state and billing links.
- **Product names**: `resources/data/m365-products.json` (generated from Microsoft's "Product names and service plan identifiers for licensing" CSV, 600+ SKUs); `php artisan m365:refresh-product-names` downloads the current CSV from `download.microsoft.com` (https only, hosts `download.microsoft.com` and `learn.microsoft.com`, redirects only followed to those hosts) into `storage/app/m365-products.json`, which wins over the bundled list.
- **HaloPSA billing comparison** (permission `m365.billing`, staff only): a subscription is linked to one recurring invoice line of the client's HaloPSA recurring invoices (`GET /api/RecurringInvoice?client_id=...&includelines=true`). The line quantity (`qty_order`, the field the Vocus billing sync writes) is stored as the billed quantity and compared with purchased and assigned. Status: not linked, match, mismatch (billed differs from purchased), plus a flag when assigned exceeds billed. "Set HaloPSA to N" (confirmation + audit) sends the line back to `POST /api/RecurringInvoice/updatelines` with only `qty_order` changed.
- **Access**: authorise, disconnect, consent and the callback are Administrator only. Staff (Administrator, Technician) with `m365.view` see every client; customers with `m365.view` see only the clients they are assigned to (`M365SubscriptionPolicy`), never billing, Halo or sync details. `m365.billing` is in `StaffPermissions::STAFF_ONLY`.
- **Audit events**: `m365.authorise`, `m365.authorise.failed`, `m365.disconnect`, `m365.consent`, `m365.consent.failed`, `m365.sync.requested|started|completed|tenant_failed`, `m365.billing.linked|unlinked|pushed`, `m365.product_names.refreshed`. Tokens never reach the audit log.
- Free or trial pools of 10,000 or more seats are listed but excluded from totals and warnings.

## 8. Future ideas (not built)

- Auto-create clients from unmapped tenants, GDAP relationship expiry warnings, and showing tenant health on the client dashboard.
- Automate consent through the Partner Center consent API instead of the admin consent URL.
