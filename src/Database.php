<?php

declare(strict_types=1);

namespace Inclitoleo\Pgsql;

use Closure;
use Generator;
use Inclitoleo\Pgsql\Connection\ConnectionConfig;
use Inclitoleo\Pgsql\Connection\PdoFactory;
use Inclitoleo\Pgsql\Connection\PdoTransactionManager;
use Inclitoleo\Pgsql\Connection\TransactionManager;
use Inclitoleo\Pgsql\Exception\ConfigurationException;
use Inclitoleo\Pgsql\Exception\QueryException;
use Inclitoleo\Pgsql\Query\QueryBuilder;
use Inclitoleo\Pgsql\Query\Raw;
use Inclitoleo\Pgsql\Result\JsonDecoder;
use Inclitoleo\Pgsql\Value\ValueBinder;
use PDO;
use PDOException;
use PDOStatement;
use SensitiveParameter;
use Throwable;

/**
 * Entry point of the library.
 *
 *     $db = Database::connect('postgresql://user:pass@localhost/app');
 *     $db->table('account')->where('email', 'ada@example.com')->first();
 */
final class Database
{
    private const MAX_CACHED_TYPES = 500;

    private ?PDO $checked = null;

    private ?QueryException $abortedBy = null;

    private int $cursors = 0;

    /** @var list<callable(string, array<int|string, mixed>, float): void> */
    private array $listeners = [];

    /** @var array<string, array<int|string, bool>> which columns are JSON, by SQL */
    private array $jsonColumns = [];

    /**
     * @param Closure(): PDO $pdo
     */
    private function __construct(
        private readonly Closure $pdo,
        private readonly TransactionManager $transactions,
        private readonly bool $debug,
        private readonly bool $decodeJson,
    ) {
    }

    /**
     * Opens its own connection, lazily, on the first query.
     *
     * @param string|array<array-key, mixed>|ConnectionConfig $config URL/DSN, framework array or config object
     */
    public static function connect(
        #[SensitiveParameter]
        string|array|ConnectionConfig $config,
        bool $decodeJson = true,
    ): self {
        $config = match (true) {
            is_string($config) => ConnectionConfig::fromDsn($config),
            is_array($config) => ConnectionConfig::fromArray($config),
            default => $config,
        };
        $pdo = null;
        $resolver = static function () use (&$pdo, $config): PDO {
            return $pdo ??= PdoFactory::connect($config);
        };

        return new self($resolver, new PdoTransactionManager($resolver), $config->debug, $decodeJson);
    }

    /**
     * Shares a connection the framework already has, including its open transactions.
     *
     * @param PDO|Closure(): PDO $pdo use a closure when the framework may reconnect
     */
    public static function fromPdo(
        PDO|Closure $pdo,
        ?TransactionManager $transactions = null,
        bool $debug = false,
        bool $decodeJson = true,
    ): self {
        $resolver = $pdo instanceof Closure ? $pdo : static fn (): PDO => $pdo;

        return new self($resolver, $transactions ?? new PdoTransactionManager($resolver), $debug, $decodeJson);
    }

    public static function raw(string $sql, mixed ...$bindings): Raw
    {
        return new Raw($sql, array_values($bindings));
    }

    /**
     * @param string $table `account`, `schema.account` or `account as a`
     */
    public function table(string $table): QueryBuilder
    {
        return new QueryBuilder($this, $table);
    }

    /**
     * Runs SQL that returns rows: SELECT, WITH, INSERT ... RETURNING.
     *
     * @param array<int|string, mixed> $bindings positional (`?`) or named (`:name`)
     * @return list<object>
     */
    public function select(string $sql, array $bindings = []): array
    {
        $statement = $this->run($sql, $bindings);

        return iterator_to_array($this->rows($statement, $sql, $bindings), false);
    }

    /**
     * First row, or null.
     *
     * @param array<int|string, mixed> $bindings
     */
    public function selectOne(string $sql, array $bindings = []): ?object
    {
        return $this->select($sql, $bindings)[0] ?? null;
    }

    /**
     * First column of the first row, or null.
     *
     * @param array<int|string, mixed> $bindings
     */
    public function scalar(string $sql, array $bindings = []): mixed
    {
        $row = $this->selectOne($sql, $bindings);

        return $row === null ? null : (array_values(get_object_vars($row))[0] ?? null);
    }

    /**
     * Runs any statement and returns the number of affected rows.
     *
     * @param array<int|string, mixed> $bindings
     */
    public function execute(string $sql, array $bindings = []): int
    {
        return $this->run($sql, $bindings)->rowCount();
    }

    /**
     * Streams a large SELECT through a server-side cursor, `$chunk` rows at a time.
     * The loop runs inside a transaction, opened here when there is none.
     *
     * @param array<int|string, mixed> $bindings
     * @return Generator<int, object>
     */
    public function cursor(string $sql, array $bindings = [], int $chunk = 1000): Generator
    {
        if ($chunk < 1) {
            throw new ConfigurationException('Cursor chunk must be at least 1.');
        }

        return $this->stream($sql, $bindings, $chunk);
    }

    /**
     * Commits when the callback returns, rolls back when it throws. Nested calls use savepoints.
     *
     * @template T
     * @param callable(self): T $callback
     * @param int $attempts how many times to run it when PostgreSQL reports a deadlock or
     *                      serialization failure; ignored inside another transaction
     * @return T
     */
    public function transaction(callable $callback, int $attempts = 1): mixed
    {
        if ($this->pdo()->inTransaction()) {
            $attempts = 1;
        }
        for ($attempt = 1; ; $attempt++) {
            $this->begin();
            try {
                $result = $callback($this);
                $this->commit();

                return $result;
            } catch (Throwable $e) {
                $this->rollBack();
                if ($attempt >= $attempts || !$e instanceof QueryException || !$e->isRetryable()) {
                    throw $e;
                }
                usleep(random_int(1, 10) * 1000 * $attempt);
            }
        }
    }

    /**
     * Called after every query with the SQL, its bindings and the time in milliseconds.
     *
     * @param callable(string, array<int|string, mixed>, float): void $listener
     */
    public function listen(callable $listener): self
    {
        $this->listeners[] = $listener;

        return $this;
    }

    public function pdo(): PDO
    {
        $pdo = ($this->pdo)();
        if ($pdo !== $this->checked) {
            if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
                throw new ConfigurationException('The given PDO connection is not PostgreSQL.');
            }
            if ($pdo->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION) {
                throw new ConfigurationException('The given PDO connection must use PDO::ERRMODE_EXCEPTION.');
            }
            $this->checked = $pdo;
        }

        return $pdo;
    }

    /**
     * @param array<int|string, mixed> $bindings
     */
    private function run(string $sql, array $bindings): PDOStatement
    {
        $pdo = $this->pdo();
        $bindings = array_map(ValueBinder::normalize(...), $bindings);
        $start = hrtime(true);

        try {
            $statement = $pdo->prepare($sql, self::statementOptions());
            ValueBinder::bind($statement, $bindings);
            $statement->execute();
        } catch (PDOException $e) {
            $exception = QueryException::fromPdo($e, $sql, $bindings, $this->debug);
            $this->abortedBy = $pdo->inTransaction() ? $exception : null;

            throw $exception;
        }
        // An aborted transaction rejects every statement, so success means it is healthy.
        $this->abortedBy = null;

        $elapsed = (hrtime(true) - $start) / 1e6;
        foreach ($this->listeners as $listener) {
            $listener($sql, $bindings, $elapsed);
        }

        return $statement;
    }

    /**
     * Values travel apart from the SQL (never emulated), without named server-side
     * statements, so it also works behind PgBouncer and other transaction poolers.
     *
     * @return array<int, bool>
     */
    private static function statementOptions(): array
    {
        /** @var int $disablePrepares */
        $disablePrepares = PHP_VERSION_ID >= 80400
            ? constant('Pdo\Pgsql::ATTR_DISABLE_PREPARES')
            : constant('PDO::PGSQL_ATTR_DISABLE_PREPARES');

        return [PDO::ATTR_EMULATE_PREPARES => false, $disablePrepares => true];
    }

    /**
     * @param array<int|string, mixed> $bindings
     * @return Generator<int, object>
     */
    private function rows(PDOStatement $statement, string $sql, array $bindings): Generator
    {
        if ($statement->columnCount() === 0) {
            return;
        }
        $decoder = null;
        if ($this->decodeJson) {
            if (count($this->jsonColumns) >= self::MAX_CACHED_TYPES) {
                $this->jsonColumns = [];
            }
            $this->jsonColumns[$sql] ??= [];
            $decoder = new JsonDecoder($statement, $this->jsonColumns[$sql]);
        }

        try {
            while (is_array($row = $statement->fetch(PDO::FETCH_ASSOC))) {
                yield (object) ($decoder === null ? $row : $decoder->decode($row));
            }
        } catch (PDOException $e) {
            throw QueryException::fromPdo($e, $sql, $bindings, $this->debug);
        }
    }

    /**
     * @param array<int|string, mixed> $bindings
     * @return Generator<int, object>
     */
    private function stream(string $sql, array $bindings, int $chunk): Generator
    {
        $owner = !$this->pdo()->inTransaction();
        if ($owner) {
            $this->begin();
        }
        $name = 'dbpgsql_cursor_' . ++$this->cursors;
        $failed = true;

        try {
            $this->run('DECLARE ' . $name . ' NO SCROLL CURSOR FOR ' . $sql, $bindings);
            do {
                $statement = $this->run('FETCH FORWARD ' . $chunk . ' FROM ' . $name, []);
                $fetched = 0;
                foreach ($this->rows($statement, $sql, $bindings) as $row) {
                    $fetched++;
                    $failed = false; // from here on the consumer may stop at any row
                    yield $row;
                    $failed = true;
                }
            } while ($fetched === $chunk);
            $failed = false;
        } finally {
            $healthy = !$failed && $this->abortedBy === null;
            if ($healthy) {
                $this->run('CLOSE ' . $name, []);
            }
            if ($owner) {
                $healthy ? $this->commit() : $this->rollBack();
            }
        }
    }

    private function begin(): void
    {
        try {
            $this->transactions->begin();
        } catch (PDOException $e) {
            throw QueryException::fromPdo($e, 'BEGIN', [], $this->debug);
        }
        $this->abortedBy = null;
    }

    private function commit(): void
    {
        if ($this->abortedBy !== null) {
            // A failed query was caught inside the callback. PostgreSQL would turn this
            // COMMIT into a silent ROLLBACK, so report the original failure instead.
            throw $this->abortedBy;
        }

        try {
            $this->transactions->commit();
        } catch (PDOException $e) {
            throw QueryException::fromPdo($e, 'COMMIT', [], $this->debug);
        }
    }

    private function rollBack(): void
    {
        $this->abortedBy = null;

        try {
            $this->transactions->rollBack();
        } catch (PDOException) {
            // The connection is gone, and so is the transaction; keep the original error.
        }
    }
}
