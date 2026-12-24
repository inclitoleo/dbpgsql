<?php

declare(strict_types=1);

namespace Inclitoleo\Pgsql\Exception;

class NotFoundException extends PgsqlException
{
    public function __construct(string $message = 'Record not found.')
    {
        parent::__construct($message, ErrorCode::NOT_FOUND);
    }
}
