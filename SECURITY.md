# Security Policy

This is an unofficial, community-maintained PHP client for the DGePay
payment gateway. It handles payment initiation and verification, so
security reports are taken seriously.

## Reporting a vulnerability

Please report vulnerabilities **privately** — do not open a public issue
for a security problem.

- Preferred: GitHub private vulnerability reporting for this repository
  (Security tab → "Report a vulnerability"), if enabled.
- Or email: hello@tamimiqbal.com with subject `dgepay-php-client security`.

Please include affected version, a description of the issue, and steps or
a proof of concept to reproduce it. You should receive an acknowledgement
within a few days. Please give a reasonable window to fix and release
before public disclosure.

## Supported versions

Security fixes are made for the latest release. If you are on an older
version, upgrade first — in particular, versions before 1.0.1 shipped
callback examples that could mark unpaid orders as paid, and versions
before 1.1.0 have no tested `verifyPayment()` helper.

## Integrator responsibilities

- **Never credit an order from callback parameters.** The callback reaches
  your server through the customer's browser and is unauthenticated;
  `parseCallbackResult()['is_success']` proves nothing. Always confirm
  with `verifyPayment($uniqueTxnId, $storedAmount)` and only proceed when
  it returns `'verified' => true`.
- Keep `client_secret` and `client_api_key` in environment variables,
  never in version control.
- Only use `https://` base URLs (the SDK enforces this).
- Protect any status-check endpoint you expose with authentication and an
  ownership check.
