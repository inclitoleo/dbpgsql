<?php

declare(strict_types=1);

namespace Inclitoleo\Pgsql\Exception;

/**
 * Public, HTTP-like codes that are safe to return to a client.
 */
final class ErrorCode
{
    public const OK = 200;
    public const FORBIDDEN = 403;
    public const NOT_FOUND = 404;
    public const CONFLICT = 409;
    public const UNPROCESSABLE = 422;
    public const FAIL = 500;

    public static function json(int $code): string
    {
        return '{"code":' . $code . '}';
    }

    public static function ok(): string
    {
        return self::json(self::OK);
    }

    public static function fromSqlState(?string $sqlState): int
    {
        return match (true) {
            $sqlState === null => self::FAIL,
            $sqlState === '42501', str_starts_with($sqlState, '28') => self::FORBIDDEN,
            $sqlState === '42P01', $sqlState === '42703' => self::NOT_FOUND,
            in_array($sqlState, ['23503', '23505', '23P01'], true) => self::CONFLICT,
            in_array($sqlState, ['23502', '23514'], true) => self::UNPROCESSABLE,
            default => self::FAIL,
        };
    }
}
