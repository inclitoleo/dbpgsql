<?php

declare(strict_types=1);

namespace Inclitoleo\Pgsql\Tests\Laravel;

use Illuminate\Support\Facades\DB;
use Inclitoleo\Pgsql\Connection\ConnectionConfig;
use Inclitoleo\Pgsql\Database;
use Inclitoleo\Pgsql\Laravel\Pgsql;
use Inclitoleo\Pgsql\Laravel\PgsqlServiceProvider;
use Inclitoleo\Pgsql\Tests\TestDatabase;
use Orchestra\Testbench\TestCase;

final class LaravelTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        TestDatabase::reset(app(Database::class));
    }

    protected function getPackageProviders($app): array
    {
        return [PgsqlServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $config = ConnectionConfig::fromDsn(TestDatabase::url());
        $app['config']->set('database.connections.pgsql', [
            'driver' => 'pgsql', 'host' => $config->host, 'port' => $config->port, 'database' => $config->database,
            'username' => $config->username, 'password' => $config->password, 'charset' => 'utf8', 'prefix' => '',
        ]);
    }

    public function testSharesConnectionAndTransactionsWithLaravel(): void
    {
        self::assertSame(DB::connection('pgsql')->getPdo(), Pgsql::pdo());

        DB::connection('pgsql')->beginTransaction();
        Pgsql::table('account')->insert(['name' => 'lost']);
        DB::connection('pgsql')->rollBack();
        self::assertSame(0, Pgsql::table('account')->count());

        $committed = false;
        Pgsql::transaction(function (Database $db) use (&$committed): void {
            DB::connection('pgsql')->afterCommit(static function () use (&$committed): void {
                $committed = true;
            });
            DB::connection('pgsql')->transaction(static fn () => DB::connection('pgsql')->table('account')->insert(['name' => 'eloquent']));
            $db->transaction(static fn (Database $db) => $db->table('account')->insert(['name' => 'dbpgsql']));
            self::assertFalse($committed);
        });
        self::assertTrue($committed);
        self::assertSame(['eloquent', 'dbpgsql'], Pgsql::table('account')->orderBy('id')->pluck('name'));
    }

    public function testQueriesReachLaravelListenersAndSurviveReconnection(): void
    {
        $queries = [];
        DB::connection('pgsql')->listen(static function ($event) use (&$queries): void {
            $queries[] = [$event->sql, $event->bindings];
        });
        app(Database::class)->table('account')->find(7);
        self::assertSame([['SELECT * FROM "account" WHERE "id" = ? LIMIT 1', [7]]], $queries);

        DB::purge('pgsql');
        self::assertSame(1, app(Database::class)->scalar('SELECT 1'));
    }
}
