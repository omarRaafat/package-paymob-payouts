# Changelog

All notable changes to this package are listed here. Versions follow [Semantic Versioning](https://semver.org).

## [1.2.0] - 2026-12-07

No database changes; no migration to run.

### Added
- `PayoutStuck` event: fired once per payout, by `reconcile()`, when a payout has been unknown longer than the new `stuck_after_minutes` setting (default 60, `null` turns it off) and Paymob still cannot confirm it. Listen to it to send an alert. Payouts that were already past the limit before this release are not announced.
- Full `@property` list on the `Payout` model, for IDEs and static analysis.

### Development
- CI runs the tests on PHP 7.4 – 8.5 with Laravel 8 – 13, and on MySQL 8 and PostgreSQL 16 as well as SQLite.
- PHPStan (level 5, with Larastan) runs in CI and checks the code as PHP 7.4.

### Documentation
- Supported versions updated (PHP 8.5, Laravel 13), an FAQ, and an alert example.

## [1.1.1] - 2026-12-07

1.1.0 was withdrawn: it was published before this release was finished (it has the `unknown_since` column and the new reconcile output, but not the fair order, the backoff or the schema re-check). Use 1.1.1. If you installed 1.1.0, update the package; there is no new migration.

No public method signature changes. This release adds a migration (see Upgrade below).

### Added
- `unknown_since` column and migration `2026_12_07_000000_add_unknown_since_to_paymob_payouts_table`: when a payout entered `unknown`, cleared when it leaves. Kept while a payout stays unknown, so polling does not reset it. Nullable, no backfill, idempotent and reversible.
- `Payout::unknownSince()` and `Payout::unknownSinceIsExact()`.
- `paymob-payouts:reconcile` now prints every checked payout with its status, check count, last check and, for unknown payouts, how long they have been unknown.
- Backoff for unknown payouts that Paymob keeps not finding: they are checked less often as their checks add up (every run, then every 30 minutes, 2 hours, 6 hours by default). They are still never marked failed. New config key `reconcile_backoff` (`[]` turns it off) and query scope `Payout::dueForCheck()`. The command prints how many unknown payouts are waiting for their next check.

### Changed
- The reconcile output has one line per checked payout, not only the ones whose status changed. The summary line, options and exit codes are unchanged.
- The reconcile command checks the least recently checked payouts first (it used to go by id), so a full `--limit` no longer re-checks the same oldest payouts every run while newer ones wait.
- `Payout::needsCheck()` is unchanged.

### Upgrade
- Publish and run the new migration: `php artisan vendor:publish --tag=paymob-payouts-migrations`, then `php artisan migrate`.
- Payouts that were already unknown show an approximate age from `created_at`, marked with `~`.
- The package keeps working before the migration is run, but the exact age is only recorded after it. Running processes notice the new column within a minute; no restart is needed.
- Apps with a published config get the backoff defaults automatically; add `reconcile_backoff` to the published file only to change them.

## [1.0.4] - 2026-12-06

No public API change, but this release adds a migration: existing installations must run it (see Upgrade below).

### Added
- Database-level duplicate-payout guard: a nullable `active_reference` column with a unique index. It holds the reference while a payout is successful, pending, unknown or being sent, and is cleared when it fails, so a failed reference can still be retried. It protects payouts even when the cache lock is missing or not shared between servers.
- A payout refused by that index at insert becomes the usual `DuplicatePayoutException` carrying the existing payout; Paymob is not called.
- `markSuccessful()` on a failed payout guards its reference again (unless another active payout already holds it).
- New migration `2026_12_06_000000_add_active_reference_to_paymob_payouts_table`: fills the column for existing rows, survives tables that already hold duplicate active references (guards the newest, logs a warning, never rewrites a status), idempotent and reversible.
- Tests for the guard, the race past the cache lock, and the migration on existing data.

### Upgrade
- Existing installations must publish and run the new migration: `php artisan vendor:publish --tag=paymob-payouts-migrations`, then `php artisan migrate`. Installations that published the old migration only get the new file by publishing again.

### Fixed (verified on Paymob staging)
- Paymob's per-field refusals (`{"amount": ["Ensure this value is greater than or equal to 5."]}`) are now kept as the status description (`amount: Ensure this value is greater than or equal to 5.`) instead of an empty one.

### Documentation
- Laravel in 5 steps, with all exceptions handled and the `Payout` model fields.
- Scheduler setup for Laravel 11 / 12 (`routes/console.php`) and 8 – 10 (`Kernel.php`).
- Supported PHP and Laravel versions, Paymob's 5 EGP minimum.
- "Testing on Paymob staging": the official test numbers per issuer and common failure answers.

## [1.0.1] - 2026-11-23

### Fixed (verified on Paymob staging)
- The client reference id is now also sent as `reference`: Paymob's inquiry by reference searches that field, so timed-out payouts are found.
- Read our reference back from Paymob's `client_transaction_reference` field.

### Added
- `DisbursementResult::fees()` and `::vat()`.

## [1.0.0] - 2026-11-23

### Added
- `PaymobPayouts` client: token login, caching, refresh and automatic renewal on 401.
- Payouts to Vodafone, Etisalat and Orange wallets, bank wallets, bank cards, instant bank transfers and Egypt Post.
- Validation before sending (issuer fields, Egyptian mobile numbers, national id, instant-bank minimum).
- Results with `successful` / `failed` / `pending` / `unknown`; timeouts and server errors are `unknown`, never `failed`.
- Transaction inquiry by Paymob id or client reference, and balance inquiry.
- Token stores: in-memory, file, Laravel cache.
- Laravel: service provider, config, facade, `paymob_payouts` migration, `PayoutManager` (one payout per reference, record-before-send, manual settlement), events, `paymob-payouts:reconcile` and `paymob-payouts:balance` commands.
