<?php

namespace OmarRaafat\PaymobPayouts\Tests\Laravel;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Orchestra\Testbench\TestCase;
use OmarRaafat\PaymobPayouts\Laravel\Events\PayoutStuck;
use OmarRaafat\PaymobPayouts\Laravel\Models\Payout;
use OmarRaafat\PaymobPayouts\Laravel\PaymobPayoutsServiceProvider;
use OmarRaafat\PaymobPayouts\Laravel\PayoutManager;
use OmarRaafat\PaymobPayouts\PaymobPayouts;
use OmarRaafat\PaymobPayouts\Status;
use OmarRaafat\PaymobPayouts\Tests\FakePaymob;

/** PayoutStuck: fired once when a payout has been unknown longer than stuck_after_minutes. */
class StuckPayoutTest extends TestCase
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
        $app['config']->set('database.connections.testing', TestDatabase::connection());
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
        require_once __DIR__ . '/../../database/migrations/2026_01_01_000000_create_paymob_payouts_table.php';
        require_once __DIR__ . '/../../database/migrations/2026_12_06_000000_add_active_reference_to_paymob_payouts_table.php';
        require_once __DIR__ . '/../../database/migrations/2026_12_07_000000_add_unknown_since_to_paymob_payouts_table.php';
        TestDatabase::dropPayoutsTable();
        (new \CreatePaymobPayoutsTable())->up();
        (new \AddActiveReferenceToPaymobPayoutsTable())->up();
        (new \AddUnknownSinceToPaymobPayoutsTable())->up();
        PayoutManager::forgetSchemaCache();

        $this->fake = new FakePaymob();
        $this->app->instance(PaymobPayouts::class, $this->fake->client);
        $this->manager = new PayoutManager($this->fake->client);
        $this->fake->queueToken();
        Event::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        PayoutManager::forgetSchemaCache();
        parent::tearDown();
    }

    private function unknown(string $reference, array $extra = []): Payout
    {
        return Payout::create($extra + [
            'reference' => $reference, 'client_reference_id' => 'c-' . $reference, 'issuer' => 'vodafone',
            'destination' => '01001234567', 'amount' => 10, 'status' => Status::UNKNOWN,
            'unknown_since' => now()->subMinutes(50), 'updated_at' => now()->subMinutes(10),
        ]);
    }

    /** Paymob still cannot find it. */
    private function notFound(): void
    {
        $this->fake->queue(FakePaymob::json(200, []));
    }

    public function test_it_is_announced_once_when_it_passes_the_limit(): void
    {
        $payout = $this->unknown('ref-1', ['last_checked_at' => now()->subMinutes(5)]);

        $this->notFound();
        $this->manager->reconcile($payout);
        Event::assertNotDispatched(PayoutStuck::class); // unknown 50 minutes: not yet

        Carbon::setTestNow(now()->addMinutes(15));
        $this->notFound();
        $this->manager->reconcile($payout->fresh());
        Event::assertDispatchedTimes(PayoutStuck::class, 1);
        Event::assertDispatched(PayoutStuck::class, function (PayoutStuck $e) use ($payout) {
            return $e->payout->id === $payout->id && $e->minutes === 65 && $e->payout->unknownSinceIsExact();
        });

        Carbon::setTestNow(now()->addMinutes(30));
        $this->notFound();
        $this->manager->reconcile($payout->fresh());
        Event::assertDispatchedTimes(PayoutStuck::class, 1); // not again
    }

    public function test_a_payout_never_checked_before_is_announced_on_its_first_check(): void
    {
        $payout = $this->unknown('ref-1', ['unknown_since' => now()->subHours(2)]);

        $this->notFound();
        $this->manager->reconcile($payout);

        Event::assertDispatched(PayoutStuck::class, function (PayoutStuck $e) {
            return $e->minutes === 120;
        });
    }

    public function test_a_payout_already_past_the_limit_at_its_previous_check_is_not_announced(): void
    {
        // E.g. stuck before this release: the reconcile output still shows its age.
        $payout = $this->unknown('ref-1', ['unknown_since' => now()->subHours(5), 'last_checked_at' => now()->subHours(3)]);

        $this->notFound();
        $this->manager->reconcile($payout);

        Event::assertNotDispatched(PayoutStuck::class);
    }

    public function test_an_old_payout_from_before_unknown_since_is_announced_from_its_attempt(): void
    {
        $payout = $this->unknown('ref-1', ['unknown_since' => null, 'created_at' => now()->subMinutes(90)]);

        $this->notFound();
        $this->manager->reconcile($payout);

        Event::assertDispatched(PayoutStuck::class, function (PayoutStuck $e) {
            return $e->minutes === 90 && !$e->payout->unknownSinceIsExact();
        });
    }

    public function test_a_payout_paymob_settles_is_not_announced(): void
    {
        $payout = $this->unknown('ref-1', ['unknown_since' => now()->subHours(2), 'transaction_id' => 'tx-1']);
        $this->fake->queue(FakePaymob::json(200, [['transaction_id' => 'tx-1', 'disbursement_status' => 'successful']]));

        $this->assertTrue($this->manager->reconcile($payout));

        Event::assertNotDispatched(PayoutStuck::class);
    }

    public function test_pending_payouts_are_not_announced(): void
    {
        $payout = $this->unknown('ref-1', ['status' => Status::PENDING, 'transaction_id' => 'tx-1', 'unknown_since' => null, 'created_at' => now()->subDay()]);
        $this->fake->queue(FakePaymob::json(200, [['transaction_id' => 'tx-1', 'disbursement_status' => 'pending']]));

        $this->manager->reconcile($payout);

        Event::assertNotDispatched(PayoutStuck::class);
    }

    public function test_the_limit_comes_from_config_and_null_turns_it_off(): void
    {
        $payout = $this->unknown('ref-1');

        config(['paymob-payouts.stuck_after_minutes' => 30]);
        $this->notFound();
        $this->manager->reconcile($payout);
        Event::assertDispatched(PayoutStuck::class, function (PayoutStuck $e) {
            return $e->minutes === 50;
        });

        $other = $this->unknown('ref-2', ['unknown_since' => now()->subDays(2)]);
        config(['paymob-payouts.stuck_after_minutes' => null]);
        $this->notFound();
        $this->manager->reconcile($other);
        Event::assertDispatchedTimes(PayoutStuck::class, 1);
    }

    public function test_the_reconcile_command_announces_it(): void
    {
        $this->unknown('ref-1', ['unknown_since' => now()->subHours(2)]);
        $this->notFound();

        $this->artisan('paymob-payouts:reconcile')->assertExitCode(0);

        Event::assertDispatchedTimes(PayoutStuck::class, 1);
    }
}
