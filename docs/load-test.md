# Engine load test (20,000 subscriptions, MySQL 8.4)

Throwaway scripts (not in the repo, `storage/app/probe/load/`) seeded 3 accounts with 20,000 subscriptions on MySQL and
ran `billing:advance` with `Carbon::setTestNow` across the renewal, grace, escalation, dunning and final-action moments.

Data: monthly 45%, yearly 15%, weekly 15%, metered monthly (+ a licensed base item) 25%; 20% with coupons, 5%
`send_invoice`, 10% `past_due` with an open invoice already in dunning, 20 test clocks x 3 customers, one webhook
endpoint per live account, database queue and cache. Periods end within 10 minutes of the renewal moment, so nearly
everything is due at once (the worst case: the 1st of a month).

Host: Windows, MySQL 8.4 with `log_bin`, `sync_binlog=1`, `innodb_flush_log_at_trx_commit=1` (a commit costs about
3.4 ms, a `select 1` 0.17 ms), PHP 8.4 with Xdebug off. Commit latency, not CPU, dominates: a renewal is ~78 queries and
5 commits.

## Engine passes

| Pass (moment) | Work | Processes | Wall | Peak memory per process |
|---|---|---|---|---|
| Renewal (T0+1h) | ~18,000 renewals (invoice, finalize, grace start, events), 2,000 dunning requests | 4 shards | 22 min | 38-40 MB |
| Grace (T0+7h) | ~4,500 deferred metered finalizations, ~18,000 requests | 4 shards | 8.7 min | 36 MB |
| Escalation (T0+26h) | ~18,800 subscriptions to `past_due`, `invoice.overdue` | 4 shards | 5.6 min | 38 MB |
| Dunning (T0+51h) | ~19,000 dunning requests | 4 shards | 5.4 min | 46 MB |
| Final action (T0+15d, T0+16d) | ~19,000 `cancel`s, weekly subscriptions rolling twice | 4 shards | 13 min + 3.3 min | 48 MB |
| Nothing due | scan of 20,000 subscriptions, 6 contexts | 1 | 0.5 s (88 queries) | 18 MB |

One process costs 125-150 ms per renewal (78 queries, 5 commits), so the 20,000-renewal pass is about 47 minutes
single-process. `BILLING_ENGINE_SHARDS=4` (or `billing:advance --shard=K/N`) ran it in 22 minutes: 2.2x, not 4x,
because finalizing takes the per-account gap-free invoice counter (`sequences`) and holds it until the renewal
commits; each shard waited about 13% of its time on that row and 6 renewals deadlocked on it (they are retried by the
next run, 21 were still due after the pass). Memory is flat: the engine only holds the due ids.

`invoice.upcoming` (7 days before the renewal, once per period) is a full preview plus event: about 70 ms each,
17,000 of them took 20 minutes in one process.

## Hotspots found and fixed

| Where | Problem | Before | After |
|---|---|---|---|
| `UsageAggregator::hasEarlierItemOnMeter` | the planner started from every item sharing the metered price: O(metered subscriptions) per metered renewal | 37-180 ms per metered item | 1 ms |
| `ClockScope` (every engine query) | `NOT IN (select id from customers where test_clock_id is not null)` was materialized with a full `customers` scan | due-subscriptions query 316 ms, incomplete/draft lookups 19-30 ms | skipped in live mode (clocks are test-only), `NOT EXISTS` in test mode: 1-3 ms |
| `BillingEngine` due subscriptions | one query with `OR` across columns scanned the whole tenant partition | 316 ms (one query) | three index ranges: 76 + 1 + 1 ms (the first returns ~8,600 due ids) |
| `GET /v1/events?type=` | `events_type_index` read every event of the type, then sorted | 3,111 ms request at 235k events | 25 ms (new `account_id, livemode, type, id` index) |
| `GET /v1/invoices?status=`, `/v1/subscriptions?status=` | primary-key walk with row filtering | 48 / 9 ms query | 2 / 2.5 ms (new `account_id, livemode, status, id` indexes) |
| `GET /v1/invoices?expand[]=payments` | one query per invoice | 110 queries per page | 11 |
| `GET /v1/subscriptions?expand[]=latest_invoice` | one invoice and one lines query per subscription | 213 queries per page | 15 |
| `MetricsService` | `liveMrr` loaded every active subscription with items, prices and discounts; upcoming renewals loaded every subscription due in 7 days; the MRR history kept every event's history and re-scanned it per month; the event cursor was buffered | 106-116 MB at 8,600 subscriptions (a 128 MB limit fails near 10,000) | chunked, keyset-paged, running totals: 14-46 MB |

Indexes are in `2026_11_06_100100_add_status_filter_indexes.php` (the engine also uses
`subscriptions (account_id, livemode, status, current_period_end)`: the old `(status, current_period_end)` index spans
all accounts, so each account's tick read everyone's due rows).

List pages at 100 items are 11-15 queries and 130-310 ms (the rest is resource rendering); with expands 180-510 ms.

## Not fixed, worth knowing

- Every domain event costs an event insert, a delivery insert, an endpoint lookup, two tenancy `exists` checks, a
  cache lock and a queue insert (the database queue and lock are one fsync each): roughly 40% of a renewal. A Redis
  queue/cache removes the fsyncs; the invoice counter stays serial by design (gap-free numbers).
- Dashboard overview: `overview()` is O(subscriptions + subscription events) of PHP work per load and both overview
  widgets call it: about 8-20 s for one account with 8,600 subscriptions and 40,000 subscription events. Memory is now
  bounded; time needs a cache or a stored MRR snapshot.
- A pass leaves a handful of renewals due when they deadlock; the next minute's run takes them.
