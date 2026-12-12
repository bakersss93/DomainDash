# Sign in with Microsoft: staff (SAML) and clients (Microsoft work accounts)

This guide is for whoever runs DomainDash. You do not need to know SAML or OpenID Connect. You need a Global
Administrator or Cloud Application Administrator in your own Microsoft Entra tenant, and DomainDash running on its
real **https** address (`APP_URL` in `.env`, for example `https://portal.example.com`). Neither method works on
`localhost` or plain http.

DomainDash is not tied to any one company. Every name, domain and URL below comes from your own settings and `APP_URL`.

## Which Entra object each feature needs

| Feature | Entra object | Tenant setting |
|---|---|---|
| Staff sign-in (SAML) | Enterprise application (non-gallery) | Your tenant only |
| Client "Sign in with Microsoft" | App registration | Multiple Entra ID tenants |
| Microsoft Partner connection + M365 licensing | App registration (a separate app from the client sign-in app) | Multiple Entra ID tenants |

## How it works, in plain English

There are two separate ways to sign in with Microsoft. People never see which one is used: they type their work email
on the login page and DomainDash picks the right one (see "Email-first login" at the end of this guide).

| | Staff (your team) | Clients (your customers' users) |
|---|---|---|
| Method | SAML 2.0 to **your own** Entra tenant | OpenID Connect to **their own** Entra tenant |
| Entra object you create | One *enterprise application* | One *multi-tenant app registration* |
| Entra groups mapped to roles? | Yes | **No** |
| Accounts created automatically? | Optional (per connection) | **Never.** You create the user in DomainDash first |
| Chosen when the email domain is | one of the staff connection's domains | anything else |

Safety rules that always apply:

* DomainDash never sees a Microsoft password.
* A client user can only ever see their own client's data. Microsoft sign-in does not change that: it only proves who the person is.
* Staff accounts cannot use client sign-in, and client accounts cannot use staff sign-in.
* Every Microsoft sign-in (success or failure, with the reason) is written to **Audit Logs** and kept as a security event.

---

# Part 1. Staff sign-in (SAML) with Entra group mapping

The new-connection page in DomainDash shows the three values Entra asks for **before you save anything**, so you only need
to visit Entra once. The page is laid out in the same order as the work: (1) values for Entra, (2) values from Entra,
(3) group to role mapping, (4) connection options. Select **Setup guide** at the top of the page to open this procedure
in a new tab.

Licensing note: assigning *groups* to an enterprise application needs Microsoft Entra ID P1 or higher. On the Free tier
you can only assign individual users and the groups claim will not work as described.

> **Important:** Set up HTTPS first (**Settings > HTTPS**). Every address you paste into Entra is built from the platform's own web address, and it switches to `https://` automatically once a certificate is active or "Force HTTPS" is on. Entra only accepts https reply addresses, and the set-up pages show a warning while the addresses are still `http://`. If you set up HTTPS after creating the connection, copy the values into Entra again.

## 1A. Create the enterprise application in Entra

1. Sign in at <https://entra.microsoft.com>. Go to **Identity > Applications > Enterprise applications >
   New application > Create your own application**.
2. Name it `DomainDash`. Choose **Integrate any other application you don't find in the gallery (Non-gallery)**. Create.
3. Open **Properties** and set **Assignment required?** to **Yes**. Save. (Only assigned people can sign in.)
4. Open **Users and groups > Add user/group**. Create (or reuse) security groups, for example `DD-Administrators`
   and `DD-Technicians`, and assign them to the app. Note each group's **Object ID** (Groups > the group > Overview).
5. Open **Single sign-on > SAML**. Leave this tab open.

## 1B. Open the new connection in DomainDash

**Settings > Single sign-on > Staff SAML connections > new connection.** The first card, **Values for Microsoft Entra**,
is already filled in. Each value has a **Copy** button. The URLs contain this connection's ID, which is reserved when
the page opens and used when you save, so they will not change. They are built from `APP_URL`.

## 1C. Paste the values into Entra

In the enterprise app, **Single sign-on > SAML > Basic SAML Configuration > Edit**. Use the names exactly as Entra shows them:

| Entra field | DomainDash value (card "Values for Microsoft Entra") |
|---|---|
| Identifier (Entity ID) | `https://<your-domain>/saml/<connection-id>/metadata` |
| Reply URL (Assertion Consumer Service URL) | `https://<your-domain>/saml/<connection-id>/acs` |
| Sign on URL (Optional) | `https://<your-domain>/saml/<connection-id>/login` |
| Relay State (Optional) | leave blank |
| Logout URL (Optional) | leave blank (single logout is not supported) |

The Sign on URL matters: DomainDash refuses sign-ins that were not started from DomainDash, so the app tile in
myapps.microsoft.com must start from this URL.

**Attributes & Claims > Edit**. Entra's defaults already match what DomainDash reads:

| What DomainDash reads | Claim name | In Entra |
|---|---|---|
| Entra user object ID (required) | `http://schemas.microsoft.com/identity/claims/objectidentifier` | sent by default, nothing to add |
| Entra tenant ID (required) | `http://schemas.microsoft.com/identity/claims/tenantid` | sent by default, nothing to add |
| Email | `http://schemas.xmlsoap.org/ws/2005/05/identity/claims/emailaddress` (falls back to the NameID when that is an email address) | default is `user.mail`. If your users have no `mail` value, change the source to `user.userprincipalname` |
| Display name | `http://schemas.microsoft.com/identity/claims/displayname` | sent by default |
| Groups | `http://schemas.microsoft.com/ws/2008/06/identity/claims/groups` | **you must add this**: **Add a group claim > Security groups**, Source attribute **Group ID** (or "Groups assigned to the application"). Do not tick "Customize the name of the group claim" |

Use **Security groups** with **Group ID** together with the assignment in step 1A: with "All groups", a user in more than
150 groups gets a group-overage reference instead of the list, and DomainDash refuses that sign-in with a clear message.
Choose **Groups assigned to the application** to avoid it.

**SAML Certificates**: signing option **Sign SAML assertion**, algorithm SHA-256. Copy the **App Federation Metadata Url**.

## 1D. Bring the Entra values back and map groups

Back on the DomainDash connection page:

1. **Values from Microsoft Entra**: paste the **App Federation Metadata URL** (preferred; the box "Import from this URL when
   I save" is ticked for new connections). Or paste the metadata XML. Or enter the values by hand: **Entra tenant ID
   (Directory ID)**, **Login URL (Identity Provider Single Sign-On URL)**, **Microsoft Entra Identifier (Identity Provider
   Issuer)**, and the **Certificate (Base64)**, which you can upload as the `.cer` file or paste.
2. Once a certificate is present DomainDash shows **Certificate information** read from the certificate itself: subject,
   serial number, signature algorithm, valid from and to, and the SHA-1 and SHA-256 thumbprints. Compare the thumbprint with
   the one Entra shows. A warning appears when fewer than 60 days remain.
3. **Group to role mapping**: DomainDash lists every **staff role** (read from the roles table; customer roles are never
   listed). For each role paste the Object IDs of the groups whose members should get it, one per line.
   **Default role (when no group matches)**: leave on *None (deny)* so people in no mapped group cannot sign in.
4. **Connection options**: **Name** and **Allowed email domains** (your staff domains, one per line).
   **Create accounts automatically on first sign-in**: on to create staff from Entra, off to require an existing account.
   **Trust Microsoft for MFA**: tick only if an Entra Conditional Access policy requires MFA for the DomainDash app.
5. Tick **Enabled**, select **Create connection**, then use **Check configuration** and **Test sign-in** in a private window.

Roles are re-read from the groups on **every** sign-in. Removing someone from the group removes the role (and their sessions)
at their next sign-in attempt. Signing in again with no mapped group is refused.

## 1E. Certificate rollover (before the 3-year expiry)

1. Entra > SAML Certificates > **New Certificate** (inactive). 2. In DomainDash click **Refresh certificates from metadata URL**
(or upload or paste it into **Second certificate (Base64, for rollover)**) and save; both are now trusted and each shows its own
Certificate information. 3. In Entra **Make certificate active**. 4. Test, then remove the old certificate.
The form warns 60 days before expiry; **Check configuration** does too.

## 1F. Optional: PowerShell (Microsoft.Graph) for the staff app

> **Untested.** These snippets were written from Microsoft's documentation and have not been run against a live tenant.
> Try them in a test tenant first. The portal steps above are the supported path.

```powershell
Install-Module Microsoft.Graph -Scope CurrentUser
Connect-MgGraph -Scopes "Application.ReadWrite.All","AppRoleAssignment.ReadWrite.All","Group.Read.All","Organization.Read.All"

(Get-MgOrganization).Id                                        # tenant ID
Get-MgGroup -Filter "startswith(displayName,'DD-')" | Select-Object DisplayName, Id   # group object IDs

# Non-gallery enterprise app, switched to SAML
$tpl = Invoke-MgGraphRequest -Method POST -Uri "https://graph.microsoft.com/v1.0/applicationTemplates/8adf8e6e-67b2-4cf2-a259-e3dc5476c621/instantiate" `
        -Body (@{ displayName = "DomainDash" } | ConvertTo-Json)
Update-MgServicePrincipal -ServicePrincipalId $tpl.servicePrincipal.id -PreferredSingleSignOnMode "saml"

# Paste YOUR values from the DomainDash connection page
$entityId = "https://portal.example.com/saml/<connection-id>/metadata"
$acs      = "https://portal.example.com/saml/<connection-id>/acs"
Update-MgApplication -ApplicationId $tpl.application.id -IdentifierUris @($entityId) -Web @{ RedirectUris = @($acs) } -GroupMembershipClaims "ApplicationGroup"
```

The Sign-on URL and claim details are quickest in the portal.

---

# Part 2. Client sign-in (Microsoft work accounts, multi-tenant)

Clients do **not** get their own Entra app and there is **no group mapping**. You register **one** multi-tenant app in your
own tenant. Any client user whose organisation has a Microsoft work or school account can then use "Sign in with Microsoft",
**but only if you already created that user in DomainDash** (**Users > Create**, assigned to the client). Unknown people are refused and never created.

## 2A. Register the app in Entra

1. Entra > **Identity > Applications > App registrations > New registration**.
2. **Name**: for example `DomainDash client sign-in` (clients see this name on the Microsoft consent/sign-in screen).
3. **Supported account types**: **Multiple Entra ID tenants** with **Allow all tenants** (older Entra screens: "Accounts in any organizational directory"). Do not choose "Any Entra ID Tenant + Personal Microsoft accounts" or "Personal accounts only".
   Do not choose personal Microsoft accounts.
4. **Redirect URI**: platform **Web**, value exactly as shown in **Settings > Single sign-on > Sign in with Microsoft (clients)**.
   It is `APP_URL` + `/auth/microsoft/callback`, for example `https://portal.example.com/auth/microsoft/callback`. Register.
5. Copy the **Application (client) ID** from the Overview page.
6. **Certificates & secrets > New client secret**. Copy the secret **Value** immediately (it is shown once). Put a reminder in your calendar for its expiry: after that date client sign-in stops until you create a new secret and save it in DomainDash.
7. **Authentication**: nothing to tick. DomainDash uses the authorization-code flow with PKCE, and Microsoft returns the ID token from the token endpoint, so the implicit-grant boxes must stay **unticked**.
8. **API permissions**: **Add a permission > Microsoft Graph > Delegated permissions**: `openid`, `profile`, `email` and `User.Read`. These need no admin consent in your tenant.
9. Nothing else is needed. (Optional: an `xms_edov` ID-token claim is only used if present; DomainDash matches on the sign-in name instead.)

## 2B. Save it in DomainDash

**Settings > Single sign-on > Sign in with Microsoft (clients)**:

* **Application (client) ID** and **Client secret** (stored encrypted; leave the box blank later to keep the stored secret).
* **Allowed Microsoft tenant IDs (optional)**: leave empty to accept any organisation (the user must still exist). Fill it in to restrict sign-in to a short list of tenants.
* **Require a tenant ID for each client before its users can sign in with Microsoft**: on by default (recommended). While on, a user is refused (`tenant_not_configured`), at first link and at every later sign-in, unless **every** client they belong to has its *Microsoft tenant ID* set (Clients > Edit). The global allowed-tenants list does **not** substitute for it. Turning it off restores the old behaviour (a client with no tenant accepts any tenant, and the tenant is recorded when its single user first links); the settings page then shows a warning because anyone controlling any Microsoft tenant could claim a client user whose email matches their sign-in name.
* **Trust Microsoft sign-in for MFA (clients)**: **off by default**. Microsoft v2 ID tokens only contain the `amr` (authentication methods) claim if you add it as an optional claim on the app registration, and Microsoft documents it as not reliably present, so trust cannot be assumed. When on, DomainDash skips its own MFA only if the ID token's `amr` contains `mfa`; otherwise (including when `amr` is missing) DomainDash MFA is still required. To use it, add the optional claim: app registration > **Token configuration > Add optional claim > ID > amr**.
* Tick **Enable** and save.

## 2C. Client tenants may need admin consent

When a user from a client's tenant signs in for the first time, Microsoft may show "Need admin approval" if that tenant
blocks users from consenting to apps. The client's Entra administrator then has to approve the app once, using this link
(replace the ID):

`https://login.microsoftonline.com/organizations/adminconsent?client_id=<Application (client) ID>`

The permissions requested are only sign-in and basic profile. If the client's admin prefers, they can also pre-approve it in their
tenant under **Enterprise applications > DomainDash client sign-in > Permissions > Grant admin consent**.

## 2D. How a client user is matched

* **First sign-in**: Microsoft sends a verified identity. DomainDash matches the user's **sign-in name (UPN, `preferred_username`)** to the email
  of an existing DomainDash user, ignoring upper/lower case. The `email` claim is deliberately **not** used (Microsoft says it can be changed by a
  tenant admin, which would let a hostile tenant claim someone else's address), unless Microsoft marks it as domain-verified (`xms_edov`).
* On success DomainDash stores the person's **tenant ID and object ID**. From then on that user can only sign in with that exact Microsoft
  identity. A different Microsoft account with the same name is refused, whatever the email says. If someone leaves or changes tenant, an
  administrator opens **Users > Edit** and clicks **Unlink Microsoft account**; the next sign-in links again.
* Staff accounts, disabled accounts and accounts with no client are refused.
* **Each client needs its tenant ID** (required by default, see 2B): on **Clients > Edit**, *Allowed Microsoft tenant ID*. With the requirement on,
  users of a client without a tenant ID cannot sign in or link (`tenant_not_configured`) and nothing is filled in automatically. Enter the
  client's tenant ID yourself before inviting their users. Only if you switch the requirement off does DomainDash fill the tenant in on the first link of a single-client user.
* **Finding a client's tenant ID**: ask the client's administrator to open the Microsoft Entra admin center (<https://entra.microsoft.com>) and read **Overview > Tenant ID**.
  Without their help, open `https://login.microsoftonline.com/<their domain, e.g. contoso.com>/v2.0/.well-known/openid-configuration` in a browser: the
  `issuer` value is `https://login.microsoftonline.com/<GUID>/v2.0`, and that GUID is the tenant ID.
* Changing a client's tenant ID or sign-in method signs out all of that client's users straight away.
* A signed-in client user can see their linked Microsoft account in **Account Settings**.

## 2E. Optional: PowerShell (Microsoft.Graph) for the app registration

> **Untested.** Written from Microsoft's documentation, not run against a live tenant. Prefer the portal steps above, or test in a trial tenant first.

```powershell
Connect-MgGraph -Scopes "Application.ReadWrite.All"

$redirect = "https://portal.example.com/auth/microsoft/callback"   # APP_URL + /auth/microsoft/callback
$graph = "00000003-0000-0000-c000-000000000000"                    # Microsoft Graph
$app = New-MgApplication -DisplayName "DomainDash client sign-in" -SignInAudience "AzureADMultipleOrgs" `
        -Web @{ RedirectUris = @($redirect) } `
        -RequiredResourceAccess @(@{ ResourceAppId = $graph; ResourceAccess = @(
            @{ Id = "37f7f235-527c-4136-accd-4a02d197296e"; Type = "Scope" },   # openid
            @{ Id = "14dad69e-099b-42c9-810b-d002981feec1"; Type = "Scope" },   # profile
            @{ Id = "64a6cdd6-aab1-4aaf-94b8-3cc8405e90d0"; Type = "Scope" },   # email
            @{ Id = "e1fe6dd8-ba31-4d61-89e7-88639da4683d"; Type = "Scope" }    # User.Read
        ) })
$app.AppId                                                           # Application (client) ID
$secret = Add-MgApplicationPassword -ApplicationId $app.Id -PasswordCredential @{ DisplayName = "DomainDash"; EndDateTime = (Get-Date).AddMonths(12) }
$secret.SecretText                                                   # shown once: paste into DomainDash
```

---

# Part 3. Login-method policy

**Settings > Single sign-on > Login method policy** controls the **password**. Microsoft sign-in is never blocked by it.

| Setting | Choices |
|---|---|
| Staff | *Password and Microsoft* or *Microsoft only* |
| Clients | *Password and Microsoft* or *Microsoft only* |
| Per client (Clients > Edit > Sign-in method) | *Use the global client policy*, *Password and Microsoft*, *Microsoft only* |
| Per user (Users > Edit, administrators only) | **May also use a password** (exception) |

Rules:

* The exception always wins over the policy. A user with several clients is held to the strictest of them.
* When a blocked person types a correct password they see the **same** error as for a wrong password, and DomainDash records `auth.password.blocked_by_policy` in the audit log.
* DomainDash **refuses to save** *Microsoft only*:
  * for staff, unless an **enabled staff SAML connection** exists **and** at least one **active Administrator** has the password exception (your break-glass login);
  * for clients (globally or for one client), unless **Sign in with Microsoft is configured and enabled**.
* While a policy depends on them, you cannot disable the last staff SAML connection, turn off client Microsoft sign-in, or remove/deactivate/delete the last password-exception Administrator.

Recommended roll-out: confirm staff can sign in with Microsoft, create a break-glass Administrator with a long random password and its own authenticator (tick *May also use a password*), test it, then switch staff to *Microsoft only*. Switch clients over client by client using the per-client override.

Note: re-entering your password for sensitive actions (revealing an EPP code and similar) still needs a local password. A person on *Microsoft only* can set one with "Forgot your password?"; it will not let them sign in.

To undo a policy in an emergency, sign in with the break-glass Administrator and change it, or run `php artisan tinker` and `App\Models\Setting::put('sso', ['staff_login' => 'both', 'client_login' => 'both']);`.

## Re-authentication (Microsoft sign-in expires)

Setting: **Settings > Single sign-on > Require Microsoft sign-in again**: *Staff (hours)* default 12, *Clients (hours)* default 24, `0` = never.
Stored in the `sso` setting as `staff_reauth_hours` / `client_reauth_hours`, Administrator-only, audited as `settings.sso_reauth.updated`.
The clock is when **Microsoft** last authenticated the person (`users.sso_authenticated_at`, from the SAML `AuthnInstant` or the OIDC `auth_time`), not when they last used DomainDash.

| Where | Behaviour |
|---|---|
| Staff SAML login start | `ForceAuthn="true"` when the connection says *Always ask*, the last Microsoft authentication is older than the window, none is recorded, or the session just expired. |
| Staff SAML ACS | The `AuthnInstant` of the signature-validated assertion must be no older than the window (+ the SAML clock skew, 60 s) and not in the future; otherwise the sign-in is refused as `reauth_stale` (`authn_instant_missing` if absent). This holds even if Entra ignored `ForceAuthn`. |
| Client OIDC authorize | `max_age=<window in seconds>`; plus `prompt=login` when the last Microsoft authentication is stale/unknown or the session just expired. |
| Client OIDC callback | `auth_time` is required when a window applies and must be recent (`reauth_stale`, `auth_time_missing`). Entra returns `auth_time` when `max_age` is sent; if your tenant omits it, add `auth_time` as an optional claim (ID token) on the app registration. |
| Signed in | The session stores `auth.sso_at`. After the window the next request ends the session and redirects to the login page (email prefilled, "For security, please sign in with Microsoft again."); JSON/API requests get 401. The next sign-in prompts Microsoft. |
| "Keep me logged in" | A remember-me login for a user whose password is not allowed, or for an SSO user outside the window, is refused (`auth.remember.refused`) and sent to the login page. Inside the window it is honoured and the SSO session rules are restored. The remember cookie of an SSO login lasts at most the window. Local password users: unchanged. |

**Strongest enforcement:** also create an Entra **Conditional Access** policy for the DomainDash enterprise application (staff) and the client app registration with **Session > Sign-in frequency** (for example 12 hours, or "every time" for the most sensitive users). DomainDash can only ask Microsoft to prompt and reject old sign-ins; Conditional Access makes Microsoft itself enforce it. If DomainDash keeps refusing sign-ins as `reauth_stale`, Microsoft is reusing an old session: check the sign-in frequency and token lifetime policies.

## MFA with Microsoft sign-in

* Staff (SAML): per connection, *Trust Microsoft for MFA* (default off).
* Clients: global setting *Trust Microsoft sign-in for MFA (clients)* (default **off**). When on it only applies if the ID token's `amr` claim contains `mfa`.
* Trust is checked on **every request**: switching it off, disabling the feature, unlinking the user, or changing them into a staff user ends or tightens their current session straight away.

---

# Troubleshooting

DomainDash shows a short message on the login page and records the exact reason in **Audit Logs**. Staff SAML events are `sso.*`
(`sso.login.failed`, field `reason`); client Microsoft events are `auth.microsoft.login.success`, `auth.microsoft.login.failed`
(field `reason`), `auth.microsoft.linked` and `auth.microsoft.unlinked`.

## Client Microsoft sign-in reasons

| `reason` | Meaning and fix |
|---|---|
| `disabled` | Sign in with Microsoft is off or missing the client ID / secret. |
| `no_flow`, `flow_expired`, `state_mismatch` | The sign-in took more than 10 minutes, was opened in a different browser, or was used twice. Start again from the login page. |
| `token_rejected` | Microsoft refused the code. Usually an expired or wrong **client secret**, or a Redirect URI that does not match exactly. |
| `token_unreachable`, `jwks_unreachable` | DomainDash could not reach login.microsoftonline.com (firewall / proxy). |
| `bad_signature`, `bad_issuer`, `bad_audience`, `nonce_mismatch`, `token_expired`, `token_not_yet_valid` | The identity token failed a check. `bad_audience` means the Application (client) ID saved in DomainDash is not the one in the token. `token_expired` / `not_yet_valid` usually means the server clock is wrong (fix NTP). |
| `unknown_user` | No DomainDash user matches the sign-in name. Create the user (email = their Microsoft sign-in name) first. Remember a UPN is not always their mail address. |
| `link_mismatch` | The user is already linked to a different Microsoft account. Unlink it on the user's edit page if the change is genuine. |
| `staff_user` | Staff use their organisation login (SAML); enter the work email so DomainDash routes to it. |
| `no_client`, `inactive` | The user has no client assigned, or is disabled. |
| `tenant_not_configured` | "Require a tenant ID for each client" is on and one of the user's clients has no Microsoft tenant ID. Set it on the client's edit page (see 2D). |
| `tenant_not_allowed`, `client_tenant_mismatch` | The person's Microsoft tenant is not on the allowed list, or is not the tenant locked to their client. |
| `identity_in_use` | That Microsoft account is already linked to another DomainDash user. |
| `idp_error` | Microsoft returned an error (for example the user cancelled, or the client's admin has not consented). See 2C. |

Microsoft-side errors: `AADSTS50011` Redirect URI mismatch (re-copy it exactly, including https); `AADSTS700016` wrong or unknown client ID;
`AADSTS65001` / "Need admin approval" the client tenant must grant consent (2C); `AADSTS7000215` wrong client secret.

## Staff SAML reasons

| Reason in audit log / message | Meaning and fix |
|---|---|
| `reauth_stale` / `authn_instant_missing` | Microsoft's AuthnInstant is older than the staff window, in the future, or absent. The Last sign-in attempts card shows it. DomainDash asks Microsoft to prompt on the next attempt; if it repeats, check Conditional Access sign-in frequency and the server clock. |
| `unknown_request` "attempt has expired or was not started here" | Took more than 10 minutes, used twice, or not started from DomainDash. Start from the login page or an app tile with the Sign-on URL. |
| `no_in_response_to` | IdP-initiated sign-in. Set the Sign-on URL in Entra and launch from DomainDash. |
| `invalid_response` | Signature, audience, destination, issuer or timing failed. Check the certificate (Check configuration), that Identifier and Reply URL match exactly, and the server clock. |
| `expired` / `not_yet_valid` | Server clock is out by more than about a minute. |
| `replay` | The same response was submitted twice (browser Back button). |
| `tenant_mismatch` | Signed in with a different Entra tenant than the connection's. |
| `domain_not_allowed` | The email domain is not on the connection. |
| `no_group_match` | Not in a mapped, application-assigned group, or Entra is not sending group IDs. Open the connection's **Last sign-in attempts** card (below). Add them, wait a minute, retry. Their roles were removed and sessions ended. |
| `groups_overage` | Too many groups for the token: use **Groups assigned to the application**. |
| `no_object_id` / `no_email` | Claims missing; re-check Attributes & Claims. |
| `client_user_on_staff_connection` | The account has no staff role (Administrator / Technician) and belongs to a client (or holds only customer roles). A user WITH a staff role may sign in via staff SAML even if a stray client link exists; remove it under Users > Edit > Remove organisation links. |
| `microsoft_linked_user`, `already_linked`, `wrong_connection` | Safety rules stopped an account being linked. Fix the user in DomainDash rather than loosening the connection. |
| `inactive`, `jit_disabled` | User disabled, or auto-creation is off and no account exists. |

### Last sign-in attempts (why was someone refused?)

Admin > Single sign-on > the connection > **Last sign-in attempts** (Administrators only). DomainDash keeps the last 20 attempts per
connection, successful or not: time, email/UPN, NameID, tenant ID received, the **list of group claim values received**, the
roles resolved, the outcome and the reason code. Received group IDs that match the connection's mapping are highlighted. The raw
assertion and its signature are never stored. The card shows a plain-English hint:

| Situation | Hint and fix |
|---|---|
| No groups claim in the response | Entra: Attributes & Claims > Add a group claim > Security groups > Source attribute: **Group ID**. |
| Values are not GUIDs (group names) | Entra is sending group names; change the source attribute to **Group ID**. |
| GUIDs received, none matches | The IDs are listed so you can copy the right **Object ID** into the mapping. |
| Overage (`groups.link`) | Assign the groups to the application and use **Groups assigned to the application**. |

Claim names read: groups `http://schemas.microsoft.com/ws/2008/06/identity/claims/groups`; and, when Entra is set to **Emit groups as
role claims**, `http://schemas.microsoft.com/ws/2008/06/identity/claims/role` (both are supported). Group IDs are compared case
insensitively with braces and spaces ignored, and mapping lines are normalised to lower-case GUIDs when saved.

Silent sign-in is normal when the browser already has a Microsoft session. **Always ask for Microsoft sign-in** (connection option)
sets `ForceAuthn="true"` on the request so Microsoft asks for credentials every time. Default off.

Other notes:

* Single logout is not implemented: logging out of DomainDash ends the DomainDash session only.
* Behind a reverse proxy, make sure Laravel trusts it (`X-Forwarded-Proto: https`), or generated URLs will be `http://` and Microsoft will reject them.
* **Changing `APP_URL` changes the values in Entra.** Update the SAML Identifier / Reply URL / Sign-on URL **and** the app registration's Redirect URI.
* The only CSRF-exempt route is the SAML Reply URL (protected by the signed assertion). The client callback is a normal GET protected by a one-time `state`, `nonce` and PKCE.

## Email-first login and per-user enablement

* The login page asks for the email first. Unknown, inactive, non-SSO and "SSO unavailable" addresses all get the same
  password view. An SSO-enabled account gets "Single sign-on" with **Log in with Microsoft**; if its policy allows a password
  there is also **Use password instead**. With JavaScript the view switches while typing (`POST /login/method`, 20/min per IP,
  uniform minimum response time, local database reads only); without it the **Continue** button does the same server side.
* **Enable Microsoft sign-in** (user edit page, Administrators) is required for every EXISTING user on both SAML and client
  Microsoft sign-in; refusals are audited as `sso_not_enabled`. Staff created by SAML JIT get it automatically.
* "Keep me logged in" carries through both SSO paths (SAML stores it with the pending request, OIDC in the session).
* Staff roles are exactly Administrator and Technician (`StaffPermissions::STAFF_ROLES`), the same rule `User::isStaff()` uses.
  A custom role is customer-class only if it holds no staff-only permission; a custom role that somehow holds one is refused
  for both SAML mapping and client Microsoft sign-in.
