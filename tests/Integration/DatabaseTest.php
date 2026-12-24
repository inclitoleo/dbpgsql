<?php

declare(strict_types=1);

namespace Inclitoleo\Pgsql\Tests\Integration;

use Inclitoleo\Pgsql\Connection\ConnectionConfig;
use Inclitoleo\Pgsql\Database;
use Inclitoleo\Pgsql\Exception\ConfigurationException;
use Inclitoleo\Pgsql\Exception\ConnectionException;
use Inclitoleo\Pgsql\Exception\ConstraintViolationException;
use Inclitoleo\Pgsql\Exception\QueryException;
use Inclitoleo\Pgsql\Tests\TestDatabase;
use LogicException;
use PDO;

final class DatabaseTest extends DatabaseTestCase
{
    public function testRawSql(): void
    {
        self::assertSame(1, $this->db->execute('INSERT INTO account (name) VALUES (?)', ['Ada']));
        self::assertSame('Ada', $this->db->selectOne('SELECT * FROM account WHERE id = :id', ['id' => 1])?->name);
        self::assertSame(2, $this->db->scalar('INSERT INTO account (name) VALUES (?) RETURNING id', ['Bob']));
        self::assertNull($this->db->selectOne('SELECT 1 WHERE false'));
        self::assertTrue($this->db->scalar("SELECT data ?? 'a' FROM (SELECT ?::jsonb AS data) t", [['a' => 1]]));
        self::assertSame([], $this->db->select('UPDATE account SET name = name'));
    }

    public function testStackedStatementsAreRejectedByTheServer(): void
    {
        try {
            $this->db->select('SELECT 1; DROP TABLE account CASCADE');
            self::fail('Two statements were accepted');
        } catch (QueryException $e) {
            self::assertSame('42601', $e->getSqlState());
        }
        self::assertSame(0, $this->db->table('account')->count());
    }

    public function testStackedStatementsAreRejectedOnSharedEmulatedConnections(): void
    {
        $pdo = $this->pdo();
        $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, true);

        $this->expectException(QueryException::class);
        Database::fromPdo($pdo)->select('SELECT 1; SELECT 2');
    }

    public function testExceptionsDoNotLeakUnlessDebugging(): void
    {
        $this->db->table('account')->insert(['email' => 'ada@example.com']);
        try {
            $this->db->table('account')->insert(['email' => 'ada@example.com']);
            self::fail('Duplicate was accepted');
        } catch (ConstraintViolationException $e) {
            self::assertTrue($e->isUnique());
            self::assertSame('account_email_key', $e->getConstraint());
            self::assertSame('{"code":409}', $e->toJson());
            self::assertSame('Database query failed [SQLSTATE 23505].', $e->getMessage());
            self::assertStringContainsString('ada@example.com', $e->getDetail());
            self::assertStringContainsString('INSERT INTO "account"', $e->getSql());
            self::assertSame(['ada@example.com'], $e->getBindings());
        }

        $debug = Database::connect(['url' => TestDatabase::url(), 'debug' => true]);
        try {
            $debug->select('SELECT * FROM missing');
            self::fail('Missing table was accepted');
        } catch (QueryException $e) {
            self::assertSame(404, $e->publicCode());
            self::assertStringContainsString('missing', $e->getMessage());
        }
    }

    public function testConnectionIsLazyAndItsFailureIsSafe(): void
    {
        $db = Database::connect(new ConnectionConfig(port: 1, database: 'x', username: 'ada', password: 's3cret'));

        try {
            $db->select('SELECT 1');
            self::fail('Connected to nowhere');
        } catch (ConnectionException $e) {
            self::assertSame('Could not connect to PostgreSQL.', $e->getMessage());
            self::assertStringNotContainsString('s3cret', (string) $e);
        }
    }

    public function testSessionSettings(): void
    {
        $db = Database::connect([
            'url' => TestDatabase::url(), 'timezone' => 'America/Recife', 'search_path' => 'public,pg_catalog',
        ]);

        self::assertSame('America/Recife', $db->scalar('SHOW timezone'));
        self::assertSame('"public", "pg_catalog"', $db->scalar('SHOW search_path'));
    }

    public function testTransactionCommitsRollsBackAndNests(): void
    {
        $result = $this->db->transaction(function (Database $db): string {
            $db->table('account')->insert(['name' => 'outer']);
            try {
                $db->transaction(function (Database $db): void {
                    $db->table('account')->insert(['name' => 'inner']);
                    throw new LogicException('domain error');
                });
            } catch (LogicException $e) {
                return $e->getMessage();
            }
        });

        self::assertSame('domain error', $result);
        self::assertSame(['outer'], $this->names());
        self::assertFalse($this->db->pdo()->inTransaction());
    }

    public function testFailureInsideNestedTransactionCanBeRecovered(): void
    {
        $this->db->transaction(function (Database $db): void {
            $db->table('account')->insert(['name' => 'a', 'email' => 'x']);
            try {
                $db->transaction(static fn (Database $db) => $db->table('account')->insert(['email' => 'x']));
            } catch (ConstraintViolationException) {
                $db->table('account')->insert(['name' => 'b']);
            }
        });

        self::assertSame(['a', 'b'], $this->names());
    }

    public function testSwallowedFailureIsNotReportedAsCommitted(): void
    {
        $this->expectException(ConstraintViolationException::class);
        $this->db->transaction(function (Database $db): void {
            $db->table('account')->insert(['email' => 'x']);
            try {
                $db->table('account')->insert(['email' => 'x']);
            } catch (ConstraintViolationException) {
                // ignored: PostgreSQL would silently discard the first insert too
            }
        });
    }

    public function testRetriesSerializationFailures(): void
    {
        $runs = 0;
        $value = $this->db->transaction(function (Database $db) use (&$runs): int {
            if (++$runs < 3) {
                $db->execute("DO $$ BEGIN RAISE EXCEPTION 'conflict' USING ERRCODE = '40001'; END $$");
            }

            return $runs;
        }, attempts: 3);

        self::assertSame(3, $value);
    }

    public function testCommitFailureIsTyped(): void
    {
        $this->db->execute('ALTER TABLE orders ALTER CONSTRAINT orders_account_id_fkey DEFERRABLE INITIALLY DEFERRED');
        try {
            $this->db->transaction(static fn (Database $db) => $db->table('orders')->insert(['account_id' => 9, 'total' => 1]));
            self::fail('Commit should fail');
        } catch (ConstraintViolationException $e) {
            self::assertTrue($e->isForeignKey());
        }
        self::assertSame(0, $this->db->table('orders')->count());
    }

    public function testSharesATransactionOpenedOutside(): void
    {
        $pdo = $this->pdo();
        $db = Database::fromPdo($pdo);
        $pdo->beginTransaction();
        $db->transaction(static fn (Database $db) => $db->table('account')->insert(['name' => 'shared']));
        self::assertTrue($pdo->inTransaction());
        $pdo->rollBack();

        self::assertSame([], $this->names());
    }

    public function testCursorStreamsInChunksWithoutLeavingATransaction(): void
    {
        $fetches = 0;
        $this->db->listen(static function (string $sql) use (&$fetches): void {
            $fetches += (int) str_starts_with($sql, 'FETCH');
        });

        $sum = 0;
        foreach ($this->db->cursor('SELECT g, jsonb_build_object(\'g\', g) AS j FROM generate_series(1, ?::int) g', [2500]) as $row) {
            $sum += $row->j['g'];
        }
        self::assertSame(2500 * 2501 / 2, $sum);
        self::assertSame(3, $fetches);
        self::assertFalse($this->db->pdo()->inTransaction());
    }

    public function testCursorAllowsWritesAndEarlyStop(): void
    {
        $this->db->table('account')->insertMany([['name' => 'a'], ['name' => 'b'], ['name' => 'c']]);
        foreach ($this->db->table('account')->orderBy('id')->cursor(chunk: 1) as $row) {
            $this->db->table('account')->where('id', $row->id)->update(['name' => strtoupper($row->name)]);
            if ($row->name === 'b') {
                break;
            }
        }
        unset($row);

        self::assertFalse($this->db->pdo()->inTransaction());
        self::assertSame(['A', 'B', 'c'], $this->names());

        try {
            iterator_to_array($this->db->cursor('SELECT 1 / 0'));
            self::fail('Division by zero was accepted');
        } catch (QueryException) {
            self::assertFalse($this->db->pdo()->inTransaction());
        }
    }

    public function testLockForUpdateSkipsLockedRows(): void
    {
        $this->db->table('account')->insertMany([['name' => 'a'], ['name' => 'b']]);
        $other = Database::connect(TestDatabase::url());
        $next = static fn (Database $db): mixed
            => $db->table('account')->orderBy('id')->lockForUpdate(skipLocked: true)->first()?->name;

        $this->db->transaction(function (Database $db) use ($other, $next): void {
            self::assertSame('a', $next($db));
            self::assertSame('b', $other->transaction($next));
        });
    }

    public function testRejectsOtherDrivers(): void
    {
        $this->expectException(ConfigurationException::class);
        Database::fromPdo(new PDO('sqlite::memory:'))->select('SELECT 1');
    }

    private function pdo(): PDO
    {
        return \Inclitoleo\Pgsql\Connection\PdoFactory::connect(ConnectionConfig::fromDsn(TestDatabase::url()));
    }
}
