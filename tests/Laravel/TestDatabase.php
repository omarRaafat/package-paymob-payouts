<?php

namespace OmarRaafat\PaymobPayouts\Tests\Laravel;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The database the Laravel tests run on. SQLite by default; CI also runs them on MySQL and
 * PostgreSQL, because the duplicate-payout guard depends on how the database enforces a unique
 * index inside a transaction:
 *
 *   TEST_DB=mysql|pgsql TEST_DB_HOST=127.0.0.1 TEST_DB_PORT=3306 TEST_DB_DATABASE=paymob_payouts \
 *   TEST_DB_USERNAME=root TEST_DB_PASSWORD=root vendor/bin/phpunit
 */
final class TestDatabase
{
    public static function driver(): string
    {
        return getenv('TEST_DB') ?: 'sqlite';
    }

    /** Connection config; $sqliteDatabase is used only on SQLite (":memory:" or a file). */
    public static function connection(string $sqliteDatabase = ':memory:'): array
    {
        $driver = self::driver();
        if ($driver === 'sqlite') {
            return ['driver' => 'sqlite', 'database' => $sqliteDatabase, 'prefix' => ''];
        }

        $config = [
            'driver' => $driver,
            'host' => getenv('TEST_DB_HOST') ?: '127.0.0.1',
            'port' => getenv('TEST_DB_PORT') ?: ($driver === 'mysql' ? '3306' : '5432'),
            'database' => getenv('TEST_DB_DATABASE') ?: 'paymob_payouts',
            'username' => getenv('TEST_DB_USERNAME') ?: ($driver === 'mysql' ? 'root' : 'postgres'),
            'password' => (string) getenv('TEST_DB_PASSWORD'),
            'prefix' => '',
        ];

        return $driver === 'mysql'
            ? $config + ['charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'strict' => true, 'engine' => null]
            : $config + ['charset' => 'utf8', 'schema' => 'public', 'sslmode' => 'prefer'];
    }

    /** MySQL and PostgreSQL keep tables between tests; SQLite in memory starts empty anyway. */
    public static function dropPayoutsTable(): void
    {
        Schema::dropIfExists(config('paymob-payouts.table', 'paymob_payouts'));
    }

    /** SQLite older than 3.35 without doctrine/dbal cannot drop a column: the migrations refuse to roll back there. */
    public static function cannotDropColumns(): bool
    {
        if (DB::connection()->getDriverName() !== 'sqlite' || class_exists('Doctrine\DBAL\Schema\Table')) {
            return false;
        }
        $version = DB::connection()->getPdo()->query('select sqlite_version()')->fetchColumn();

        return version_compare($version, '3.35.0', '<');
    }
}
