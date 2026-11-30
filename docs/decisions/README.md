# Design decisions

Each record states the problem, the decision, the alternatives that were rejected and why, and what the decision
costs. They explain why the engine is shaped the way it is; [PLAN.md](../PLAN.md) holds the rules that follow from them.

| # | Decision | Answers |
|---|---|---|
| [0001](0001-billing-never-moves-money.md) | Billing never moves money; collection is a request, not a charge | Billing locked to one processor |
| [0002](0002-deadlines-follow-the-billing-timeline.md) | Every deadline is computed from the billing timeline, never from when a job ran | Downtime and late schedulers changing outcomes |
| [0003](0003-events-share-the-transaction.md) | Events are written in the transaction of their change and carry a per-object version | Webhooks that arrive out of order or describe state that never committed |
| [0004](0004-finalized-invoices-are-reproducible.md) | A finalized invoice stores enough to be recomputed, and corrections go forward | Disputed amounts nobody can explain; late usage that is dropped |
| [0005](0005-collection-schedule-per-customer.md) | Collection schedules are objects; losing access is separate from collection | One dunning policy per account; access tied to retries |
| [0006](0006-leaving-stripe.md) | Migration is read-only and idempotent; compatibility is tested with Stripe's own library | No way out of a processor's billing |
