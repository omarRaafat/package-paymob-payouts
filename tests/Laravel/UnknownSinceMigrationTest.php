<?php

namespace OmarRaafat\PaymobPayouts\Tests\Laravel;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase;
use OmarRaafat\PaymobPayouts\Laravel\Models\Payout;
use OmarRaafat\PaymobPayouts\Laravel\PaymobPayoutsServiceProvider;
use OmarRaafat\PaymobPayouts\Status;

/** Upgrading an installation that already holds payouts. */
class UnknownSinceMigrationTest extends TestCase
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
        // The state of an installation on 1.0.4, before the upgrade.
        require_once __DIR__ . '/../../database/migrations/2026_01_01_000000_create_paymob_payouts_table.php';
        require_once __DIR__ . '/../../database/migrations/2026_12_06_000000_add_active_reference_to_paymob_payouts_table.php';
        require_once __DIR__ . '/../../database/migrations/2026_12_07_000000_add_unknown_since_to_paymob_payouts_table.php';
        (new \CreatePaymobPayoutsTable())->up();
        (new \AddActiveReferenceToPaymobPayoutsTable())->up();
        $this->table = config('paymob-payouts.table', 'paymob_payouts');
    }

    private function insert(string $reference, string $status): int
    {
        return (int) DB::table($this->table)->insertGetId([
            'reference' => $reference, 'client_reference_id' => 'c-' . $reference, 'issuer' => 'vodafone',
            'destination' => '01001234567', 'amount' => 10, 'status' => $status,
            'created_at' => now()->subDay(), 'updated_at' => now()->subDay(),
        ]);
    }

    public function test_the_migration_adds_an_empty_column_and_leaves_existing_rows_alone(): void
    {
        $statuses = [Status::UNKNOWN, Status::PENDING, Status::SUCCESSFUL, Status::FAILED, Payout::SENDING];
        foreach ($statuses as $status) {
            $this->insert('ref-' . $status, $status);
        }
        $before = DB::table($this->table)->orderBy('id')->get(['id', 'status', 'updated_at', 'active_reference'])->toArray();

        $migration = new \AddUnknownSinceToPaymobPayoutsTable();
        $migration->up();
        $migration->up(); // already applied: returns early

        $this->assertTrue(Schema::hasColumn($this->table, 'unknown_since'));
        $this->assertSame(0, DB::table($this->table)->whereNotNull('unknown_since')->count(), 'no backfill');
        $this->assertEquals($before, DB::table($this->table)->orderBy('id')->get(['id', 'status', 'updated_at', 'active_reference'])->toArray());

        // Nullable: a new row without it is accepted.
        $id = $this->insert('ref-new', Status::UNKNOWN);
        $this->assertNull(DB::table($this->table)->where('id', $id)->value('unknown_since'));
    }

    public function test_the_migration_is_reversible(): void
    {
        $this->insert('ref-1', Status::UNKNOWN);
        $migration = new \AddUnknownSinceToPaymobPayoutsTable();
        $migration->up();

        $sqlite = DB::connection()->getPdo()->query('select sqlite_version()')->fetchColumn();
        if (!class_exists('Doctrine\DBAL\Schema\Table') && version_compare($sqlite, '3.35.0', '<')) {
            // Old SQLite without doctrine/dbal cannot drop a column: down() refuses before changing anything.
            try {
                $migration->down();
                $this->fail('Expected RuntimeException');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('Nothing was changed', $e->getMessage());
            }
            $this->assertTrue(Schema::hasColumn($this->table, 'unknown_since'));

            return;
        }

        $migration->down();
        $migration->down(); // already reverted: returns early
        $this->assertFalse(Schema::hasColumn($this->table, 'unknown_since'));
        $this->assertSame(1, DB::table($this->table)->count());

        $migration->up();
        $this->assertTrue(Schema::hasColumn($this->table, 'unknown_since'));
    }

    public function test_the_migration_does_nothing_without_the_table(): void
    {
        Schema::drop($this->table);

        (new \AddUnknownSinceToPaymobPayoutsTable())->up();
        (new \AddUnknownSinceToPaymobPayoutsTable())->down();

        $this->assertFalse(Schema::hasTable($this->table));
    }
}
