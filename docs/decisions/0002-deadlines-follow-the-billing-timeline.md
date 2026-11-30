# 0002. Deadlines follow the billing timeline

## Problem

Billing jobs run on a scheduler, and schedulers stop: deploys, outages, a queue that backs up. If a deadline is
computed as "now + 24 hours" when a job happens to run, a three-hour outage gives every customer three more hours of
grace, a renewal processed late starts its dunning late, and the outcome of the same subscription depends on
infrastructure rather than on its terms.

## Decision

Every deadline is derived from a stored anchor of the subscription's own timeline, never from the wall clock at the
time a job ran:

- the grace window ends `renewal_grace_hours` after `current_period_end`, even if the renewal ran later;
- dunning starts when grace ends; retry days, the access cutoff and the final action are counted from that start;
- payment requests that were missed during downtime are not replayed one by one: one request goes out and its attempt
  number covers the skipped ones;
- a catch-up first applies any final action that was due before the period it is about to renew.

Pause shifts the anchors by the paused time, so paused time never counts towards any deadline.

## Alternatives rejected

- **Relative deadlines set when each step runs.** Simple, and wrong under downtime, as above.
- **Replaying every missed step in order.** Faithful on paper, but it sends a burst of stale payment requests and can
  escalate a customer who paid during the outage before the payment report is processed.

## Consequences

- A late or stopped scheduler changes *when* work happens, not *what* it decides. Runs after one minute, three days and
  twenty days of downtime are recorded in [STATUS.md](../STATUS.md).
- Every step must be idempotent and safe to run concurrently; the engine locks the subscription before its invoice
  everywhere so two workers never deadlock.
- Test clocks fall out of this for free: advancing a clock is just running the engine at a later time.

Proof: `tests/Feature/Renewal/RenewalTest.php`, `tests/Feature/Probe/RenewalProbeTest.php`,
`tests/Feature/Subscriptions/PauseEdgeCasesTest.php`.
