<?php

namespace OmarRaafat\PaymobPayouts\Laravel;

use Carbon\CarbonInterface;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use OmarRaafat\PaymobPayouts\DisbursementRequest;
use OmarRaafat\PaymobPayouts\DisbursementResult;
use OmarRaafat\PaymobPayouts\Exceptions\PaymobPayoutsException;
use OmarRaafat\PaymobPayouts\Laravel\Events\PayoutFailed;
use OmarRaafat\PaymobPayouts\Laravel\Events\PayoutPending;
use OmarRaafat\PaymobPayouts\Laravel\Events\PayoutStuck;
use OmarRaafat\PaymobPayouts\Laravel\Events\PayoutSucceeded;
use OmarRaafat\PaymobPayouts\Laravel\Exceptions\DuplicatePayoutException;
use OmarRaafat\PaymobPayouts\Laravel\Models\Payout;
use OmarRaafat\PaymobPayouts\PaymobPayouts;
use OmarRaafat\PaymobPayouts\Status;

/**
 * Sends payouts safely and keeps a record of each one.
 *
 *   $payout = app(PayoutManager::class)->send(
 *       'invoice-1042',                      // your reference: never paid twice
 *       DisbursementRequest::vodafone('01001234567', 250),
 *       ['payable' => $merchant, 'created_by' => auth()->id(), 'meta' => ['order_ids' => [1, 2]]]
 *   );
 *
 * - The same reference is never sent twice while a payout for it is successful, pending,
 *   unknown or in progress (DuplicatePayoutException). Only after a FAILED one can it be retried.
 * - A row is saved before Paymob is called; the answer updates it.
 * - Timeouts become "unknown" and are settled later by reconcile() / `php artisan paymob-payouts:reconcile`.
 * - Events: PayoutSucceeded, PayoutFailed, PayoutPending (pending or unknown), PayoutStuck (unknown too long).
 */
class PayoutManager
{
    /** @var PaymobPayouts */
    private $paymob;

    /** Seconds before a missing unknown_since column is looked for again. */
    private const SCHEMA_RECHECK_SECONDS = 60;

    /** @var array<string, bool|int> Per table: true once unknown_since exists, else when it was found missing. */
    private static $unknownSinceColumn = [];

    public function __construct(PaymobPayouts $paymob)
    {
        $this->paymob = $paymob;
    }

    /**
     * @param array{payable?: Model, created_by?: int, meta?: array} $options
     * @throws DuplicatePayoutException|PaymobPayoutsException
     */
    public function send(string $reference, DisbursementRequest $request, array $options = []): Payout
    {
        $request->validate();

        return $this->withLock($reference, function () use ($reference, $request, $options) {
            $existing = $this->activePayoutFor($reference);
            if ($existing) {
                throw new DuplicatePayoutException($existing);
            }

            $payout = new Payout([
                'reference' => $reference,
                // Set here as well as in Payout::creating, so the guard holds even when model
                // events are muted (Event::fake(), withoutEvents()).
                'active_reference' => $reference,
                'client_reference_id' => $request->clientReferenceId(),
                'issuer' => $request->issuer(),
                'destination' => (string) $request->destination(),
                'full_name' => $request->fullName(),
                'amount' => $request->amount(),
                'customer_bears_fees' => $request->customerBearsFees(),
                'status' => Payout::SENDING,
                'created_by' => $options['created_by'] ?? null,
                'meta' => $options['meta'] ?? null,
            ]);
            if (!empty($options['payable']) && $options['payable'] instanceof Model) {
                $payout->payable()->associate($options['payable']);
            }

            // The unique index on active_reference is the last line of defence when the cache lock
            // is missing or not shared between servers. The transaction (a savepoint inside the
            // caller's) keeps a refused insert from aborting an outer PostgreSQL transaction.
            try {
                DB::transaction(function () use ($payout) {
                    $payout->save();
                });
            } catch (QueryException $e) {
                if (!$this->isActiveReferenceViolation($e)) {
                    throw $e;
                }
                $existing = $this->activePayoutFor($reference);
                if (!$existing) {
                    throw $e;
                }

                throw new DuplicatePayoutException($existing);
            }

            try {
                $result = $this->paymob->disburse($request);
            } catch (PaymobPayoutsException $e) {
                // Login refused / invalid request: Paymob was not asked to pay, so this is a clean failure.
                $payout->fill([
                    'status' => Status::FAILED,
                    'active_reference' => null,
                    'status_description' => $e->getMessage(),
                    'completed_at' => now(),
                ])->save();
                Event::dispatch(new PayoutFailed($payout));

                throw $e;
            }

            $this->apply($payout, $result);

            return $payout;
        });
    }

    /**
     * Ask Paymob about a pending / unknown / interrupted payout and store the answer.
     * Returns true when the status changed.
     */
    public function reconcile(Payout $payout): bool
    {
        if (!$payout->isInFlight()) {
            return false;
        }

        $before = $payout->status;
        // Read before it is overwritten below: tells whether the payout just became stuck.
        $previousCheck = $payout->last_checked_at;
        $result = $this->paymob->transactionStatus($payout->transaction_id, $payout->client_reference_id, $payout->isBankTransaction());

        $payout->checks++;
        $payout->last_checked_at = now();

        if (!$result) {
            // Paymob has no record of it (yet). It is never marked failed automatically: if the
            // lookup missed it, a resend would pay twice. A person checks it in the Paymob
            // dashboard and calls markFailed() / markSuccessful().
            if ($payout->status === Payout::SENDING) {
                $payout->status = Status::UNKNOWN;
                if ($this->hasUnknownSince($payout)) {
                    $payout->unknown_since = now();
                }
                $payout->status_description = 'Not found at Paymob. Check the Paymob dashboard (client reference '
                    . $payout->client_reference_id . ') before sending again.';
                $payout->save();
                $this->announceIfStuck($payout, $previousCheck);

                return true;
            }
            $payout->save();
            $this->announceIfStuck($payout, $previousCheck);

            return false;
        }

        $this->apply($payout, $result, false);
        $this->announceIfStuck($payout, $previousCheck);

        return $payout->status !== $before;
    }

    /**
     * Settle a payout by hand after checking it in the Paymob dashboard (e.g. an "unknown" one
     * Paymob's inquiry could not find). Marking it failed allows sending the reference again.
     */
    public function markFailed(Payout $payout, string $note): Payout
    {
        $payout->fill($this->withUnknownSince($payout, [
            'status' => Status::FAILED,
            'active_reference' => null,
            'status_description' => $note,
            'completed_at' => now(),
        ], null))->save();
        Event::dispatch(new PayoutFailed($payout));

        return $payout;
    }

    public function markSuccessful(Payout $payout, string $note, ?string $transactionId = null): Payout
    {
        // A successful payout keeps blocking its reference. A row settled from "failed" has no guard
        // yet: take it, unless another active row already holds it (a legacy duplicate).
        $guard = $payout->active_reference;
        if ($guard === null && !$this->activePayoutFor($payout->reference, $payout->id)) {
            $guard = $payout->reference;
        }

        $payout->fill($this->withUnknownSince($payout, [
            'status' => Status::SUCCESSFUL,
            'active_reference' => $guard,
            'status_description' => $note,
            'transaction_id' => $transactionId ?: $payout->transaction_id,
            'completed_at' => now(),
        ], null))->save();
        Event::dispatch(new PayoutSucceeded($payout));

        return $payout;
    }

    private function apply(Payout $payout, DisbursementResult $result, bool $fromSend = true): void
    {
        if ($result->status() === Status::FAILED) {
            // Free the reference at the database level so it can be retried.
            $payout->active_reference = null;
        }

        // Entering unknown starts the clock. A row that was already unknown keeps its time, so the
        // age is not reset on every poll; a NULL there (unknown before the column existed) stays
        // NULL rather than pretending it just became unknown. Any other status clears it.
        $unknownSince = null;
        if ($result->status() === Status::UNKNOWN) {
            $unknownSince = $payout->status === Status::UNKNOWN ? $payout->unknown_since : now();
        }

        $payout->fill($this->withUnknownSince($payout, [
            'status' => $result->status(),
            'transaction_id' => $result->transactionId() ?: $payout->transaction_id,
            'paymob_status' => $result->paymobStatus(),
            'status_code' => $result->statusCode(),
            'status_description' => $result->statusDescription(),
            'http_status' => $result->httpStatus() ?: $payout->http_status,
            'response' => $result->raw() ?: $payout->response,
            'completed_at' => $result->isFinal() ? now() : null,
        ], $unknownSince))->save();

        if ($result->isSuccessful()) {
            Event::dispatch(new PayoutSucceeded($payout));
        } elseif ($result->isFailed()) {
            Event::dispatch(new PayoutFailed($payout));
        } elseif ($fromSend) {
            Event::dispatch(new PayoutPending($payout));
        }
    }

    /**
     * Fires PayoutStuck on the check where an unknown payout passes stuck_after_minutes. Once per
     * payout without storing anything: a later check finds its previous check already past that
     * moment and stays quiet. A payout that was already past it before this release is not
     * announced; the reconcile output still shows its age.
     */
    private function announceIfStuck(Payout $payout, ?CarbonInterface $previousCheck): void
    {
        $limit = (int) config('paymob-payouts.stuck_after_minutes', 60);
        $since = $payout->unknownSince();
        if ($limit <= 0 || !$since) {
            return;
        }

        $stuckAt = $since->getTimestamp() + $limit * 60;
        $now = now()->getTimestamp();
        if ($now < $stuckAt || ($previousCheck && $previousCheck->getTimestamp() >= $stuckAt)) {
            return;
        }

        Event::dispatch(new PayoutStuck($payout, intdiv($now - $since->getTimestamp(), 60)));
    }

    /** Adds unknown_since to the attributes, when the column exists. */
    private function withUnknownSince(Payout $payout, array $attributes, $unknownSince): array
    {
        if ($this->hasUnknownSince($payout)) {
            $attributes['unknown_since'] = $unknownSince;
        }

        return $attributes;
    }

    /**
     * Whether the unknown_since migration has been run. An app may upgrade the package before it
     * migrates: writing a missing column would throw inside send() right after Paymob was called,
     * leaving the payout stuck in "sending". Until the migration runs the package works as before,
     * only without the exact unknown age. Once found, the column is remembered for the process.
     * While missing it is looked for again every minute, so a long-running queue worker starts
     * recording soon after the migration runs, without a restart and without a query per call.
     */
    private function hasUnknownSince(Payout $payout): bool
    {
        $table = $payout->getTable();
        $known = self::$unknownSinceColumn[$table] ?? null;
        if ($known === true) {
            return true;
        }
        if (is_int($known) && now()->getTimestamp() - $known < self::SCHEMA_RECHECK_SECONDS) {
            return false;
        }

        $exists = Schema::hasColumn($table, 'unknown_since');
        self::$unknownSinceColumn[$table] = $exists ?: now()->getTimestamp();

        return $exists;
    }

    /** @internal Forget the cached column check (tests, or after migrating in a long-running process). */
    public static function forgetSchemaCache(): void
    {
        self::$unknownSinceColumn = [];
    }

    /** The payout that currently blocks this reference: successful, pending, unknown or being sent. */
    private function activePayoutFor(string $reference, ?int $exceptId = null): ?Payout
    {
        $query = Payout::where('reference', $reference)->whereIn('status', Payout::ACTIVE);
        if ($exceptId !== null) {
            $query->where('id', '<>', $exceptId);
        }

        return $query->latest('id')->first();
    }

    /**
     * Whether the insert was refused by the unique index on active_reference. Read from the driver
     * message: PDO SQLite does not report SQLSTATE 23000 the same way on every PHP version.
     */
    private function isActiveReferenceViolation(QueryException $e): bool
    {
        $message = $e->getMessage();
        $index = config('paymob-payouts.table', 'paymob_payouts') . '_active_reference_unique';

        return strpos($message, 'active_reference') !== false || strpos($message, $index) !== false;
    }

    /** One payout per reference at a time, across requests and queue workers. */
    private function withLock(string $reference, callable $callback)
    {
        $store = Cache::getStore();
        if (!$store instanceof LockProvider) {
            return $callback();
        }

        $lock = Cache::lock('paymob-payout:' . sha1($reference), 120);
        if (!$lock->get()) {
            throw new DuplicatePayoutException(null, 'Another payout for "' . $reference . '" is being sent right now.');
        }

        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }
}
