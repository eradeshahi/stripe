# 0005. Collection schedules are objects; access is separate from collection

## Problem

Two business rules come up in every subscription business and rarely fit a processor's dunning settings:

- **Different customers deserve different patience.** An enterprise customer on purchase orders needs a long grace
  window and a month of follow-up; a self-serve customer needs a short window and a quick end. Account-level retry
  settings force one compromise for both.
- **Stopping service and stopping collection are different decisions.** "Suspend access after three days, keep
  collecting for three weeks" is common, and so is the reverse. When the subscription status is the only signal, the
  application has to rebuild the timeline to know when to cut access.

## Decision

- **`billing.dunning_policy`** is a complete collection schedule (grace, request interval, retry days, final action,
  uncollectible, access cutoff). A subscription can name one; otherwise its customer's applies; otherwise the account
  billing settings. The engine resolves it whenever it runs a collection step and stamps the policy id on every
  `invoice.payment_requested`, so the collector knows which rules it is following.
- **`access_cutoff_days`** (settings and policies) is counted from the start of dunning, like every other deadline
  ([0002](0002-deadlines-follow-the-billing-timeline.md)). At the cutoff the subscription gets `access_suspended_at`,
  set to the cutoff time rather than the time the job ran, and loses its entitlements. Its status stays `past_due`,
  so Stripe-shaped clients see nothing unexpected, and payment requests continue. A payment that clears every overdue
  invoice restores access in the same transaction that makes the subscription active again.

## Alternatives rejected

- **Per-field overrides that fall back to the account one by one.** Fewer rows, but a schedule assembled from two
  sources can be internally invalid (retry days beyond the max days of the other source). A policy is validated as a
  whole, with the same rules as the account settings.
- **Snapshot the policy on the invoice when collection starts.** Stable, but then fixing a wrong policy does not help
  invoices already in collection, which is exactly when it is needed. Anchors (grace end, dunning start) are stored;
  the remaining steps follow the current policy.
- **A new subscription status for "suspended".** Every Stripe-compatible client switches on status; a status it does
  not know breaks it. A nullable timestamp next to `past_due` is additive.
- **Per-plan policies.** A subscription can hold several prices, so "the plan's policy" is ambiguous; set it when
  creating a subscription for a plan instead.

## Consequences

- Policies cannot be deleted while assigned (409), so no subscription silently falls back to another schedule.
- The due-invoice scan uses the shortest final deadline across all schedules of the account; it may look at a few
  invoices early, never late.
- Changes are visible as `customer.subscription.updated` with `previous_attributes` (`access_suspended_at`,
  `dunning_policy`) and as `entitlements.active_entitlement_summary.updated`.

Proof: `tests/Feature/Renewal/DunningPolicyTest.php`.
