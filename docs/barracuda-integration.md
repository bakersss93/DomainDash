# Barracuda integration

Settings > BarracudaONE (Connection, Accounts, Requests, Billing), Services > Barracuda (staff), Email security (customers).
Setup steps for owners are in the in-portal article `resources/help/integration/integrations/barracuda-connection.md`.

## Sources

- BarracudaONE API (OpenAPI 3.0.4): `https://data.barracudanetworks.com/b1`, OAuth 2.0 client credentials, `POST /v1/authorization/token`
  (credentials in the body, form-urlencoded; HTTP Basic is not supported), scope `read:barracuda_one`, **a User-Agent header on every request**.
  Read endpoints used: `GET /v1/accounts/{parentAccountId}/child-accounts`, `GET /v1/product-state/{accountId}`, `GET /v1/alerts`
  (cursor paging, `AlertsRelativeDateRange` = ALL_TIME, LAST_24_HOURS, LAST_3_DAYS, LAST_7_DAYS, LAST_30_DAYS), `GET /v1/reports/report-data`
  (`ValueReport` / `AiRiskReport`; `LAST_7_DAYS`, `LAST_30_DAYS`, `LAST_90_DAYS`, `LAST_6_MONTHS`). `/beta/alerts` is deprecated and unused.
- Credentials: Barracuda Campus "Generating and viewing credentials for custom apps" (Settings > Apps & credentials > Create app; the secret is shown once).
- Email Gateway Defense API (beta; US and UK documented): Barracuda Campus EGD API pages (Obtaining an Access Token, List Accounts, List Domains,
  Get Statistics, Paging, Inbound and Outbound Statistics Response Values).
- End-user quarantine portal, Australia: `https://au.ess.barracudanetworks.com` (Campus "Email Gateway Defense User Interface User Guide" and "Quarantine Notifications").

## Unverified

- Product code names other than EGD and XDR are guesses; they live in `config/barracuda.php`.
- Where Barracuda shows the parent account ID: the API text says it is on the app's details page ("Associated account").
- Report widgets have no schema in the spec: they render generically; a per-account user count is a best-effort reading (`BarracudaWidgets::reportedQuantity`).
- The EGD API response for an Australian account, and the exact token response of the Token Service, were not testable (no network access to Barracuda).
