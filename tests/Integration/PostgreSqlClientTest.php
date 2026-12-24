<?php

declare(strict_types=1);

namespace Inclitoleo\Pgsql\Tests\Integration;

use Inclitoleo\Pgsql\Connection\ConnectionConfig;
use Inclitoleo\Pgsql\database\PostgreSqlClient;
use Inclitoleo\Pgsql\Tests\TestDatabase;

/**
 * The examples of the v1 README.
 */
final class PostgreSqlClientTest extends DatabaseTestCase
{
    private PostgreSqlClient $client;

    protected function setUp(): void
    {
        parent::setUp();
        $config = ConnectionConfig::fromDsn(TestDatabase::url());
        foreach (
            [
                'INCLITOHOST' => $config->host, 'INCLITOPORT' => $config->port, 'INCLITODBNAME' => $config->database,
                'INCLITOUSER' => $config->username, 'INCLITOPWD' => $config->password, 'INCLITODRIVER' => 'pgsql',
            ] as $name => $value
        ) {
            defined($name) || define($name, $value);
        }
        $this->client = new PostgreSqlClient();
    }

    public function testCrud(): void
    {
        $db = $this->client;
        self::assertSame(1, $db->insert('account', (object) ['Name' => 'Leo', 'email' => 'leo@example.com']));
        self::assertSame(2, $db->insert('Account', (object) ['name' => 'Ana', 'email' => 'ana@example.com']));

        self::assertSame('Leo', $db->select('account', 'id', 1)->name);
        self::assertSame(['Ana', 'Leo'], array_column($db->select_s('account', ['name', 'ASC']), 'name'));
        self::assertCount(2, $db->select_s('account'));
        self::assertSame('Leo', $db->select_all("SELECT * FROM account WHERE name = 'Leo'")->name);
        self::assertCount(1, $db->select_all('SELECT * FROM account WHERE name = ?', 'A', ['Leo']));

        self::assertTrue($db->update('account', (object) ['name' => 'Leonardo'], 'id', '1'));
        self::assertSame('Leonardo', $db->select('account', 'id', 1)->name);
        self::assertTrue($db->delete('account', 'id', 2));
        self::assertFalse($db->delete('account', 'id', 2));

        self::assertSame([], $db->execute("INSERT INTO account (name) VALUES ('New')"));
        self::assertCount(2, $db->execute('SELECT * FROM account'));
    }

    public function testAnEmptyValueDoesNotMatchTheFirstRow(): void
    {
        $this->client->insert('account', (object) ['name' => 'Leo']);

        self::assertFalse($this->client->select('account', 'id', 0));
        self::assertFalse($this->client->select('account', 'name', ''));
    }

    public function testFailuresAreLoggedNotEchoed(): void
    {
        $log = (string) tempnam(sys_get_temp_dir(), 'dbpgsql');
        $previous = ini_set('error_log', $log);
        try {
            $this->expectOutputString('');
            self::assertSame(0, $this->client->insert('missing', (object) ['a' => 1]));
            self::assertSame([], $this->client->select_s('missing'));
            self::assertFalse($this->client->select_all('SELECT * FROM missing'));
            self::assertStringContainsString('missing', (string) file_get_contents($log));
        } finally {
            ini_set('error_log', (string) $previous);
            unlink($log);
        }
    }
}
