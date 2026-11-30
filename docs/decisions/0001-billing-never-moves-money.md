# 0001. Billing never moves money

## Problem

In processor-owned billing, the system that decides what a customer owes is the same system that charges the card.
Money collected anywhere else (a second processor, a bank transfer, an invoice paid by a finance team) is a
second-class citizen: no retries, no recovery emails, and still a fee on it. Switching processors means rebuilding
every subscription, because the subscriptions live inside the processor.

## Decision

The engine decides *what is owed and when*, and stops there. Collection is expressed as a fact the engine publishes
and a fact it receives:

- out: `invoice.payment_requested`, a signed webhook with the attempt number, phase, deadline and a dedupe key;
- in: `POST /v1/invoices/{id}/pay` (full, partial or out of band) or `POST /v1/invoices/{id}/payment_failed`.

The only code that touches money is a `GatewayDriver`, one class per gateway, used for customer-present payments
(hosted invoice, Checkout) and optionally for off-session charges. Having no driver is a supported state.

## Alternatives rejected

- **Charge through a built-in processor integration.** Simplest to demo, but it recreates the coupling this project
  exists to remove: every processor-specific rule leaks into the renewal logic.
- **A plugin interface with `charge()` called from the renewal job.** A charge inside the renewal transaction either
  holds locks across a network call or commits an invoice whose payment outcome is unknown. A request/report pair keeps
  every transaction local and makes retries the collector's concern, with a dedupe key to make them safe.

## Consequences

- Any collector works, including people: the same timeline drives a card processor, a bank transfer reconciliation
  job or an accounts-receivable team.
- The merchant must answer payment requests. An integration that ignores them gets dunning, by design.
- Smart, processor-side retry optimisation is out of scope; the request carries `retryable` and the last error so the
  collector can apply its own.

Proof: `tests/Feature/PaymentGateways/NoGatewayTest.php`, `tests/Feature/Renewal/RequestPaymentAndUpcomingTest.php`.
