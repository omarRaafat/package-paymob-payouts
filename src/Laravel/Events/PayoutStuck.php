<?php

namespace OmarRaafat\PaymobPayouts\Laravel\Events;

use OmarRaafat\PaymobPayouts\Laravel\Models\Payout;

/**
 * A payout has been "unknown" for longer than `stuck_after_minutes` and Paymob still cannot
 * confirm it: someone should check it in the Paymob dashboard and settle it with markFailed() /
 * markSuccessful(). Fired once per payout, by reconcile(). Listen to it to send an alert.
 */
class PayoutStuck
{
    /** @var Payout */
    public $payout;

    /**
     * Minutes the payout has been unknown. Approximate (counted from the attempt) when
     * $payout->unknownSinceIsExact() is false.
     *
     * @var int
     */
    public $minutes;

    public function __construct(Payout $payout, int $minutes)
    {
        $this->payout = $payout;
        $this->minutes = $minutes;
    }
}
