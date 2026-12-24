<?php

declare(strict_types=1);

namespace Inclitoleo\Pgsql\Query;

final class Page
{
    public readonly int $lastPage;

    /**
     * @param list<object> $items
     */
    public function __construct(
        public readonly array $items,
        public readonly int $total,
        public readonly int $perPage,
        public readonly int $currentPage,
    ) {
        $this->lastPage = max(1, (int) ceil($total / $perPage));
    }

    public function hasMore(): bool
    {
        return $this->currentPage < $this->lastPage;
    }
}
