<?php

declare(strict_types=1);

namespace Inclitoleo\Pgsql\Exception;

use PDOException;

class QueryException extends PgsqlException
{
    /**
     * @param array<int|string, mixed> $bindings
     */
    final public function __construct(
        private readonly string $sql,
        private readonly array $bindings,
        private readonly ?string $sqlState,
        PDOException $previous,
        bool $debug = false,
    ) {
        parent::__construct(
            'Database query failed' . ($sqlState !== null ? ' [SQLSTATE ' . $sqlState . '].' : '.'),
            ErrorCode::fromSqlState($sqlState),
            'Database query failed: ' . $previous->getMessage(),
            $debug,
            $previous,
        );
    }

    /**
     * @param array<int|string, mixed> $bindings
     */
    public static function fromPdo(PDOException $e, string $sql, array $bindings, bool $debug = false): self
    {
        $state = $e->errorInfo[0] ?? null;
        if (!is_string($state) || $state === '') {
            $state = preg_match('/^[0-9A-Z]{5}$/', (string) $e->getCode()) === 1 ? (string) $e->getCode() : null;
        }
        $class = $state !== null && str_starts_with($state, '23')
            ? ConstraintViolationException::class
            : self::class;

        return new $class($sql, $bindings, $state, $e, $debug);
    }

    public function getSql(): string
    {
        return $this->sql;
    }

    /**
     * @return array<int|string, mixed>
     */
    public function getBindings(): array
    {
        return $this->bindings;
    }

    public function getSqlState(): ?string
    {
        return $this->sqlState;
    }

    /**
     * Serialization failure or deadlock: running the whole transaction again may succeed.
     */
    public function isRetryable(): bool
    {
        return in_array($this->sqlState, ['40001', '40P01'], true);
    }
}
