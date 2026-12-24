# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.1.0] - 2026-12-24

### Added

- **`DgePay::verifyPayment($uniqueTxnId, $expectedAmount, $expectedCurrency = null)`** —
  server-to-server verification helper that encapsulates the checks every
  callback handler must run before crediting an order: success status,
  matching `unique_txn_id`, and amount equality in minor units (paisa).
  Returns `['verified' => bool, 'reason' => string, 'message' => string,
  'data' => ?array]`; only credit when `verified` is `true`, and record
  only the verified `data`. Covered by unit tests with a fake HTTP
  transport (success, status failure, amount/txn mismatch, gateway and
  malformed-response errors, currency checks).
- CI workflow (PHPUnit + lint on PHP 8.1–8.4) and `SECURITY.md`.

### Security

- Examples and README now use `verifyPayment()`; the Laravel example no
  longer lets the customer set the amount (server-side plan pricing),
  requires authentication for `initiate()`, and `checkStatus()` requires
  authentication plus an ownership check (was an unauthenticated IDOR).
  Callback logging no longer records the full unauthenticated payload.
- `base_url` must be `https://` (credentials are sent to it).
- Failure logs no longer include full gateway response bodies or callback
  ciphertext previews; connection errors no longer leak cURL internals.
- `generateTransactionId()` now uses a 64-bit random suffix instead of
  3 digits (IDs appear in browser callbacks and must not be guessable).
  **Note:** generated IDs are longer than before
  (`DG` + timestamp + 16 hex chars).
- `getTransactionStatus()` no longer reports `success => true` for a bare
  2xx response without a transaction `status_code`.

### Fixed

- Constructor no longer throws `TypeError` on null config values (the
  Laravel unset-env path); it throws `InvalidArgumentException` naming
  the missing keys. Whitespace-only credentials are rejected.
- `initiatePayment()` validates amount (> 0), `orderId`, and
  `redirectUrl` (https; http only for localhost) before any HTTP call
  instead of sending zero/negative amounts or null fields.
- Error messages are normalized when the gateway returns `error` as a
  string instead of a list; `parseCallbackResult()` is robust to
  non-scalar input and `is_success`/`is_cancelled` are mutually exclusive.
- README corrections: removed "complete coverage / production-tested"
  overclaims and the false "verified against official documentation
  example" testing claim (no official test vector exists in this repo;
  signature canonicalization is now pinned by a self-derived known-answer
  test), fixed manual-install path and Laravel/PHP version claims.
- Untracked `.phpunit.result.cache`; removed hard-coded `version` from
  `composer.json` (Packagist derives it from git tags); added
  `illuminate/support` to `suggest` for the Laravel integration.

No existing public method signatures changed. Signature generation is
unchanged: its one-decimal number formatting is gateway-mandated and is
now documented as a limitation — amount integrity must come from
`verifyPayment()`, not the signature.

## [1.0.1] - 2026-09-25

### Security

- **Callback verification examples could mark unpaid orders as paid.** The
  callback DGePay sends after payment reaches your server through the
  customer's browser, so its contents can't prove a payment happened. The
  shipped examples could still record an order as paid when DGePay's
  server-to-server verification had not confirmed the payment, or had
  confirmed it at a different amount. If you copied `examples/laravel-controller.php`,
  `examples/handle-callback.php`, or the README "Handle Callback" snippet into
  your application, **review your callback handler and apply the same checks**
  (#1).

### Changed

- `examples/laravel-controller.php`: only marks a payment `completed` after
  `getTransactionStatus()` returns `success === true`, `DgePay::isSuccessStatus()`
  holds for the verified `status_code`, and the verified `unique_txn_id` and
  `amount` match the stored order. Otherwise it marks the payment `failed` or
  `pending_review`, logs the reason, and asks the customer to contact support
  with their order ID. Records only verified data (`txn_number`,
  `payment_method`, `amount`).
- `examples/laravel-controller.php`: an unverified "cancelled"/"failed"
  callback no longer closes an open order. Orders are only marked `cancelled`
  when DGePay confirms it, and orders held in `pending_review` can still be
  completed by a later fully verified callback.
- `examples/handle-callback.php` and README: same verification requirements,
  including the amount check and use of verified data only. The example now
  escapes values it echoes and logs only selected verification fields.
- `DgePay::parseCallbackResult()`: added a docblock warning that its result
  must never be trusted on its own.

No public method signatures changed.

## [1.0.0]

- Initial release.

[1.1.0]: https://github.com/IamTIqbal/dgepay-php-client/compare/v1.0.1...v1.1.0
[1.0.1]: https://github.com/IamTIqbal/dgepay-php-client/compare/v1.0.0...v1.0.1
[1.0.0]: https://github.com/IamTIqbal/dgepay-php-client/releases/tag/v1.0.0
