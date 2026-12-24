<?php

declare(strict_types=1);

namespace Inclitoleo\Pgsql\Laravel;

use Illuminate\Support\Facades\Facade;
use Inclitoleo\Pgsql\Database;

/**
 * @mixin Database
 */
final class Pgsql extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return Database::class;
    }
}
