# 0006. Leaving Stripe: a read-only import, and compatibility tested with Stripe's own library

## Problem

An alternative billing engine is only useful if a team can move to it. Two things usually stop them: subscriptions
cannot be exported from the processor, so they would be recreated by hand, and "Stripe-compatible" is a claim that is
rarely tested with the client libraries merchants actually run.

## Decision

**`php artisan billing:import:stripe {account} [--live] [--dry-run]`** copies products (keeping their ids), prices,
customers (with balances) and active or trialing subscriptions.

- *Read only on Stripe.* Only `GET` requests, with a key from the environment or a hidden prompt, never an argument.
  A restricted read-only key is enough.
- *Idempotent.* Every imported object is recorded in `import_mappings`; a re-run imports only what is new.
- *Mode-safe.* A key of the other mode is refused, and so is any object whose `livemode` differs from the target mode.
- *No double billing.* A subscription arrives with its current period and no invoice; this engine bills from
  `current_period_end`. The merchant sets `cancel_at_period_end` in Stripe so exactly one system renews it.
- *Skip, don't approximate.* Metered prices, discounts, tax rates, test-clock customers and statuses other than active
  or trialing are listed with a reason. An approximation would change what customers pay.
- *Dry run is the real run.* The import runs in one transaction that is rolled back, so validation and every skip
  reason are exactly what a real import would produce.

**`tests/Feature/Sdk/StripeSdkCompatibilityTest.php`** drives this API with `stripe/stripe-php` (a dev dependency): a
subscription lifecycle with expansion, idempotency keys, `paid_out_of_band`, auto-pagination, error types, and
`Stripe\Webhook::constructEvent` verifying this engine's signatures.

## Alternatives rejected

- **Import invoices and payment history.** Historical invoices were computed by Stripe's rules; importing them as
  native invoices would claim a derivation this engine never made ([0004](0004-finalized-invoices-are-reproducible.md)).
  They stay in Stripe as the record of that period.
- **Keep subscriptions syncing in both directions during a transition.** Two writers for one subscription is the
  drift problem this project exists to remove. The cutover happens per subscription at its period end.
- **Test compatibility only with our own SDK.** It would prove the SDK matches the API, not that the API matches
  Stripe.

## Consequences

- A team can try the engine on a copy of its real catalog and customers in test mode, then move live subscriptions
  one renewal at a time.
- Subscriptions with discounts or tax are moved by hand for now; the skip list says which.
- The compatibility test covers the PHP library; other languages are not tested.

Proof: `tests/Feature/Import/StripeImportTest.php`, `tests/Feature/Sdk/StripeSdkCompatibilityTest.php`.
