<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When a payout entered the "unknown" status, so the people chasing stuck payouts with Paymob
 * can see how long each one has been unknown. Set by PayoutManager, cleared when the row leaves
 * "unknown". `updated_at` cannot be used for this: every reconcile run refreshes it.
 */
class AddUnknownSinceToPaymobPayoutsTable extends Migration
{
    public function up()
    {
        $table = config('paymob-payouts.table', 'paymob_payouts');

        if (!Schema::hasTable($table) || Schema::hasColumn($table, 'unknown_since')) {
            return;
        }

        // No backfill on purpose: for existing rows NULL means "not recorded" (the time they became
        // unknown was never stored). The reconcile command falls back to created_at for those and
        // marks the age as approximate.
        Schema::table($table, function (Blueprint $t) {
            $t->timestamp('unknown_since')->nullable()->after('last_checked_at');
        });
    }

    public function down()
    {
        $table = config('paymob-payouts.table', 'paymob_payouts');

        if (!Schema::hasTable($table) || !Schema::hasColumn($table, 'unknown_since')) {
            return;
        }

        // Laravel 8 - 10 need doctrine/dbal to drop a column on SQLite; SQLite 3.35+ can do it natively.
        // Checked before anything changes.
        $nativeSqliteDrop = DB::connection()->getDriverName() === 'sqlite' && !class_exists('Doctrine\DBAL\Schema\Table');
        if ($nativeSqliteDrop) {
            $version = DB::connection()->getPdo()->query('select sqlite_version()')->fetchColumn();
            if (version_compare($version, '3.35.0', '<')) {
                throw new RuntimeException('Rolling back unknown_since on SQLite ' . $version
                    . ' needs doctrine/dbal or SQLite 3.35+. Nothing was changed.');
            }

            DB::statement('ALTER TABLE ' . DB::getQueryGrammar()->wrapTable($table) . ' DROP COLUMN "unknown_since"');

            return;
        }

        Schema::table($table, function (Blueprint $t) {
            $t->dropColumn('unknown_since');
        });
    }
}
