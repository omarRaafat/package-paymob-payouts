<?php

namespace OmarRaafat\PaymobPayouts\Laravel\Models;

use Illuminate\Database\Eloquent\Model;
use OmarRaafat\PaymobPayouts\Issuer;
use OmarRaafat\PaymobPayouts\Msisdn;
use OmarRaafat\PaymobPayouts\Status;

/**
 * @property int $id
 * @property string $reference
 * @property string|null $active_reference  Package-managed guard: equals reference while active, NULL once failed. Do not write it by hand.
 * @property string $client_reference_id
 * @property string|null $payable_type
 * @property int|string|null $payable_id
 * @property int|null $created_by
 * @property string $issuer
 * @property string $destination
 * @property string|null $full_name
 * @property string $amount
 * @property bool $customer_bears_fees
 * @property string $status
 * @property string|null $transaction_id
 * @property string|null $paymob_status
 * @property string|null $status_code
 * @property string|null $status_description
 * @property int|null $http_status
 * @property array|null $response
 * @property array|null $meta
 * @property int $checks
 * @property \Illuminate\Support\Carbon|null $last_checked_at
 * @property \Illuminate\Support\Carbon|null $unknown_since  Package-managed: when the payout became unknown, NULL otherwise. Do not write it by hand.
 * @property \Illuminate\Support\Carbon|null $completed_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 */
class Payout extends Model
{
    /** Row written, Paymob not answered yet (or the process stopped mid-call). */
    public const SENDING = 'sending';

    protected $guarded = ['id'];

    protected $casts = [
        'amount' => 'decimal:2',
        'customer_bears_fees' => 'boolean',
        'response' => 'array',
        'meta' => 'array',
        'checks' => 'integer',
        'http_status' => 'integer',
        'last_checked_at' => 'datetime',
        'completed_at' => 'datetime',
        'unknown_since' => 'datetime',
    ];

    /** Statuses that block another payout for the same reference. */
    public const ACTIVE = [Status::SUCCESSFUL, Status::PENDING, Status::UNKNOWN, self::SENDING];

    protected static function boot()
    {
        parent::boot();

        // Fill the database guard for active rows created outside PayoutManager. Only on insert:
        // recomputing it on update could hit the unique index on a legacy duplicate row.
        static::creating(function (Payout $payout) {
            // No status yet means the column default, "sending", which is active.
            $status = $payout->status ?: self::SENDING;
            if (empty($payout->active_reference) && in_array($status, self::ACTIVE, true)) {
                $payout->active_reference = $payout->reference;
            }
        });
    }

    public function getTable()
    {
        return config('paymob-payouts.table', 'paymob_payouts');
    }

    public function payable()
    {
        return $this->morphTo();
    }

    public function scopeNeedsCheck($query, int $olderThanMinutes = 2)
    {
        return $query->whereIn('status', [Status::PENDING, Status::UNKNOWN, self::SENDING])
            ->where('updated_at', '<=', now()->subMinutes($olderThanMinutes));
    }

    /**
     * Leaves out "unknown" payouts that are not due yet under the backoff schedule
     * ([checks so far => minutes between checks], see config reconcile_backoff). Other statuses,
     * and rows never checked, are always due. Built on checks and last_checked_at only, so it
     * works on any database and without the unknown_since column.
     */
    public function scopeDueForCheck($query, array $backoff)
    {
        $tiers = [];
        foreach ($backoff as $checks => $minutes) {
            if ((int) $minutes > 0) {
                $tiers[(int) $checks] = (int) $minutes;
            }
        }
        if (!$tiers) {
            return $query;
        }
        ksort($tiers);
        $thresholds = array_keys($tiers);

        return $query->where(function ($query) use ($tiers, $thresholds) {
            $query->where('status', '<>', Status::UNKNOWN)
                ->orWhereNull('last_checked_at')
                ->orWhere('checks', '<', $thresholds[0]);

            foreach ($thresholds as $i => $from) {
                $to = $thresholds[$i + 1] ?? null;
                $query->orWhere(function ($tier) use ($from, $to, $tiers) {
                    $tier->where('checks', '>=', $from)
                        ->where('last_checked_at', '<=', now()->subMinutes($tiers[$from]));
                    if ($to !== null) {
                        $tier->where('checks', '<', $to);
                    }
                });
            }
        });
    }

    public function isSuccessful(): bool
    {
        return $this->status === Status::SUCCESSFUL;
    }

    public function isFailed(): bool
    {
        return $this->status === Status::FAILED;
    }

    /** Not final yet: pending, unknown, or interrupted while sending. */
    public function isInFlight(): bool
    {
        return in_array($this->status, [Status::PENDING, Status::UNKNOWN, self::SENDING], true);
    }

    /**
     * Since when this payout has been unknown; null if it is not unknown. Rows that were already
     * unknown before unknown_since existed fall back to created_at (the attempt), which can
     * overstate the time spent unknown: see unknownSinceIsExact().
     * CarbonInterface, not Illuminate\Support\Carbon: apps may switch date casts to CarbonImmutable.
     */
    public function unknownSince(): ?\Carbon\CarbonInterface
    {
        if ($this->status !== Status::UNKNOWN) {
            return null;
        }

        return $this->unknown_since ?: $this->created_at;
    }

    /** Whether unknownSince() is the recorded time, not the created_at fallback. */
    public function unknownSinceIsExact(): bool
    {
        return $this->status === Status::UNKNOWN && $this->unknown_since !== null;
    }

    public function isBankTransaction(): bool
    {
        return in_array($this->issuer, [Issuer::BANK_CARD, Issuer::INSTANT_BANK], true);
    }

    public function issuerLabel(): string
    {
        return Issuer::label($this->issuer);
    }

    /** Destination with the middle hidden, for screens and emails. */
    public function maskedDestination(): string
    {
        return Issuer::isWallet($this->issuer)
            ? Msisdn::mask($this->destination)
            : '****' . substr($this->destination, -4);
    }
}
