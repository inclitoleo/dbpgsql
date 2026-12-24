<?php

declare(strict_types=1);

namespace Inclitoleo\Pgsql\Connection;

use Closure;
use PDO;

/**
 * Real transaction on the first level, savepoints below it. Also nests correctly
 * inside a transaction somebody else opened on the same PDO.
 */
final class PdoTransactionManager implements TransactionManager
{
    /** @var list<string|null> savepoint names; null marks the real transaction */
    private array $levels = [];

    /**
     * @param Closure(): PDO $pdo
     */
    public function __construct(private readonly Closure $pdo)
    {
    }

    public function begin(): void
    {
        $pdo = ($this->pdo)();
        if (!$pdo->inTransaction()) {
            $pdo->beginTransaction();
            $this->levels = [null];

            return;
        }
        $savepoint = 'dbpgsql_' . (count($this->levels) + 1);
        $pdo->exec('SAVEPOINT ' . $savepoint);
        $this->levels[] = $savepoint;
    }

    public function commit(): void
    {
        $savepoint = array_pop($this->levels);
        $pdo = ($this->pdo)();
        $savepoint === null ? $pdo->commit() : $pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
    }

    public function rollBack(): void
    {
        $savepoint = array_pop($this->levels);
        $pdo = ($this->pdo)();
        if (!$pdo->inTransaction()) {
            return; // a failed COMMIT already ended it
        }
        $savepoint === null ? $pdo->rollBack() : $pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
    }
}
