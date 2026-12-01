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

Every sign-in, MFA event, impersonation and permission change is written to [Audit Logs](/support/help/security/audit-logs-and-retention).
