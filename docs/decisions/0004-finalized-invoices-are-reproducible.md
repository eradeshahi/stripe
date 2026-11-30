# 0004. Finalized invoices are reproducible, and corrections go forward

## Problem

When a customer disputes an amount months later, the question is "how was this number reached?". Billing systems
usually keep the result, not the derivation: discount and tax shares are recomputed for display, rules change between
versions, and the usage behind a metered line is whatever the meter says *now*. Usage that arrives after an invoice is
finalized is often accepted and then appears on no invoice at all.

## Decision

1. **Store the derivation.** Amounts are integer minor units. Each line stores its discount, credit and tax shares. A
   metered line stores its usage origin: meter, aggregation, window, events counted, raw value, and `computed_at`, the
   cutoff of what was counted. Each invoice stores the `calculation_version` of the rules that produced it.
2. **Prove it can be replayed.** `billing:invoices:verify` recomputes the money math of finalized invoices with the
   same calculator and recounts metered usage as it stood at `computed_at` (events created before the cutoff and not
   cancelled before it). It lists every difference and exits non-zero on one. Invoices from an older
   `calculation_version` or with automatic tax (an external decision) are reported as not replayable, not as passing.
3. **Never rewrite a finalized invoice.** `billing:usage:reconcile` recounts finalized metered lines whose meter
   changed after `computed_at`. A difference becomes a `billing.usage_correction` and, by default, a pending item on
   the next invoice: positive for late usage, negative for a cancelled event. The original invoice stays as issued.

## Alternatives rejected

- **Re-open or amend the finalized invoice.** Invoices are legal documents once issued; amending them breaks numbering,
  tax reporting and anything the customer already paid.
- **Credit notes for every correction.** Correct for negative differences, but a late positive difference cannot be a
  credit note. One mechanism for both directions keeps the ledger simple; credit notes remain available by hand.
- **Drop late usage (the common default).** Silent revenue loss, and silent over-billing when an event is cancelled.

## Consequences

- A disputed invoice can be explained line by line, and the explanation can be checked by a machine.
- Corrections are bounded by the 35-day meter event window; older lines are not recounted.
- The calculator must stay deterministic for a given `calculation_version`; changing a rule means a new version.

Proof: `tests/Feature/Invoices/InvoiceVerifyTest.php`, `tests/Feature/Usage/UsageCorrectionsTest.php`.
