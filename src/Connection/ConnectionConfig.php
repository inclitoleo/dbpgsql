<?php

declare(strict_types=1);

namespace Inclitoleo\Pgsql\Connection;

use Inclitoleo\Pgsql\Exception\ConfigurationException;
use SensitiveParameter;

final class ConnectionConfig
{
    /** libpq settings accepted from URLs and framework arrays. */
    private const LIBPQ_OPTIONS = [
        'sslmode', 'sslrootcert', 'sslcert', 'sslkey', 'sslcrl', 'channel_binding',
        'connect_timeout', 'application_name', 'target_session_attrs', 'options',
    ];

    /**
     * @param array<string, string|int> $options libpq options: sslmode, sslrootcert, application_name...
     * @param list<string> $searchPath
     */
    public function __construct(
        public readonly string $host = '127.0.0.1',
        public readonly int $port = 5432,
        public readonly string $database = '',
        public readonly string $username = '',
        #[SensitiveParameter]
        public readonly string $password = '',
        public readonly array $options = [],
        public readonly string $charset = 'utf8',
        public readonly array $searchPath = [],
        public readonly ?string $timezone = null,
        public readonly bool $persistent = false,
        public readonly bool $debug = false,
    ) {
        if ($host === '') {
            throw new ConfigurationException('Connection host must not be empty.');
        }
        if ($database === '') {
            throw new ConfigurationException('Connection database must not be empty.');
        }
        if ($port < 1 || $port > 65535) {
            throw new ConfigurationException('Connection port must be between 1 and 65535.');
        }
        foreach (array_keys($options) as $option) {
            if (!in_array($option, self::LIBPQ_OPTIONS, true)) {
                throw new ConfigurationException('Unknown connection option: ' . $option);
            }
        }
    }

    /**
     * Accepts the arrays used by Laravel, CakePHP, Doctrine/Symfony, CodeIgniter and Yii.
     *
     * @param array<array-key, mixed> $config
     */
    public static function fromArray(#[SensitiveParameter] array $config): self
    {
        $url = $config['url'] ?? $config['dsn'] ?? $config['DSN'] ?? null;
        if (is_string($url) && $url !== '') {
            // Keys the URL does not define (username, search_path...) come from the array.
            $config = self::parseDsn($url) + $config;
        }

        $first = static function (string ...$keys) use ($config): mixed {
            foreach ($keys as $key) {
                if (isset($config[$key]) && $config[$key] !== '') {
                    return $config[$key];
                }
            }

            return null;
        };

        $options = [];
        foreach (self::LIBPQ_OPTIONS as $name) {
            // "options" is an array of PDO attributes in Laravel; only the libpq string form is ours.
            if (isset($config[$name]) && is_scalar($config[$name]) && (string) $config[$name] !== '') {
                $options[$name] = (string) $config[$name];
            }
        }

        $searchPath = $first('search_path', 'schema') ?? [];
        if (is_string($searchPath)) {
            $searchPath = preg_split('/[\s,"\']+/', $searchPath, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }

        return new self(
            host: (string) ($first('host', 'hostname') ?? '127.0.0.1'),
            port: (int) ($first('port') ?? 5432),
            database: (string) $first('database', 'dbname'),
            username: (string) $first('username', 'user'),
            password: (string) $first('password'),
            options: $options,
            charset: (string) ($first('charset', 'encoding') ?? 'utf8'),
            searchPath: array_values((array) $searchPath),
            timezone: $first('timezone'),
            persistent: (bool) $first('persistent', 'pConnect'),
            debug: (bool) $first('debug'),
        );
    }

    /**
     * Accepts a URL (`postgresql://user:pass@host:5432/db?sslmode=require`)
     * or a PDO DSN (`pgsql:host=127.0.0.1;port=5432;dbname=app`).
     */
    public static function fromDsn(
        #[SensitiveParameter]
        string $dsn,
        string $username = '',
        #[SensitiveParameter]
        string $password = '',
        bool $debug = false,
    ): self {
        return self::fromArray([
            'url' => $dsn,
            'username' => $username,
            'password' => $password,
            'debug' => $debug,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['password' => '***'] + get_object_vars($this);
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function parseDsn(#[SensitiveParameter] string $dsn): array
    {
        $dsn = trim($dsn);

        if (preg_match('#^(postgres|postgresql|pgsql|pdo[-_]pgsql)://#i', $dsn) === 1) {
            $parts = parse_url($dsn);
            if ($parts === false || !isset($parts['host'])) {
                throw new ConfigurationException('Invalid connection URL.');
            }
            parse_str($parts['query'] ?? '', $query);

            return array_filter([
                'host' => trim(rawurldecode($parts['host']), '[]'),
                'port' => $parts['port'] ?? null,
                'database' => rawurldecode(ltrim($parts['path'] ?? '', '/')),
                'username' => rawurldecode($parts['user'] ?? ''),
                'password' => rawurldecode($parts['pass'] ?? ''),
            ], static fn (mixed $v): bool => $v !== null && $v !== '') + $query;
        }

        if (preg_match('/^pgsql:/i', $dsn) === 1) {
            $parts = [];
            foreach (preg_split('/[;\s]+/', substr($dsn, 6), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $piece) {
                [$key, $value] = explode('=', $piece, 2) + [1 => ''];
                $parts[strtolower($key)] = trim($value, "'");
            }
            if (isset($parts['dbname'])) {
                $parts['database'] = $parts['dbname'];
            }

            return $parts;
        }

        throw new ConfigurationException('Connection DSN must start with postgresql:// or pgsql:');
    }
}
