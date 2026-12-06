<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use OmarRaafat\PaymobPayouts\Laravel\Models\Payout;

/**
 * Database-level guard against paying the same reference twice.
 *
 * `active_reference` holds the reference while a payout is successful, pending, unknown or
 * being sent, and NULL once it failed. A unique index on it lets a reference have any number
 * of failed rows but only one active row, even when the cache lock in PayoutManager is not
 * shared between servers. A plain unique index on `reference` would block retries after a
 * failure, so it is not used.
 */
class AddActiveReferenceToPaymobPayoutsTable extends Migration
{
    public function up()
    {
        $table = config('paymob-payouts.table', 'paymob_payouts');

        if (!Schema::hasTable($table) || Schema::hasColumn($table, 'active_reference')) {
            return;
        }

        // 191 chars: with utf8mb4 that is 764 bytes, under the 767-byte index limit of older MySQL.
        Schema::table($table, function (Blueprint $t) {
            $t->string('active_reference', 191)->nullable()->after('reference');
        });

        // Query builder, not Eloquent: no model events fire during the backfill.
        DB::table($table)->whereIn('status', Payout::ACTIVE)->update(['active_reference' => DB::raw('reference')]);

        // Existing data may already hold two active rows for one reference. Guard only the newest
        // so the index can be created, and never touch `status`: that money may already have left.
        $duplicates = DB::table($table)
            ->select('reference')
            ->whereIn('status', Payout::ACTIVE)
            ->groupBy('reference')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('reference')
            ->all();

        foreach ($duplicates as $reference) {
            $keep = DB::table($table)->where('reference', $reference)->whereIn('status', Payout::ACTIVE)->max('id');

            DB::table($table)
                ->where('reference', $reference)
                ->whereIn('status', Payout::ACTIVE)
                ->where('id', '<>', $keep)
                ->update(['active_reference' => null]);
        }

        if ($duplicates) {
            Log::warning('paymob-payouts: these references have more than one active payout. Only the newest row is '
                . 'guarded against resending. Check each one in the Paymob dashboard and settle the others with '
                . 'PayoutManager::markFailed() or markSuccessful().', ['references' => $duplicates]);
        }

        // Separate call: a column and its unique index in one ALTER does not create the index on SQLite.
        Schema::table($table, function (Blueprint $t) use ($table) {
            $t->unique('active_reference', $table . '_active_reference_unique');
        });
    }

    public function down()
    {
        $table = config('paymob-payouts.table', 'paymob_payouts');

        if (!Schema::hasTable($table) || !Schema::hasColumn($table, 'active_reference')) {
            return;
        }

        // Laravel 8 - 10 need doctrine/dbal to drop a column on SQLite; SQLite 3.35+ can do it natively.
        // Checked before anything changes, so the guard is never left half removed.
        $nativeSqliteDrop = DB::connection()->getDriverName() === 'sqlite' && !class_exists('Doctrine\DBAL\Schema\Table');
        if ($nativeSqliteDrop) {
            $version = DB::connection()->getPdo()->query('select sqlite_version()')->fetchColumn();
            if (version_compare($version, '3.35.0', '<')) {
                throw new RuntimeException('Rolling back active_reference on SQLite ' . $version
                    . ' needs doctrine/dbal or SQLite 3.35+. Nothing was changed.');
            }
        }

        Schema::table($table, function (Blueprint $t) use ($table) {
            $t->dropUnique($table . '_active_reference_unique');
        });

        if ($nativeSqliteDrop) {
            DB::statement('ALTER TABLE ' . DB::getQueryGrammar()->wrapTable($table) . ' DROP COLUMN "active_reference"');

            return;
        }

        Schema::table($table, function (Blueprint $t) {
            $t->dropColumn('active_reference');
        });
    }
}
