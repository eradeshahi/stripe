# Persian localization and RTL

The dashboard, the customer-facing pages (hosted invoice, checkout, customer portal), invoice and credit note PDFs and
customer emails can run in Persian (`fa`, right to left, Jalali calendar, Persian digits, rial/toman). The `/v1` API is
unchanged: it stays English and Stripe-shaped, API errors and event payloads are never translated, and this feature adds
no API endpoints, resources or events of its own. Amounts stay in minor units (rials) everywhere; only their display changes.

Supported languages: `en` (default) and `fa`.

## Settings

| Setting | Where | Stored in | Default |
|---|---|---|---|
| Language (`en`/`fa`) | Dashboard > Settings > Account (owner only) | `accounts.locale` | `en` |
| Time zone (any PHP time zone, e.g. `Asia/Tehran`) | same | `accounts.timezone` | `UTC` |
| Persian digits in Persian pages | same | `accounts.persian_digits` | on |
| Iranian rial display (`irr` rials or `irt` tomans) | same | `accounts.irr_display` | `irr` |
| Dashboard language override for one user | Profile page, "Dashboard language" | `users.locale` (empty = follow the account) | empty |
| Customer language | `preferred_locales` on the customer (API or dashboard) | `customers.preferred_locales` | empty |

Settings belong to the account, so test and live mode share them. Changes to the account are audited (`account.updated`).
The settings are not writable through the API on purpose (`preferred_locales` is the existing Stripe-style customer
field); `GET /v1/account` shows the account's language, time zone and digit and rial display read-only.

Migration: `2026_11_17_000100_add_localization_settings.php`.

### Which language a person sees

- Dashboard: the user's override, else the active account's language, else `en`.
- Hosted invoice page, hosted credit note page, credit note and invoice PDFs, checkout page, customer portal and customer emails: the customer's
  `preferred_locales[0]` when it is `fa` or `en` (`fa-IR`, `en_US` count), else the account's language. Checkout sessions
  without a customer use the account's language. Expired-link pages follow the same rule.
- Everything else (API, webhooks, logs, the login page of the dashboard) is English.

Code: `App\Billing\Support\Locale` (`forUser`, `forCustomer`, `forCustomerId`, `run`, `dir`, `digits`, `value`, `interval`).

## Dashboard

- `App\Http\Middleware\ApplyLocale` runs after `DashboardContext` in the panel's persistent auth middleware (so Livewire
  updates keep the language). It sets the app locale and `FilamentTimezone` to the account's time zone. Filament switches
  to RTL by itself for `fa` (its own `fa` translations cover the framework strings).
- Strings: dashboard labels are English keys translated through `lang/fa.json`; enum-like values (statuses, collection
  methods, ...) through `lang/fa/billing.php` (`billing.values.*`, looked up by `Locale::value()`); validation messages in
  `lang/fa/validation.php`.
- `App\Providers\LocalizationServiceProvider` makes every Filament field, column, entry, filter and action translate its
  label (explicit or derived from the field name), so `->label('Grace window')` needs no `__()`. Other text (section
  headings, descriptions, notifications, modal text, placeholders) is written with `__('English text')`. Resources use
  `App\Filament\Concerns\TranslatesResourceLabels` for model, plural and navigation labels; navigation groups are keyed by
  their English name.
- Adding a string: write it in English with `__()`, then add the key to `lang/fa.json`. A test fails when a `__('...')` key
  used in `app/Filament` or `resources/views` is missing from `lang/fa.json`.
- Dates in tables and infolists use `->localDate()` / `->localDateTime()` (macros on `TextColumn` and `TextEntry`): the
  normal Filament formatting in English, Jalali in Persian, both in the account time zone.
- The profile page shows a "Dashboard language" form (Livewire component `LanguagePreference`, added with a render hook so
  the profile page itself stays untouched).
- The overview page (MRR, ARR, subscribers, churn, past due, renewals, charts and tables) is translated like every other
  screen; numbers use Persian digits when the account asks for them.

### Font

Persian pages use the stack `Vazirmatn, Tahoma, sans-serif`. The Vazirmatn font file cannot be bundled here (no
downloads), so to use it:

1. Download the variable font `Vazirmatn[wght].woff2` from the Vazirmatn releases (SIL OFL licence).
2. Save it as `public/fonts/vazirmatn/Vazirmatn.woff2`.

The `@font-face` rule is emitted automatically (dashboard, hosted pages, checkout, portal) once that file exists; without
it the browser falls back to Tahoma or the system font. Emails use the same stack with `DejaVu Sans` as a fallback.

## Jalali dates

`App\Billing\Support\JalaliDate` formats through PHP `intl` (`fa_IR@calendar=persian`), no extra packages:

```php
JalaliDate::date($carbon, 'UTC', false);      // 1405/01/01 for 2026-03-21
JalaliDate::dateTime($carbon);                // 1405/01/01 00:30 (Persian digits unless the account switched them off)
JalaliDate::format($carbon, JalaliDate::LONG_DATE);  // 1 فروردین 1405
JalaliDate::fromPhpPattern('M j, Y');         // ICU pattern for an existing PHP date() pattern
```

`App\Billing\Support\LocalDate` is the one to use in views and mails: `date()`, `dateTime()` and `format($date, $phpPattern)`
convert to the account time zone and render Jalali when the active locale is Persian, Gregorian otherwise. `date()` and
`dateTime()` are numeric in Persian (`1405/01/01`); `format()` keeps the pattern's month names.

## Currency

- IRR (and IRT) are zero-decimal: `Money::digits('irr') === 0`, so `1250000` is 1,250,000 rials.
- `Money::format($amount, $currency, $locale = null)`:
  - English: `1,250,000 IRR`.
  - Persian: `۱٬۲۵۰٬۰۰۰ ریال` (digits and thousands separators follow the account's digit setting; `1,250,000 ریال` when off).
  - Toman display: on an account with `irr_display = irt`, rial amounts show divided by ten as `125,000 IRT` /
    `۱۲۵٬۰۰۰ تومان`; a remainder shows one decimal (`125,000.5`). This is display only: amounts are stored, entered in
    dashboard forms and sent through the API in rials.
  - Amounts are always read in their own currency's units: an object an integrator created with currency `irt` (the API
    accepts any three-letter code) is already in tomans and is never divided again (`Money::format(125000, 'irt')` is
    `125,000 IRT`), so the shown amount always matches the API amount for that currency.
  - Other currencies keep their code (`۱۹٫۹۹ USD` in Persian).
- `irr` is also offered in the dashboard's currency choices.

## Customer-facing pages, PDFs and emails

- Pages carry `lang` and `dir="rtl"`, logical alignment (`start`/`end`) so tables flip, Persian labels, Jalali dates, the
  Persian font stack, Persian digits for quantities, percentages and amounts.
- Customer emails: the subject, body, amounts and dates are rendered in the customer's language; the mailable carries the
  locale. The markdown mail layout is overridden in `resources/views/vendor/mail/html/layout.blade.php` to add
  `dir="rtl"` and right alignment.
- PDFs (dompdf) get the same direction, translations, Jalali dates and digits. Limitation: dompdf has no Arabic-script
  shaping or bidi support, so Persian text in PDFs is drawn with unjoined letters in the DejaVu Sans font. Use the hosted
  invoice page (print to PDF from the browser) when joined Persian letters matter, or swap the PDF engine later; the
  template is already direction-aware.

## Deliberate differences from Stripe

- Stripe localizes hosted pages from the customer's `preferred_locales` too; the account-level fallback language, time
  zone, digit and toman options are ours (Stripe has no equivalent).
- Stripe's API error messages are English only; so are ours.

## Tests

`tests/Feature/Localization`: Jalali formatting (including `2026-03-21` -> `1405/01/01` and time zone shifts), Money in
IRR/IRT/Persian, locale resolution, the locale middleware (user override over account language), account settings and the
profile language form, every dashboard screen rendering in Persian, the translation key check, the hosted invoice page
(`dir="rtl"`), PDF, expired link, checkout page and the Persian email subject and body. `PersianUiTest` covers the security, team, tax and reports pages, resource labels,
Jalali chart month labels, security emails in the recipient's language and the hosted quote page.

## Known gaps

Closed: the security pages (security page, team page, invitation accept, password confirmation, profile prompts), the
newer resources (features, quotes, credit grants, payment methods, payment links, pricing tables, tax settings,
registrations and rules, reports), the hosted quote page and PDF, payment-link confirmation, pricing table, the `/platform` console, the overview checklist and the MRR charts are translated, and
chart month labels are Jalali (`App\Filament\Support\MonthLabel`). Dashboard users get security, access and invitation
emails in their own language (`RendersInRecipientLocale`; the language of the recipient's user or account).

Closed in the guest/messages round: signed-out pages (sign-in, password reset, invitation accept, signup) have a
language switch (`POST /dashboard/language`, cookie `billing_locale`, validated against `en`/`fa`, default
`config('app.locale')`; `App\Http\Middleware\GuestLocale`, persistent so Livewire updates keep it; signed-in users
still follow `ApplyLocale`). Team invitations store the inviter's language (`team_invitations.locale`, migration
`2026_11_30_000100`) and the email goes out in it. Export-completed notifications are written in the requesting user's
language, and `BillingException::dashboardMessage()` translates the message shown in dashboard notifications through
`lang/fa.json`; the API keeps `getMessage()`, so JSON API errors stay English (tested).

Closed in round 13 and 14: billing exception messages carry a template with `:name` placeholders plus `replace:` values
(`BillingException::dashboardMessage()` translates the template and fills the values; state words such as an invoice
status or `voided` are shown through `Locale::value`), and the API text stays byte-identical. Every call site in
`app/Billing`, `app/Models` and `app/Filament` that a dashboard action can reach is a template with a `lang/fa.json`
key (`ExceptionTemplatesTest` scans for interpolated or untranslated messages), including the `Page` cursor lookup, test
clock `frozen_time` bounds, checkout, refund, automatic tax, meter and parameter-validation messages.

Still English:

- Messages only API callers see: the files under `app/Http` (controllers and middleware: unknown-parameter checks,
  list filters, idempotency, malformed input, key checks), search query errors, the customer portal API
  (`Portal*Service`), signed provider callbacks, the suspension and live-mode gates, and the text a gateway returns
  for a failed refund. They are also English in the API on purpose. A gateway's own failure text is shown as it came.
- `Received unknown parameter: ...` style errors raised in controllers are never translated.
