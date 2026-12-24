<?php

declare(strict_types=1);

namespace Inclitoleo\Pgsql\database;

use Inclitoleo\Pgsql\Database;
use Inclitoleo\Pgsql\Exception\PgsqlException;
use PDO;

/**
 * Keeps v1 code working on top of the new library.
 *
 * Failures are written to the PHP error log and reported as `false` (or an empty array),
 * never echoed. Define INCLITOSTRICT as true to receive the exceptions.
 *
 * @author LeoCosta (Inclitoleo) <inclitoleo@yandex.com>
 * @deprecated Use Inclitoleo\Pgsql\Database instead.
 */
class PostgreSqlClient extends DataBaseConnection
{
    /**
     * @var array
     */
    protected $encapsulateKey = ['`', '`'];

    /**
     * @var PDO|null
     */
    protected $driver;

    private ?Database $db = null;

    public function __construct()
    {
        $this->attempt(function (): void {
            $db = Database::connect($this->connectionConfig(), decodeJson: false);
            $this->driver = $db->pdo();
            $this->db = $db;
        }, null);
    }

    /**
     * Inserts a row; the properties of the object are the column names.
     *
     * @param string $table - Name of the table
     * @param object $objValues - Values to be inserted
     * @return integer generated id; 0 on failure or when the table has no integer id
     */
    public function insert(string $table, object $objValues): int
    {
        return $this->attempt(function () use ($table, $objValues): int {
            $row = $this->db()->table(self::fold($table))->insert(self::foldKeys($objValues));
            $id = $row->id ?? array_values(get_object_vars($row))[0] ?? 0;

            return is_numeric($id) ? (int) $id : 0;
        }, 0);
    }

    /**
     * Returns the first row where the field has this value
     *
     * @param string $table - Name of the table
     * @param string $field - Field to be compared; empty returns the first row of the table
     * @param int|float|string|null $value - Value to search for
     * @return object|false
     */
    public function select(string $table, string $field, $value)
    {
        return $this->attempt(function () use ($table, $field, $value): object|false {
            $query = $this->db()->table(self::fold($table));
            if ($field !== '') {
                $query->where(self::fold($field), '=', $value);
            }

            return $query->first() ?? false;
        }, false);
    }

    /**
     * Returns every row of the table
     *
     * @param string $table - Name of the table
     * @param array|bool $sort - array('field', 'ASC' or 'DESC')
     * @return array
     */
    public function select_s(string $table, $sort = false): array
    {
        return $this->attempt(function () use ($table, $sort): array {
            $query = $this->db()->table(self::fold($table));
            if (is_array($sort) && isset($sort[0])) {
                $query->orderBy(self::fold((string) $sort[0]), (string) ($sort[1] ?? 'ASC'));
            }

            return $query->get();
        }, []);
    }

    /**
     * Runs a complete SELECT
     *
     * @param string $sqlSelect - SQL Statement
     * @param string $type - U = first row / A = all rows
     * @param array $bindings - Values for the ? placeholders of the statement
     * @return object|array|false
     */
    public function select_all(string $sqlSelect, string $type = 'U', array $bindings = []): object|array|false
    {
        $all = strtoupper($type) === 'A';

        return $this->attempt(function () use ($sqlSelect, $all, $bindings): object|array|false {
            $rows = $this->db()->select($sqlSelect, $bindings);

            return $all ? $rows : ($rows[0] ?? false);
        }, $all ? [] : false);
    }

    /**
     * Updates the rows where the field has this value
     *
     * @param string $table - Name of the table
     * @param object $objValues - New values
     * @param string $field - Field used as criteria
     * @param string $value - Value used as criteria
     * @return boolean true on success or false otherwise
     */
    public function update(string $table, object $objValues, string $field, string $value): bool
    {
        return $this->attempt(function () use ($table, $objValues, $field, $value): bool {
            $this->db()->table(self::fold($table))
                ->where(self::fold($field), '=', $value)
                ->update(self::foldKeys($objValues));

            return true;
        }, false);
    }

    /**
     * Removes the rows where the field has this value
     *
     * @param string $table - Name of the table
     * @param string $field - Field used as criteria
     * @param int|float|string $value - Value used as criteria
     * @return boolean true when something was removed
     */
    public function delete(string $table, string $field, $value): bool
    {
        return $this->attempt(
            fn (): bool => $this->db()->table(self::fold($table))->where(self::fold($field), '=', $value)->delete() > 0,
            false,
        );
    }

    /**
     * Runs a statement inside a transaction
     *
     * @param string $sql
     * @param array $bindings - Values for the ? placeholders of the statement
     * @return array rows, when the statement returns any
     */
    public function execute(string $sql, array $bindings = []): array
    {
        return $this->attempt(
            fn (): array => $this->db()->transaction(static fn (Database $db): array => $db->select($sql, $bindings)),
            [],
        );
    }

    /**
     * The new API on the same connection, to migrate gradually. JSON columns are not decoded.
     */
    public function db(): Database
    {
        return $this->db ?? throw new PgsqlException('PostgreSqlClient is not connected.');
    }

    /**
     * @return array
     */
    public function getEncapsulateKey(): array
    {
        return $this->encapsulateKey;
    }

    /**
     * @param array $encapsulateKey
     */
    public function setEncapsulateKey(array $encapsulateKey)
    {
        $this->encapsulateKey = $encapsulateKey;
    }

    /**
     * v1 sent names unquoted, which PostgreSQL folds to lower case.
     */
    private static function fold(string $name): string
    {
        return strtolower(trim($name));
    }

    /**
     * @return array<string, mixed>
     */
    private static function foldKeys(object $values): array
    {
        $row = [];
        foreach (get_object_vars($values) as $key => $value) {
            $row[self::fold((string) $key)] = $value;
        }

        return $row;
    }

    /**
     * @template T
     * @param callable(): T $action
     * @param T $fallback
     * @return T
     */
    private function attempt(callable $action, mixed $fallback): mixed
    {
        try {
            return $action();
        } catch (PgsqlException $e) {
            if (defined('INCLITOSTRICT') && constant('INCLITOSTRICT') === true) {
                throw $e;
            }
            error_log('[dbpgsql] ' . $e->getDetail());

            return $fallback;
        }
    }
}
