<?php

declare(strict_types=1);

namespace Inclitoleo\Pgsql\Exception;

use RuntimeException;
use Throwable;

/**
 * Base type of every failure raised by the library.
 *
 * - getMessage(): never contains SQL, values or credentials (unless debug is on)
 * - getDetail():  full driver text, for your logs only
 * - toJson():     {"code":N}, for the client
 */
class PgsqlException extends RuntimeException
{
    private readonly string $detail;

    public function __construct(
        string $message,
        private readonly int $publicCode = ErrorCode::FAIL,
        ?string $detail = null,
        bool $debug = false,
        ?Throwable $previous = null,
    ) {
        $this->detail = $detail ?? $message;
        parent::__construct($debug ? $this->detail : $message, 0, $previous);
    }

    public function publicCode(): int
    {
        return $this->publicCode;
    }

    public function getDetail(): string
    {
        return $this->detail;
    }

    public function toJson(): string
    {
        return ErrorCode::json($this->publicCode);
    }
}
