# Reports and exports

Three pieces, all read-only over billing data: a **Reports** page in the dashboard, **report runs** in the API
(Stripe's `reporting.report_run`, simplified) and **CSV exports** on the dashboard list pages.

Months are UTC calendar months, an interval's ends are inclusive, amounts are integer minor units in one currency
per row and include tax. Everything is scoped to the active account and mode like the rest of the platform.

Code: `app/Billing/Services/ReportingService.php` (numbers), `ReportRunService.php` (report runs),
`app/Filament/Pages/Reports.php` + `app/Filament/Widgets/Reports/` (page), `app/Filament/Exports/` +
`app/Billing/Exports/` (exports). Tests: `tests/Feature/Reports`.

## How the numbers are defined

| Figure | Definition |
|---|---|
| Revenue, gross | Sum of the invoice payment ledger (`invoice_payments`, so partial payments and out-of-band payments count) by `paid_at` month and currency. |
| Refunds | `refunds` with status `succeeded`, by the month they were recorded, of payments whose money is in the ledger (see below). A refund named by the refund list of an issued credit note of the same invoice (by its `re_` id, as Stripe's `refunds[].refund`, or by its `reference`) counts once, through the credit note. A refund reversed later (failed or canceled after it succeeded) stops counting. |
| Credit notes | What issued credit notes returned after payment: `post_payment_amount - credit_amount` (refunds and out-of-band returns), by `effective_at`. Their customer balance credit (`credit_amount`) is left out: it lowers revenue once, when a later invoice consumes it (see below). Pre-payment credit notes reduce `amount_due` before payment, so they never reach the ledger. |
| Revenue, net | gross - refunds - credit notes. |
| Top customers | The same net revenue, grouped by customer, one currency, top 10. |
| MRR movements | Replayed from subscription events with `MetricsService` (same MRR rules and the same per-customer classification as the overview): `new` (first time a customer has MRR), `reactivation` (MRR again after churning), `expansion` / `contraction` (MRR goes up / down while it stays above zero), `churn` (MRR falls to zero). Contraction and churn are positive numbers; `net_new = new + expansion + reactivation - contraction - churn`; `mrr` is the month-end level. |
| Subscriptions by status | Month-end count per status, replayed from subscription events. |
| Failed payments | `failed_attempts`: `invoice.payment_failed` events in the month. `invoices`: invoices that entered dunning that month (`dunning_started_at`), with their outcome: `recovered` (paid), `uncollectible`, `canceled` (the subscription was canceled for `payment_failed`), `in_progress` (still in dunning), `unpaid` (dunning ended and the invoice is still open, or voided). `recovery_rate` = recovered / (invoices - in_progress), `null` while nothing is resolved. |
| AR aging | Unchanged, on the Overview page; the Reports page has an "AR aging" button that links there. |

**Which refunds reduce revenue.** Revenue is the invoice payment ledger, so a refund reduces it only when the
payment it returns was counted there: the ledger has a row of that payment (`invoice_payments.payment_id`), or the
merchant reported it on the same invoice under the payment's `provider_reference` (`POST /v1/invoices/{id}/pay`, the
dashboard "Mark paid"), which billing treats as the same money. Money that never reached the ledger is left out on
both sides: an unkept amount mismatch (`failure_code` `amount_mismatch`) and a payment that succeeded for an invoice
that was already paid or void under another reference (`payment.requires_refund`) add nothing to gross, and refunding
them takes nothing from net. The same holds for the part of a gateway payment beyond what the merchant reported
under its `provider_reference` (`provider_details.over_collected_amount`): the first refunds of that payment, up to that
amount, are left out. A refund named by a credit note is counted through the credit note either way; when that refund
is reversed, the credit note's share becomes customer balance credit and counts as balance credit below
([payment-gateways.md](payment-gateways.md#reversed-refunds-and-credit-notes)).

### Customer balance credit counts once

Revenue is money the ledger received, and the customer balance is not part of it: an invoice that a balance credit
pays partly only puts the rest in the ledger (`invoice_payments`), and balance adjustments, overpayment credits and
balance debits never show. A post-payment credit note that credits the balance therefore does not reduce revenue when
it is issued; the reduction is the money a later invoice does not collect because it consumes the balance. Counting
it at issue as well would take it off twice. Worked example (usd, minor units):

| When | What happens | Ledger | Credit notes | Net |
|---|---|---|---|---|
| Jan 10 | Invoice A of 10000 is paid | 10000 | 0 | 10000 |
| Jan 15 | Credit note of 3000 on A: 2000 to the balance (`credit_amount`), 1000 returned out of band | 0 | 1000 | -1000 |
| Feb 5 | Invoice B of 10000 consumes the 2000 balance (`starting_balance` -2000) and 8000 is paid | 8000 | 0 | 8000 |

January nets 9000, February 8000: 17000 in total, the 18000 the customer paid minus the 1000 handed back. Before this
rule January netted 7000 (the 2000 counted at issue) and February still showed only 8000, so the 2000 were taken off
twice (15000). A balance credit never consumed (the customer leaves) never reduces revenue, and the same applies to a
reversed refund's share that a credit note moved to the balance. Refunds paid out of the balance later (a new refund
plus a balance debit) count once, as refunds.

History comes from events, so it is as accurate as the events. Like the overview's MRR trend it also applies
customer-level discounts, which no subscription event lists: while a subscription has no discount of its own the
customer's running ones count (oldest first, as on invoices), and the MRR is re-valued when one starts, ends or is
removed.

## Dashboard: Reports

Navigation group **Reports** > Reports (`/dashboard/reports`). Open to every role, read-only. Filters: from, until
(default: the last 12 months) and currency (shown when the account has more than one; one currency at a time).
Charts are Filament chart widgets: revenue by month (gross and net), MRR movements (stacked), subscriptions by status
(stacked), failed payments and recovery (stats) and a top-customers table.

## API: report runs

Scope `report_runs` (restricted keys). Object `reporting.report_run`, ids `frr_...`.

| Endpoint | |
|---|---|
| `POST /v1/reporting/report_runs` | `report_type` (required) and `parameters`. Returns the run, usually `pending`. |
| `GET /v1/reporting/report_runs/{id}` | Retrieve. |
| `GET /v1/reporting/report_runs` | List, newest first (`limit`, `starting_after`, `ending_before`, `created`). |
| `GET /files/report_runs/{id}` | The CSV (not under `/v1`). Needs the signed link of `result.url` or an API key of the run's account and mode (with `report_runs:read` when restricted). |

`parameters` (all optional, unknown keys are rejected with 400):

- `interval_start`, `interval_end`: unix timestamps, end after start. Monthly reports default to the 11 months before
  the month of `interval_end`; itemized reports to the beginning. `interval_end` defaults to now. Itemized reports
  filter on the record's creation time.
- `currency`: three letters. Without it itemized reports list every currency and monthly reports one row per month and currency.
- `columns`: a subset of the type's columns, in the order wanted. Default: all.

The response shows the effective parameters (defaults filled in).

| `report_type` | Rows | Columns |
|---|---|---|
| `revenue.monthly` | month x currency | `month, currency, invoices_paid, gross, refunds, credit_notes, net` |
| `mrr.monthly` | month x currency | `month, currency, new, expansion, contraction, churn, reactivation, net_new, mrr` |
| `invoices.itemized` | one per invoice | `invoice, number, customer, customer_email, subscription, status, billing_reason, collection_method, currency, subtotal, discount, tax, total, amount_paid, amount_remaining, created, due_date, paid_at` |
| `payments.itemized` | one per payment | `payment, invoice, customer, provider, provider_reference, status, currency, amount, refunded, failure_code, created` |
| `subscriptions.itemized` | one per subscription | `subscription, customer, status, currency, collection_method, mrr, start_date, current_period_start, current_period_end, trial_end, cancel_at_period_end, canceled_at, ended_at, created` |
| `customers.itemized` | one per customer (deleted ones excluded) | `customer, name, email, external_id, currency, balance, delinquent, tax_exempt, country, created` |

CSV format: UTF-8, header row, money as a decimal in the major unit (`12.50`, `1250` for zero-decimal currencies) next
to a `currency` column, dates as ISO 8601 UTC (`2026-02-05T12:00:00Z`), booleans as `true`/`false`. Text that starts
with `=`, `+`, `-` or `@` and is not a number is prefixed with a single quote so a spreadsheet does not run it as a formula.

### Lifecycle

`POST` stores the run as `pending` and queues `GenerateReportRun`. The job restores the account and mode from the
run row (never from the request), writes the CSV to the `reports` disk (`storage/app/reports/{account_id}/{id}.csv`)
and sets `succeeded` with `succeeded_at`, or `failed` with a generic `error` (the cause is reported to the log).
With `QUEUE_CONNECTION=sync` the run is already `succeeded` in the POST response. A job that is killed or times out
is marked `failed` by its `failed()` hook. Generating twice is a no-op, and the move out of `pending` is a
conditional update, so each run emits exactly one of the two events even when two workers race.

Events (webhooks, `/v1/events`): `reporting.report_run.succeeded` and `reporting.report_run.failed`, carrying the run.
In an event `result.url` is the plain `/files/report_runs/{id}` link (download it with an API key, as on Stripe) and
`result.expires_at` is `null`: signed links are only handed out by the report run endpoints, so a restricted key that
can read events but not report runs cannot fetch the file.

`result` (a Stripe `file` object): `id`, `object`, `created`, `expires_at`, `filename`, `purpose`
(`finance_report_run`), `size`, `title`, `type` (`csv`) and `url`. The `url` is a signed temporary route valid for
**one hour**; every retrieval of the run issues a fresh one. A link that is expired or altered gets
`403 invalid_signature`; without a link, a missing key is `401`, a key of another account or mode (or without the
scope) `403`.

### Differences from Stripe

- Own report types (the table above) instead of Stripe's `balance.*` / `payout_reconciliation.*` types; no
  `reporting_category`, `timezone`, `connected_account` or `payout` parameters (UTC only).
- `POST` returns 200 like Stripe. `result.expires_at` is when the signed `url` stops working (Stripe's is the file's
  retention), and the file is served by this application, not a separate file host.
- Report files are not deleted automatically; remove old ones from `storage/app/reports` as needed.

## Dashboard: CSV exports

An **Export CSV** button on the Customers, Invoices, Payments, Subscriptions and Credit notes lists (Filament
`ExportAction`, CSV only, no column picker). It exports what the table shows (tab, filters, search) for the current
account and mode, as a queued job; Filament then sends a database notification with the download link.

- **Roles**: every role that can see the list (viewer and up). Exporting shows nothing a viewer cannot already page
  through, and the viewer role is read-only by design. To make exports admin-only, guard `ExportActions::csv()` with
  `->visible(fn () => Gate::allows('billing.write'))`.
- **Tenancy**: Filament's export row is bound to `TenantExport` (`exports.account_id` and `livemode`, filled from the
  billing context at creation). The queued jobs (`TenantPrepareCsvExport`, `TenantExportCsv`) re-establish that
  context before reading, because a queue worker has none; without a context the tenant scope returns no rows, and a
  row without an account throws. A test runs the job on a bare context.
- **Download**: `ExportPolicy` allows only the user who made the export, and only while they are still a member of its
  account.
- **Columns** are in `app/Filament/Exports`, with the same CSV format as report runs (decimals, ISO dates, formula
  quoting). Files go to the `local` disk under `filament_exports/{id}/`; Filament's `Export` model is prunable
  (`php artisan model:prune --model="Filament\Actions\Exports\Models\Export"`).
- Setup: the Filament migration for `exports` (plus `account_id` and `livemode`) and the `notifications` table are in
  `database/migrations/2026_11_18_*`; the panel has database notifications enabled. Needs a running queue worker
  like the rest of the platform (`QUEUE_CONNECTION=database`).

## Limits

- **Event-based history is only as old as the events.** MRR movements, subscriptions by status and failed attempts are
  replayed from the subscription and `invoice.payment_failed` events, which `billing:webhooks:prune` keeps for
  `billing.webhooks.report_event_retention_days` (400, `BILLING_REPORT_EVENT_RETENTION_DAYS`) while other events go
  after 30 days. So the 12-month reports are complete once the platform has run a year; history from before an
  upgrade that predates this rule is only as old as the 30 days kept then. Revenue, top customers, dunning outcomes and
  the itemized reports read tables and are not affected. Monthly snapshot rows would make history independent of
  events and are not built.
- Reports read live rows with PHP-side grouping (streamed with cursors), which is fine for the volumes a
  single account has but is not an analytics store.
