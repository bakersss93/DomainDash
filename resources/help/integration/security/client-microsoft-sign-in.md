---
title: Client Microsoft sign-in and the login-method policy
summary: Let client users sign in with their own Microsoft work accounts, and decide whether passwords are still allowed.
category: security
order: 20
audience: integration
related: [staff-sso-saml, microsoft-partner-connection, users-roles-permissions-mfa, audit-logs-and-retention]
---

Clients do not get their own Entra app and there is no group mapping. You register **one** multi-tenant app in your own Entra tenant. A client user whose organisation has a Microsoft work or school account can then sign in with Microsoft, but **only if you already created that user** in {company} **and switched on Enable Microsoft sign-in for them** (section 3). Unknown people are refused and never created.

There is no always-visible Microsoft button on the login page. People type their email first; if their account is set up for Microsoft sign-in they are taken to the **Single sign-on** view (see [Logging in](/support/help/getting-started/logging-in)). Everyone else just sees the password form, so the page never reveals which addresses exist.

## 1. Register the app in Entra

1. Entra > **Identity > Applications > App registrations > New registration**.
2. **Name**: for example `{company} client sign-in`. Clients see this name on the Microsoft sign-in screen.
3. **Supported account types**: **Multiple Entra ID tenants** with **Allow all tenants** (older Entra screens: "Accounts in any organizational directory (Any Microsoft Entra ID tenant - Multitenant)"). Do not choose "Any Entra ID Tenant + Personal Microsoft accounts" or "Personal accounts only".
4. **Redirect URI**: platform **Web**, exactly as shown in **Admin > Settings > Single sign-on > Sign in with Microsoft (clients)**. It is `{app_url}/auth/microsoft/callback`.
5. **Authentication**: leave the implicit-grant boxes (**Access tokens** and **ID tokens**) unticked. {company} uses the authorization-code flow with a client secret and receives the ID token from Microsoft's token endpoint.
6. **Certificates & secrets > New client secret.** Copy the secret **Value** (not the Secret ID) immediately (shown once). Add a calendar reminder for its expiry: when it expires, client sign-in stops until you create a new secret and save it in {company}.
7. **API permissions**: add Microsoft Graph delegated permissions `openid`, `profile`, `email` and `User.Read`.
8. Optional, only for **Trust Microsoft sign-in for MFA (clients)**: **Token configuration > Add optional claim > ID**, add `amr`.
9. Copy the **Application (client) ID** from the **Overview** page into {company} (next section).

The **Single sign-on** page shows the same checklist (**Steps in Microsoft Entra**), with a Copy button for the redirect URI.

> **Note:** **Allow only certain tenants (Preview)** also works instead of **Allow all tenants**, but every client tenant must then be added to that list or its users cannot sign in. {company}'s own **Allowed Microsoft tenant IDs** restriction is simpler to maintain.

## 2. Save it in {company}

On **Admin > Settings > Single sign-on > Sign in with Microsoft (clients)**:

- **Application (client) ID** and **Client secret** (encrypted; leave the secret blank later to keep it).
- **Allowed Microsoft tenant IDs (optional)**: empty accepts any organisation (the user must still exist). Fill in to restrict to a short list.
- **Require a tenant ID for each client before its users can sign in with Microsoft**: on by default and recommended. Each client needs its **Allowed Microsoft tenant ID** set on **Admin > Clients > Edit**.
- **Trust Microsoft sign-in for MFA (clients)**: off by default. Only skips {company}'s own MFA when the Microsoft ID token itself says MFA was used (the optional `amr` claim must be added in Entra under **Token configuration**).
- Tick **Enable Sign in with Microsoft for clients** and select **Save Microsoft sign-in**.

### Finding a client's tenant ID

If you are a Microsoft partner (CSP or GDAP), you do not have to look these up one by one: the [Microsoft Partner connection](/support/help/integrations/microsoft-partner-connection) reads your customer tenants and maps each to a client, which fills in the client's **Allowed Microsoft tenant ID** for you.

Otherwise ask the client's administrator to open the Microsoft Entra admin centre and read **Overview > Tenant ID**. Without their help, open `https://login.microsoftonline.com/contoso.com/v2.0/.well-known/openid-configuration` (replace `contoso.com` with their domain). The GUID in the `issuer` value is the tenant ID.

### Admin consent

If a client's tenant blocks users from approving apps they see "Need admin approval". Their Entra administrator approves once with `https://login.microsoftonline.com/organizations/adminconsent?client_id=<Application (client) ID>`.

## 3. Switch it on for each user

Microsoft sign-in is **off by default for every user**. Switching the global setting on does not change anyone's login.

1. **Admin > Users > Edit** (or the create form) and tick **Enable Microsoft sign-in**. Only administrators see this switch.
2. Save. The change is audited as `user.sso_enabled.changed`.

The next time that person types their email on the login page they see **Single sign-on** with **Log in with Microsoft**. If the switch is off, or Microsoft sign-in cannot be used for them (for example their client has no tenant ID while **Require a tenant ID** is on), they get the normal password form. A refused Microsoft attempt is recorded as `sso_not_enabled`.

## How a client user is matched

- The user's **sign-in name (UPN)** must equal the email of an existing {company} user (upper and lower case ignored).
- On first sign-in {company} links that Microsoft identity (tenant ID and object ID) to the user. From then on only that exact identity can sign in. If someone leaves or moves tenant, open **Admin > Users > Edit** and select **Unlink Microsoft account**.
- Users without **Enable Microsoft sign-in**, staff, disabled and no-client users are refused.
- Changing a client's tenant ID or sign-in method signs out that client's users straight away.

## Login-method policy

**Admin > Settings > Single sign-on > Login method policy** controls the **password**. Microsoft sign-in is never blocked by it.

| Setting | Choices |
|---|---|
| **Staff** | Password and Microsoft, or Microsoft only |
| **Clients** | Password and Microsoft, or Microsoft only |
| Per client (**Admin > Clients > Edit > Sign-in method**) | Use the global client policy, Password and Microsoft, or Microsoft only |
| Per user (**Admin > Users > Edit**, administrators only) | **Enable Microsoft sign-in** (needed to use Microsoft at all) and **May also use a password (exception to the login-method policy)** |

Rules:

- The password is allowed when the policy is *Password and Microsoft*, or when the user has **May also use a password**. So a user on *Microsoft only* without the exception gets the **Single sign-on** view with no password box; a user with both sees **Use password instead** under the button.
- The per-user exception always wins. A user with several clients is held to the strictest of them.
- A blocked person who types a correct password sees the same error as for a wrong password, and `auth.password.blocked_by_policy` is written to the audit log.
- {company} refuses to save *Microsoft only* for staff unless an **enabled staff SAML connection** exists **and** at least one **active Administrator** has the password exception (your break-glass login), and refuses it for clients unless Sign in with Microsoft is configured and enabled.

### Recommended roll-out

1. Confirm staff can sign in with Microsoft.
2. Create a break-glass Administrator with a long random password and its own authenticator, tick **May also use a password**, and test it.
3. Switch staff to *Microsoft only*.
4. Switch **Enable Microsoft sign-in** on for client users, then switch clients over client by client with the per-client override.

> **Warning:** Always keep a working break-glass Administrator. If a policy locks everyone out, the way back is to sign in as that account and change the policy.

## Require Microsoft sign-in again (re-authentication)

> **Note:** This window is separate from the idle timeout and maximum session length for all users under **Settings > MFA and audit > Sessions** (see [Users, roles, permissions and the MFA policy](/support/help/security/users-roles-permissions-mfa)). Both apply to Microsoft sessions and the shorter limit ends the session first.

Microsoft quietly reuses its browser session, so without a limit a person could stay signed in to {company} for as long as their Microsoft session lasts, never seeing a password or MFA prompt. **Admin > Settings > Single sign-on > Require Microsoft sign-in again** sets how long a Microsoft sign-in stays valid:

| Setting | Default | Meaning |
|---|---|---|
| **Staff (hours)** | 12 | Staff Microsoft Entra (SAML) sign-ins |
| **Clients (hours)** | 24 | Client Sign in with Microsoft |

Use **0** for "never" (the old behaviour). Only Administrators can change it and every change is written to the audit log.

What it does:

- **At sign-in**: {company} asks Microsoft to prompt for credentials (SAML `ForceAuthn`, OpenID `prompt=login` and `max_age`) when the person's last Microsoft sign-in is older than the limit, was never recorded, or their session just ended. A staff connection's **Always ask for Microsoft sign-in** still forces a prompt every time.
- **A real, recent sign-in is required**: {company} reads **when Microsoft authenticated the person** (the SAML `AuthnInstant`, the OpenID `auth_time`) from the signed response. If it is older than the limit, or in the future, the sign-in is refused as `reauth_stale`, even if Microsoft ignored the request to prompt. The staff connection's **Last sign-in attempts** card shows the AuthnInstant and a hint.
- **While signed in**: when the limit passes the person is signed out at their next click, taken to the login page with their email filled in and the message "For security, please sign in with Microsoft again." (apps using the API get a 401).
- **Keep me logged in**: it cannot be used to skip Microsoft. People whose password is not allowed (Microsoft only) are sent to Microsoft sign-in when the cookie is used, and for single-sign-on users the cookie only works inside the limit (and never lasts longer than it). Normal password users are unaffected.

> **Tip:** For the strongest enforcement also set an Entra **Conditional Access** policy for this application with **Session > Sign-in frequency**. {company} cannot make Microsoft prompt if Microsoft's own policy reuses an old sign-in. If sign-ins are refused as `reauth_stale` again and again, a longer Conditional Access sign-in frequency than the setting here is the usual cause.

## Troubleshooting

Each failed sign-in shows a short message on the login page and the exact reason is recorded as `auth.microsoft.login.failed` (field `reason`) in **Admin > Audit Logs**.

| `reason` | Meaning and fix |
|---|---|
| `reauth_stale` | Microsoft reused a sign-in older than the **Clients (hours)** limit, or did not say when the person signed in (`auth_time_missing`: add the optional claim `auth_time` to the ID token on the app registration). Ask the person to sign in again; check Conditional Access sign-in frequency if it repeats. |
| `sso_not_enabled` | **Enable Microsoft sign-in** is off for that user. Switch it on at **Admin > Users > Edit**. |
| `unknown_user` | No {company} user matches the sign-in name. Create the user first. A UPN is not always their mail address. |
| `link_mismatch` | Already linked to a different Microsoft account. Unlink it on the user's edit page if genuine. |
| `tenant_not_configured` | "Require a tenant ID" is on and a client has none. Set it on **Clients > Edit**. |
| `tenant_not_allowed`, `client_tenant_mismatch` | Tenant not on the allowed list, or not the tenant locked to the client. |
| `token_rejected` | Wrong or expired client secret, or the Redirect URI does not match exactly. |
| `bad_audience` | The client ID saved in {company} is not the one Microsoft issued the token for. |
| `idp_error` | Microsoft returned an error, for example consent has not been given. |

Microsoft-side: `AADSTS50011` is a Redirect URI mismatch, `AADSTS700016` an unknown client ID, `AADSTS65001` needs admin consent and `AADSTS7000215` is a wrong client secret.
