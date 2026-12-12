---
title: Staff single sign-on (Microsoft Entra ID SAML)
summary: Let your team sign in with Microsoft Entra ID, with Entra security groups mapped to {company} roles.
category: security
order: 10
audience: integration
related: [client-microsoft-sign-in, users-roles-permissions-mfa, audit-logs-and-retention]
---

Staff sign in through SAML 2.0 to **your own** Microsoft Entra tenant. Entra security groups decide which {company} role each person gets. You need a Global Administrator or Cloud Application Administrator in Entra, and {company} running on its real https address (`APP_URL`, currently `{app_url}`). It does not work on localhost or plain http.

> **Note:** Assigning *groups* to an Entra enterprise application needs Microsoft Entra ID P1 or higher. On the Free tier you can only assign users, and group-to-role mapping will not work as described.

The connection page is laid out in the order you work: **Values for Microsoft Entra**, **Values from Microsoft Entra**, **Group to role mapping**, **Connection options**. It also has a **Setup guide** button (this article) and a short **Steps in Microsoft Entra** checklist.

> **Important:** Set up HTTPS first (**Settings > HTTPS**). Every address you paste into Entra is built from the platform's own web address, and it switches to `https://` automatically once a certificate is active or "Force HTTPS" is on. Entra only accepts https reply addresses, and the set-up pages show a warning while the addresses are still `http://`. If you set up HTTPS after creating the connection, copy the values into Entra again.

## 1. Create the enterprise application in Entra

1. Sign in at entra.microsoft.com and go to **Identity > Applications > Enterprise applications > New application > Create your own application**.
2. Name it `{company}` and choose **Integrate any other application you don't find in the gallery (Non-gallery)**.
3. Open **Properties** and set **Assignment required?** to **Yes**.
4. Open **Users and groups > Add user/group**. Assign security groups, for example `DD-Administrators` and `DD-Technicians`. Note each group's **Object ID** (Groups > the group > Overview).
5. Open **Single sign-on > SAML** and leave the tab open.

## 2. Open the new connection in {company}

Open **Admin > Settings > Single sign-on** and select the new-connection button under **Staff SAML connections**. The first card, **Values for Microsoft Entra**, is filled in straight away, each value with a **Copy** button. The URLs contain this connection's ID, which is reserved when the page opens and used when you save, so they do not change.

## 3. Paste the values into Entra

In **Single sign-on > SAML > Basic SAML Configuration > Edit** paste the values, using the same names Entra shows:

| Entra field | {company} value |
|---|---|
| Identifier (Entity ID) | `{app_url}/saml/<connection-id>/metadata` |
| Reply URL (Assertion Consumer Service URL) | `{app_url}/saml/<connection-id>/acs` |
| Sign on URL (Optional) | `{app_url}/saml/<connection-id>/login` |
| Relay State (Optional) | leave blank |
| Logout URL (Optional) | leave blank |

The Sign on URL matters: {company} refuses sign-ins that were not started from {company}.

In **Attributes & Claims**:

- Entra sends the object ID (`objectidentifier`), tenant ID (`tenantid`) and display name claims by default. Nothing to add.
- Email: the default claim is `user.mail`. If your users have no `mail` value, change its source to `user.userprincipalname`.
- **You must add the group claim**: **Add a group claim > Security groups**, source attribute **Group ID**. Choose **Groups assigned to the application** to avoid the 150-group limit, where users in more groups get no groups at all. Leave "Customize the name of the group claim" unticked.

In **SAML Certificates**, sign the SAML assertion with SHA-256 and copy the **App Federation Metadata Url**.

## 4. Bring the Entra values back and map groups

Back in {company}, on the same page:

1. **Values from Microsoft Entra**: paste the **App Federation Metadata URL** (preferred). Or paste the metadata XML, or enter the values by hand: **Entra tenant ID (Directory ID)**, **Login URL (Identity Provider Single Sign-On URL)**, **Microsoft Entra Identifier (Identity Provider Issuer)** and **Certificate (Base64)** (upload the `.cer` file or paste it).
2. Under each certificate, **Certificate information** shows what {company} read from the certificate itself: subject, serial number, signature algorithm, valid from and to, and SHA-1 and SHA-256 thumbprints. It warns when fewer than 60 days remain.
3. **Group to role mapping**: each staff role is listed. Paste the Object IDs of the groups whose members should get it, one per line. Customer roles are never listed. Leave **Default role (when no group matches)** on **None (deny)** so people in no mapped group cannot sign in.
4. **Connection options**: set the **Name** and **Allowed email domains** (your staff domains, one per line, for example `contoso.com`). Tick **Create accounts automatically on first sign-in** if staff should be created from Entra, or leave it off to require an existing account. Tick **Trust Microsoft for MFA** only if an Entra Conditional Access policy requires MFA for this application.
5. Tick **Enabled** and select **Create connection**. Use **Check configuration**, then **Test sign-in** in a private window.

Roles are re-read from the groups at every sign-in. Removing someone from a group removes the role (and their sessions) at their next sign-in attempt.

## 5. Switch it on per user

The login page asks for the email first and only offers **Single sign-on** to people whose account has **Enable Microsoft sign-in** switched on (**Admin > Users > Edit**, administrators only).

- **Staff created by SAML on first sign-in** get the switch automatically.
- **Staff who already exist** need it ticked once, otherwise they see the normal password form and a SAML attempt is refused as `sso_not_enabled`.
- Their email domain must also be on the enabled connection's **Allowed email domains**.
- The staff person types their email, sees **Single sign-on**, and selects **Log in with Microsoft**. If their policy also allows a password (**Password and Microsoft**, or the user's **May also use a password** exception) a **Use password instead** link is shown too.

Mapped groups can point at the staff roles, **Administrator** and **Technician**. Custom roles created under **Admin > Roles & Permissions** are client-level roles, so they cannot be mapped from Entra groups.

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

## Certificate rollover

Before the SAML certificate expires: add a **New Certificate** in Entra (inactive), select **Refresh certificates from metadata URL** in {company} (or upload it as the **Second certificate**) so both are trusted, then **Make certificate active** in Entra, test, and remove the old one. The form and **Check configuration** warn 60 days before expiry.

## Safety rules that always apply

- {company} never sees a Microsoft password.
- Staff accounts cannot use client Microsoft sign-in, and client accounts cannot use staff SAML.
- Every attempt, success or failure with the reason, is written to **Admin > Audit Logs** as an `sso.*` security event.
- Single logout is not implemented: logging out of {company} ends the {company} session only.
- Changing `APP_URL` changes the values in Entra. Update Identifier, Reply URL and Sign on URL.

## Troubleshooting (common)

### Last sign-in attempts

Open the connection (**Admin > Single sign-on**, then the connection). The **Last sign-in attempts** card (Administrators only) lists the last 20 sign-ins through this connection, successful or not: when, the email/UPN, the NameID, the tenant ID Microsoft sent, the **group IDs Microsoft sent**, the roles that resulted and the reason. Group IDs that match your mapping are ticked and highlighted. The sign-in response itself, and its signature, are never stored. If a person sees "Ask your administrator to check the connection's Last sign-in attempts", this is where to look.

Being signed in silently is normal: Microsoft reuses the browser's existing session. Tick **Always ask for Microsoft sign-in** in Connection options if you want Microsoft to ask for credentials every time (useful on shared computers).

| What the card shows | What to do |
|---|---|
| "No groups claim received" | In Entra open the app, **Single sign-on > Attributes & Claims > Add a group claim > Security groups > Source attribute: Group ID**. |
| Group **names** instead of IDs | Entra is sending group names. Change the group claim source attribute to **Group ID**. |
| Group IDs shown, none highlighted | The IDs are not in your mapping. Copy the right **Object ID** from the card into **Group to role mapping** (upper case, braces and spaces are cleaned up when you save). |
| "Too many groups" (overage) | Assign the groups to the application and set the group claim to **Groups assigned to the application**. |

Both Entra group claim names are read: `http://schemas.microsoft.com/ws/2008/06/identity/claims/groups` and, if you chose **Emit groups as role claims**, `http://schemas.microsoft.com/ws/2008/06/identity/claims/role`.

| Reason in the audit log | What to do |
|---|---|
| `unknown_request` / `no_in_response_to` | Start from the {company} login page or an app tile that uses the Sign-on URL. |
| `invalid_response`, `expired`, `not_yet_valid` | Check the certificate (Check configuration), that Identifier and Reply URL match exactly, and the server clock. |
| `no_group_match` | The user is not in a mapped, application-assigned group, or Entra is not sending group IDs (see the card above). |
| `groups_overage` | Use "Groups assigned to the application" for the group claim. |
| `domain_not_allowed`, `tenant_mismatch` | Check Allowed email domains and the Entra tenant ID. |
| `client_user_on_staff_connection` | The account has no staff role (Administrator or Technician) and belongs to a client. Staff accounts with a stray client link are allowed; remove the link under **Users > Edit**. |

If SSO blocks everyone out, sign in with the local break-glass Administrator. See [Client Microsoft sign-in and login policy](/support/help/security/client-microsoft-sign-in) for how to keep one.
