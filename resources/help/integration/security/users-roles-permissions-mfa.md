---
title: Users, roles, permissions and the MFA policy
summary: Create users, give them roles, grant or revoke permissions per role and set multi-factor authentication rules.
category: security
order: 50
audience: integration
related: [staff-sso-saml, client-microsoft-sign-in, api-keys-and-scopes]
---

## Roles in {company}

| Role | For | Notes |
|---|---|---|
| **Administrator** | Owners and senior staff | Has every permission. Can use the whole **Admin** menu. |
| **Technician** | Your support staff | Works with the permissions assigned to the role. Staff role. |
| **Customer** | Your clients' users | Sees only the clients they are assigned to. |

You can add more roles on **Admin > Roles & Permissions**. A role is just a named bundle of permissions, and every role you create appears in the **Permission Group** list when you create or edit a user. A custom role counts as a staff role if it holds any staff-only permission (below), otherwise it is a customer role.

## Staff and Clients

**Admin > Users** has two tabs with a count on each:

* **Staff**: people who hold a staff role (Administrator or Technician). Your own team.
* **Clients**: everyone else, the customer users who sign in to see their organisation's services.

Use the search box and the role filter inside either tab. A staff account is never linked to a client organisation; a client account always is.

## Create a user

1. **Admin > Users**, then **New staff user** or **New client user** (or the create button, then choose the type).
2. **Account type** comes first:
   * **Staff**: pick Administrator or Technician. There is no organisation picker. Only Administrators can assign the Administrator role.
   * **Client**: pick a customer role and at least one **Client Organisation**. Staff roles cannot be given to a client.
3. **Personal Information**: **First Name**, **Last Name**, **Email Address**.
4. **Enable user account**: disabled users cannot log in. **MFA Policy**: see below.
5. **Password & Security > Set Password** is optional. Leave it empty and send a reset link later.
6. **Save user**.

The server enforces these rules, so a staff account cannot be saved with organisations and a client account cannot be saved without one. The API (`POST /api/v1/users`) follows the same rules: a staff role cannot come with `client_ids`, and a customer role needs at least one.

**Changing the type.** On **Edit User** an Administrator can switch an account between Staff and Client. You must tick the confirmation; the user is signed out everywhere, the single sign-on link that belonged to the old type is removed, switching to Staff removes the organisations, and the change is audited.

**Staff with organisation links.** If an older staff account still has client organisations, its edit page shows a notice and an Administrator can press **Remove organisation links** (audited). Nothing is removed automatically. Such an account can still sign in with staff Microsoft sign-in.

Administrators also see **Enable Microsoft sign-in** (off by default; for Staff it means the staff SAML connection, for Clients it means Microsoft sign-in with their own work account; required before the person can use Microsoft sign-in, see [Staff SSO](/support/help/security/staff-sso-saml) and [Client Microsoft sign-in](/support/help/security/client-microsoft-sign-in)).

On **Edit User** you can also use **Reset Password** (set a password or **Send reset email**), **Unlink Microsoft account**, the sign-in policy exception **May also use a password**, impersonate the user (needs `users.impersonate`; sessions end after 60 minutes by default) and **Delete User**.

> **Warning:** Public registration is switched off. All accounts are created by administrators (or the API).

## Roles and permissions

**Admin > Roles & Permissions** shows one card per role with a checkbox for every permission.

- Tick or untick permissions and select **Save permissions** for that role.
- **Create role/group** adds a new role. **Delete role** works only for roles with no users, and never for Administrator.

### Staff-only permissions

These can only be held by **Administrator** and **Technician**. If you try to grant one to any other role the page refuses with "These permissions are staff-only":

`domains.manage`, `domains.transfer`, `domains.register`, `domains.renew`, `services.manage`, `ssl.manage`, `internet.manage`, `clients.view`, `clients.manage`, `users.view`, `users.manage`, `users.impersonate`, `settings.manage`, `apikeys.manage`, `analytics.view`, `sync.run`, `domain-pricing.view`, `domain-pricing.manage`, `help.integrations.view`.

### Customer-facing permissions

| Permission | What it controls for customers |
|---|---|
| `domains.view` | The **Domains > Manage** list |
| `dns.manage` | Adding, editing and deleting DNS records and DNS options (not given to Customer by default) |
| `services.view`, `ssl.view` | Service and SSL visibility |
| `tickets.create` | Granted to Customer by default |
| `internet.view` | **Internet** pages (Customer by default) |
| `internet.diagnostics` | The connection test (also needs the per-client option) |
| `internet.order`, `internet.cancel` | Requesting a new service or a cancellation (also need the Vocus customer-request options) |

Customer help articles that describe a feature are hidden from users who lack that feature's permission.

### Help permission

`help.integrations.view` ("Help: integration set-up guides") controls the integration articles in **Support > Help**, including this one. Administrators and Technicians have it by default. Untick it on the Technician card and **Save permissions** to hide those articles from technicians.

## MFA policy

- **Roles that must use MFA:** by default **Administrator** and **Technician**, set by `MFA_REQUIRED_ROLES` in `.env`. Their users can only reach the MFA setup page until they enrol.
- **Per user (MFA Policy):** **Enabled (user can configure)**, **Enforced (required)** or **Disabled**. Disabled is not accepted for roles that must use MFA.
- **Global defaults:** **Admin > Settings > MFA and audit > Multi-factor**:
  - **Remember a browser for (days)** (1 to 365), with **Allow remembered devices**.
  - The only second factor is an authenticator app (TOTP). An "email one-time passcode" option is not offered because it is not implemented.
  - **Issuer label**: the name shown in the authenticator app.
  - **Allow recovery codes**: stored, but not yet enforced; recovery codes are always available. Users are shown eight single-use recovery codes when they finish enrolment, and can regenerate them from Account Settings with a current authenticator code (audited). Recovery codes are accepted at the sign-in code step.
- **Microsoft sign-in:** you can trust Microsoft's own MFA per staff connection or for clients. Default is off. See [Staff SSO](/support/help/security/staff-sso-saml).

Users enrol themselves: see the customer article [Setting up and using MFA](/support/help/getting-started/setting-up-mfa).

### Locked-out user

- A user who lost their phone: an administrator can reset their MFA from the **Admin > Users** list with the **Reset MFA** icon, then the user enrols again.
- A locked-out administrator: on the server run `php artisan domaindash:mfa-reset admin@example.com`. As a last resort set `MFA_ENFORCE=false` in `.env`, run `php artisan config:clear`, fix the problem, then set it back.

## Sign-in session timeouts

**Admin > Settings > MFA and audit > Sessions** (Administrators only) controls how long a signed-in session lasts for **everyone**, whether they sign in with a password, with Microsoft or with a "Keep me logged in" cookie. Staff and clients have separate values. Changes are audited as `settings.session_timeouts.updated` and apply to sessions that are already open.

| Setting | Staff default | Clients default | Meaning |
| --- | --- | --- | --- |
| **Idle timeout (minutes)**, 5 to 1440 | 60 | 120 | Signed out after this long with no activity. |
| **Maximum session length (hours)**, 0 = no limit | 12 | 24 | Signed out this long after signing in, even if the person is busy. |
| **Allow Keep me logged in** | on | on | Off: the checkbox does nothing and any remembered sign-in stops working. |
| **Keep me logged in for up to (days)**, 1 to 90 | 7 | 30 | How long a remembered sign-in is honoured after the browser was closed. |

- **What counts as activity:** page visits and actions. Pages that poll in the background (the notification centre, the sync progress and worker status, the MFA setup check) never count, so a forgotten open tab does not keep you signed in. Activity is recorded at most once a minute, so the idle timeout can be up to a minute early.
- **Warning:** two minutes before the idle timeout a notice appears ("You'll be signed out soon"). **Stay signed in** counts as activity; ignoring it signs you out. A warning about the maximum session length has no Stay button, because that limit cannot be extended.
- **Signed out:** the person lands on the sign-in page with their email filled in and a message ("You were signed out after a period of inactivity." or "Your session reached its maximum length. Please sign in again."). Background and API-style requests get a 401 with the same message.
- **Keep me logged in:** a remembered sign-in only restores a session after the browser was closed and only for the configured number of days. It then counts as a new sign-in (idle timeout and maximum length start again), but the days do not restart. A newer "Keep me logged in" sign-in on another device restarts the days. A session ended by a timeout also ends the remembered sign-in. The checkbox is shown to everyone unless remembering is off for both staff and clients, because the sign-in page does not know who is typing; where it is off for the person's group the choice is simply ignored.
- **Impersonation:** an administrator who impersonates someone is timed with the administrator's own staff limits, never the person's.
- **Microsoft re-sign-in window:** this is separate from **Admin > Single sign-on > Require Microsoft sign-in again** (default 12 hours for staff, 24 for clients), which is about when Microsoft last authenticated the person. Both apply to Microsoft sessions and whichever limit is reached first ends the session; a remembered Microsoft sign-in never outlives either. Password sessions use the settings here only.

Every sign-in, MFA event, impersonation and permission change is written to [Audit Logs](/support/help/security/audit-logs-and-retention).
