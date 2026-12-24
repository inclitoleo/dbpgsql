<?php

declare(strict_types=1);

namespace Inclitoleo\Pgsql\Laravel;

use Closure;
use Illuminate\Database\Connection;
use Inclitoleo\Pgsql\Connection\TransactionManager;

/**
 * Delegates to Laravel, so DB::transaction(), Eloquent and afterCommit() see the same transaction.
 */
final class LaravelTransactionManager implements TransactionManager
{
    /**
     * @param Closure(): Connection $connection
     */
    public function __construct(private readonly Closure $connection)
    {
    }

    public function begin(): void
    {
        ($this->connection)()->beginTransaction();
    }

    public function commit(): void
    {
        ($this->connection)()->commit();
    }

    public function rollBack(): void
    {
        ($this->connection)()->rollBack();
    }
}
