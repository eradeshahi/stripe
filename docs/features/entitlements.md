# Entitlements

Mirrors Stripe's Entitlements API: define **features**, attach them to **products**, and the platform tells you which
features each customer currently has (**active entitlements**) through the subscriptions they hold. Your application
asks the list endpoint, or keeps a local copy fresh from the
`entitlements.active_entitlement_summary.updated` webhook.

Restricted API keys use the scope `entitlements` (`read` or `write`). It covers features, product features and active
entitlements (a key with only `products:write` cannot attach features).

## Objects

### Feature (`entitlements.feature`, id `feat_...`)

| Field | Notes |
|---|---|
| `id`, `object`, `livemode` | |
| `name` | Up to 80 characters. Updatable. |
| `lookup_key` | Your own identifier, up to 80 characters. Unique per account and mode. **Immutable.** Your code should check this, not the id. |
| `active` | `false` = archived. |
| `metadata` | Usual metadata rules (50 keys, 40/500 characters). |

### Product feature (`product_feature`, id `prodft_...`)

`{id, object, entitlement_feature: <Feature>, livemode}`. A feature is attached to a product at most once; a product
holds at most 25 features.

### Active entitlement (`entitlements.active_entitlement`, id `ent_...`)

`{id, object, feature, livemode, lookup_key}`. `feature` is the feature id, or the Feature object with
`expand[]=data.feature` (list) / `expand[]=feature` (retrieve). The id is stable for as long as the customer keeps the
feature: it is created when access starts and deleted when it ends (regaining access creates a new id).

### Active entitlement summary (`entitlements.active_entitlement_summary`)

Only appears as `data.object` of the webhook event: `{object, customer, livemode, entitlements: <list of active
entitlements>}`. It is not retrievable on its own; use the list endpoint.

## Endpoints

| Method and path | Purpose |
|---|---|
| `POST /v1/entitlements/features` | Create. Params: `name`, `lookup_key` (both required), `metadata`. Duplicate key: `400 resource_already_exists`. |
| `POST /v1/entitlements/features/{id}` | Update. Params: `name`, `active`, `metadata`. `lookup_key` is rejected (`parameter_unknown`). Archive with `active=false`. |
| `GET /v1/entitlements/features` | List. Filters: `lookup_key`, `archived` (`true` = only archived, `false` = only active; both included when unset). |
| `GET /v1/entitlements/features/{id}` | Retrieve. |
| `POST /v1/products/{product}/features` | Attach. Param: `entitlement_feature` (a `feat_` id). |
| `GET /v1/products/{product}/features` | List the product's features. |
| `GET /v1/products/{product}/features/{id}` | Retrieve a product feature. |
| `DELETE /v1/products/{product}/features/{id}` | Detach. Returns `{id, object: "product_feature", deleted: true}`. |
| `GET /v1/entitlements/active_entitlements?customer=cus_...` | List the customer's active entitlements (`customer` is required). |
| `GET /v1/entitlements/active_entitlements/{id}` | Retrieve one. |

Errors: unknown feature or customer in a parameter is `400 resource_missing` (with `param`), unknown ids in the path
are `404`; attaching an archived feature, or a 26th feature, is `400 parameter_invalid`; attaching twice is
`400 resource_already_exists`.

## Who has access

A customer has a feature when **all** of these hold:

1. They have a subscription in an access status: `active`, `trialing` or `past_due`.
2. One of its items has a price whose product has the feature attached.
3. The feature is `active`.

| Subscription status | Access | Why |
|---|---|---|
| `active` | yes | |
| `trialing` | yes | Trials are paid access to the product. |
| `past_due` | **yes** | Payment is late but the dunning window is still running; cutting access immediately would punish customers for a retry that is about to succeed. The merchant's final action (`unpaid`, `canceled`) ends it. |
| `unpaid` | no | Dunning gave up; collection is stopped. |
| `paused` | no | Paused subscriptions provide no service. |
| `incomplete` | no | The first invoice is not settled yet; access starts when the subscription becomes `active`. |
| `incomplete_expired`, `canceled` | no | Ended. |

Only the subscription `status` matters. `pause_collection` and `cancel_at_period_end` do not change access until the
status does (a subscription canceled at period end keeps access until the engine ends it). An archived product keeps
granting its features to existing subscriptions. A deleted customer loses everything (their subscriptions end).

Two subscriptions that grant the same feature produce one entitlement; it disappears only when neither does.

## Webhook: `entitlements.active_entitlement_summary.updated`

Emitted whenever the **set** of features a customer has changes, never for changes that keep it (for example
`active` to `past_due`). Triggers: subscription created, status change, canceled/deleted, item added, removed or
re-priced; a feature attached to or detached from a product; a feature archived or restored; a customer deleted.

```json
{
  "type": "entitlements.active_entitlement_summary.updated",
  "data": {
    "object": {
      "object": "entitlements.active_entitlement_summary",
      "customer": "cus_01...",
      "livemode": false,
      "entitlements": {
        "object": "list",
        "data": [{"id": "ent_01...", "object": "entitlements.active_entitlement", "feature": "feat_01...", "livemode": false, "lookup_key": "sso"}],
        "has_more": false,
        "url": "/v1/entitlements/active_entitlements?customer=cus_01..."
      }
    },
    "previous_attributes": {"entitlements": {"object": "list", "data": [], "has_more": false, "url": "..."}}
  }
}
```

`data.object.entitlements` is the complete new set (sorted by lookup key, capped at 100 entries with `has_more`),
`previous_attributes.entitlements` the set before. Subscribe with `entitlements.active_entitlement_summary.updated`
or `entitlements.*`.

Changes made to a feature or product that affect many customers (archiving a feature, detaching it from a popular
product) re-sync those customers inside the request, one event per affected customer.

## Dashboard

- **Product catalog > Features**: create, edit (name, metadata), archive and restore features; shows how many
  products carry each feature and how many customers currently have it.
- **Product page > Features** tab: attach and detach features.
- **Customer page > Entitlements** tab: the customer's current features and since when, plus a "Recompute" action.

## Design decisions and differences from Stripe

- Entitlements are **stored**, not computed per request: `active_entitlements` holds the current set per customer.
  That gives stable ids, a cheap list endpoint and exact change detection for the webhook. The set is updated after
  the commit of every change that can affect it (model observers on subscriptions and subscription items, plus the
  feature and product feature services), so it always reflects committed data.
- A failure while updating the set never fails the request that triggered it (it is reported and the next change, or
  `php artisan billing:sync-entitlements`, repairs it). The scheduler runs the command daily as a safety net (only
  customers holding entitlements or an access-granting subscription are checked; repaired customers get the usual
  event). Run it once after deploying the feature to backfill existing customers; add `--silent-events` to skip the
  webhooks, `--account=acct_...` to limit it.
- No feature events (`entitlements.feature.*`) and no fast check endpoint: Stripe has no feature events, and the
  summary webhook plus the list endpoint cover access checks.
- Archiving a feature leaves it attached to products but it grants nothing; archived features cannot be attached to
  products.
- Which statuses keep access is a platform decision (see the table above); `past_due` keeps access.
- Product features need the `entitlements` restricted-key scope, not `products`.
