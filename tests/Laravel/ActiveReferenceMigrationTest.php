<?php

namespace OmarRaafat\PaymobPayouts\Tests\Laravel;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase;
use OmarRaafat\PaymobPayouts\Laravel\Models\Payout;
use OmarRaafat\PaymobPayouts\Laravel\PaymobPayoutsServiceProvider;
use OmarRaafat\PaymobPayouts\Status;

/** Upgrading an installation that already ran the create migration and holds data. */
class ActiveReferenceMigrationTest extends TestCase
{
    /** @var string */
    private $table;

    protected function getPackageProviders($app)
    {
        return [PaymobPayoutsServiceProvider::class];
    }

    protected function getEnvironmentSetUp($app)
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $app['config']->set('cache.default', 'array');
    }

    protected function setUp(): void
    {
        parent::setUp();
        // Only the original migration: this is the state of an installation before the upgrade.
        require_once __DIR__ . '/../../database/migrations/2026_01_01_000000_create_paymob_payouts_table.php';
        require_once __DIR__ . '/../../database/migrations/2026_12_06_000000_add_active_reference_to_paymob_payouts_table.php';
        (new \CreatePaymobPayoutsTable())->up();
        $this->table = config('paymob-payouts.table', 'paymob_payouts');
    }

    private function insert(string $reference, string $status, string $clientReferenceId, array $extra = []): int
    {
        return (int) DB::table($this->table)->insertGetId([
            'reference' => $reference, 'client_reference_id' => $clientReferenceId, 'issuer' => 'vodafone',
            'destination' => '01001234567', 'amount' => 10, 'status' => $status,
            'created_at' => now(), 'updated_at' => now(),
        ] + $extra);
    }

    private function guardOf(int $id): ?string
    {
        return DB::table($this->table)->where('id', $id)->value('active_reference');
    }

    public function test_the_migration_guards_existing_rows_and_survives_duplicate_references(): void
    {
        $olderDuplicate = $this->insert('legacy-1', Payout::SENDING, 'c-1');
        $newerDuplicate = $this->insert('legacy-1', Payout::SENDING, 'c-2');
        $successful = $this->insert('legacy-2', Status::SUCCESSFUL, 'c-3');
        $failed = $this->insert('legacy-3', Status::FAILED, 'c-4');

        Log::spy();
        (new \AddActiveReferenceToPaymobPayoutsTable())->up();
        Log::shouldHaveReceived('warning')->once();

        $this->assertSame(4, DB::table($this->table)->count());
        $this->assertSame(Payout::SENDING, DB::table($this->table)->where('id', $olderDuplicate)->value('status'), 'status is never rewritten');
        $this->assertNull($this->guardOf($olderDuplicate));
        $this->assertSame('legacy-1', $this->guardOf($newerDuplicate));
        $this->assertSame('legacy-2', $this->guardOf($successful));
        $this->assertNull($this->guardOf($failed));

        try {
            $this->insert('legacy-1', Payout::SENDING, 'c-5', ['active_reference' => 'legacy-1']);
            $this->fail('Expected QueryException');
        } catch (QueryException $e) {
            $this->assertStringContainsString('active_reference', $e->getMessage());
        }

        $this->insert('legacy-3', Payout::SENDING, 'c-6', ['active_reference' => 'legacy-3']);
        $this->assertSame(2, DB::table($this->table)->where('reference', 'legacy-3')->count());
    }

    public function test_the_migration_is_idempotent_and_reversible(): void
    {
        $this->insert('ref-1', Status::SUCCESSFUL, 'c-1');

        $migration = new \AddActiveReferenceToPaymobPayoutsTable();
        $migration->up();
        $migration->up(); // already applied: returns early
        $this->assertTrue(Schema::hasColumn($this->table, 'active_reference'));

        $sqlite = DB::connection()->getPdo()->query('select sqlite_version()')->fetchColumn();
        if (!class_exists('Doctrine\DBAL\Schema\Table') && version_compare($sqlite, '3.35.0', '<')) {
            // Old SQLite without doctrine/dbal cannot drop a column: down() must refuse before
            // changing anything, so the guard stays fully in place.
            try {
                $migration->down();
                $this->fail('Expected RuntimeException');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('Nothing was changed', $e->getMessage());
            }
            $this->expectException(QueryException::class);
            $this->insert('ref-1', Payout::SENDING, 'c-2', ['active_reference' => 'ref-1']);

            return;
        }

        $migration->down();
        $migration->down(); // already reverted: returns early
        $this->assertFalse(Schema::hasColumn($this->table, 'active_reference'));

        // Without the guard the database accepts a second active row again, as before the upgrade.
        $this->insert('ref-1', Payout::SENDING, 'c-2');
        $this->assertSame(2, DB::table($this->table)->where('reference', 'ref-1')->count());
    }

    public function test_the_migration_does_nothing_without_the_table(): void
    {
        Schema::drop($this->table);

        (new \AddActiveReferenceToPaymobPayoutsTable())->up();
        (new \AddActiveReferenceToPaymobPayoutsTable())->down();

        $this->assertFalse(Schema::hasTable($this->table));
    }
}
