---
title: "Microsoft 365 licensing: packages, assigned users and HaloPSA billing"
summary: Authorise the Microsoft Partner app to read each customer's licence packages and licensed users through GDAP, grant consent per customer, and compare with HaloPSA billing.
category: integrations
order: 66
audience: integration
related: [microsoft-partner-connection, halopsa-billing, sync-scheduler, users-roles-permissions-mfa]
---

{company} can show each client's Microsoft 365 licence packages (for example "Microsoft 365 Business Premium": purchased, assigned, available) and which users hold which licence. Staff see every client under **Services > Microsoft 365**. Customers see only their own client under **Microsoft 365** when their role has the `m365.view` permission. It is read-only towards Microsoft.

It uses the same app registration as the [Microsoft Partner connection](/support/help/integrations/microsoft-partner-connection) and works the way HaloPSA does ("app + user" with GDAP): a partner administrator signs in once, and {company} then asks Microsoft for a token for each customer tenant.

## What you need

- The Microsoft Partner connection saved (tenant ID, application ID, client secret) and customer tenants mapped to clients.
- An active **GDAP relationship** with each customer that includes the **Global Reader** role, assigned to a security group your authorising account belongs to.
- The app consented in each customer tenant (step 4).

## 1. Change the app registration in Entra (partner tenant)

The **Licensing** tab shows these steps (**Steps in Microsoft Entra**) and a **Values for Microsoft Entra** card with a Copy button for the redirect URI and each permission.

1. **App registrations >** the app used for the Connection tab **> Authentication.** Under **Supported account types** choose **Multiple Entra ID tenants** and **Allow all tenants** (older Entra screens call this "Accounts in any organizational directory (Multitenant)"). Customer tenants cannot use a single-tenant app. **Allow only certain tenants (Preview)** also works, but then every client tenant must be added to that list or its licences will stop syncing, so **Allow all tenants** is the simpler choice.
2. Still in **Authentication**, **Add a platform > Web** and add the **Redirect URI (platform: Web)** shown on **Admin > Settings > Microsoft Partner > Licensing** (use its Copy button). It must match exactly, and Microsoft only accepts https.
3. **API permissions > Add a permission > Microsoft Graph > Delegated permissions.** Add `LicenseAssignment.Read.All`, `User.Read.All`, `offline_access`, `openid` and `profile`. Do **not** add any ReadWrite permission: {company} never changes licences. Then select **Grant admin consent** for your own tenant.
4. **GDAP:** the account you authorise with must be in the security group that holds **Global Reader** for your customers' GDAP relationships (section 3).
5. Save the Connection tab, then **Authorise** (section 2) and, for each customer, **Grant consent** (section 4).

> **Note:** The existing application permissions (`DelegatedAdminRelationship.Read.All`) for the customer list stay as they are. Licensing only adds delegated ones.

## 2. Authorise

On **Admin > Settings > Microsoft Partner > Licensing** select **Authorise** and sign in with a **partner administrator account** that is in the GDAP security group with Global Reader and completes multi-factor authentication. The page then shows "Authorised as name on date". The refresh token is stored encrypted and replaced whenever Microsoft issues a new one. **Re-authorise** replaces it; **Disconnect** deletes it.

If the authorising account leaves, is disabled or the token is revoked, syncs show "reauthorise required". Re-authorise to continue.

## 3. GDAP role

Reading licence packages and users needs a read role in the customer tenant. **Global Reader** is enough and is what {company} expects. Add it to the GDAP relationship's access assignment for the security group your authorising account belongs to. If a customer shows "no access" or a 403, the relationship is not active, has expired, or the group does not hold the role.

## 4. Grant consent per customer tenant

Under GDAP the app must be consented in **every** customer tenant. In **Licensing**, each mapped client shows a consent status. **Grant consent** opens Microsoft's tenant-wide admin consent page for that customer. Sign in with:

- an account that has the **Cloud Application Administrator** or **Application Administrator** role in that customer's GDAP relationship (add one of these roles to the relationship for consenting, and remove it afterwards if you prefer), or
- the customer's own administrator, who can open `https://login.microsoftonline.com/{customer tenant ID}/adminconsent?client_id={your application ID}` themselves. {company} then records "Granted" when the next sync succeeds.

When Microsoft answers with a consent error (AADSTS65001) during a sync, the status turns **Missing** and the client's page explains it. After consenting, the status turns **Granted** and **Sync now** reads the tenant.

## 5. Sync

**Sync now** (per client or for all) queues a background job. To run it automatically enable **Sync Microsoft 365 licences** under **Admin > Settings > Sync scheduler**. A problem in one tenant (consent missing, no GDAP role, Microsoft throttling with a Retry-After) is recorded for that client and never stops the others.

Friendly product names come from a list shipped with {company}. To refresh it from Microsoft run `php artisan m365:refresh-product-names` on the server.

> **Note:** Licence pools of 10,000 or more seats (free and trial products) are listed but left out of totals and warnings.

## Warnings on the list

| Warning | Meaning |
|---|---|
| Suspended / warning | A package is suspended, expiring or locked out |
| Unassigned | Licences bought but not assigned to anyone |
| Over-assigned | More assigned than purchased |
| Disabled users licensed | Disabled accounts still holding licences (a common saving) |
| Billing mismatch | Billed in HaloPSA differs from purchased (needs the billing permission) |

## HaloPSA billing comparison

Users with the staff-only `m365.billing` permission see a **Billing** column on a client's page. **Link to HaloPSA** picks one of that client's recurring invoices and a line on it. {company} then shows the quantity billed on that line next to the purchased and assigned quantities and flags differences. **Refresh billed quantities** re-reads HaloPSA (it also happens after each sync).

When the billed quantity differs, **Set HaloPSA to N** writes the purchased quantity into that recurring invoice line after you confirm. Only the line's quantity changes, and the change is audited. This changes what the client is billed, so check it first. Nothing is pushed automatically.

## Security and audit

- Only `login.microsoftonline.com` and `graph.microsoft.com` are called; redirects are not followed and next-page links must stay on the Graph host.
- Tenant IDs must be GUIDs. The sign-in and consent state and PKCE verifier are single use.
- Tokens are never logged or audited. Audit events: `m365.authorise`, `m365.disconnect`, `m365.consent`, `m365.sync.*`, `m365.billing.*`.
- Names and sign-in names of client staff are stored (nothing else about them). Customers can only ever see their own client's data.

## Troubleshooting

| Message | Cause |
|---|---|
| Consent missing / AADSTS65001 | Use **Grant consent** for that customer |
| No access / 403 | GDAP relationship inactive, or the group lacks Global Reader |
| MFA required | Re-authorise with an account that completes MFA |
| Reauthorise required | Refresh token expired or revoked, or the client secret expired |
| Throttled | Microsoft asked to slow down; the next sync retries |
