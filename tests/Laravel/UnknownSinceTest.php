<?php

namespace OmarRaafat\PaymobPayouts\Tests\Laravel;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase;
use OmarRaafat\PaymobPayouts\DisbursementRequest;
use OmarRaafat\PaymobPayouts\Laravel\Events\PayoutFailed;
use OmarRaafat\PaymobPayouts\Laravel\Events\PayoutPending;
use OmarRaafat\PaymobPayouts\Laravel\Events\PayoutSucceeded;
use OmarRaafat\PaymobPayouts\Laravel\Models\Payout;
use OmarRaafat\PaymobPayouts\Laravel\PaymobPayoutsServiceProvider;
use OmarRaafat\PaymobPayouts\Laravel\PayoutManager;
use OmarRaafat\PaymobPayouts\PaymobPayouts;
use OmarRaafat\PaymobPayouts\Status;
use OmarRaafat\PaymobPayouts\Tests\FakePaymob;

/** unknown_since: when a payout became unknown, and the reconcile command's per-row output. */
class UnknownSinceTest extends TestCase
{
    /** @var FakePaymob */
    private $fake;
    /** @var PayoutManager */
    private $manager;

    protected function getPackageProviders($app)
    {
        return [PaymobPayoutsServiceProvider::class];
    }

    protected function getEnvironmentSetUp($app)
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $app['config']->set('cache.default', 'array');
        $app['config']->set('paymob-payouts.client_id', 'cid');
        $app['config']->set('paymob-payouts.client_secret', 'cs');
        $app['config']->set('paymob-payouts.username', 'u');
        $app['config']->set('paymob-payouts.password', 'p');
    }

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-07 12:00:00'));
        $this->migrate(true);

        $this->fake = new FakePaymob();
        $this->app->instance(PaymobPayouts::class, $this->fake->client);
        $this->manager = new PayoutManager($this->fake->client);
        Event::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        PayoutManager::forgetSchemaCache();
        parent::tearDown();
    }

    /** Builds the table, with or without the unknown_since migration (an app that has not migrated yet). */
    private function migrate(bool $withUnknownSince): void
    {
        require_once __DIR__ . '/../../database/migrations/2026_01_01_000000_create_paymob_payouts_table.php';
        require_once __DIR__ . '/../../database/migrations/2026_12_06_000000_add_active_reference_to_paymob_payouts_table.php';
        require_once __DIR__ . '/../../database/migrations/2026_12_07_000000_add_unknown_since_to_paymob_payouts_table.php';

        Schema::dropIfExists(config('paymob-payouts.table', 'paymob_payouts'));
        (new \CreatePaymobPayoutsTable())->up();
        (new \AddActiveReferenceToPaymobPayoutsTable())->up();
        if ($withUnknownSince) {
            (new \AddUnknownSinceToPaymobPayoutsTable())->up();
        }
        PayoutManager::forgetSchemaCache();
    }

    private function payout(string $reference, string $status, array $extra = []): Payout
    {
        return Payout::create($extra + [
            'reference' => $reference, 'client_reference_id' => 'c-' . $reference, 'issuer' => 'vodafone',
            'destination' => '01001234567', 'amount' => 10, 'status' => $status,
            'updated_at' => now()->subMinutes(10),
        ]);
    }

    private function found(Payout $payout, string $status): \GuzzleHttp\Psr7\Response
    {
        return FakePaymob::json(200, [[
            'transaction_id' => 'tx-' . $payout->reference,
            'client_reference_id' => $payout->client_reference_id,
            'disbursement_status' => $status,
        ]]);
    }

    private function vodafone(): DisbursementRequest
    {
        return DisbursementRequest::vodafone('01001234567', 250);
    }

    // a.
    public function test_a_timed_out_send_records_when_it_became_unknown(): void
    {
        $this->fake->queueToken()->queue(new ConnectException('timed out', new Request('POST', 'x')));

        $payout = $this->manager->send('ref-t', $this->vodafone())->fresh();

        $this->assertSame(Status::UNKNOWN, $payout->status);
        $this->assertNotNull($payout->unknown_since);
        $this->assertSame(now()->getTimestamp(), $payout->unknown_since->getTimestamp());
        $this->assertTrue($payout->unknownSinceIsExact());
    }

    // b.
    public function test_an_interrupted_payout_not_found_at_paymob_records_when_it_became_unknown(): void
    {
        $payout = $this->payout('ref-crash', Payout::SENDING);
        $this->fake->queueToken()->queue(FakePaymob::json(200, []));

        $this->assertTrue($this->manager->reconcile($payout));

        $payout->refresh();
        $this->assertSame(Status::UNKNOWN, $payout->status);
        $this->assertSame(now()->getTimestamp(), $payout->unknown_since->getTimestamp());
    }

    // c.
    public function test_polling_a_payout_that_stays_unknown_keeps_its_time(): void
    {
        $payout = $this->payout('ref-crash', Payout::SENDING);
        $this->fake->queueToken()->queue(FakePaymob::json(200, []), FakePaymob::json(200, []));
        $this->manager->reconcile($payout);
        $since = $payout->fresh()->unknown_since->getTimestamp();

        Carbon::setTestNow(now()->addMinutes(10));
        $this->assertFalse($this->manager->reconcile($payout->fresh()));

        $payout->refresh();
        $this->assertSame(Status::UNKNOWN, $payout->status);
        $this->assertSame($since, $payout->unknown_since->getTimestamp());
        $this->assertSame(2, $payout->checks);
        $this->assertSame(now()->getTimestamp(), $payout->last_checked_at->getTimestamp());
    }

    public function test_an_unrecognised_answer_for_an_unknown_payout_keeps_its_time(): void
    {
        $since = now()->subHours(3);
        $payout = $this->payout('ref-odd', Status::UNKNOWN, ['transaction_id' => 'tx-ref-odd', 'unknown_since' => $since]);
        $this->fake->queueToken()->queue($this->found($payout, 'something-new'));

        $this->assertFalse($this->manager->reconcile($payout));

        $this->assertSame(Status::UNKNOWN, $payout->fresh()->status);
        $this->assertSame($since->getTimestamp(), $payout->fresh()->unknown_since->getTimestamp());
    }

    public function test_an_unknown_payout_from_before_the_upgrade_is_not_given_a_made_up_time(): void
    {
        $payout = $this->payout('ref-old', Status::UNKNOWN, ['transaction_id' => 'tx-ref-old', 'created_at' => now()->subDays(2)]);
        $this->fake->queueToken()->queue($this->found($payout, 'something-new'));

        $this->manager->reconcile($payout);

        $payout->refresh();
        $this->assertNull($payout->unknown_since, 'still not recorded: the time it became unknown is not known');
        $this->assertFalse($payout->unknownSinceIsExact());
        $this->assertSame(now()->subDays(2)->getTimestamp(), $payout->unknownSince()->getTimestamp());
    }

    // d.
    public function test_an_unknown_payout_settled_by_paymob_clears_its_time(): void
    {
        $cases = [Status::SUCCESSFUL => PayoutSucceeded::class, Status::FAILED => PayoutFailed::class, Status::PENDING => null];

        $this->fake->queueToken();
        foreach ($cases as $status => $event) {
            $payout = $this->payout('ref-' . $status, Status::UNKNOWN, [
                'transaction_id' => 'tx-ref-' . $status, 'unknown_since' => now()->subHour(),
            ]);
            $this->fake->queue($this->found($payout, $status));

            $this->assertTrue($this->manager->reconcile($payout));

            $payout->refresh();
            $this->assertSame($status, $payout->status);
            $this->assertNull($payout->unknown_since, $status);
            $this->assertNull($payout->unknownSince(), $status);
            if ($event) {
                Event::assertDispatched($event, function ($e) use ($payout) {
                    return $e->payout->id === $payout->id;
                });
            }
        }
        // As before: reconcile() announces a result, not a payout that is still pending.
        Event::assertNotDispatched(PayoutPending::class);
    }

    // e.
    public function test_settling_by_hand_clears_the_time(): void
    {
        $failed = $this->payout('ref-f', Status::UNKNOWN, ['unknown_since' => now()->subHour()]);
        $successful = $this->payout('ref-s', Status::UNKNOWN, ['unknown_since' => now()->subHour()]);

        $this->manager->markFailed($failed, 'Not in the Paymob dashboard.');
        $this->manager->markSuccessful($successful, 'Found in the Paymob dashboard.', 'tx-9');

        $this->assertNull($failed->fresh()->unknown_since);
        $this->assertNull($successful->fresh()->unknown_since);
        Event::assertDispatched(PayoutFailed::class);
        Event::assertDispatched(PayoutSucceeded::class);
    }

    // f.
    public function test_unknown_since_falls_back_to_the_attempt_for_older_rows(): void
    {
        $exact = $this->payout('ref-1', Status::UNKNOWN, ['unknown_since' => now()->subHour(), 'created_at' => now()->subDay()]);
        $legacy = $this->payout('ref-2', Status::UNKNOWN, ['created_at' => now()->subDay()]);
        $pending = $this->payout('ref-3', Status::PENDING, ['unknown_since' => now()->subHour()]);

        $this->assertSame(now()->subHour()->getTimestamp(), $exact->fresh()->unknownSince()->getTimestamp());
        $this->assertTrue($exact->fresh()->unknownSinceIsExact());

        $this->assertSame(now()->subDay()->getTimestamp(), $legacy->fresh()->unknownSince()->getTimestamp());
        $this->assertFalse($legacy->fresh()->unknownSinceIsExact());

        $this->assertNull($pending->fresh()->unknownSince());
        $this->assertFalse($pending->fresh()->unknownSinceIsExact());
    }

    // g.
    public function test_unknown_since_does_not_change_which_payouts_are_checked(): void
    {
        $stale = $this->payout('ref-stale', Status::UNKNOWN, ['unknown_since' => now()->subMinute()]);
        $staleLegacy = $this->payout('ref-stale-legacy', Status::UNKNOWN);
        $this->payout('ref-fresh', Status::UNKNOWN, ['unknown_since' => now()->subDays(3), 'updated_at' => now()]);
        $this->payout('ref-fresh-legacy', Status::UNKNOWN, ['updated_at' => now()]);

        $this->assertSame([$stale->id, $staleLegacy->id], Payout::needsCheck(2)->orderBy('id')->pluck('id')->all());
    }

    // h, i.
    public function test_the_command_prints_every_checked_payout(): void
    {
        $unknown = $this->payout('inv-1', Status::UNKNOWN, [
            'unknown_since' => now()->subHours(3)->subMinutes(12), 'created_at' => now()->subDay(),
            'checks' => 4, 'last_checked_at' => now()->subMinutes(4),
        ]);
        $legacy = $this->payout('inv-2', Status::UNKNOWN, ['created_at' => now()->subDays(2)->subHours(4)]);
        $pending = $this->payout('inv-3', Status::PENDING, [
            'transaction_id' => 'tx-inv-3', 'checks' => 1, 'last_checked_at' => now()->subMinutes(6),
        ]);
        $settled = $this->payout('inv-4', Status::PENDING, ['transaction_id' => 'tx-inv-4']);
        $interrupted = $this->payout('inv-5', Payout::SENDING);

        $this->fake->queueToken()->queue(
            FakePaymob::json(200, []),
            FakePaymob::json(200, []),
            $this->found($pending, 'pending'),
            $this->found($settled, 'successful'),
            FakePaymob::json(200, [])
        );

        $this->artisan('paymob-payouts:reconcile')
            ->expectsOutput('#' . $unknown->id . ' inv-1 unknown 3h12m (5 checks, last check 4m ago)')
            ->expectsOutput('#' . $legacy->id . ' inv-2 unknown ~2d4h since attempt (1 check, last check never)')
            ->expectsOutput('#' . $pending->id . ' inv-3 pending (2 checks, last check 6m ago)')
            ->expectsOutput('#' . $settled->id . ' inv-4 → successful')
            ->expectsOutput('#' . $interrupted->id . ' inv-5 → unknown <1m')
            ->expectsOutput('Checked 5, updated 2, errors 0.')
            ->assertExitCode(0);
    }

    public function test_the_command_with_nothing_to_check(): void
    {
        $this->payout('inv-1', Status::UNKNOWN, ['updated_at' => now()]);

        $this->artisan('paymob-payouts:reconcile')
            ->expectsOutput('Nothing to check.')
            ->assertExitCode(0);
    }

    public function test_the_command_reports_an_error_and_exits_with_1(): void
    {
        $payout = $this->payout('inv-1', Status::UNKNOWN, ['unknown_since' => now()->subHour()]);
        $ok = $this->payout('inv-2', Status::PENDING, ['transaction_id' => 'tx-inv-2', 'last_checked_at' => now()->subMinutes(45)]);
        // The first login is refused (that payout errors); the second payout logs in and is checked.
        $this->fake->queue(FakePaymob::json(401, ['error' => 'invalid_client']))->queueToken()->queue($this->found($ok, 'pending'));

        $this->artisan('paymob-payouts:reconcile')
            ->expectsOutput('#' . $ok->id . ' inv-2 pending (1 check, last check 45m ago)')
            ->expectsOutput('Checked 2, updated 0, errors 1.')
            ->assertExitCode(1);

        $this->assertSame(Status::UNKNOWN, $payout->fresh()->status);
    }

    public function test_least_recently_checked_payouts_go_first_so_a_full_limit_takes_turns(): void
    {
        $older = $this->payout('inv-1', Status::UNKNOWN, ['updated_at' => now()->subMinutes(5)]);
        $waitedLonger = $this->payout('inv-2', Status::UNKNOWN, ['updated_at' => now()->subMinutes(30)]);
        $this->fake->queueToken()->queue(FakePaymob::json(200, []), FakePaymob::json(200, []));

        $this->artisan('paymob-payouts:reconcile', ['--limit' => 1])
            ->expectsOutput('#' . $waitedLonger->id . ' inv-2 unknown ~<1m since attempt (1 check, last check never)')
            ->expectsOutput('Checked 1, updated 0, errors 0.')
            ->assertExitCode(0);

        // The one just checked goes to the back of the queue.
        Carbon::setTestNow(now()->addMinutes(10));
        $this->artisan('paymob-payouts:reconcile', ['--limit' => 1])
            ->expectsOutput('#' . $older->id . ' inv-1 unknown ~10m since attempt (1 check, last check never)')
            ->assertExitCode(0);
    }

    public function test_unknown_payouts_paymob_keeps_not_finding_are_checked_less_often(): void
    {
        $tooSoon = $this->payout('u-1', Status::UNKNOWN, ['checks' => 6, 'last_checked_at' => now()->subMinutes(10)]);
        $dueAgain = $this->payout('u-2', Status::UNKNOWN, ['checks' => 6, 'last_checked_at' => now()->subMinutes(31)]);
        $fewChecks = $this->payout('u-3', Status::UNKNOWN, ['checks' => 5, 'last_checked_at' => now()->subMinutes(3)]);
        $neverChecked = $this->payout('u-4', Status::UNKNOWN, ['checks' => 40]);
        $laterTierTooSoon = $this->payout('u-5', Status::UNKNOWN, ['checks' => 24, 'last_checked_at' => now()->subHours(5)]);
        $laterTierDue = $this->payout('u-6', Status::UNKNOWN, ['checks' => 24, 'last_checked_at' => now()->subHours(7)]);
        $pending = $this->payout('p-1', Status::PENDING, ['checks' => 40, 'last_checked_at' => now()->subMinutes(10)]);
        $sending = $this->payout('s-1', Payout::SENDING, ['checks' => 40, 'last_checked_at' => now()->subMinutes(10)]);

        $due = Payout::needsCheck(2)->dueForCheck([6 => 30, 12 => 120, 24 => 360])->orderBy('id')->pluck('id')->all();

        $this->assertSame([$dueAgain->id, $fewChecks->id, $neverChecked->id, $laterTierDue->id, $pending->id, $sending->id], $due);
        $this->assertNotContains($tooSoon->id, $due);
        $this->assertNotContains($laterTierTooSoon->id, $due);
        $this->assertCount(8, Payout::needsCheck(2)->dueForCheck([])->get(), '[] turns the backoff off');
        $this->assertCount(8, Payout::needsCheck(2)->get(), 'needsCheck itself is unchanged');
    }

    public function test_the_command_shows_how_many_unknown_payouts_are_waiting(): void
    {
        $this->payout('u-1', Status::UNKNOWN, ['checks' => 6, 'last_checked_at' => now()->subMinutes(10)]);
        $this->payout('u-2', Status::UNKNOWN, ['checks' => 12, 'last_checked_at' => now()->subMinutes(60)]);

        $this->artisan('paymob-payouts:reconcile')
            ->expectsOutput('2 unknown payouts not due yet (checked less often after many checks).')
            ->expectsOutput('Nothing to check.')
            ->assertExitCode(0);

        config(['paymob-payouts.reconcile_backoff' => []]);
        $this->fake->queueToken()->queue(FakePaymob::json(200, []), FakePaymob::json(200, []));
        $this->artisan('paymob-payouts:reconcile')
            ->doesntExpectOutput('2 unknown payouts not due yet (checked less often after many checks).')
            ->expectsOutput('Checked 2, updated 0, errors 0.')
            ->assertExitCode(0);
    }

    public function test_a_running_process_starts_recording_soon_after_the_migration(): void
    {
        $this->migrate(false);
        $this->fake->queueToken()->queue(
            new ConnectException('timed out', new Request('POST', 'x')),
            new ConnectException('timed out', new Request('POST', 'x')),
            new ConnectException('timed out', new Request('POST', 'x'))
        );
        $this->manager->send('ref-1', $this->vodafone());

        (new \AddUnknownSinceToPaymobPayoutsTable())->up();

        // Within the minute the missing column is still remembered: nothing breaks, nothing recorded.
        $this->assertNull($this->manager->send('ref-2', $this->vodafone())->fresh()->unknown_since);

        Carbon::setTestNow(now()->addSeconds(61));
        $payout = $this->manager->send('ref-3', $this->vodafone())->fresh();
        $this->assertSame(Status::UNKNOWN, $payout->status);
        $this->assertSame(now()->getTimestamp(), $payout->unknown_since->getTimestamp());
    }

    // k.
    public function test_the_package_keeps_working_before_the_migration_is_run(): void
    {
        $this->migrate(false);
        $this->assertFalse(Schema::hasColumn(config('paymob-payouts.table', 'paymob_payouts'), 'unknown_since'));

        $this->fake->queueToken()->queue(new ConnectException('timed out', new Request('POST', 'x')));
        $timedOut = $this->manager->send('ref-t', $this->vodafone());
        $this->assertSame(Status::UNKNOWN, $timedOut->fresh()->status);

        $interrupted = $this->payout('ref-crash', Payout::SENDING);
        $this->fake->queue(FakePaymob::json(200, []));
        $this->assertTrue($this->manager->reconcile($interrupted));
        $this->assertSame(Status::UNKNOWN, $interrupted->fresh()->status);

        $this->fake->queue(FakePaymob::json(200, [[
            'transaction_id' => 'tx-55', 'client_reference_id' => $timedOut->client_reference_id, 'disbursement_status' => 'successful',
        ]]));
        $this->assertTrue($this->manager->reconcile($timedOut->fresh()));
        $this->assertSame(Status::SUCCESSFUL, $timedOut->fresh()->status);

        $this->manager->markFailed($interrupted->fresh(), 'Not in the Paymob dashboard.');
        $this->assertSame(Status::FAILED, $interrupted->fresh()->status);

        // Without the column the age is taken from the attempt and marked approximate.
        $legacy = $this->payout('inv-9', Status::UNKNOWN, ['created_at' => now()->subHours(5)]);
        $this->fake->queue(FakePaymob::json(200, []));
        $this->artisan('paymob-payouts:reconcile')
            ->expectsOutput('#' . $legacy->id . ' inv-9 unknown ~5h0m since attempt (1 check, last check never)')
            ->assertExitCode(0);
    }
}
