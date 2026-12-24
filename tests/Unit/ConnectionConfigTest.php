<?php

declare(strict_types=1);

namespace Inclitoleo\Pgsql\Tests\Unit;

use Inclitoleo\Pgsql\Connection\ConnectionConfig;
use Inclitoleo\Pgsql\Connection\PdoFactory;
use Inclitoleo\Pgsql\Exception\ConfigurationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConnectionConfigTest extends TestCase
{
    /**
     * @param array<string, mixed> $array
     */
    #[DataProvider('frameworks')]
    public function testReadsFrameworkArrays(array $array): void
    {
        $config = ConnectionConfig::fromArray($array);

        self::assertSame('db.local', $config->host);
        self::assertSame(5433, $config->port);
        self::assertSame('app', $config->database);
        self::assertSame('ada', $config->username);
        self::assertSame('s3cret', $config->password);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function frameworks(): iterable
    {
        $base = ['host' => 'db.local', 'port' => 5433, 'username' => 'ada', 'password' => 's3cret', 'database' => 'app'];

        yield 'Laravel' => [$base + [
            'driver' => 'pgsql', 'url' => null, 'charset' => 'utf8', 'prefix' => '',
            'search_path' => 'public', 'sslmode' => 'prefer', 'options' => [],
        ]];
        yield 'CakePHP' => [$base + ['className' => 'Cake\Database\Connection', 'encoding' => 'utf8', 'timezone' => 'UTC', 'url' => null]];
        yield 'Doctrine' => [[
            'driver' => 'pdo_pgsql', 'host' => 'db.local', 'port' => 5433, 'user' => 'ada',
            'password' => 's3cret', 'dbname' => 'app', 'driverOptions' => [],
        ]];
        yield 'CodeIgniter' => [[
            'DSN' => '', 'hostname' => 'db.local', 'username' => 'ada', 'password' => 's3cret', 'database' => 'app',
            'DBDriver' => 'Postgre', 'schema' => 'public', 'pConnect' => false, 'charset' => 'utf8', 'port' => 5433,
        ]];
        yield 'Yii' => [[
            'dsn' => 'pgsql:host=db.local;port=5433;dbname=app', 'username' => 'ada', 'password' => 's3cret', 'charset' => 'utf8',
        ]];
        yield 'URL with separate credentials' => [[
            'url' => 'postgresql://db.local:5433/app', 'username' => 'ada', 'password' => 's3cret',
        ]];
    }

    public function testReadsUrlWithEncodedPasswordAndSslOptions(): void
    {
        $config = ConnectionConfig::fromDsn(
            'postgresql://ada:p%40ss%2Fw@db.local/app?sslmode=require&channel_binding=require&serverVersion=16&charset=utf8',
        );

        self::assertSame('p@ss/w', $config->password);
        self::assertSame(5432, $config->port);
        self::assertSame(['sslmode' => 'require', 'channel_binding' => 'require'], $config->options);
        self::assertStringContainsString("sslmode='require'", PdoFactory::dsn($config));
    }

    public function testValuesCannotAddConnectionOptions(): void
    {
        $dsn = PdoFactory::dsn(new ConnectionConfig(database: "app' sslmode='disable"));
        self::assertStringContainsString("dbname='app\\' sslmode=\\'disable'", $dsn);

        $this->expectException(ConfigurationException::class);
        PdoFactory::dsn(new ConnectionConfig(database: 'app;sslmode=disable'));
    }

    public function testPasswordIsHiddenWhenDumped(): void
    {
        $dump = print_r(new ConnectionConfig(database: 'app', password: 's3cret'), true);

        self::assertStringNotContainsString('s3cret', $dump);
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('invalid')]
    public function testRejectsInvalidConfiguration(array $config): void
    {
        $this->expectException(ConfigurationException::class);
        ConnectionConfig::fromArray($config);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalid(): iterable
    {
        yield 'no database' => [['host' => 'x']];
        yield 'bad port' => [['database' => 'x', 'port' => 70000]];
        yield 'other driver' => [['url' => 'mysql://root@localhost/x']];
    }
}
