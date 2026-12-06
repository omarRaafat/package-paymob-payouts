<?php

namespace OmarRaafat\PaymobPayouts\Laravel\Console;

use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use OmarRaafat\PaymobPayouts\Laravel\Models\Payout;
use OmarRaafat\PaymobPayouts\Laravel\PayoutManager;

/**
 * Settles payouts that are pending, unknown (timed out) or were interrupted while sending.
 * Prints one line per payout checked, so stuck ones stay visible:
 *
 *   #12 inv-1042 unknown 3h12m (7 checks, last check 4m ago)
 *   #14 inv-1050 pending (2 checks, last check 6m ago)
 *   #15 inv-1051 → successful
 *
 * Schedule it every few minutes:
 *
 *   $schedule->command('paymob-payouts:reconcile')->everyFiveMinutes()->withoutOverlapping();
 */
class ReconcileCommand extends Command
{
    protected $signature = 'paymob-payouts:reconcile
                            {--older-than= : Only payouts not updated for this many minutes (default from config)}
                            {--limit=100 : Maximum payouts to check in one run}';

    protected $description = 'Check pending / unknown Paymob payouts with Paymob and record the final result';

    public function handle(PayoutManager $manager): int
    {
        $olderThan = (int) ($this->option('older-than') ?? config('paymob-payouts.reconcile_after_minutes', 2));
        $payouts = Payout::needsCheck($olderThan)->orderBy('id')->limit((int) $this->option('limit'))->get();

        if ($payouts->isEmpty()) {
            $this->info('Nothing to check.');
            return 0;
        }

        $changed = 0;
        $errors = 0;
        foreach ($payouts as $payout) {
            // Read before reconcile(): it sets last_checked_at to now.
            $previousCheck = $payout->last_checked_at;
            try {
                if ($manager->reconcile($payout)) {
                    $changed++;
                    $this->line(sprintf('#%d %s → %s', $payout->id, $payout->reference, $payout->status)
                        . $this->unknownAge($payout));
                } else {
                    $this->line(sprintf(
                        '#%d %s %s%s (%d %s, last check %s)',
                        $payout->id,
                        $payout->reference,
                        $payout->status,
                        $this->unknownAge($payout),
                        $payout->checks,
                        $payout->checks === 1 ? 'check' : 'checks',
                        $previousCheck ? $this->age($previousCheck) . ' ago' : 'never'
                    ));
                }
            } catch (\Throwable $e) {
                $errors++;
                $this->error(sprintf('#%d %s: %s', $payout->id, $payout->reference, $e->getMessage()));
            }
        }

        $this->info(sprintf('Checked %d, updated %d, errors %d.', $payouts->count(), $changed, $errors));

        return $errors ? 1 : 0;
    }

    /**
     * " 3h12m" for an unknown payout, "" otherwise. Rows that were unknown before unknown_since
     * existed are aged from the attempt: "~" and "since attempt" say it may be overstated.
     */
    private function unknownAge(Payout $payout): string
    {
        $since = $payout->unknownSince();
        if (!$since) {
            return '';
        }

        return $payout->unknownSinceIsExact()
            ? ' ' . $this->age($since)
            : ' ~' . $this->age($since) . ' since attempt';
    }

    /** Time since $from in whole units: <1m, 45m, 3h12m, 2d4h. */
    private function age(CarbonInterface $from): string
    {
        // From timestamps: diffInMinutes() is a signed float on Carbon 3 and an absolute int on Carbon 2.
        $minutes = (int) floor(max(0, now()->getTimestamp() - $from->getTimestamp()) / 60);

        if ($minutes < 1) {
            return '<1m';
        }
        if ($minutes < 60) {
            return $minutes . 'm';
        }
        if ($minutes < 1440) {
            return intdiv($minutes, 60) . 'h' . ($minutes % 60) . 'm';
        }

        return intdiv($minutes, 1440) . 'd' . intdiv($minutes % 1440, 60) . 'h';
    }
}
