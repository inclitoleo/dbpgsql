<?php

declare(strict_types=1);

return [
    // Name of a "pgsql" connection in config/database.php. It is shared, not duplicated.
    'connection' => env('DBPGSQL_CONNECTION', 'pgsql'),

    // Puts the driver message (SQL and values) in exception messages. Keep it off in production.
    'debug' => (bool) env('DBPGSQL_DEBUG', false),
];
