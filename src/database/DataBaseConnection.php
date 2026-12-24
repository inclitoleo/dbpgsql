<?php

declare(strict_types=1);

namespace Inclitoleo\Pgsql\database;

use Inclitoleo\Pgsql\Connection\ConnectionConfig;

/**
 * Reads the INCLITO* constants used by v1.
 *
 * @author LeoCosta (Inclitoleo) <inclitoleo@yandex.com>
 * @deprecated Use Inclitoleo\Pgsql\Database::connect() instead.
 */
class DataBaseConnection
{
    /**
     * Returns the connection data
     * @return object
     */
    protected function Conn()
    {
        $constant = static fn (string $name, mixed $default = ''): mixed => defined($name) ? constant($name) : $default;

        return (object) [
            'driver' => $constant('INCLITODRIVER', 'pgsql'),
            'host' => $constant('INCLITOHOST'),
            'port' => $constant('INCLITOPORT', 5432),
            'username' => $constant('INCLITOUSER'),
            'password' => $constant('INCLITOPWD'),
            'database' => $constant('INCLITODBNAME'),
        ];
    }

    protected function connectionConfig(): ConnectionConfig
    {
        $conn = $this->Conn();

        return new ConnectionConfig(
            host: (string) $conn->host,
            port: (int) $conn->port,
            database: (string) $conn->database,
            username: (string) $conn->username,
            password: (string) $conn->password,
            persistent: true,
        );
    }
}
