<?php

namespace OmarRaafat\PaymobPayouts\Tests\Laravel;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\TestCase;
use OmarRaafat\PaymobPayouts\DisbursementRequest;
use OmarRaafat\PaymobPayouts\Laravel\Exceptions\DuplicatePayoutException;
use OmarRaafat\PaymobPayouts\Laravel\Models\Payout;
use OmarRaafat\PaymobPayouts\Laravel\PaymobPayoutsServiceProvider;
use OmarRaafat\PaymobPayouts\Laravel\PayoutManager;
use OmarRaafat\PaymobPayouts\PaymobPayouts;
use OmarRaafat\PaymobPayouts\Status;
use OmarRaafat\PaymobPayouts\Tests\FakePaymob;

/** The unique index on active_reference: the last line of defence behind the cache lock. */
class ActiveReferenceGuardTest extends TestCase
{
    /** @var FakePaymob */
    private $fake;
    /** @var PayoutManager */
    private $manager;
    /** @var string */
    private $dbFile;

    protected function getPackageProviders($app)
    {
        return [PaymobPayoutsServiceProvider::class];
    }

    protected function getEnvironmentSetUp($app)
    {
        // A file, not :memory:, so a second connection ("another server") sees the same database.
        $this->dbFile = tempnam(sys_get_temp_dir(), 'paymob-payouts-');
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', ['driver' => 'sqlite', 'database' => $this->dbFile, 'prefix' => '']);
        $app['config']->set('database.connections.other_server', ['driver' => 'sqlite', 'database' => $this->dbFile, 'prefix' => '']);
        $app['config']->set('cache.default', 'array');
        $app['config']->set('paymob-payouts.client_id', 'cid');
        $app['config']->set('paymob-payouts.client_secret', 'cs');
        $app['config']->set('paymob-payouts.username', 'u');
        $app['config']->set('paymob-payouts.password', 'p');
    }

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../database/migrations/2026_01_01_000000_create_paymob_payouts_table.php';
        (new \CreatePaymobPayoutsTable())->up();
        require_once __DIR__ . '/../../database/migrations/2026_12_06_000000_add_active_reference_to_paymob_payouts_table.php';
        (new \AddActiveReferenceToPaymobPayoutsTable())->up();
        require_once __DIR__ . '/../../database/migrations/2026_12_07_000000_add_unknown_since_to_paymob_payouts_table.php';
        (new \AddUnknownSinceToPaymobPayoutsTable())->up();

        $this->fake = new FakePaymob();
        $this->app->instance(PaymobPayouts::class, $this->fake->client);
        $this->manager = new PayoutManager($this->fake->client);
        // No Event::fake() here: it would also mute the Payout::creating listener under test.
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        @unlink($this->dbFile);
    }

    private function row(string $reference, string $status, string $clientReferenceId): array
    {
        return [
            'reference' => $reference, 'client_reference_id' => $clientReferenceId, 'issuer' => 'vodafone',
            'destination' => '01001234567', 'amount' => 10, 'status' => $status,
        ];
    }

    public function test_the_database_rejects_a_second_active_payout_for_the_same_reference(): void
    {
        $this->fake->queueToken()->queue(FakePaymob::json(200, ['transaction_id' => 'tx-1', 'disbursement_status' => 'successful']));
        $first = $this->manager->send('ref-db', DisbursementRequest::vodafone('01001234567', 250));
        $this->assertSame('ref-db', $first->fresh()->active_reference);

        try {
            Payout::create($this->row('ref-db', Payout::SENDING, 'c-db-2'));
            $this->fail('Expected QueryException');
        } catch (QueryException $e) {
            $this->assertStringContainsString('active_reference', $e->getMessage());
        }
        $this->assertSame(1, Payout::where('reference', 'ref-db')->count());
    }

    public function test_a_failed_payout_frees_the_reference_at_the_database_level(): void
    {
        $this->fake->queueToken()->queue(FakePaymob::json(200, ['disbursement_status' => 'failed', 'status_description' => 'Wallet not registered']));
        $failed = $this->manager->send('ref-db2', DisbursementRequest::vodafone('01001234567', 250));

        $this->assertSame(Status::FAILED, $failed->status);
        $this->assertNull($failed->fresh()->active_reference);

        $retry = Payout::create($this->row('ref-db2', Payout::SENDING, 'c-db2-2'));
        $this->assertSame('ref-db2', $retry->fresh()->active_reference);
        $this->assertSame(2, Payout::where('reference', 'ref-db2')->count());
    }

    public function test_a_race_that_beats_the_pre_check_throws_duplicate_payout_exception(): void
    {
        // The Cache facade is mocked so withLock() sees a store without locks and runs the callback
        // unguarded, as on an app whose cache is not shared. Do not add other Cache calls to this test.
        Cache::shouldReceive('getStore')->andReturn(new \stdClass());

        // Another server inserts and commits its row between our pre-check and our insert. It uses
        // its own connection: a row written on ours would sit inside our transaction and be rolled
        // back with our refused insert. Raw insert: no model events, so this listener does not recurse.
        $table = config('paymob-payouts.table', 'paymob_payouts');
        $fired = false;
        Payout::creating(function () use (&$fired, $table) {
            if ($fired) {
                return;
            }
            $fired = true;
            DB::connection('other_server')->table($table)->insert($this->row('ref-race', Payout::SENDING, 'c-other-server') + [
                'active_reference' => 'ref-race', 'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        try {
            $this->manager->send('ref-race', DisbursementRequest::vodafone('01001234567', 250));
            $this->fail('Expected DuplicatePayoutException');
        } catch (DuplicatePayoutException $e) {
            $this->assertNotNull($e->existing());
            $this->assertSame('ref-race', $e->existing()->reference);
            $this->assertSame('c-other-server', $e->existing()->client_reference_id);
        }

        $this->assertTrue($fired);
        $this->assertEmpty($this->fake->history, 'Paymob was never called');
        $this->assertSame(1, Payout::where('reference', 'ref-race')->count());
    }

    public function test_a_client_reference_id_collision_is_still_a_plain_query_exception(): void
    {
        Payout::create($this->row('ref-a', Status::FAILED, 'c-same'));

        $this->expectException(QueryException::class);
        Payout::create($this->row('ref-b', Payout::SENDING, 'c-same'));
    }

    public function test_marking_a_failed_payout_successful_guards_its_reference_again(): void
    {
        $payout = Payout::create($this->row('ref-ms', Status::FAILED, 'c-ms-1'));
        $this->assertNull($payout->fresh()->active_reference);

        $this->manager->markSuccessful($payout, 'Found as paid in the Paymob dashboard.', 'tx-ms');

        $this->assertSame('ref-ms', $payout->fresh()->active_reference);
        $this->expectException(QueryException::class);
        Payout::create($this->row('ref-ms', Payout::SENDING, 'c-ms-2'));
    }

    public function test_mark_failed_and_reconcile_keep_the_guard_in_step(): void
    {
        $payout = Payout::create($this->row('ref-mf', Status::UNKNOWN, 'c-mf-1'));
        $this->assertSame('ref-mf', $payout->fresh()->active_reference);

        // reconcile() moving "sending" to "unknown" keeps the guard.
        $sending = Payout::create($this->row('ref-rc', Payout::SENDING, 'c-rc-1'));
        $this->fake->queueToken()->queue(FakePaymob::json(200, []));
        $this->manager->reconcile($sending);
        $this->assertSame(Status::UNKNOWN, $sending->fresh()->status);
        $this->assertSame('ref-rc', $sending->fresh()->active_reference);

        $this->manager->markFailed($payout, 'Not sent.');
        $this->assertNull($payout->fresh()->active_reference);
    }
}
