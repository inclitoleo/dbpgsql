<?php

declare(strict_types=1);

namespace Inclitoleo\Pgsql\Connection;

use Inclitoleo\Pgsql\Exception\ConfigurationException;
use Inclitoleo\Pgsql\Exception\ConnectionException;
use Inclitoleo\Pgsql\Query\Identifier;
use PDO;
use PDOException;

final class PdoFactory
{
    public static function connect(ConnectionConfig $config): PDO
    {
        $dsn = self::dsn($config);

        try {
            $pdo = new PDO($dsn, $config->username, $config->password, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_PERSISTENT => $config->persistent,
            ]);

            $session = [];
            if ($config->searchPath !== []) {
                $session['search_path'] = implode(', ', array_map(Identifier::simple(...), $config->searchPath));
            }
            if ($config->timezone !== null) {
                $session['TimeZone'] = $config->timezone;
            }
            foreach ($session as $name => $value) {
                $pdo->prepare('SELECT set_config(?, ?, false)')->execute([$name, $value]);
            }

            return $pdo;
        } catch (PDOException $e) {
            throw ConnectionException::fromPdo($e, $config->debug);
        }
    }

    public static function dsn(ConnectionConfig $config): string
    {
        $parts = [
            'host' => $config->host,
            'port' => $config->port,
            'dbname' => $config->database,
            'client_encoding' => $config->charset,
        ] + $config->options;

        $dsn = [];
        foreach ($parts as $key => $value) {
            $value = (string) $value;
            // PDO turns every ";" into a separator, even inside quotes.
            if (strpbrk($value, ";\0") !== false) {
                throw new ConfigurationException('Connection option "' . $key . '" contains an invalid character.');
            }
            // Quoting stops a value such as "app sslmode=disable" from adding options.
            $dsn[] = $key . "='" . addcslashes($value, "'\\") . "'";
        }

        return 'pgsql:' . implode(' ', $dsn);
    }
}
