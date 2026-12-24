<?php

declare(strict_types=1);

namespace Inclitoleo\Pgsql\Exception;

/**
 * A table, column, operator or sort direction was rejected before reaching the database.
 */
class InvalidIdentifierException extends PgsqlException
{
    public function __construct(string $message, private readonly string $identifier = '')
    {
        parent::__construct($message, ErrorCode::FORBIDDEN);
    }

    public function getIdentifier(): string
    {
        return $this->identifier;
    }
}
