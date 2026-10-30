# Billing platform (Stripe Billing–style, no money movement)

Read `docs/PLAN.md` before changing code: it holds the architecture, conventions, module ownership and the
renewal/dunning and webhook-security rules. Module research notes live in `docs/specs/`.

- Laravel 13 / PHP 8.4. Composer is at `C:/wamp64/bin/php/php8.4.15/composer.phar` (run with `php`).
- Run the suite with `php artisan test`. Tests use in-memory SQLite.
- `_legacy/` is an abandoned earlier attempt: do not read, edit or reuse it.
- Do not install Laravel Boost.
- Keep comments and tests lean, as described in `docs/PLAN.md`.
