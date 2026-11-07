# Billing credits and billing thresholds

Two usage-billing features modelled on Stripe Billing: **credit grants** (prepaid or promotional credit applied to
invoices) and **billing thresholds** (invoice a subscription's usage mid-period once it reaches an amount).
Money still never moves here: a grant is a ledger of credit the merchant has promised, an applied credit is a
pre-tax reduction of the invoice.

## Credit grants

### API

Scopes: `billing_credit_grants` (grants), `billing_credit_balance_summary`, `billing_credit_balance_transactions`
(read only). Object `billing.credit_grant` (`credgr_`).

| Method and path | Description |
|---|---|
| `POST /v1/billing/credit_grants` | Create. |
| `GET /v1/billing/credit_grants` | List. Filter `customer`. Expand `data.customer`. |
| `GET /v1/billing/credit_grants/{id}` | Retrieve. |
| `POST /v1/billing/credit_grants/{id}` | Update `expires_at` (empty clears it) and `metadata`. |
| `POST /v1/billing/credit_grants/{id}/expire` | Expire now; the unused balance is written off. |
| `POST /v1/billing/credit_grants/{id}/void` | Void; the unused balance is removed. |
| `GET /v1/billing/credit_balance_summary` | Balance per currency. |
| `GET /v1/billing/credit_balance_transactions` | List the ledger (`customer` required, optional `credit_grant`). |
| `GET /v1/billing/credit_balance_transactions/{id}` | Retrieve one entry. |

Create takes `customer`, `amount{type: monetary, monetary{currency, value}}` (minor units), `category`
(`paid|promotional`), `applicability_config{scope{price_type}}`, `priority` (0-100, default 50, lower is used
first), `name`, `effective_at` (default now), `expires_at` (must be in the future and after `effective_at`) and
`metadata`.

Summary: `GET /v1/billing/credit_balance_summary?customer=cus_...` returns
`{object: "billing.credit_balance_summary", balances: [{available_balance, ledger_balance}], customer, livemode}`, one
entry per currency, amounts as `{type: "monetary", monetary: {currency, value}}`. `available_balance` is what invoices can
use right now; `ledger_balance` also counts grants that start later. Optional `currency` narrows it (and returns a
zero balance when the customer has no grant in it); `filter[type]=applicability_scope` with
`filter[applicability_scope][price_type]` keeps grants that can pay for that kind of line (`metered` counts `metered`
and `all` grants, `all` only `all` grants).

### Ledger

Every change to a grant's balance is a `billing.credit_balance_transaction` (`credtxn_`, Stripe's `cbtxn_` is already
taken by customer balance transactions):

| `type` | Entry | Why |
|---|---|---|
| `credit` | `credits_granted` | The grant was created. |
| `credit` | `credits_application_invoice_voided` | An invoice that consumed the grant was voided; the credit comes back. |
| `debit` | `credits_applied` | Applied to an invoice line (`credits_applied{invoice, invoice_line_item}`). |
| `debit` | `credits_expired` | The grant expired (or was expired) with a balance left. |
| `debit` | `credits_voided` | The grant was voided with a balance left. |

A grant's remaining balance is the sum of its entries. Expiry by time is written to the ledger lazily (billing
engine, balance summary and transaction list); whether a grant is usable never depends on that entry.

### Applying credits

At invoice finalization (`InvoiceService::finalize`, so renewals, manual finalization and deferred metered drafts alike)
the customer's usable grants (effective, not voided, not expired, same currency, balance left) are applied
**before** the customer balance:

1. Grants are ordered by `priority`, then earliest `expires_at` (no expiry last), then creation.
2. Eligible lines are those the grant's scope covers: `metered` grants cover metered usage lines, `all` grants every
   line.
3. A line takes credit up to its amount after discounts. The total credit never exceeds the invoice total before
   exclusive tax.
4. One debit entry is recorded per (grant, line); the invoice gets
   `total_pretax_credit_amounts: [{amount, credit_balance_transaction, type: "credit_balance_transaction"}]` and each
   line `pretax_credit_amounts` in the same shape.
5. The invoice is recalculated: tax applies to what the credits leave, and `total`, `total_excluding_tax`, `tax`,
   `amount_due` are net of the credits (`subtotal` is not), as in Stripe. An invoice fully covered by credit is paid at
   finalization, like one covered by the customer balance. A credit note can therefore never give back more than the
   post-credit `total`, so promotional credit cannot be turned into customer balance. The hosted invoice page and the
   dashboard invoice page show a *Credits applied* row.

Voiding the invoice (`void`, including `pause_collection=void`) writes a `credits_application_invoice_voided`
credit for every unreversed application, then writes off again whatever belongs to a grant that has since expired or
been voided. Marking an invoice uncollectible keeps the credits applied.

Events: `billing.credit_grant.created`, `billing.credit_grant.updated` (update, expire, void; with
`previous_attributes`), `billing.credit_balance_transaction.created`.

### Differences from Stripe

- `applicability_config[scope][price_type]` also accepts `all` (every line, not only metered usage) and defaults to
  `metered` (Stripe requires the field). Stripe's `prices` scope is not supported.
- The balance summary `filter` is optional, a `currency` parameter is added, and `customer_account` is not supported.
- Previews (`upcoming`, `create_preview`, `invoice.upcoming`, the dashboard previews) show the credits with the same
  planner as finalization (priority, expiry as of the billing date, currency, scope) without consuming anything:
  `total_pretax_credit_amounts` and line `pretax_credit_amounts` entries have `credit_balance_transaction: null`.
- A credit note line (by invoice line) carries its share of the line's credit (`pretax_credit_amounts`, proportional per
  grant application, the closing part takes the rest) and its `total` is net of it. Creating the note gives that
  credit back to the grants as `credits_application_credit_note` entries (a grant that expired or was voided
  meanwhile is written off again); voiding the note takes it back (`credits_credit_note_voided`, as far as the grant still
  holds it), and voiding the invoice gives back only what no credit note restored. A note by flat `amount` is the
  note's `total`; it carries the fraction `amount / (invoice total - issued notes)` of what is left of every credit
  application of the invoice (same rounding; a note crediting everything left takes all of it), so its line is
  `amount` plus that credit gross, and the credit goes back to the grants like a line note's. Credit given back by
  any note of the invoice, flat or by line, is deducted from what later notes can carry.
  The pre/post payment split still uses `amount_remaining` only. The ledger types `credits_application_credit_note` and
  `credits_credit_note_voided` are additions to Stripe's.
- Voiding a credit note takes back, per restored entry, `min(restored, balance the grant holds now)` (locking order:
  customer, grants, locking ledger read). Credit the customer spent meanwhile stays spent, so a balance never goes
  negative; the part not taken back stays counted as restored, so a later invoice void gives back only the rest.
- Voiding a partly used grant is allowed and removes only the unused rest.
- Transaction ids are `credtxn_...`; the transaction also carries `customer`.

## Billing thresholds

`billing_thresholds` on a subscription, set on create and update, cleared with an empty value:

```
billing_thresholds[amount_gte]=5000           integer, smallest currency unit
billing_thresholds[reset_billing_cycle_anchor]=true|false
```

Returned as `billing_thresholds: {amount_gte, reset_billing_cycle_anchor}` or `null`. Not allowed on subscriptions
managed by a schedule or on incomplete ones (same rules as other subscription edits).

### Behaviour

The accrued amount is the price of the metered usage reported in the current period that has not been invoiced yet
(each metered item's quantity through `amountForQuantity`, before discounts and tax; licensed items do not count). It
is checked

- when a meter event is ingested for the customer (one indexed query for customers without thresholds; a failure never
  fails the event), and
- by the billing engine every run (covers usage records, backdated events and thresholds set after the usage).

Event timestamps have second resolution, so a check counts usage up to the previous second; usage of the current
second waits for the next check (the next event, or the engine within a minute) and is never swallowed by the invoice.

When it reaches `amount_gte` (and is at least 1) on an `active` subscription whose collection is not paused, the
usage so far is invoiced at once: a finalized invoice with `billing_reason: subscription_threshold`, then the usual
payment request, `invoice.*` events and `customer.subscription.updated` (with the new `latest_invoice`). Pending
invoice items (prorations, one-off charges) are swept into it like into any subscription invoice.

**No double billing.** The metered items' `usage_from` moves to the end of the invoiced window, so the usage window of
every later invoice (the renewal, a final invoice, an upcoming preview, the next threshold invoice) starts after it.
At period end only the usage since the threshold invoice is billed. Usage whose event timestamp lies before the
threshold invoice but that is reported afterwards is not billed again.

**`reset_billing_cycle_anchor`.** The period restarts at the moment of the invoice (`billing_cycle_anchor`,
`current_period_start` now, `current_period_end` one interval later), and like `billing_cycle_anchor=now` the invoice
credits the unused rest of the old period for the licensed items (proration lines) and bills them for the new period
in advance. A subscription with a scheduled
cancellation (`cancel_at`, `cancel_at_period_end`) keeps its period (the flag is ignored for it).

The check is skipped while a renewal draft is still waiting for late meter events (it owns the usage window that just
closed), for trialing, past-due, unpaid and paused subscriptions, and once the period has ended (the renewal bills it).

### Differences from Stripe

- Item-level `usage_gte` thresholds are not implemented.
- Only metered usage counts towards `amount_gte`, priced per invoice window: tiered prices restart their tiers after a
  threshold invoice instead of continuing across the whole period.
- Past-due and trialing subscriptions are never threshold-invoiced.
- Meter events are checked at ingestion; legacy usage records are only picked up by the next engine run.

## Concurrency

Finalizing an invoice locks the customer row, then the customer's grants, and reads the ledger with a locking read
(`CreditGrantService::remainingFor(..., locking: true)`; also used when a grant is written off). A plain `SUM` is not
enough on MySQL's repeatable read: a renewal rolling a period has already read rows when it waits for the customer
lock, so its snapshot misses the credits a manual invoice applied meanwhile and the same grant is spent twice (found by
`tests/Feature/Concurrency`, fixed here). Two invoices of one customer finalized at once, and a renewal racing a manual
invoice, now consume a grant exactly once and its balance never goes negative. Voiding or expiring a grant while an
invoice consumes it writes off exactly what was left (applied plus written off equals the grant, once).

## Known gaps

- The credit shares are per application, not per grant priority at the time of the note; a flat note's share is
  spread over all applications in proportion, not matched to the lines it "stands for".
- The hosted credit note page (`/cn/{token}`, linked from the credit note email and the hosted invoice page) and its PDF
  show the credits applied, like the dashboard credit note page and the invoice PDF and hosted page.

## Dashboard

- Customer page, relation manager **Credit grants**: balance line (available, and including future grants), table of
  grants with remaining balance and status (active, scheduled, expired, voided), actions **Grant credit**, **Expire**
  and **Void** (owner and admin only).
- Subscription form (create, from the list and from the customer page): **Billing threshold** amount in major units of
  the price currency and a *restart the billing period* toggle. Subscription page: **Billing threshold** action (More
  menu) to change or remove it, and a *Billing threshold* line in the details.

## Code map

`app/Billing/Services/CreditGrantService.php` (grants, ledger, application, reversal, summary),
`app/Billing/Services/BillingThresholdService.php`, hooks in `InvoiceService::finalize` / `void`,
`BillingEngine::runForContext` and `MeterEventIngestor::ingest`, previews in `InvoicePreviewService`, credit note shares in `CreditNoteService`; `app/Http/Controllers/Api/V1/CreditGrantsController.php`,
`CreditBalanceController.php`; `routes/api/credits.php`; migrations `2026_11_14_0001*`, `2026_11_14_0002*`, `2026_11_21_000100*`.
Tests: `tests/Feature/Credits`, `tests/Feature/Concurrency` (MySQL only).
