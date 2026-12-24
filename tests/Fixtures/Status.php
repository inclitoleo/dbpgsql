<?php

declare(strict_types=1);

namespace Inclitoleo\Pgsql\Tests\Fixtures;

enum Status: string
{
    case Active = 'active';
    case Blocked = 'blocked';
}
