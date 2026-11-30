# 0003. Events share the transaction of their change

## Problem

Integrations react to webhooks. Two failure modes make them mirror and reconcile the processor's state instead:
an event can describe a change that later rolled back (or a change can commit without its event), and events arrive
out of order with timestamps too coarse to sort them.

## Decision

- **Transactional outbox.** `EventRecorder` writes the event row in the same database transaction as the state change;
  delivery jobs are dispatched only after commit. Delivery is at least once, signed (`Billing-Signature`, the same
  scheme Stripe uses), with secret rotation and SSRF protection.
- **Per-object version.** Each event carries `object_version`, a counter per object id raised in that same
  transaction (`event_object_versions`, one row per object, incremented under the row lock). For one object the
  version order is the commit order.

## Alternatives rejected

- **Dispatch the webhook job inside the transaction.** A worker can pick it up before commit and read old state, or
  the transaction rolls back after the job was queued.
- **Order by `created` timestamp or event id.** Timestamps have one-second resolution and ids are generated before
  commit, so two concurrent transactions can commit in the opposite order of their ids.
- **A global sequence.** Serialises every write in the system on one counter; per-object ordering is what receivers
  need.

## Consequences

- No state change without its event and no event without its state change.
- A receiver stores the highest `object_version` it applied per object and drops anything lower, without calling the
  API back.
- One extra row write per event.

Proof: `tests/Feature/Probe/CrashProbeTest.php`, `tests/Feature/Webhooks/WebhooksTest.php`,
`tests/Feature/Concurrency` (MySQL).
