# Plan: Microsoft 365 services section (licence packages and assignments)

Status: **implemented (Nov 2026).** See docs/microsoft-partner-connection.md section 7 for how it works.

Owner decisions applied: customers see packages AND which users hold which licence (`m365.view`, customer-grantable, granted to the Customer role by default); the existing Partner app is reused (made multi-tenant with delegated permissions); GDAP role is Global Reader; HaloPSA billing comparison is in the first release.

Deviations from this plan:
- One extra delegated scope pair for sign-in (`openid`, `profile`) and a single redirect URI that serves both the Authorise sign-in and the per-tenant admin consent answer.
- Per-tenant consent is a first-class step (status per tenant, "Grant consent" via the tenant-wide admin consent URL); the Partner Center consent API is not used.
- Only users that hold a licence are stored. SKU pools of 10,000+ seats (free/trial) are excluded from totals and warnings.
- Billing: the link is per client + SKU to a HaloPSA recurring invoice line, with an explicit staff-only "Set HaloPSA to N" push (the Vocus flow also writes lines, so the same capability is offered). `m365.billing` is staff only.
- Staff list/detail are available to Administrator and Technician with `m365.view`; authorise / disconnect / consent are Administrator only.
- Product names ship as a full snapshot of Microsoft's CSV (not a subset) plus an admin command to refresh it.

## Goal

A **Services › Microsoft 365** section that, for each client linked to a Microsoft tenant, shows:

1. **Licence packages (subscriptions)** — product name (e.g. "Microsoft 365 Business Premium"), purchased, assigned,
   available, status (enabled / warning / suspended), renewal or expiry where Microsoft provides it.
2. **Who has what** — each user in the client's tenant with the licences assigned to them, and unassigned (wasted)
   licences highlighted.
3. Later: reconcile against HaloPSA billing (licences billed vs licences in the tenant).

Staff see every client; customers see only their own tenant, read-only, behind a new permission.

## What already exists that this builds on

- **Microsoft Partner connection** (Settings › Microsoft Partner): lists customer tenants and maps each one to a
  DomainDash client (`clients.microsoft_tenant_id`). That mapping tells us *which tenant belongs to which client*.
- Encrypted settings, the sync scheduler/queue, the audit log, the permissions matrix and the customer
  "services" pages pattern (internet services).

## How DomainDash would read licence data (verified against Microsoft Learn)

| Data | Graph call | Least-privilege permission |
|---|---|---|
| Licence packages per tenant | `GET /subscribedSkus` | `LicenseAssignment.Read.All` (delegated or application) |
| Users and their licences | `GET /users?$select=id,displayName,userPrincipalName,accountEnabled,assignedLicenses` | `User.Read.All` (`LicenseAssignment.Read.All` covers assignments; user list needs a user-read permission) |
| Friendly product names | Microsoft's published "Product names and service plan identifiers for licensing" list (CSV) | none — cached file, refreshed periodically |

Delegated calls to `subscribedSkus` also need the signed-in admin to hold an Entra role such as **Global Reader** or
**Directory Readers** in the customer tenant.

### The access model: GDAP "app + user" (the HaloPSA approach)

Microsoft's guidance for partners using **GDAP** (the current partner access model) is:

- **Application-only access to customer tenants is not pre-consentable under GDAP.** It would need an admin in *each*
  customer tenant to consent manually. Not practical for many clients.
- The supported pattern is **"app + user"** (the *secure application model*): a multi-tenant app registered in the
  partner tenant, and a partner staff account that is in a GDAP security group with a read-only role (e.g.
  **Global Reader** or **Directory Readers**) for the customers. An admin signs in once ("Authorise", as in HaloPSA);
  DomainDash stores the refresh token (encrypted) and requests a token **per customer tenant** to read that tenant's
  licences.

This is why HaloPSA shows delegated permissions, an "Authorise" step and "Please save before authorising".

**Proposed permissions (read-only, delegated):** `User.Read.All`, `LicenseAssignment.Read.All`, `offline_access`.
We would **not** request `LicenseAssignment.ReadWrite.All` (HaloPSA asks for it because it can change licences);
DomainDash would only display.

## Proposed design

1. **Settings › Microsoft Partner › Licensing** (extends the existing tab)
   - Shows the redirect URI and the exact permissions to add (copy buttons), and a link to the setup guide.
   - App ID / secret (can be the same multi-tenant app or a dedicated one), **Authorise** button (admin sign-in,
     authorization code + PKCE), status: authorised as *name*, token health, last sync.
   - Clear guidance that the authorising account must be in a GDAP security group with Global Reader or
     Directory Readers for the customers.
2. **Sync** (queue job + optional schedule, like other integrations)
   - For each mapped client tenant: fetch `subscribedSkus` and licensed users; store snapshots in new tables
     `m365_subscriptions` (tenant, skuId, skuPartNumber, friendly name, enabled/suspended/warning units, consumed) and
     `m365_user_licenses` (tenant, user object id, display name, UPN, enabled, skuIds).
   - Per-tenant errors (e.g. no GDAP role for that customer) are recorded and shown, never stop the whole sync.
   - Only Microsoft hosts, no redirects, GUID-validated tenant IDs (same safeguards as the Partner connection).
3. **Staff UI: Services › Microsoft 365**
   - List of clients with tenant, total licences, assigned, unassigned, any warnings/suspended.
   - Client detail: subscriptions table and a users × licences view; filter "unassigned licences", "disabled users
     still holding licences" (common savings).
4. **Customer UI** (permission `m365.view`, granted per role on the Permissions page; off by default for Customer)
   - Read-only view of their own tenant's packages and assignments only. No admin actions.
5. **Audit & privacy**
   - Audit authorise/de-authorise and syncs. Store only what is shown (names, UPNs, licence IDs) — no mailbox or
     sign-in data. Note in the privacy section that user names/UPNs of client staff are stored.
6. **Later (separate phase): HaloPSA billing reconciliation** — compare licence counts per SKU with the HaloPSA
   recurring invoice lines for that client and flag differences.

## Open questions for the owner

1. Should customers see **who** has each licence, or only package totals?
2. Use the **same** app registration as the Partner connection, or a **separate** one for licensing? (Separate is
   cleaner: the Partner connection stays app-only and minimal.)
3. Which GDAP role do your relationships already include — Global Reader, Directory Readers, or something else?
4. Is HaloPSA billing reconciliation wanted in the first release, or later?

## Rough effort

Settings + authorise flow + token storage: medium. Sync + tables: medium. Staff and customer UI: medium.
Tests with faked Graph responses throughout. Halo reconciliation: separate, medium.

## References (Microsoft Learn)

- List subscribedSkus — permissions and roles: https://learn.microsoft.com/graph/api/subscribedsku-list
- Migrate CSP applications to GDAP (application consent, app + user): https://learn.microsoft.com/partner-center/developer/gdap-and-secure-application-model
- Call Microsoft Graph from a CSP application: https://learn.microsoft.com/graph/auth-cloudsolutionprovider
- Product names and service plan identifiers for licensing: https://learn.microsoft.com/entra/identity/users/licensing-service-plan-reference
