<?php

declare(strict_types=1);

namespace Inclitoleo\Pgsql\Query;

/**
 * SQL used exactly as written. Never put user input in it: pass it through the bindings.
 */
final class Raw
{
    /**
     * @param list<mixed> $bindings
     */
    public function __construct(
        public readonly string $sql,
        public readonly array $bindings = [],
    ) {
    }
}
