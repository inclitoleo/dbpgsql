<?php

declare(strict_types=1);

namespace Inclitoleo\Pgsql\Tests\Fixtures;

use DateTimeImmutable;

final class Account
{
    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        public readonly int $id,
        public readonly string $email,
        public readonly Status $status,
        public readonly float $balance,
        public readonly array $data,
        public readonly DateTimeImmutable $createdAt,
        public readonly string $extra = 'default',
    ) {
    }
}
