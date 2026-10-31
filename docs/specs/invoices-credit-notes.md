# Spec: Invoices, Invoice Items, Credit Notes, Hosted Invoice Page (M4 + M5)

Source: docs.stripe.com (fetched live, API version 2026-10-28.endive) plus Stripe knowledge for parts the pages do not spell
out (marked *[knowledge]*). Legend for fields: **K** keep, **S** simplify, **X** skip (Connect, shipping, Stripe Tax, PaymentIntent, Sources).
All amounts are integer minor units. Timestamps are unix seconds. Every object has `object`, `livemode`, `metadata` (50 keys / 40 / 500).

---

## 1. Objects

### 1.1 Invoice (`in_…`, preview: `upcoming_in_…`)

| Field | Type | Keep | Notes |
|---|---|---|---|
| id, object, livemode, created, metadata | – | K | |
| status | enum `draft\|open\|paid\|uncollectible\|void` | K | `status_details` X |
| collection_method | `charge_automatically\|send_invoice` | K | default `charge_automatically` |
| auto_advance | bool | K | API-created invoice default **false**; subscription invoices true. Always false in paid/void/uncollectible |
| automatically_finalizes_at | ts null | K | only while draft, set when engine will finalize |
| billing_reason | enum | K | `manual, subscription_create, subscription_cycle, subscription_update, subscription_threshold(X), upcoming, automatic_pending_invoice_item_invoice(X), quote_accept(X)` |
| customer | id (expandable) | K | |
| customer_email / name / phone / address / shipping / tax_exempt / tax_ids | – | K (email,name,phone,address,tax_exempt) | snapshot: tracks customer while draft; **frozen at finalize** |
| currency | lowercase ISO | K | defaults to customer's currency; one currency per invoice |
| number | string null (<=26) | K | null until finalize (or until set manually on draft) |
| description (memo), footer, statement_descriptor(<=22) | string null | K | |
| custom_fields | up to 4 `{name,value}` | S (keep, cheap) | |
| subtotal | int | K | sum of lines before invoice-level discounts and exclusive tax; line discounts already applied |
| subtotal_excluding_tax | int null | K | |
| total | int | K | after discounts and tax |
| total_excluding_tax | int null | K | |
| total_discount_amounts | `[{amount, discount}]` | K | |
| total_taxes | `[{amount, tax_behavior, taxability_reason, tax_rate_details:{tax_rate}}]` | S | manual tax rates only |
| amount_due | int | K | `total` − applied balance − pre-payment credit notes; floor 0 |
| amount_paid | int | K | |
| amount_remaining | int | K | `amount_due − amount_paid` |
| amount_overpaid | int | K | overpayment, credited to customer balance |
| amount_shipping | int | X | always 0 |
| starting_balance / ending_balance | int / int null | K | customer balance before/after finalize; ending null until finalized |
| attempted | bool | K | true after first payment attempt/report (or at finalize if nothing due) |
| attempt_count | int | K | counts failed/attempted reports (our `payment_failed`) |
| next_payment_attempt | ts null | K | null for `send_invoice`; ours = next payment-request time (PLAN 2.5) |
| due_date | ts null | K | only `send_invoice` |
| days_until_due | (request only) | K | sets `due_date = finalize time + N days` *[knowledge: Stripe computes at finalize]* |
| effective_at | ts null | K | replaces "date of issue" on PDF; = finalized_at unless overridden |
| default_tax_rates | `[tax_rate]` | K | apply to lines without own `tax_rates` |
| discounts | `[di_…]` (expandable) | K | invoice-level discounts; line discounts applied first |
| lines | list of line items | K | sorted: pending invoice items/prorations (reverse chrono), subscription items, items added after creation (chrono) |
| parent | `{type: subscription_details\|quote_details, subscription_details:{subscription, metadata}}` | S | keep `subscription_details`; also expose flat `subscription` id *[legacy shape; implementers pick one — we expose both]* |
| period_start / period_end | ts | K | earliest/latest line period (draft manual: = created) |
| pre_payment_credit_notes_amount / post_payment_credit_notes_amount | int | K | sums over issued (non-void) credit notes |
| payments | list of `invoice_payment` (`inpay_…`) | K (own table) | includable; one row per payment record, see 1.5 |
| amount_paid_off_stripe | int | K (rename `amount_paid_out_of_band`) | includable |
| status_transitions | `{finalized_at, paid_at, voided_at, marked_uncollectible_at}` | K | |
| hosted_invoice_url, invoice_pdf | string null | K | null until finalized |
| receipt_number | string null | S | optional; set when paid |
| account_name, account_country, account_tax_ids | – | S | snapshot from account profile |
| last_finalization_error | object null | K | `{type, code, message}`; cleared on success |
| webhooks_delivered_at | ts null | S | see 3.2 (we use a simpler gate) |
| test_clock | id null | K | |
| from_invoice / latest_revision (revisions) | – | X | |
| payment_settings, default_payment_method, default_source, confirmation_secret, issuer, on_behalf_of, application, transfer_data, shipping_*, rendering, automatic_tax | – | X | no money movement / Connect / Stripe Tax. Keep `default_payment_method` out entirely |
| attempted external ref | – | add | `last_payment_reference`, `last_payment_error {code,message}` (ours, not Stripe) |

### 1.2 Invoice line item (`il_…`, `object: "line_item"`)
`id, object, amount, currency, description, discount_amounts[{amount,discount}], discountable, discounts[di ids], invoice, livemode, metadata, parent, period{start,end}, pricing, quantity, quantity_decimal, subtotal, taxes[{amount, tax_behavior, tax_rate_details}]`.
- `parent`: `{type: "invoice_item_details", invoice_item_details:{invoice_item, proration, proration_details:{credited_items}, subscription}}` or `{type:"subscription_item_details", subscription_item_details:{subscription, subscription_item, proration, proration_details, invoice_item}}`. K.
- `pricing`: `{type:"price_details", price_details:{price, product}, unit_amount_decimal}`. K (S: omit when ad-hoc).
- Legacy `type`, `price`, `plan` fields: X. We expose top-level `proration` bool for convenience *[non-Stripe]*.
- `discountable` always false for prorations. `amount` = line amount **before** discounts and tax-exclusive. Persist `subtotal`=amount for K parity; discount/tax columns separate.
- Endpoints: `GET /v1/invoices/{id}/lines` (list), `POST /v1/invoices/{id}/lines/{line_id}` (update description, metadata, period, quantity, amount/pricing, discountable, tax_rates, discounts; **draft only**), `POST /v1/invoices/{id}/add_lines`, `/remove_lines`, `/update_lines` (batch, draft only, K for dashboard editor; P1).

### 1.3 Invoice item (`ii_…`, `object: "invoiceitem"`)
Fields: `id, object, amount, currency, customer, date, description, discountable, discounts, invoice (null=pending), livemode, metadata, parent, period{start,end}, pricing, proration, quantity, quantity_decimal, tax_rates, test_clock, subscription`.
Create params: `customer` (req), `amount` **or** `pricing[price]`/`price_data` (+`quantity`) **or** `unit_amount_decimal`×`quantity`; `currency`, `description`, `discountable`, `discounts`, `invoice`, `metadata`, `period`, `subscription`, `tax_rates`. Negative `amount`/`unit_amount` allowed (reduces amount_due; default `discountable=false`). Max **250** items per invoice.
Rules:
- No `invoice` → **pending** item, swept into the customer's next invoice (subscription renewal, or manual invoice created with `pending_invoice_items_behavior=include`). If `subscription` set, only that subscription's invoices sweep it.
- `invoice` given → invoice must be `draft`, else 400 `invoice_not_editable`. Currency must match invoice.
- Update/delete only when `invoice` null or invoice is draft; else 400 `invoice_not_editable`.
- Prorations are invoice items created by M6 (`proration=true`); they are not editable by API users.
- Event: `invoiceitem.created`, `.updated`, `.deleted` (PLAN lists created only; emit all three).

### 1.4 Credit note (`cn_…`) and line (`cnli_…`)
Credit note: `id, object, amount, amount_shipping(X), created, currency, customer, customer_balance_transaction (id|null), discount_amount, discount_amounts[], effective_at, invoice, lines (list), livemode, memo, metadata, number, out_of_band_amount (int|null), pdf, pre_payment_amount, post_payment_amount, pretax_credit_amounts (X), reason, refunds[] (S), shipping_cost(X), status ("issued"|"void"), subtotal, subtotal_excluding_tax, total, total_excluding_tax, total_taxes[], type ("pre_payment"|"post_payment"|"mixed"), voided_at`.
Credit note line (`object:"credit_note_line_item"`): `id, amount, description, discount_amount, discount_amounts[], invoice_line_item, livemode, quantity, tax_rates, taxes[], type ("invoice_line_item"|"custom_line_item"), unit_amount, unit_amount_decimal`.
- `number`: `<invoice number>-CN-NN` (Stripe example: `C9E0C52C-0036-CN-01`). Ours: `{invoice.number}-CN-{seq, 2 digits}`.
- `refunds[]` in our adaptation: `[{id, amount, status, reference}]` recorded references only (no money moved).
- `reason` enum: `duplicate | fraudulent | order_change | product_unsatisfactory`.
- `type`: `pre_payment` (only reduced amount_remaining), `post_payment` (only post-payment amount), `mixed` (both).

### 1.5 Invoice payment (`inpay_…`) *[knowledge]*
`{id, object:"invoice_payment", invoice, amount_requested, amount_paid, currency, status: "open|paid|canceled", is_default, payment:{type:"out_of_band"|"payment", ...}, status_transitions{paid_at, canceled_at}, livemode, created}`. We keep it as the ledger row behind `invoice.payments`; M10 `payments` objects link here. `GET /v1/invoice_payments?invoice=` (P1).

---

## 2. Endpoints and parameters

All POSTs accept `Idempotency-Key`. Lists use PLAN 2.2 pagination.

### 2.1 Invoices
| Method/path | Notes |
|---|---|
| `POST /v1/invoices` | Create **draft**. Params: `customer` (req), `collection_method`, `auto_advance` (default false), `currency`, `days_until_due`/`due_date` (send_invoice only; 400 otherwise), `description`, `footer`, `statement_descriptor`, `custom_fields`, `default_tax_rates`, `discounts` (`[{coupon\|promotion_code\|discount}]`, `""` = ignore customer discount, omitted = inherit customer discount), `effective_at`, `automatically_finalizes_at` (<= 5 years ahead), `number` (<=26, unique per account+livemode), `metadata`, `subscription` (limits swept items to that sub), `pending_invoice_items_behavior` (`exclude` default \| `include`). `account_tax_ids`, Connect fields: X. |
| `GET /v1/invoices/{id}` | `expand[]`: `customer, discounts, payments, subscription, lines.data.price`. |
| `POST /v1/invoices/{id}` | Update. Draft: nearly everything. Open (and uncollectible): only `metadata, description, footer, custom_fields, due_date, auto_advance` (Stripe allows a similarly small set; bigger changes = credit note or void + re-create). Paid/void: only `metadata`. Anything else → 400 `invoice_not_editable` with `param`. |
| `DELETE /v1/invoices/{id}` | Draft only and `parent` not a subscription invoice → `{id, object:"invoice", deleted:true}`; event `invoice.deleted`. Pending items attached to it are released back to pending (invoice_id=null) *[knowledge: Stripe deletes only manual drafts and detaches items]*. Non-draft → void instead. |
| `GET /v1/invoices` | Filters: `customer`, `status`, `subscription`, `collection_method`, `created[gt/gte/lt/lte]`, `due_date[...]`. Never returns previews. |
| `GET /v1/invoices/search` | `query` DSL (P2). We may implement `status:`, `customer:`, `number:`, `metadata[...]` only. |
| `POST /v1/invoices/{id}/finalize` | Param `auto_advance`. Draft only. Else 400 `invoice_not_draft`. See 3.3. |
| `POST /v1/invoices/{id}/pay` | Params (ours): `payment_reference`, `amount` (default amount_remaining), `paid_at`, `paid_out_of_band` (bool). Stripe's `forgive`, `mandate`, `off_session`, `payment_method`, `source`: X. See 3.5. |
| `POST /v1/invoices/{id}/payment_failed` | Ours (PLAN 2.3): `failure_code?`, `failure_message?`. |
| `POST /v1/invoices/{id}/send` | Open only; emits `invoice.sent`; for `send_invoice` invoices triggers notification (M15). Else 400. |
| `POST /v1/invoices/{id}/void` | `open` or `uncollectible` only (non-zero or zero). Else 400 `invoice_not_voidable`. |
| `POST /v1/invoices/{id}/mark_uncollectible` | `open` only. |
| `POST /v1/invoices/create_preview` | See 3.10. |
| `POST /v1/invoices/{id}/attach_payment`, `GET /v1/invoices/{id}/lines`, `add_lines`, `remove_lines`, `update_lines` | `attach_payment` X. Line endpoints per 1.2. |

### 2.2 Invoice items
`POST/GET/DELETE /v1/invoiceitems[/{id}]`, `GET /v1/invoiceitems` filters: `customer`, `invoice`, `pending=true|false`, `created`.

### 2.3 Credit notes
| Method/path | Notes |
|---|---|
| `POST /v1/credit_notes` | Params: `invoice` (req), one of `amount` \| `lines[]` (\| `shipping_cost` X). `lines[]`: `{type: invoice_line_item\|custom_line_item, invoice_line_item (il_…), quantity \| amount (invoice_line_item; mutually exclusive across lines of the same item), description, unit_amount \| unit_amount_decimal, tax_rates, tax_amounts}`. Post-payment allocation: `credit_amount`, `refund_amount`, `refunds[]` (link existing refund refs), `out_of_band_amount`. Also `reason`, `memo`, `metadata`, `effective_at`, `email_type` (`credit_note`\|`none`). |
| `GET /v1/credit_notes/preview` | Same params as create, returns an un-persisted credit note (id null). `GET /v1/credit_notes/preview/lines` lists its lines. |
| `GET /v1/credit_notes/{id}`, `GET /v1/credit_notes` (filters `invoice`, `customer`, `created`), `GET /v1/credit_notes/{id}/lines` | |
| `POST /v1/credit_notes/{id}` | Update `memo`, `metadata` only. |
| `POST /v1/credit_notes/{id}/void` | See 3.7. |
| `GET /v1/invoices/{id}/credit_notes` is not Stripe; use filter `invoice=`. |

---

## 3. State machines and exact rules

### 3.1 Invoice states
```
draft --finalize--> open --pay(full)--> paid --(unlink payments, X in v1)--> open
  |                  |  \--void--------> void (terminal)
  |                  |  \--mark_uncollectible--> uncollectible --pay--> paid
  \--delete--> (gone)  \--credit note to 0--> paid                   \--void--> void
```
Allowed transitions only: draft→open (finalize), draft→deleted, open→paid, open→void, open→uncollectible, uncollectible→paid, uncollectible→void. `paid` and `void` are terminal. Anything else → 400 (`invoice_not_draft`, `invoice_not_open`, `invoice_not_voidable`, …). `auto_advance` forced to false when entering paid/void/uncollectible. All transitions go through `InvoiceService` + `EventRecorder`, row-locked, idempotent (repeating the same terminal transition returns 200 with current object and emits no event).

### 3.2 Draft lifecycle and auto_advance
- Subscription invoices are created `draft` with `auto_advance=true`; `invoice.created` is emitted immediately. Stripe waits **1 hour after all webhook endpoints answered `invoice.created`** (max 72h without success; configurable grace) before finalizing, so integrators can add invoice items/discounts to the draft. `webhooks_delivered_at` tracks it; `automatically_finalizes_at` exposes the deadline.
- Manual invoices: `auto_advance=false` by default → stay draft until `finalize` (or `automatically_finalizes_at`).
- `auto_advance=false` disables: auto finalize, auto collection attempts, retries, reminder/invoice emails (receipts still sent). Toggle allowed only in draft/open.

### 3.3 Finalize
Preconditions: status draft. Steps, atomically:
1. Recompute lines/totals (sweep pending items if subscription invoice), apply invoice discounts, tax, then customer balance.
2. Assign `number` if null: `{prefix}-{seq}` with per-account (and per livemode) gapless sequence, prefix = `customer.invoice_prefix` or account prefix (Stripe format `<8char prefix>-0001`). Sequence row locked in same txn (gapless: a rolled-back finalize must not consume a number). Manual `number` set on draft is kept (unique check, 409 `invoice_number_taken`... Stripe uses 400 `invoice_number_conflict` *[knowledge]*).
3. Freeze customer snapshot (name, email, phone, address, tax_exempt, tax_ids), `status_transitions.finalized_at`, `effective_at` default, `starting_balance`/`ending_balance`, `hosted_invoice_url`, `invoice_pdf`, `due_date` (send_invoice: now + days_until_due, default account setting), `status=open`.
4. Zero/low amount rule: if `amount_due == 0` (trial, fully covered by balance/credit, or total 0) → invoice immediately `paid` (`amount_paid=0`, `attempted=true`), emits `invoice.finalized` then `invoice.paid` (no payment_succeeded). Stripe also does this for amount_due below the card minimum, converting the remainder to customer balance (`invoice_too_small`); we skip the minimum-charge rule (no processor).
5. Emit `invoice.finalized`. On failure (e.g. no tax rate, currency mismatch) keep draft, set `last_finalization_error`, emit `invoice.finalization_failed`; auto-retry while `auto_advance`.
After finalize: amount-related fields, customer fields, lines, currency and most else are immutable; corrections are credit notes (or void + re-create).

### 3.4 Customer balance application *[knowledge+docs]*
Sign: **negative = credit** (we owe customer), positive = debit (customer owes us). Applied at finalize (not on draft preview except as `starting_balance`):
- Computation order: lines → discounts → pre-tax → tax → **customer balance** → credit notes (pre-payment) → `amount_due`.
- Positive balance (customer owes us) is applied **up to the invoice total**: `applied = +min(balance, total)`, raising `amount_due` to `total + applied`... Stripe docs: "a positive balance is applied up to the invoice total". Implement: `if balance > 0: applied = min(balance, total)`; `if balance < 0: applied = −min(|balance|, total)` (reduces due, never below 0; leftover credit stays on the customer). `amount_due = total + applied`. `ending_balance = starting_balance − applied` (a positive balance is consumed by adding it to this invoice; a credit is consumed by reducing it).
- Currency must equal invoice currency, else balance not applied.
- Each application writes a `customer_balance_transaction` `type=applied_to_invoice` with `invoice`, `amount`, `ending_balance`. Voiding/deleting/uncollectible does **not** automatically restore unless voided: voiding an open invoice writes `type=unapplied_from_invoice` reversing the applied amount *[knowledge]*.
- Overpayment (`pay` with amount > amount_remaining): excess → `amount_overpaid`, written as balance credit (`type=invoice_overpaid`), invoice `paid`.
- Balance applies only to newly finalized invoices, never retroactively to open ones.

### 3.5 Pay (our merchant-reported semantics) and payment_failed
- `pay` on `open` or `uncollectible`: `amount` default `amount_remaining`; `amount < remaining` → partial: `amount_paid += amount`, stay open, record `invoice_payment`, event `invoice.updated`? (Stripe has partial payments via hosted page; emits `invoice.payment_succeeded` per payment but `invoice.paid` only when remaining=0). We do the same. `amount ≥ remaining` → `paid`, `paid_at`, `amount_overpaid` for excess.
- `paid_out_of_band=true`: no payment reference required, flagged `payment.type=out_of_band`, counted in `amount_paid_out_of_band`; emits `invoice.paid` but **not** `invoice.payment_succeeded`.
- Already `paid` → 200 idempotent when same `payment_reference`, otherwise 400 `invoice_already_paid`. `void` → 400.
- `payment_failed`: only `open`; increments `attempt_count`, sets `attempted`, `last_payment_error`, emits `invoice.payment_failed`; does not change status. In Stripe a failed `pay` leaves invoice open (or uncollectible stays uncollectible).
- Events: success → `invoice.payment_succeeded` (when a real payment was recorded), then `invoice.paid`; failure → `invoice.payment_failed`. Stripe also emits `invoice.payment_action_required` (3DS), not applicable.

### 3.6 Void / mark uncollectible
- `void`: from open or uncollectible. Sets `voided_at`, `amount_remaining=0` (totals remain for reporting; treated as zero-value in reports), unlinks sweepable items? **No**: items stay attached to the voided invoice (Stripe) – re-create via a new invoice. For subscription invoices, voiding does not alter subscription status by itself (engine rules in M9 decide). Event `invoice.voided`. Hosted page still reachable, shows "void".
- `mark_uncollectible`: open only. Stops all retries/payment requests (`next_payment_attempt=null`), keeps amount for bad-debt reporting, `marked_uncollectible_at`. Event `invoice.marked_uncollectible`. Can later be `paid` (e.g. late payment) or `void`. Cannot be edited.

### 3.7 Credit note rules (create)
Allowed invoice states: `open`, `paid`, `uncollectible` (Dashboard: not uncollectible; API: yes). `draft` and `void` → 400 `invoice_not_creditable`.
Amount derivation:
- Via `lines` of type `invoice_line_item`: by `quantity` **or** `amount` (not both; for one invoice line you cannot mix modes across credit notes — qty-credited lines can only be credited by qty later, amount-credited only by amount). Credit amount per line is the **post-discount** line amount: discounts are distributed pro rata across lines (`line_discount_share`); tax added per line using that line's tax rates. Max per line = line total − previously credited.
- `custom_line_item`: `unit_amount × quantity`, optional `tax_rates` XOR `tax_amounts`; not allowed with automatic tax; cannot be negative.
- Negative invoice lines can be credited with negative `amount`/quantity; total CN must stay > 0.
- `amount` (flat, tax-inclusive) is shorthand for one custom line.
- `total` = sum(lines) − discounts + tax ≤ invoice `total − Σ(issued credit notes) − refunds recorded`. Else 400 `credit_note_amount_exceeds_invoice` (our code).
Split (**pre-payment vs post-payment**):
```
pre  = min(cn.total, invoice.amount_remaining)         // reduces amount_remaining and amount_due
post = cn.total − pre                                   // must be allocated
type = post==0 ? pre_payment : (pre==0 ? post_payment : mixed)
```
- Open invoice: all pre-payment; `amount_due -= pre`, `pre_payment_credit_notes_amount += pre`. If `amount_remaining` hits 0 → invoice becomes `paid` (event `invoice.paid`, `amount_paid` unchanged) — no payment recorded.
- Paid invoice: `amount_remaining=0` so all post-payment. Required: `refund_amount + credit_amount + out_of_band_amount (+ linked refunds) == post`. Else 400 `credit_note_allocation_mismatch` (param `credit_amount`, …).
- `credit_amount` → `customer_balance_transaction` `type=credit_note`, amount `−credit_amount` (credit), linked in `customer_balance_transaction`.
- `refund_amount`/`refunds[]` → in Stripe creates a real refund; **ours records references only** (see 4).
- Uncollectible invoice: treated like open for pre-payment arithmetic *[knowledge]*.
- Open invoice with an in-flight payment cannot get a CN (Stripe: pending PaymentIntent). Ours: reject when invoice has a payment in `processing`.
- `issued` credit notes decrease invoice total reporting but invoice `total` itself never changes.
- Sequence number per invoice: `-CN-01`, `-CN-02`…

### 3.8 Void credit note
`POST /v1/credit_notes/{id}/void`: only if `status=issued` **and invoice is still `open`** (only pre-payment CNs; Stripe: "can only void a credit note on an open invoice"). Effects: `status=void`, `voided_at`; invoice `amount_due/remaining += pre`, `pre_payment_credit_notes_amount -= pre`. If CN had been issued while invoice was paid-by-CN (→paid), voiding is rejected because the invoice is no longer open. Post-payment CNs (refund/credit/OOB) are **not voidable**; reverse credit with a balance adjustment instead. Event `credit_note.voided`.

### 3.9 Events emitted
Invoice: `invoice.created`, `invoice.updated` (any change incl. line edits, partial pay, auto_advance), `invoice.deleted`, `invoice.finalized`, `invoice.finalization_failed`, `invoice.sent`, `invoice.paid`, `invoice.payment_succeeded`, `invoice.payment_failed`, `invoice.payment_action_required` (X), `invoice.voided`, `invoice.marked_uncollectible`, `invoice.overdue` (ours, past `due_date` for send_invoice or past grace for subscription invoices; also Stripe `invoice.overdue` exists for send_invoice), `invoice.upcoming` (subscription, N days before renewal; N = account setting, default 7; payload is a preview invoice), `invoice.payment_requested` (ours, PLAN 2.3/2.5), `invoice.will_be_due` (send_invoice, X/P2), `invoiceitem.created/updated/deleted`, `credit_note.created`, `credit_note.updated`, `credit_note.voided`. Customer balance: `customer_balance_transaction` has no event. Payload `data.object` is the full object; `data.previous_attributes` for `*.updated`. PLAN catalog should add `invoice.deleted`, `invoice.updated`, `invoice.sent`, `invoice.finalization_failed`, `invoice.payment_succeeded`, `invoiceitem.updated/deleted`, `credit_note.updated`.
Ordering on creation of a finalized zero invoice: `invoice.created → invoice.finalized → invoice.paid` (+ `invoice.payment_succeeded` only if a real payment).

### 3.10 Preview (`create_preview`, replaces legacy `upcoming`)
`POST /v1/invoices/create_preview` (also keep `GET /v1/invoices/upcoming` as alias *[legacy]*). Params: `customer` or `subscription` (or `subscription_details.items` to preview creating a subscription), `subscription_details` `{items, proration_behavior, proration_date, billing_cycle_anchor, cancel_at, cancel_at_period_end, resume_at, trial_end}`, `invoice_items[]` (up to 250, to add/override), `discounts` (`""` clears inheritance), `currency`, `preview_mode` `next` (default) \| `recurring` (long-run estimate: recurring items, repeating/forever coupons only; requires subscription or `subscription_details.items`; no prorations/trials/pause), `schedule`, `schedule_details`, `customer_details` (X), `automatic_tax` (X).
Returns an invoice with `id="upcoming_in_<…>"`, `status=draft`, `billing_reason=upcoming` (or `subscription_update`/`subscription_create` when previewing changes), `number=null`, never persisted, absent from lists, cannot be paid/edited; includes pending items and the balance effect (`starting_balance`, `ending_balance` computed). Prorations identified by `lines.data[].parent.subscription_item_details.proration=true`. To get exactly the previewed prorations on a real update, pass the same `proration_date`. Implementation: build the invoice via the same `InvoiceBuilder` used by the engine inside a rolled-back transaction or pure in-memory DTO (preferred; no DB writes, no events).

---

## 4. Our adaptation (maps onto PLAN.md)

1. **Tenancy**: `invoices`, `invoice_lines`, `invoice_items`, `invoice_payments`, `credit_notes`, `credit_note_lines`, `invoice_number_sequences` all carry `account_id` + `livemode` through `BelongsToAccount`. Number sequence is per `(account_id, livemode, prefix)`; `number` uniqueness index on `(account_id, livemode, number)`. Test and live modes have independent sequences in the same format. ID prefixes: `in_`, `il_`, `ii_`, `cn_`, `cnli_`, `inpay_`, preview `upcoming_in_`.
2. **No money movement**: nothing creates a charge, PaymentIntent or refund. `charge_automatically` + finalize → `invoice.payment_requested` events (PLAN 2.3) with `attempt`, `next_request_at`; merchant answers via `pay` / `payment_failed`. `send_invoice` → hosted page + provider callback (M10) calls the same `InvoiceService::recordPayment()`; `pay` endpoint and provider callback share one code path. Stripe's `forgive`, `mandate`, `payment_method`, `source`, `off_session` are rejected as unknown params (400 `parameter_unknown`).
3. **Payments are merchant-reported**: `payment_reference` is stored on the `invoice_payment` row and indexed `(invoice_id, payment_reference)` unique → duplicate report is idempotent (200, same invoice, no second event). `paid_at` defaults now, must be ≥ `finalized_at` and ≤ now+5min. `paid_out_of_band` maps to Stripe's flag.
4. **Refunds in credit notes are references**: `refund_amount` records `{amount, reference, status:"recorded"}` and emits `credit_note.created` carrying `refunds[]`; merchant performs the refund externally. `refunds[]` input accepts `{amount_refunded, refund: "<reference string>"}`. Optional follow-up event `credit_note.refund_recorded` (P2). `credit_amount` is the only post-payment part we execute (balance ledger); `out_of_band_amount` is stored.
5. **Auto-advance owner = engine (M9)**: `billing:advance` finalizes subscription drafts when `auto_advance=true` and `now >= created + finalization_delay` (delay replaces Stripe's webhook gate; setting `invoice_finalization_delay_minutes`, default 60, 0 in test clocks; 72h max wait is not needed because delivery is not a gate). Manual invoices follow `automatically_finalizes_at` only. Overdue/dunning for subscription invoices per PLAN 2.5; for `send_invoice` use `due_date` (+ same dunning schedule optional).
6. **Failure-safe collection**: finalize is the single place that emits `invoice.payment_requested` first time (in same transaction as `invoice.finalized`, ordered after it).
7. **Customer balance** goes through `CustomerBalanceService` (M1) only; invoice and credit-note services call it; writes `customer_balance_transactions` with `invoice`/`credit_note` links and `ending_balance`. Currency mismatch → skipped.
8. **Numbering**: `{customer.invoice_prefix ?? account.invoice_prefix}-{0001…}` gapless per prefix inside the finalize transaction (SELECT … FOR UPDATE on sequence row; SQLite: single-writer transaction). Credit notes `{invoice.number}-CN-NN`.
9. **Hosted invoice page (P0 minimal)**: `hosted_invoice_url = {APP_URL}/i/{token}` where token = 48 random bytes base64url stored hashed? Store plain unique `hosted_token` (url must be re-derivable). Route `GET /i/{token}` is unauthenticated, resolves invoice **ignoring** the account scope but sets BillingContext from the invoice (never from request). Shows: business name, number, status badge (open / paid / void / uncollectible), lines, discounts, tax, total, amount due, credit notes, due date. Open invoice → "Pay" button: only if a `PaymentProvider` is configured for the account (M10 redirect); otherwise show merchant instructions. PDF: `/i/{token}/pdf` (dompdf) for open/paid/void; credit note PDF `/cn/{token}/pdf`. Token never changes after finalize; page expires `due_date + 30d` (or `finalized_at + 30d`), hard cap 120d but never before `due_date`; sending the invoice or emailing it again (`hosted_link_renewed_at`) restarts both windows from that moment; expired → 410 with contact page (PDF expiry returns 400 `URL expired` for non-browser UAs, optional). Page is `noindex`, no auth cookies, rate limited, stays accessible for paid/void invoices. Test-mode pages show a "Test mode" banner.
10. **Webhook payloads**: use event types from 3.9; `invoice.payment_requested` payload adds `attempt`, `next_request_at`, `amount_remaining`, `hosted_invoice_url`. Never include `hosted_token` anywhere except the URL.
11. **Skipped (v1)**: invoice revisions/`from_invoice`, `latest_revision`, shipping, `confirmation_secret`, PaymentIntent fields, Stripe Tax/automatic_tax (manual `tax_rates` only, exclusive or inclusive per M2 `tax_behavior`), card installments, scheduled payments, customer tax IDs reverse-charge logic, threshold billing, `attach_payment`, quote invoices, `pending_if_incomplete`, Connect fields (`on_behalf_of`, `issuer`, `application_fee_amount`, `transfer_data`), minimum/maximum charge amount rules.
12. **Tests (lean, per PLAN)**: one feature file for invoices (draft→finalize→numbering gapless, zero invoice auto-paid, pay idempotency, void/uncollectible transitions guarded, cross-account 404) and one for credit notes (open pre-payment to zero → paid, paid post-payment allocation mismatch, void only on open, balance credit ledger).

---

## 5. Edge cases and gotchas (checklist for implementers)

- Draft invoices **mutate** with the customer (email, address, balance preview, discounts inherited); finalization snapshots them. Test-clock invoices use the clock time for all timestamps.
- Inherited discounts: invoice `discounts` omitted → copy customer's active discount; `""`/`[]` explicit → none. Subscription invoices inherit subscription discount first, then customer's (M3). Discount `duration=once` is consumed at finalize, not at draft creation (do not burn on preview).
- Line discount applies before invoice discount; fixed-amount invoice discounts are spread across **discountable** lines pro rata by amount, remainder cent to the largest line (document rounding; total must equal sum).
- Rounding: tax per line rounded half-up minor units; inclusive tax extracted as `amount − amount/(1+rate)`; `total_taxes` aggregates by rate; `total` must equal `subtotal − discounts + exclusive_tax`.
- Negative totals impossible: if negative lines exceed positives, `total` floors at 0 and the shortfall goes to customer balance as credit at finalize (Stripe behavior, `type=applied_to_invoice` negative applied, i.e. balance credit).
- A negative `amount_due` never exists; negative-total invoices finalize as `paid`.
- 250 items cap; `limit` of lines list 100; `has_more`.
- Invoice `currency` locks on first line; pending items in another currency are not swept; they stay pending for a later invoice in that currency.
- `pay` on a draft → 400 `invoice_not_open`; finalize first. `send` on non-open → 400.
- Paid invoice with later credit notes keeps `status=paid`; `post_payment_credit_notes_amount` grows; cumulative credit ≤ `total`.
- Voiding an invoice with issued pre-payment credit notes: allowed; credit notes stay `issued` but are inert (Stripe keeps them). Do not touch customer balance from voided invoice CNs except `unapplied_from_invoice` for balance applied at finalize.
- Credit note on invoice with applied balance: refundable amount is only `total − balance applied`; excess beyond amount paid goes to balance (`credit_amount`) automatically? Stripe docs: first up to paid-by-card refundable, anything above goes to customer balance. Ours: since nothing is refunded, require explicit allocation but default-fill `credit_amount = post − refund − OOB` when none provided is **not** done (explicit > implicit → 400).
- Idempotency of events: each transition emits exactly one event, even on retried HTTP calls (event creation inside the same DB txn as the state change, deduped by `Idempotency-Key`).
- Webhook ordering for a paid renewal: `invoice.created`, `invoice.finalized`, `invoice.payment_requested`, `invoice.payment_succeeded`, `invoice.paid`, `customer.subscription.updated`.
- Hosted-page token must not be guessable and must not leak the account or invoice id; do not expose `/i/{id}`.
- All timestamps in responses are ints; `null` not omitted. Money fields always ints, `unit_amount_decimal` string.
