<?php

declare(strict_types=1);

namespace Inclitoleo\Pgsql\Laravel;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Support\ServiceProvider;
use Inclitoleo\Pgsql\Database;
use PDO;

final class PgsqlServiceProvider extends ServiceProvider
{
    private const CONFIG = __DIR__ . '/../../config/dbpgsql.php';

    public function register(): void
    {
        $this->mergeConfigFrom(self::CONFIG, 'dbpgsql');

        $this->app->singleton(Database::class, static function (Application $app): Database {
            $config = $app->make('config');
            $manager = $app->make('db');
            $name = (string) $config->get('dbpgsql.connection');
            // Resolved on every use, because Laravel may reconnect (queues, Octane).
            $connection = static fn (): Connection => $manager->connection($name);

            return Database::fromPdo(
                static fn (): PDO => $connection()->getPdo(),
                new LaravelTransactionManager($connection),
                (bool) $config->get('dbpgsql.debug'),
            )->listen(static function (string $sql, array $bindings, float $milliseconds) use ($connection): void {
                // Makes the queries visible to DB::listen(), Telescope and Debugbar.
                $connection()->logQuery($sql, $bindings, $milliseconds);
            });
        });
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([self::CONFIG => $this->app->configPath('dbpgsql.php')], 'dbpgsql-config');
        }
    }
}
