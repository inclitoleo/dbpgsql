<?php

declare(strict_types=1);

namespace Inclitoleo\Pgsql\Exception;

/**
 * SQLSTATE class 23: unique, foreign key, not null, check or exclusion constraint.
 */
class ConstraintViolationException extends QueryException
{
    public function isUnique(): bool
    {
        return $this->getSqlState() === '23505';
    }

    public function isForeignKey(): bool
    {
        return $this->getSqlState() === '23503';
    }

    public function isNotNull(): bool
    {
        return $this->getSqlState() === '23502';
    }

    public function isCheck(): bool
    {
        return $this->getSqlState() === '23514';
    }

    /**
     * Constraint name, e.g. "account_email_key". Null for NOT NULL violations.
     */
    public function getConstraint(): ?string
    {
        // Only the first line comes from the server's own message; DETAIL holds user data.
        $line = strtok((string) $this->getPrevious()?->getMessage(), "\n");

        return preg_match('/constraint "([^"]+)"[^"]*$/', (string) $line, $m) === 1 ? $m[1] : null;
    }
}
