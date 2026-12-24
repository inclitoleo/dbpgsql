<?php

declare(strict_types=1);

namespace Inclitoleo\Pgsql\Exception;

use PDOException;

class ConnectionException extends PgsqlException
{
    public static function fromPdo(PDOException $e, bool $debug = false): self
    {
        // Before PHP 8.2 the PDO stack trace carries the plain password, so it is not chained.
        return new self(
            'Could not connect to PostgreSQL.',
            ErrorCode::FAIL,
            'Could not connect to PostgreSQL: ' . $e->getMessage(),
            $debug,
            PHP_VERSION_ID >= 80200 ? $e : null,
        );
    }
}
