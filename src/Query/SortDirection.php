<?php

declare(strict_types=1);

namespace Inclitoleo\Pgsql\Query;

enum SortDirection: string
{
    case ASC = 'ASC';
    case DESC = 'DESC';
}
