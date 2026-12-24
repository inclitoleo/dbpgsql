<?php

declare(strict_types=1);

namespace Inclitoleo\Pgsql\Connection;

/**
 * Lets a framework own the transaction, so both sides agree on the nesting level.
 * Every method must support nesting.
 */
interface TransactionManager
{
    public function begin(): void;

    public function commit(): void;

    public function rollBack(): void;
}
