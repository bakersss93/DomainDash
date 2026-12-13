---
title: "Barracuda: connect, map clients, products, requests and billing"
summary: Create a BarracudaONE app, enter its credentials and the parent account ID, map Barracuda accounts to clients, set up customer requests, the quarantine portal link, the optional Email Gateway Defense API and HaloPSA billing.
category: integrations
order: 68
audience: integration
related: [halopsa-sync-and-mappings, sync-scheduler, users-roles-permissions-mfa, microsoft-partner-connection]
---

{company} can show each client's Barracuda products and their health, open alerts, reports and email statistics, and lets clients raise email-security requests as support tickets. Staff see every client under **Services > Barracuda**. Clients see only their own account under **Email security**. The Barracuda connection is read-only: nothing here can change a Barracuda setting.

## What you need

- A BarracudaONE **partner (parent) account** with at least one child account per customer.
- A user who can open **Global Settings > Apps & Credentials** in BarracudaONE (an administrator of the partner account).
- HaloPSA connected, if clients should be able to raise requests, and a ticket type mapping for the category **Email security** (see section 4).

## 1. Create the app in BarracudaONE

1. Sign in to BarracudaONE and open **Global Settings** (bottom left), then **Apps & Credentials** (also listed under **API Portal**).
2. Select **Create app**, enter a name (for example "{company} integration"), choose your **partner account** as the associated account, add a description and create the app.
3. Open the app and copy the **Client ID**. Copy the **Client secret** at once: Barracuda shows it only when the app is created or when you generate a new one. If it is lost, open the app and select **Generate new secret** (the old secret stops working immediately, so update {company} straight away).
4. On the app's details page, under **Associated account**, find the account number. For a partner app this is the **parent account ID**: the account whose child accounts are your customers.

> **Note:** Barracuda's public documentation describes creating the app and its credentials. It does not say where the parent account ID is displayed beyond the app's details page ("Associated account"); if you cannot see it there, ask Barracuda support.

Source: Barracuda Campus, "Generating and viewing credentials for custom apps", and the BarracudaONE API description.

## 2. Enter the connection

On **Admin > Settings > BarracudaONE > Connection**:

1. Enter **Client ID**, **Client secret** and **Parent account ID**, then **Save connection**. The secret is stored encrypted and is never shown again.
2. Select **Test connection**. A green message means a token was issued and the child accounts could be read.
3. Switch the integration on (the **Enable BarracudaONE** switch at the top), then **Sync now**.

{company} only ever sends your credentials to `https://data.barracudanetworks.com`, identifies itself with a User-Agent on every request (Barracuda requires this) and never follows redirects. If you see **403**, the app was created on a sub account: create it on the partner account. **401** or "client ID or secret was rejected": generate a new secret.

### Quarantine portal link

**Quarantine portal URL** is where users manage their own quarantined email. For Australia Barracuda documents `https://au.ess.barracudanetworks.com` as the Email Gateway Defense login address (also used by quarantine notifications). Other regions: ca., de., in., uk. and us. instead of au. The address must be https on `barracudanetworks.com`. Clients with the **Barracuda: link to the quarantine portal** permission see a button to it. Leave it empty to hide the button.

## 3. Map accounts to clients

Open the **Accounts** tab. Each Barracuda child account is listed with a suggested client (by name similarity). Select **Confirm suggestion**, or type a client and select **Map**. One account maps to one client; changes are written to the audit log. Only mapped accounts are read, and a client only ever sees its own account.

## 3a. Products: rename, switch off, add codes

Barracuda reports each product as a short code (for example `EGD`). Open **Settings > BarracudaONE > Products** to control how each code is shown. The list starts with the codes {company} knows about; some names are best guesses, so correct them to match what you sell.

- **Rename:** hover a row and select the pencil. **Name** is shown to staff and clients; **Category** is optional (empty uses the category Barracuda reports); **HaloPSA line description hint** suggests matching invoice lines when you link billing (see section 7). The code itself never changes.
- **Switch a product off** if you do not use it (the **Enabled** switch on the row). A disabled product is hidden from staff and client product lists and summaries and the dashboard, left out of billing checks (it is never flagged as "not billed"), and a client whose only products are disabled no longer sees the Email security page. Its data keeps syncing, so switching it back on shows it again straight away. Alerts are not tied to a product and are not affected.
- **Add product** to add a code Barracuda introduces later: enter the code exactly as Barracuda returns it (capital letters, digits and underscores), a name and, if you like, a hint.
- **New codes appear by themselves.** When a sync returns a code that is not in the list, {company} adds it (switched on, named after its code) with a **New** badge, and administrators get a notification. Open the row, give it a proper name (or switch it off) and save: the badge and the notification go away.
- **Delete** is only possible for a code you added or a sync found, that no client account currently has. Otherwise switch it off.

## 4. Customer requests

Barracuda's API cannot release a message, change allow and block lists or change policy, so clients raise **requests** that become HaloPSA tickets:

| Request | Permission | Default for Customer |
|---|---|---|
| Release a quarantined message | `barracuda.request.release` | off |
| Report a suspicious email (optional pasted headers, size-limited, kept only in the ticket) | `barracuda.request.report-suspicious` | off |
| Allow or block a sender | `barracuda.request.allowblock` | off |
| Change filter policy | `barracuda.request.policy` | off |

Turn each on per role under **Admin > Roles & Permissions**. On **Settings > BarracudaONE > Requests** you can switch a type off for everyone and set the ticket category (default **Email security**). Add a mapping with that service category under **Settings > HaloPSA > Tickets**, or clients are told to contact you directly.

## 5. What clients can see

| Permission | Shows | Default for Customer |
|---|---|---|
| `barracuda.view` | The Email security page | on |
| `barracuda.products.view` | Products and health | on |
| `barracuda.alerts.view` | Open alerts (links to Barracuda only when the link is https on barracudanetworks.com) | on |
| `barracuda.reports.view` | Value report and AI risk report | on |
| `barracuda.stats.view` | Email statistics | on |
| `barracuda.portal.link` | Quarantine portal button | on |

`barracuda.manage` (settings and mapping) and `barracuda.billing` are staff only.

## 6. Email statistics and the Email Gateway Defense API (optional, beta)

Without it, email figures come from the email widgets of the BarracudaONE **Value report**. If your reports carry none, the page shows "Email statistics are not available for this account".

Barracuda also has a separate **Email Gateway Defense API** (beta). Its documentation lists the **United States** (`api.barracudanetworks.com`) and **United Kingdom** (`uk.api.barracudanetworks.com`) only; no Australian address is documented. If Barracuda gave you URLs for another region choose **Other** and enter both the API base URL and the token URL (https, host ending `.barracudanetworks.com`, no redirects).

1. Create an application in the Barracuda Token Service (US: `https://login.bts.barracudanetworks.com/register`, UK: `https://uk.login.bts.barracudanetworks.com/register`) with the `ess:account:read` scope.
2. On **Settings > BarracudaONE > Connection** tick **Use the Email Gateway Defense API**, choose the region, enter the client ID and secret, **Save API settings** and **Test API**.
3. Accounts with the same ID as a mapped BarracudaONE account are used automatically; otherwise map them on the Accounts tab.

When the API works, statistics come from it; if it fails, {company} falls back to the Value report.

## 7. HaloPSA billing

On **Settings > BarracudaONE > Billing** (permission `barracuda.billing`, staff only) you choose whether active products without a billing line are flagged. The description hint per product that suggests invoice lines is set on the **Products** tab. Products switched off there are not compared or flagged. On **Services > Barracuda > a client** link each product to one of that client's HaloPSA recurring invoice lines. Each product shows **Linked**, **Not linked**, **Linked line inactive** or **Billed, product not active** (not activated or trial).

BarracudaONE reports no seat or licence counts. Quantities are compared only when a Value report carries a user or mailbox count; if one does, **Set HaloPSA to N** (confirmed and audited) writes it to the linked line. Clients never see billing.

## Sync

**Sync now**, or enable **Sync Barracuda** under **Sync scheduler**. Each run reads the child accounts, then products, open alerts (last 30 days) and the Value and AI risk reports of every mapped client. A problem with one account is recorded on that account and does not stop the others.
