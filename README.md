# Paymob wallet payouts for PHP & Laravel

[![Latest version](https://img.shields.io/packagist/v/omarraafat/paymob-payouts.svg)](https://packagist.org/packages/omarraafat/paymob-payouts)
[![PHP](https://img.shields.io/packagist/php-v/omarraafat/paymob-payouts.svg)](https://packagist.org/packages/omarraafat/paymob-payouts)
[![Tests](https://github.com/omarRaafat/package-paymob-payouts/actions/workflows/tests.yml/badge.svg)](https://github.com/omarRaafat/package-paymob-payouts/actions/workflows/tests.yml)
[![License](https://img.shields.io/packagist/l/omarraafat/paymob-payouts.svg)](LICENSE)

Wallet payouts in Laravel, end to end: [Paymob payouts in Laravel: a wallet payout that can't be sent twice](https://dev.to/omarelgendy/paymob-payouts-in-laravel-a-wallet-payout-that-cant-be-sent-twice-47bp).

PHP and Laravel package for the **Paymob Payouts (disbursement) API**: send money to Egyptian mobile wallets (Vodafone Cash, Etisalat Cash / e& money, Orange Cash), bank accounts, bank cards and Egypt Post. The optional Laravel integration stops the same payout from being sent twice.

باكيدج PHP للتحويل من رصيد Paymob Payouts لمحافظ الموبايل (فودافون كاش، اتصالات كاش، أورنج كاش) والحسابات والكروت البنكية، ومعاها تكامل اختياري مع Laravel بيمنع تكرار التحويل.

Send money from your **Paymob Payouts** balance to Egyptian **mobile wallets** (Vodafone Cash, Etisalat Cash, Orange Cash, bank wallets), **bank cards**, **bank accounts** (instant transfer) and **Egypt Post** — with the safety checks a real payout system needs.

- **Plain PHP client** (PHP 7.4 – 8.5, any framework): log in, send a payout, check its status, read your balance.
- **Laravel add-on** (optional): a `paymob_payouts` table, **duplicate-payout protection**, events, and a command that settles timed-out payouts.

> Built on Paymob's **official Payouts API**, following Paymob's own documentation and request formats, with duplicate-payout protection built in. Test on Paymob **staging** before going live.

```bash
composer require omarraafat/paymob-payouts
```

[Why not just call the API](#why-not-just-call-the-api) · [Plain PHP](#plain-php) · [Laravel in 5 steps](#laravel) · [Payout types](#payout-types) · [Testing on staging](#testing-on-paymob-staging) · [FAQ](#faq)

---

## Why not just call the API?

Sending money is easy. Not sending it **twice** is the hard part.

| Situation | What this package does |
|---|---|
| Paymob times out or returns a 5xx | Result is **`unknown`**, never "failed" — so nobody presses "send" again while the money may already have left. |
| The same payout is triggered twice (double click, retry, two workers, two servers) | Laravel `PayoutManager` refuses a second payout for the same **reference** while one is successful, pending, unknown or in progress. Enforced twice: by a cache lock, and by a unique index in the database that holds even when the cache is not shared between servers. |
| The server crashes mid-payout | A record is written **before** Paymob is called; the `reconcile` command finds out what happened. |
| Each payout needs to be traceable | Every request carries a unique `client_reference_id` you can look up at Paymob. |
| Access tokens expire every 60 minutes | Tokens are cached, refreshed, and renewed automatically on a 401. |
| Logs | Phone, card and national-id numbers are masked (`010****4567`). |

More on why a timeout must not be treated as a failure: [A timeout is not a failed payout](https://dev.to/omarelgendy/a-timeout-is-not-a-failed-payout-how-to-never-send-the-same-transfer-twice-2hg).

---

## Installation

```bash
composer require omarraafat/paymob-payouts
```

| Requirement | Supported |
|---|---|
| PHP | 7.4 – 8.5 |
| Laravel (optional) | 8 – 13 (auto-discovered) |
| Database (Laravel) | MySQL, PostgreSQL or SQLite (the tests run on all three) |
| Paymob | A **Payouts** account (staging and / or production) |

You need **Paymob Payouts** credentials (client id, client secret, username, password). These are different from Paymob Accept (online payments) keys — ask your Paymob account manager. Using Laravel? Skip to [Laravel in 5 steps](#laravel).

---

## Plain PHP

```php
use OmarRaafat\PaymobPayouts\Config;
use OmarRaafat\PaymobPayouts\DisbursementRequest;
use OmarRaafat\PaymobPayouts\PaymobPayouts;
use OmarRaafat\PaymobPayouts\Token\FileTokenStore;

$paymob = new PaymobPayouts(
    Config::fromArray([
        'client_id'     => getenv('PAYMOB_PAYOUTS_CLIENT_ID'),
        'client_secret' => getenv('PAYMOB_PAYOUTS_CLIENT_SECRET'),
        'username'      => getenv('PAYMOB_PAYOUTS_USERNAME'),
        'password'      => getenv('PAYMOB_PAYOUTS_PASSWORD'),
        'environment'   => 'staging',            // 'production' for real money
    ]),
    new FileTokenStore(__DIR__ . '/storage/paymob') // share the token between requests
);

$request = DisbursementRequest::vodafone('01001234567', 250.00);

// Save $request->clientReferenceId() in your database BEFORE sending.
$result = $paymob->disburse($request);

if ($result->isSuccessful()) {
    // Money sent. $result->transactionId()
} elseif ($result->isFailed()) {
    // Refused, nothing sent. $result->statusDescription() says why. Safe to fix and retry.
} else {
    // Pending or unknown: DO NOT send again. Check later:
    $later = $paymob->transactionStatus($result->transactionId(), $request->clientReferenceId());
}
```

> **Duplicate protection is your job in plain PHP.** `disburse()` sends every time you call it. The protection against paying the same payout twice (cache lock and database unique index) belongs to the Laravel [`PayoutManager`](#laravel). Without Laravel, do the same yourself:
> 1. Save a row with your reference **before** calling `disburse()`.
> 2. Put a unique index on the reference while the payout is active, so a second attempt fails before any money is sent.
> 3. Never resend a reference whose result is `pending` or `unknown`: check it with `transactionStatus()` first.

### Payout types

```php
DisbursementRequest::vodafone('01001234567', 100);
DisbursementRequest::etisalat('01101234567', 100);
DisbursementRequest::orange('01201234567', 100, 'Ahmed Ali');          // full name required
DisbursementRequest::bankWallet('01001234567', 100, 'Ahmed Ali');      // full name required
DisbursementRequest::bankCard('1111222233334444', 'CIB', 'Ahmed Ali', 1500, 'cash_transfer');
DisbursementRequest::instantBank('EG380019000500000000263180002', 'CIB', 'Ahmed Ali', 1500); // min 112 EGP
DisbursementRequest::post('29001010000000', 'Ahmed Ali', 300);          // cash at Egypt Post

// Options
$request = DisbursementRequest::vodafone('01001234567', 100)
    ->withClientReferenceId('my-own-unique-id')   // default: a random UUID
    ->withCustomerBearsFees();                     // receiver pays the fees (default: you do)
```

| Issuer | Code | Needs |
|---|---|---|
| Vodafone Cash | `vodafone` | `msisdn` |
| Etisalat Cash (e& money) | `etisalat` | `msisdn` |
| Orange Cash | `orange` | `msisdn`, `full_name` |
| Bank wallet | `bank_wallet` | `msisdn`, `full_name` |
| Bank card | `bank_card` | `bank_card_number`, `bank_code`, `full_name`, `bank_transaction_type` (`salary`, `credit_card`, `prepaid_card`, `cash_transfer`) |
| Instant bank transfer | `instant_bank` | `bank_card_number` (account / IBAN), `bank_code`, `full_name` — min 112 EGP |
| Egypt Post | `post` | `national_id`, `full_name` |

Phone numbers are normalised for you: `+20 100 123 4567`, `00201001234567`, `1001234567` and Arabic digits all become `01001234567`. Requests are validated before anything is sent (`ValidationException` with per-field errors). Bank codes come from Paymob (the `bank_card` and `instant_bank` lists differ).

**Minimum amounts:** Paymob refuses payouts under **5 EGP** (answer: `amount: Ensure this value is greater than or equal to 5.`), and instant bank transfers under **112 EGP**. Nothing is sent in either case.

### Results

| Method | Meaning |
|---|---|
| `isSuccessful()` | Money sent. |
| `isFailed()` | Refused by Paymob; nothing sent. |
| `isPending()` | Paymob is processing it. |
| `isUnknown()` | No clear answer (timeout / server error). **Check before resending.** |
| `transactionId()`, `clientReferenceId()`, `statusCode()`, `statusDescription()`, `raw()` | Details. |

### Other calls

```php
$paymob->transactionStatus($transactionId);            // by Paymob id
$paymob->transactionStatus(null, $clientReferenceId);  // by your reference
$paymob->inquire(['tx-1', 'tx-2']);                    // raw inquiry
$paymob->balance();                                    // e.g. 15250.5
```

### Errors

All exceptions extend `OmarRaafat\PaymobPayouts\Exceptions\PaymobPayoutsException`:

- `ValidationException` — bad input, nothing sent (`->errors()` per field)
- `AuthenticationException` — Paymob refused the credentials, nothing sent
- `ApiException` — an inquiry / balance call failed

`disburse()` itself never throws for a payout outcome — it returns a result.

---

## Laravel

The service provider and facade are auto-discovered. Five steps:

**1. Install, publish the config and the migration, migrate**

```bash
composer require omarraafat/paymob-payouts
php artisan vendor:publish --tag=paymob-payouts-config
php artisan vendor:publish --tag=paymob-payouts-migrations
php artisan migrate        # creates the paymob_payouts table
```

Upgrading from an earlier version? Publish the migrations again and run `php artisan migrate`: 1.0.4 and 1.1.1 each add a migration (see [Upgrading to 1.0.4](#upgrading-to-104) and [Upgrading to 1.1.1](#upgrading-to-111)).

**2. Add your credentials to `.env`**

```dotenv
PAYMOB_PAYOUTS_CLIENT_ID=
PAYMOB_PAYOUTS_CLIENT_SECRET=
PAYMOB_PAYOUTS_USERNAME=
PAYMOB_PAYOUTS_PASSWORD=
PAYMOB_PAYOUTS_ENV=staging
```

**3. Check the credentials work**

```bash
php artisan paymob-payouts:balance
# Paymob Payouts balance: 1,734.56 EGP
```

**4. Send a payout with `PayoutManager`**

```php
use OmarRaafat\PaymobPayouts\DisbursementRequest;
use OmarRaafat\PaymobPayouts\Exceptions\PaymobPayoutsException;
use OmarRaafat\PaymobPayouts\Exceptions\ValidationException;
use OmarRaafat\PaymobPayouts\Laravel\Exceptions\DuplicatePayoutException;
use OmarRaafat\PaymobPayouts\Laravel\PayoutManager;

try {
    $payout = app(PayoutManager::class)->send(
        "invoice-{$invoice->id}",                         // your reference: paid at most once
        DisbursementRequest::vodafone($wallet->msisdn, $invoice->total),
        [
            'payable'    => $merchant,                    // any Eloquent model (optional)
            'created_by' => auth()->id(),                 // optional
            'meta'       => ['invoice_id' => $invoice->id], // optional
        ]
    );
} catch (ValidationException $e) {
    // Bad input (e.g. wrong number): nothing sent. $e->errors() per field.
} catch (DuplicatePayoutException $e) {
    // Already paid or in progress: nothing sent again. $e->existing() is that payout.
} catch (PaymobPayoutsException $e) {
    // Paymob refused the credentials, or similar: nothing sent.
}

if ($payout->isSuccessful()) {
    // Money sent: $payout->transaction_id
} elseif ($payout->isFailed()) {
    // Refused, nothing sent: $payout->status_description says why. Fix it and send the same reference again.
} else {
    // pending / unknown: do NOT send again. Step 5 settles it; you get an event.
}
```

- One **reference** = at most one successful / in-flight payout. After a **failed** one you can send it again. The database enforces this too (a unique index on `active_reference`), so two servers racing on the same reference still send only once: the loser gets `DuplicatePayoutException` and Paymob is never called.
- Every attempt is a row in `paymob_payouts`. Query it with the `OmarRaafat\PaymobPayouts\Laravel\Models\Payout` model:

| On `Payout` | |
|---|---|
| `status` | `successful`, `failed`, `pending`, `unknown` (or `sending` while the call is running) |
| `isSuccessful()`, `isFailed()`, `isInFlight()` | `isInFlight()` = pending, unknown or sending: wait, don't resend |
| `reference`, `client_reference_id`, `transaction_id` | Your reference, the id sent to Paymob, Paymob's id |
| `active_reference` | Managed by the package (equals `reference` while active, empty once failed). Do not write it by hand. |
| `unknown_since`, `unknownSince()` | Managed by the package: when the payout became `unknown`, empty unless it is unknown. `unknownSince()` falls back to `created_at` for rows that were unknown before 1.1.1 (`unknownSinceIsExact()` is then false). |
| `amount`, `issuer`, `destination`, `maskedDestination()` | What was sent where |
| `status_code`, `status_description`, `response` | Paymob's answer |
| `payable`, `created_by`, `meta` | What it was for and who sent it |

**5. Schedule the reconcile command** (settles pending and timed-out payouts)

```php
// routes/console.php (Laravel 11 and 12)
use Illuminate\Support\Facades\Schedule;

Schedule::command('paymob-payouts:reconcile')->everyFiveMinutes()->withoutOverlapping();
```

```php
// app/Console/Kernel.php, schedule() method (Laravel 8 – 10)
$schedule->command('paymob-payouts:reconcile')->everyFiveMinutes()->withoutOverlapping();
```

Make sure the scheduler runs (`php artisan schedule:work`, or the usual `schedule:run` cron entry).

### Upgrading to 1.0.4

1.0.4 adds a database guard: a nullable `active_reference` column with a unique index. Publish and run the new migration:

```bash
php artisan vendor:publish --tag=paymob-payouts-migrations
php artisan migrate
```

- Safe on a table that already holds data. If a reference already has more than one active payout, only the newest row is guarded, no status is changed, and a warning lists those references: check them in the Paymob dashboard and settle the others with `markFailed()` / `markSuccessful()`.
- On MySQL with a case-insensitive (`_ci`) collation, references are compared case-insensitively (`INV-1` and `inv-1` are the same reference), exactly as the existing check in `PayoutManager` already does there.
- Rolling back on SQLite older than 3.35 with Laravel 8 – 10 needs `doctrine/dbal`; without it the rollback refuses and changes nothing.
- Plain PHP use (no Laravel) is not affected: the guard belongs to the Laravel `PayoutManager` and its table.

### Upgrading to 1.1.1

1.1.1 adds a nullable `unknown_since` column (when a payout became `unknown`). Publish and run the new migration:

```bash
php artisan vendor:publish --tag=paymob-payouts-migrations
php artisan migrate
```

- Existing rows are not changed. Payouts that were already `unknown` show an approximate age taken from `created_at`, marked with `~` in the reconcile output.
- The package keeps working before you migrate; the exact age is only recorded once the column exists. Running queue workers notice the new column within a minute; no restart is needed.
- The reconcile command now checks unknown payouts that Paymob keeps not finding less often (see `reconcile_backoff` below). To keep checking them on every run, set `'reconcile_backoff' => []` in `config/paymob-payouts.php`.

### Events

| Event | When |
|---|---|
| `PayoutSucceeded` | Money sent (on send or when reconciled). |
| `PayoutFailed` | Refused; nothing sent. |
| `PayoutPending` | Pending or unknown; will be reconciled. |
| `PayoutStuck` | Unknown for longer than `stuck_after_minutes` (default 60) and Paymob still cannot confirm it. Fired once per payout. |

```php
Event::listen(PayoutSucceeded::class, function ($event) {
    $event->payout->payable->notify(new PayoutSentNotification($event->payout));
});
```

### Settling timed-out payouts

The `paymob-payouts:reconcile` command (step 5) asks Paymob about payouts that are pending, unknown or were interrupted, and records the final result (firing the events). It prints one line per payout it checked:

```text
1 unknown payout not due yet (checked less often after many checks).
#12 inv-1042 unknown 3h12m (9 checks, last check 32m ago)
#13 inv-1047 unknown ~2d4h since attempt (31 checks, last check 6h2m ago)
#14 inv-1050 pending (2 checks, last check 6m ago)
#15 inv-1051 → successful
Checked 4, updated 1, errors 0.
```

For `unknown` payouts the age is how long they have been unknown; `~… since attempt` means it is counted from when the payout was attempted (rows from before 1.1.1), so it may be overstated. The oldest unknown ones are the ones to chase with Paymob.

- Payouts checked least recently go first, so when more payouts need checking than `--limit` (default 100) allows, they take turns.
- An `unknown` payout that Paymob keeps not finding is checked less often as its checks add up: by default every run for about the first 30 minutes, then every 30 minutes, then every 2 hours, then every 6 hours. It is never marked failed. Change this with `reconcile_backoff` in `config/paymob-payouts.php` (`[checks so far => minutes between checks]`, `[]` = every run). Pending payouts are always checked on every run.

**Alerts.** When a payout has been `unknown` for longer than `stuck_after_minutes` (default 60, `null` = off) and Paymob still cannot confirm it, reconcile fires `PayoutStuck` once for it. Send yourself a message from a listener:

```php
use OmarRaafat\PaymobPayouts\Laravel\Events\PayoutStuck;

Event::listen(PayoutStuck::class, function (PayoutStuck $event) {
    Log::critical("Payout {$event->payout->reference} unknown for {$event->minutes} minutes: check it in the Paymob dashboard.");
    // or: Notification::route('mail', 'finance@example.com')->notify(new PayoutStuckNotification($event->payout));
});
```

A payout Paymob cannot find is **never** marked failed automatically — check it in the Paymob dashboard, then:

```php
app(PayoutManager::class)->markFailed($payout, 'Checked in Paymob dashboard: not sent.');
app(PayoutManager::class)->markSuccessful($payout, 'Found in Paymob dashboard.', 'tx-123');
```

### Facade

```php
use OmarRaafat\PaymobPayouts\Laravel\Facades\PaymobPayouts;

PaymobPayouts::balance();
PaymobPayouts::disburse(DisbursementRequest::etisalat('01101234567', 50)); // no record / duplicate check
```

---

## Testing on Paymob staging

Staging moves test money only, but it behaves like production. Before your first test payout:

1. **Use Paymob's staging test numbers.** Only these get a successful answer on staging (and they work on staging only). Other numbers are refused with `Request type is not supported`: the payout gets a `transaction_id` but fails, and nothing is sent.

   | Issuer | Test destination | Example |
   |---|---|---|
   | `vodafone` | `01023456789` | `DisbursementRequest::vodafone('01023456789', 10)` |
   | `etisalat` | `01123456789` | `DisbursementRequest::etisalat('01123456789', 10)` |
   | `orange` | `01223456789` | `DisbursementRequest::orange('01223456789', 10, 'Test User')` |
   | `bank_wallet` | `01123416789` | `DisbursementRequest::bankWallet('01123416789', 10, 'Test User')` |
   | `bank_card` | card `1111222233334444` or IBAN `EG829299835722904511873050307` | `DisbursementRequest::bankCard('1111222233334444', 'CIB', 'Test User', 10)` |
   | `instant_bank` | account `1234567890123456` or IBAN `EG187277769381221446527989011` | `DisbursementRequest::instantBank('1234567890123456', 'CIB', 'Test User', 112)` |

   For `bank_card` and `instant_bank`, use a bank code from Paymob's bank list (`CIB` above is an example).

   ```bash
   # In a Laravel app, quick check from the terminal:
   php artisan tinker --execute="dump(app(\OmarRaafat\PaymobPayouts\Laravel\PayoutManager::class)->send('staging-test-1', \OmarRaafat\PaymobPayouts\DisbursementRequest::vodafone('01023456789', 10))->status);"
   ```

2. **Send at least 5 EGP** (112 EGP for instant bank transfers).
3. Check the balance first (`php artisan paymob-payouts:balance`): if it works, your credentials and `PAYMOB_PAYOUTS_ENV` are right.
4. When a payout fails, read `status_description` (or `$payout->response` for Paymob's full answer). It says why.

| You see | Meaning | What to do |
|---|---|---|
| `AuthenticationException` / balance command fails | Wrong credentials, or staging credentials with `PAYMOB_PAYOUTS_ENV=production` (or the reverse) | Check the four values and the environment |
| `failed`: `amount: Ensure this value is greater than or equal to 5.` | Below Paymob's minimum | Send 5 EGP or more |
| `failed`: `Request type is not supported` | The number isn't a wallet Paymob can pay (on staging: not one of the test numbers above) | On staging, use the test number for that issuer; in production, check the number and issuer |
| `unknown` | Timeout or server error: the money may have left | Don't resend; wait for `paymob-payouts:reconcile` |

Going live: switch to your production credentials and `PAYMOB_PAYOUTS_ENV=production`, then send one small real payout first.

---

## Security checklist

- Keep the four credentials in environment variables or a secrets manager; never commit them.
- Only **trusted, authenticated** code paths should be able to trigger a payout. Never expose a public "send payout" endpoint without authentication, authorisation and an audit log.
- Restrict who can change payout destinations (wallet number, card, IBAN), and notify the account owner when they change.
- Use a **shared** cache / token store in production so tokens are reused across servers.
- Schedule `paymob-payouts:reconcile`, and alert on payouts stuck in `unknown`: listen to the `PayoutStuck` event (see [Settling timed-out payouts](#settling-timed-out-payouts)). The command also prints how long each has been unknown.
- Test on **staging** first; switch `PAYMOB_PAYOUTS_ENV=production` only when ready.

## Verified against Paymob staging

Tested end to end on `stagingpayouts.paymobsolutions.com` (Vodafone wallet payouts):

- Token: `expires_in` 3600, `token_type` Bearer, with a `refresh_token`.
- Disburse answer: `transaction_id`, `disbursement_status` (`successful`), `status_code` (`"200"`), `status_description`, `fees`, `vat`, and our id echoed as `client_transaction_reference` (available as `$result->fees()` / `$result->vat()`).
- Inquiry by id and **by reference** both answer `{"count", "next", "previous", "results": [...]}`; an unknown id gives an empty `results` list. The by-reference inquiry searches the `reference` field, which this package fills with the client reference id — so a payout that timed out is found and settled.
- Budget: `{"current_budget": "Your current budget is 1811.49 LE", "current_balance": 1811.49, "currency": "EGP"}`.

Still to confirm with Paymob for your account: the full list of failure `status_code` values, and other issuers (bank card, instant bank, Egypt Post) on staging. Unrecognised statuses are treated as **unknown**, never as success.

## Testing

```bash
composer install
composer test
```

The tests use recorded fake Paymob answers — they never send real money. CI runs them on PHP 7.4 – 8.5 with Laravel 8 – 13, on SQLite, MySQL and PostgreSQL, and runs PHPStan (with Larastan).

## FAQ

**How do I send money to Vodafone Cash from Laravel?**
Install the package, add your Paymob Payouts credentials, then call `app(PayoutManager::class)->send('invoice-1042', DisbursementRequest::vodafone('01001234567', 250))`. See [Laravel in 5 steps](#laravel).

**Are Paymob Payouts credentials the same as Paymob Accept keys?**
No. Payouts has its own client id, client secret, username and password. Ask your Paymob account manager.

**What happens if Paymob times out during a payout?**
The payout is recorded as `unknown`, never `failed`, because the money may already have left. `paymob-payouts:reconcile` asks Paymob later and records the real result.

**Can the same invoice be paid twice by mistake?**
Not through `PayoutManager`: one reference can have only one successful or in-progress payout, enforced by a cache lock and a unique index in the database. After a failed payout you can send the same reference again.

**Which payout types are supported?**
Vodafone Cash, Etisalat Cash (e& money), Orange Cash, bank wallets, bank cards, instant bank transfers and Egypt Post. See [Payout types](#payout-types).

**إزاي أحول فلوس لفودافون كاش من Laravel؟**
نزّل الباكيدج، حط بيانات Paymob Payouts في `.env`، وبعدين استخدم `PayoutManager::send()` مع `DisbursementRequest::vodafone()`. التفاصيل في [Laravel in 5 steps](#laravel).

**لو Paymob ما ردّش وقت التحويل، الفلوس هتتبعت مرتين؟**
لا. التحويل بيتسجل `unknown` ومش بيتبعت تاني، والأمر `paymob-payouts:reconcile` بيسأل Paymob بعدين ويسجل النتيجة الحقيقية.

## Contributing

Issues and pull requests are welcome.

- Found a bug, or a payout type that answers differently than described here? Open an issue with the request and the response you got, with phone, card and national-id numbers masked.
- Sending a fix: keep one rule intact. A timeout or a 5xx stays `unknown` and is never recorded as `failed`.
- Run `composer test` before opening a pull request. CI runs the same suite on PHP 7.4 – 8.5, on SQLite, MySQL and PostgreSQL, plus PHPStan.
- Small, focused pull requests are easier to review and land faster.

If this package saves you from sending a payout twice, a star helps other Laravel developers find it.

## License

MIT — see [LICENSE](LICENSE).
