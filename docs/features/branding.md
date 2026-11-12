# Branding

Like Stripe's Settings > Branding: each account has an **icon**, a **logo**, a **brand color** (`primary_color`) and an
**accent color** (`secondary_color`). They belong to the account, so test and live mode look the same. An account with
nothing set looks exactly as before.

## Where it shows

| Place | Images | Colors |
|---|---|---|
| Hosted invoice, credit note and quote pages (including the accept button) | logo, else icon, above the card | brand color on primary buttons, accent bar on the card |
| Checkout, payment link confirmation, customer portal (all on the checkout layout), payment result and expired-link pages | logo, else icon | same |
| Invoice, credit note and quote PDFs | logo, else icon, embedded as a data URI (dompdf never fetches a URL) | heading in the brand color when it is dark enough to read, accent rule under the image |
| Pricing tables | none | brand color only where the table has no `primary_color` of its own; per-table colors always win |
| Customer emails (every template under `mail/customer`, through the shared layout) | header: logo, else icon and business name, else business name | button in the brand color (text black or white by contrast), accent bar on the header; footer names the business |

Button text switches between dark and white by the color's luminance, as pricing tables do.

## Setting it

Dashboard > Settings > Account > Branding, for owners and admins (`settings.write`). Admins can open the page for
this section only; the profile, language and security sections stay owner-only. The section has the two uploads, two
color pickers and a live preview. Saving records `account.branding_updated` in the audit log (before and after) and emits
`account.updated`, because `GET /v1/account` shows `settings.branding`
([api.md](../api.md#account)).

There is no `POST /v1/files` or account write endpoint. Stripe takes a `file_...` id from a `business_icon` /
`business_logo` upload. Adding a files API and an account update endpoint would have meant two new write surfaces with
cross-account file references to guard, for settings that change rarely. So uploads go through the dashboard only, and
the API shows the image URLs in place of file ids.

## Upload rules and security

- Types: PNG, JPG, WebP, GIF, detected from the decoded image (`getimagesize`), not the name or the MIME type the client
  claims. SVG is refused because it can carry script. So is anything GD cannot decode.
- Size: up to 512 KB. Icon: square, at least 128 × 128 px. Logo: at least 128 px wide. Both: at most 2048 px on each side,
  checked before decoding.
- Every accepted image is decoded and re-encoded with GD (JPEG stays JPEG, everything else becomes PNG; a GIF keeps its
  first frame), so metadata, scripts and polyglot payloads are dropped. Icons are scaled down to at most 512 px and logos
  to at most 1200 × 600.
- Files live on the private `branding` disk (`storage/app/branding`) under 40-character random names. The public route
  `GET /branding/{name}` only matches that pattern and serves the file as `image/png` or `image/jpeg` with
  `X-Content-Type-Options: nosniff`, a `sandbox` CSP and no session or cookies. Mail clients have to fetch these images
  without a session, so they are public by design and the random name is the only credential.
- An account can only reference a file it uploaded. The submitted file name is client state, so saving accepts only the
  account's current file or one stored during that same request (plus Filament's file path tamper check). That also
  stops an account from pointing at another account's file, and later deleting it when replacing its own. A replaced
  or removed image is deleted. Images stored by a save that then fails are deleted too.
- Colors must be `#rrggbb` when saved, and are checked again whenever they are read (`Branding`, `PricingTableTheme::color`)
  before they reach CSS. Blade escapes them in the output too.

## Code

`App\Billing\Support\Branding` (read model: URLs, data URIs, CSS, mail data), `App\Billing\Services\BrandingImages`
(validation, re-encoding, storage), `BrandingImageController`, the partial `resources/views/branding/header.blade.php`, and
the mail layout overrides `resources/views/vendor/mail/html/{message,button}.blade.php`. `CustomerNotificationMail`
reads the branding from the billing context it is built in (or takes it as its last argument) and shares it with the
layout only while it renders, so the templates themselves need no change.
