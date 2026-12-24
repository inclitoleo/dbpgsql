<?php

declare(strict_types=1);

namespace Inclitoleo\Pgsql\Query;

use Closure;
use Generator;
use Inclitoleo\Pgsql\Database;
use Inclitoleo\Pgsql\Exception\ConfigurationException;
use Inclitoleo\Pgsql\Exception\InvalidIdentifierException;
use Inclitoleo\Pgsql\Exception\NotFoundException;
use Inclitoleo\Pgsql\Result\Hydrator;
use Inclitoleo\Pgsql\Value\Json;
use Inclitoleo\Pgsql\Value\PgArray;

/**
 * Created by Database::table(). Methods change and return the same instance; use `clone`
 * to branch a query. Methods that run the query never change it.
 *
 * Columns accept JSON paths wherever a name is expected: `data->address->city`.
 */
final class QueryBuilder
{
    private const COMPARISONS = ['=', '!=', '<>', '<', '>', '<=', '>='];

    private const OPERATORS = [
        ...self::COMPARISONS,
        'LIKE', 'NOT LIKE', 'ILIKE', 'NOT ILIKE', '~', '~*', '!~', '!~*',
        'IS DISTINCT FROM', 'IS NOT DISTINCT FROM', '@>', '<@', '&&',
    ];

    /** PostgreSQL accepts at most 65535 parameters per statement. */
    private const MAX_PARAMETERS = 65535;

    /** @var list<Raw> */
    private array $ctes = [];

    /** @var list<Raw> */
    private array $columns = [];

    private bool $distinct = false;

    /** @var list<Raw> */
    private array $joins = [];

    /** @var list<array{string, Raw}> */
    private array $wheres = [];

    /** @var list<string> */
    private array $groups = [];

    /** @var list<Raw> */
    private array $havings = [];

    /** @var list<Raw> */
    private array $orders = [];

    private ?int $limit = null;

    private ?int $offset = null;

    private string $lock = '';

    /** @var Hydrator<object>|null */
    private ?Hydrator $hydrator = null;

    /**
     * @internal use Database::table()
     */
    public function __construct(private readonly Database $db, private readonly string $table)
    {
        Identifier::table($table);
    }

    // ---------------------------------------------------------------- building

    /**
     * `id`, `a.name`, `a.*`, `name as label`, `data->address->city`, or Database::raw().
     */
    public function select(string|Raw ...$columns): self
    {
        foreach ($columns as $column) {
            $this->columns[] = $column instanceof Raw ? $column : new Raw(Identifier::selected($column));
        }

        return $this;
    }

    public function distinct(): self
    {
        $this->distinct = true;

        return $this;
    }

    /**
     * Common table expression, to be used as a table: `->with('recent', $query)`.
     *
     * @param list<mixed> $bindings only when $query is SQL
     */
    public function with(string $name, string|self $query, array $bindings = []): self
    {
        $raw = $query instanceof self ? $query->compile() : new Raw($query, $bindings);
        $this->ctes[] = new Raw(Identifier::simple($name) . ' AS (' . $raw->sql . ')', $raw->bindings);

        return $this;
    }

    public function join(string $table, string $left, string $operator, string $right): self
    {
        return $this->addJoin('INNER', $table, $left, $operator, $right);
    }

    public function leftJoin(string $table, string $left, string $operator, string $right): self
    {
        return $this->addJoin('LEFT', $table, $left, $operator, $right);
    }

    /**
     * Any other join, as SQL: `->joinRaw('CROSS JOIN LATERAL ...', [...])`.
     *
     * @param list<mixed> $bindings
     */
    public function joinRaw(string $sql, array $bindings = []): self
    {
        $this->joins[] = new Raw($sql, $bindings);

        return $this;
    }

    /**
     * - `where('email', $email)`
     * - `where('total', '>', 100)`
     * - `where(['active' => true, 'role' => 'admin'])`
     * - `where(fn ($q) => $q->where(...)->orWhere(...))` adds parentheses
     *
     * @param string|Raw|array<string, mixed>|Closure(self): mixed $column
     */
    public function where(string|Raw|array|Closure $column, mixed $operator = null, mixed $value = null): self
    {
        return $this->addWhere('AND', func_num_args(), $column, $operator, $value);
    }

    /**
     * @param string|Raw|array<string, mixed>|Closure(self): mixed $column
     */
    public function orWhere(string|Raw|array|Closure $column, mixed $operator = null, mixed $value = null): self
    {
        return $this->addWhere('OR', func_num_args(), $column, $operator, $value);
    }

    /**
     * @param list<mixed> $bindings
     */
    public function whereRaw(string $sql, array $bindings = []): self
    {
        return $this->condition('(' . $sql . ')', $bindings);
    }

    public function whereNull(string $column): self
    {
        return $this->condition(self::textColumn($column) . ' IS NULL');
    }

    public function whereNotNull(string $column): self
    {
        return $this->condition(self::textColumn($column) . ' IS NOT NULL');
    }

    /**
     * An empty list matches nothing. The whole list uses a single parameter.
     *
     * @param array<mixed>|self $values
     */
    public function whereIn(string $column, array|self $values): self
    {
        return $this->membership($column, $values, ' = ANY(?)', ' IN ');
    }

    /**
     * An empty list matches everything.
     *
     * @param array<mixed>|self $values
     */
    public function whereNotIn(string $column, array|self $values): self
    {
        return $this->membership($column, $values, ' <> ALL(?)', ' NOT IN ');
    }

    public function whereBetween(string $column, mixed $from, mixed $to): self
    {
        return $this->where($column, '>=', $from)->where($column, '<=', $to);
    }

    /**
     * Compares two columns: `whereColumn('updated_at', '>', 'created_at')`.
     */
    public function whereColumn(string $left, string $operator, string $right): self
    {
        return $this->condition(
            Identifier::column($left) . ' ' . self::operator($operator) . ' ' . Identifier::column($right),
        );
    }

    /**
     * The JSON contains this structure (`@>`, can use a GIN index):
     * `whereJson('data', ['address' => ['city' => 'Recife']])`, `whereJson('data->tags', ['php'])`.
     */
    public function whereJson(string $column, mixed $value): self
    {
        return $this->condition(self::jsonb($column) . ' @> ?::jsonb', [Json::encode($value)]);
    }

    /**
     * The JSON object has this key, even when its value is null.
     */
    public function whereJsonHas(string $column, string $key): self
    {
        // PDO turns "??" into the "?" operator.
        return $this->condition(self::jsonb($column) . ' ?? ?', [$key]);
    }

    /**
     * SQL/JSON path predicate:
     * `whereJsonPath('data', '$.items[*] ? (@.price > $min)', ['min' => 10])`.
     *
     * @param array<string, mixed> $variables
     */
    public function whereJsonPath(string $column, string $path, array $variables = []): self
    {
        return $this->condition(
            'jsonb_path_exists(' . self::jsonb($column) . ', ?::jsonpath, ?::jsonb)',
            [$path, Json::encode((object) $variables)],
        );
    }

    /**
     * Applies the callback only when the condition is truthy.
     *
     * @param callable(self, mixed): mixed $callback
     */
    public function when(mixed $condition, callable $callback): self
    {
        if ($condition) {
            $callback($this, $condition);
        }

        return $this;
    }

    public function groupBy(string ...$columns): self
    {
        foreach ($columns as $column) {
            $this->groups[] = Identifier::column($column);
        }

        return $this;
    }

    /**
     * @param list<mixed> $bindings
     */
    public function havingRaw(string $sql, array $bindings = []): self
    {
        $this->havings[] = new Raw('(' . $sql . ')', $bindings);

        return $this;
    }

    public function orderBy(string|Raw $column, SortDirection|string $direction = SortDirection::ASC): self
    {
        if (is_string($direction)) {
            $direction = SortDirection::tryFrom(strtoupper($direction))
                ?? throw new InvalidIdentifierException('Invalid sort direction: ' . $direction, $direction);
        }
        $raw = $column instanceof Raw ? $column : new Raw(Identifier::column($column));
        $this->orders[] = new Raw($raw->sql . ' ' . $direction->value, $raw->bindings);

        return $this;
    }

    /**
     * For a column chosen by the user (`?sort=name`): throws unless it is in the list.
     *
     * @param list<string> $allowed
     */
    public function orderByAllowed(
        string $column,
        array $allowed,
        SortDirection|string $direction = SortDirection::ASC,
    ): self {
        if (!in_array($column, $allowed, true)) {
            throw new InvalidIdentifierException('Sorting by this column is not allowed: ' . $column, $column);
        }

        return $this->orderBy($column, $direction);
    }

    public function limit(int $limit): self
    {
        $this->limit = self::atLeast(0, $limit, 'LIMIT');

        return $this;
    }

    public function offset(int $offset): self
    {
        $this->offset = self::atLeast(0, $offset, 'OFFSET');

        return $this;
    }

    /**
     * Locks the rows until the transaction ends. With $skipLocked, ignores rows locked by
     * others, which is what a job queue needs.
     */
    public function lockForUpdate(bool $skipLocked = false): self
    {
        $this->lock = ' FOR UPDATE' . ($skipLocked ? ' SKIP LOCKED' : '');

        return $this;
    }

    /**
     * Returns instances of this class instead of plain objects.
     *
     * @param class-string $class
     */
    public function as(string $class): self
    {
        $this->hydrator = new Hydrator($class);

        return $this;
    }

    // ----------------------------------------------------------------- reading

    /**
     * @return list<object>
     */
    public function get(): array
    {
        $query = $this->compile();

        return array_map($this->hydrate(...), $this->db->select($query->sql, $query->bindings));
    }

    public function first(): ?object
    {
        return (clone $this)->limit(1)->get()[0] ?? null;
    }

    public function firstOrFail(): object
    {
        return $this->first() ?? throw new NotFoundException();
    }

    public function find(mixed $id, string $column = 'id'): ?object
    {
        return (clone $this)->where($column, '=', $id)->first();
    }

    public function findOrFail(mixed $id, string $column = 'id'): object
    {
        return $this->find($id, $column) ?? throw new NotFoundException();
    }

    /**
     * One column of the first row.
     */
    public function value(string $column): mixed
    {
        return array_values((clone $this)->limit(1)->pluck($column))[0] ?? null;
    }

    /**
     * One column of every row, optionally indexed by another.
     *
     * @return array<mixed>
     */
    public function pluck(string $column, ?string $key = null): array
    {
        $clone = clone $this;
        $clone->columns = [new Raw(Identifier::column($column) . ' AS "value"')];
        if ($key !== null) {
            $clone->columns[] = new Raw(Identifier::column($key) . ' AS "key"');
        }
        $query = $clone->compile();

        return array_column($this->db->select($query->sql, $query->bindings), 'value', $key === null ? null : 'key');
    }

    public function count(): int
    {
        return (int) $this->aggregate('count(*)');
    }

    public function exists(): bool
    {
        $query = $this->compile();

        return (bool) $this->db->scalar('SELECT EXISTS(' . $query->sql . ')', $query->bindings);
    }

    /**
     * numeric results come back as strings, to keep their precision.
     */
    public function sum(string $column): int|float|string
    {
        return $this->aggregate('coalesce(sum(' . Identifier::column($column) . '), 0)');
    }

    public function avg(string $column): int|float|string|null
    {
        return $this->aggregate('avg(' . Identifier::column($column) . ')');
    }

    public function min(string $column): mixed
    {
        return $this->aggregate('min(' . Identifier::column($column) . ')');
    }

    public function max(string $column): mixed
    {
        return $this->aggregate('max(' . Identifier::column($column) . ')');
    }

    /**
     * Use an orderBy() on a unique column, or rows may repeat between pages.
     */
    public function paginate(int $page = 1, int $perPage = 20): Page
    {
        self::atLeast(1, $perPage, 'Items per page');
        $page = max(1, $page);
        $items = (clone $this)->limit($perPage)->offset(($page - 1) * $perPage)->get();

        return new Page($items, $this->count(), $perPage, $page);
    }

    /**
     * Streams the rows with constant memory. See Database::cursor().
     *
     * @return Generator<int, object>
     */
    public function cursor(int $chunk = 1000): Generator
    {
        $query = $this->compile();
        foreach ($this->db->cursor($query->sql, $query->bindings, $chunk) as $row) {
            yield $this->hydrate($row);
        }
    }

    /**
     * @return list<object>
     */
    public function explain(bool $analyze = false): array
    {
        $query = $this->compile();

        return $this->db->select('EXPLAIN ' . ($analyze ? 'ANALYZE ' : '') . $query->sql, $query->bindings);
    }

    public function toSql(): string
    {
        return $this->compile()->sql;
    }

    /**
     * @return list<mixed>
     */
    public function bindings(): array
    {
        return $this->compile()->bindings;
    }

    // ----------------------------------------------------------------- writing

    /**
     * Inserts one row and returns it as stored, with id, defaults and generated columns.
     *
     * @param array<string, mixed>|object $row arrays inside it are stored as JSON
     */
    public function insert(array|object $row): object
    {
        $insert = $this->compileInsert([self::toRow($row)]);

        return $this->hydrate(
            $this->db->select($insert->sql . ' RETURNING *', $insert->bindings)[0]
                ?? throw new NotFoundException('The insert was suppressed by a trigger or rule.'),
        );
    }

    /**
     * Inserts one row, or returns null when it conflicts with an existing one.
     *
     * @param array<string, mixed>|object $row
     */
    public function insertOrIgnore(array|object $row): ?object
    {
        $insert = $this->compileInsert([self::toRow($row)]);
        $result = $this->db->select($insert->sql . ' ON CONFLICT DO NOTHING RETURNING *', $insert->bindings);

        return $result === [] ? null : $this->hydrate($result[0]);
    }

    /**
     * Inserts many rows, all or nothing, and returns how many. Rows may have different
     * columns: a missing one receives its DEFAULT.
     *
     * @param array<array<string, mixed>|object> $rows
     */
    public function insertMany(array $rows): int
    {
        return $this->inChunks(array_map(self::toRow(...), array_values($rows)), '');
    }

    /**
     * Inserts one row or a list, updating those that already exist.
     *
     * @param array<mixed>|object $rows a row or a list of rows, all with the same columns
     * @param string|list<string> $uniqueBy columns of a primary key or unique index
     * @param list<string>|null $update columns to overwrite; null means all the others
     */
    public function upsert(array|object $rows, string|array $uniqueBy, ?array $update = null): int
    {
        $rows = is_array($rows) && array_is_list($rows) ? $rows : [$rows];
        $rows = array_map(self::toRow(...), $rows);
        $uniqueBy = (array) $uniqueBy;
        if ($uniqueBy === []) {
            throw new ConfigurationException('upsert() requires the unique columns.');
        }
        if ($rows === []) {
            return 0;
        }
        $columns = array_keys($rows[0]);
        foreach ($rows as $row) {
            // A DEFAULT filled in for a missing column would overwrite stored data.
            if (count($row) !== count($columns) || array_diff($columns, array_keys($row)) !== []) {
                throw new ConfigurationException('Every upsert() row must have the same columns.');
            }
        }

        $update ??= array_values(array_diff($columns, $uniqueBy));
        $assignments = array_map(static function (string $column): string {
            $name = Identifier::simple($column);

            return $name . ' = excluded.' . $name;
        }, $update);

        return $this->inChunks(
            $rows,
            ' ON CONFLICT (' . implode(', ', array_map(Identifier::simple(...), $uniqueBy)) . ') DO '
                . ($assignments === [] ? 'NOTHING' : 'UPDATE SET ' . implode(', ', $assignments)),
        );
    }

    /**
     * Requires a where(). A JSON path changes only that key: `['data->address->city' => 'Recife']`.
     *
     * @param array<string, mixed>|object $values
     * @return int affected rows
     */
    public function update(array|object $values): int
    {
        $update = $this->compileUpdate(self::toRow($values));

        return $this->db->execute($update->sql, $update->bindings);
    }

    /**
     * Same as update(), but returns the changed rows.
     *
     * @param array<string, mixed>|object $values
     * @return list<object>
     */
    public function updateReturning(array|object $values): array
    {
        $update = $this->compileUpdate(self::toRow($values));

        return array_map(
            $this->hydrate(...),
            $this->db->select($update->sql . ' RETURNING *', $update->bindings),
        );
    }

    /**
     * Atomic `column = column + $by`. Use a negative number to decrement.
     */
    public function increment(string $column, int|float $by = 1): int
    {
        return $this->update([$column => new Raw(Identifier::simple($column) . ' + ?', [$by])]);
    }

    /**
     * Merges top-level keys into a jsonb column, keeping the others.
     *
     * @param array<string, mixed>|object $values
     */
    public function mergeJson(string $column, array|object $values): int
    {
        return $this->update([$column => new Raw(
            self::jsonObject(Identifier::simple($column) . '::jsonb') . ' || ?::jsonb',
            [Json::encode((object) $values)],
        )]);
    }

    /**
     * Removes a key: `removeJson('data->address->city')`.
     */
    public function removeJson(string $path): int
    {
        $parsed = Identifier::jsonPath($path) ?? throw new InvalidIdentifierException('Not a JSON path: ' . $path, $path);
        $column = explode('->', $path, 2)[0];

        return $this->update([$column => new Raw(
            $parsed['column'] . '::jsonb #- ?::text[]',
            [PgArray::of($parsed['keys'])],
        )]);
    }

    /**
     * Requires a where().
     *
     * @return int affected rows
     */
    public function delete(): int
    {
        $delete = $this->compileDelete();

        return $this->db->execute($delete->sql, $delete->bindings);
    }

    /**
     * Same as delete(), but returns the removed rows.
     *
     * @return list<object>
     */
    public function deleteReturning(): array
    {
        $delete = $this->compileDelete();

        return array_map(
            $this->hydrate(...),
            $this->db->select($delete->sql . ' RETURNING *', $delete->bindings),
        );
    }

    // --------------------------------------------------------------- compiling

    private function compile(): Raw
    {
        $parts = [];
        if ($this->ctes !== []) {
            $parts[] = self::implode('WITH ', ', ', $this->ctes);
        }
        $parts[] = self::implode(
            $this->distinct ? 'SELECT DISTINCT ' : 'SELECT ',
            ', ',
            $this->columns === [] ? [new Raw('*')] : $this->columns,
        );
        $parts[] = new Raw('FROM ' . Identifier::table($this->table));
        array_push($parts, ...$this->joins);
        if ($this->wheres !== []) {
            $parts[] = $this->compileWheres('WHERE ');
        }
        if ($this->groups !== []) {
            $parts[] = new Raw('GROUP BY ' . implode(', ', $this->groups));
        }
        if ($this->havings !== []) {
            $parts[] = self::implode('HAVING ', ' AND ', $this->havings);
        }
        if ($this->orders !== []) {
            $parts[] = self::implode('ORDER BY ', ', ', $this->orders);
        }
        $tail = ($this->limit === null ? '' : ' LIMIT ' . $this->limit)
            . ($this->offset === null ? '' : ' OFFSET ' . $this->offset)
            . $this->lock;
        $sql = self::implode('', ' ', $parts);

        return new Raw($sql->sql . $tail, $sql->bindings);
    }

    private function compileWheres(string $prefix): Raw
    {
        $sql = $prefix;
        $bindings = [];
        foreach ($this->wheres as $i => [$boolean, $where]) {
            $sql .= ($i === 0 ? '' : ' ' . $boolean . ' ') . $where->sql;
            array_push($bindings, ...$where->bindings);
        }

        return new Raw($sql, $bindings);
    }

    /**
     * @param non-empty-list<array<string, mixed>> $rows
     */
    private function compileInsert(array $rows): Raw
    {
        $into = 'INSERT INTO ' . Identifier::table($this->table);
        $columns = array_keys(array_merge(...$rows));
        if ($columns === []) {
            if (count($rows) > 1) {
                throw new ConfigurationException('Cannot insert many rows without columns.');
            }

            return new Raw($into . ' DEFAULT VALUES');
        }

        $tuples = [];
        $bindings = [];
        foreach ($rows as $row) {
            $tuple = [];
            foreach ($columns as $column) {
                if (!array_key_exists($column, $row)) {
                    $tuple[] = 'DEFAULT';
                    continue;
                }
                $value = self::operand($row[$column]);
                $tuple[] = $value->sql;
                array_push($bindings, ...$value->bindings);
            }
            $tuples[] = '(' . implode(', ', $tuple) . ')';
        }

        return new Raw(
            $into . ' (' . implode(', ', array_map(Identifier::simple(...), $columns)) . ') VALUES '
                . implode(', ', $tuples),
            $bindings,
        );
    }

    /**
     * @param array<string, mixed> $values
     */
    private function compileUpdate(array $values): Raw
    {
        $this->guardWrite('update');
        if ($values === []) {
            throw new ConfigurationException('update() requires at least one column.');
        }

        $assignments = [];
        $paths = [];
        foreach ($values as $target => $value) {
            $path = Identifier::jsonPath($target);
            if ($path !== null) {
                $paths[explode('->', $target, 2)[0]][] = [$path['keys'], $value];
                continue;
            }
            $raw = self::operand($value);
            $assignments[$target] = new Raw(Identifier::simple($target) . ' = ' . $raw->sql, $raw->bindings);
        }
        foreach ($paths as $column => $changes) {
            if (isset($assignments[$column])) {
                throw new ConfigurationException('Cannot replace "' . $column . '" and change its keys at once.');
            }
            $assignments[$column] = self::compileJsonUpdate($column, $changes);
        }

        return self::implode('', ' ', [
            self::implode('UPDATE ' . Identifier::table($this->table) . ' SET ', ', ', array_values($assignments)),
            $this->compileWheres('WHERE '),
        ]);
    }

    /**
     * Nested jsonb_set() calls. jsonb_set() silently does nothing when a parent key is
     * missing, so the parents are created first.
     *
     * @param list<array{non-empty-list<string>, mixed}> $changes
     */
    private static function compileJsonUpdate(string $column, array $changes): Raw
    {
        $name = Identifier::simple($column);
        $sql = self::jsonObject($name . '::jsonb');
        $bindings = [];
        $parents = [];
        $leaves = [];
        foreach ($changes as [$keys, $value]) {
            $leaves[Json::encode($keys)] = [$keys, $value];
            for ($depth = 1; $depth < count($keys); $depth++) {
                $parent = array_slice($keys, 0, $depth);
                $parents[Json::encode($parent)] = $parent;
            }
        }
        if (count($leaves) !== count($changes) || array_intersect_key($leaves, $parents) !== []) {
            throw new ConfigurationException('Conflicting JSON paths for "' . $column . '" in the same update().');
        }

        usort($parents, static fn (array $a, array $b): int => count($a) <=> count($b));
        foreach ($parents as $parent) {
            $sql = 'jsonb_set(' . $sql . ', ?::text[], ' . self::jsonObject($name . '::jsonb #> ?::text[]') . ')';
            array_push($bindings, PgArray::of($parent), PgArray::of($parent));
        }
        foreach ($leaves as [$keys, $value]) {
            $new = $value instanceof Raw ? $value : new Raw('?::jsonb', [Json::encode($value)]);
            $sql = 'jsonb_set(' . $sql . ', ?::text[], ' . $new->sql . ')';
            array_push($bindings, PgArray::of($keys), ...$new->bindings);
        }

        return new Raw($name . ' = ' . $sql, $bindings);
    }

    private function compileDelete(): Raw
    {
        $this->guardWrite('delete');

        return self::implode('', ' ', [
            new Raw('DELETE FROM ' . Identifier::table($this->table)),
            $this->compileWheres('WHERE '),
        ]);
    }

    /**
     * Refuses to write to the whole table by accident, or to ignore part of the query.
     */
    private function guardWrite(string $method): void
    {
        if ($this->wheres === []) {
            throw new ConfigurationException(
                $method . '() requires a where(). To affect the whole table, use Database::execute().',
            );
        }
        if (
            $this->ctes !== [] || $this->joins !== [] || $this->groups !== [] || $this->havings !== []
            || $this->orders !== [] || $this->limit !== null || $this->offset !== null
        ) {
            throw new ConfigurationException(
                $method . '() only supports where(). Filter with whereIn(\'id\', $query) instead.',
            );
        }
    }

    // ----------------------------------------------------------------- helpers

    /**
     * @param string|Raw|array<string, mixed>|Closure(self): mixed $column
     */
    private function addWhere(
        string $boolean,
        int $arguments,
        string|Raw|array|Closure $column,
        mixed $operator,
        mixed $value,
    ): self {
        if (is_array($column)) {
            $pairs = $column;
            $column = static function (self $query) use ($pairs): void {
                foreach ($pairs as $name => $item) {
                    $query->where((string) $name, '=', $item);
                }
            };
        }
        if ($column instanceof Closure) {
            $group = new self($this->db, $this->table);
            $column($group);
            if ($group->wheres !== []) {
                $raw = $group->compileWheres('(');
                $this->condition($raw->sql . ')', $raw->bindings, $boolean);
            }

            return $this;
        }
        if ($arguments === 1) {
            if (!$column instanceof Raw) {
                throw new ConfigurationException('where() requires a value for column "' . $column . '".');
            }

            return $this->condition('(' . $column->sql . ')', $column->bindings, $boolean);
        }
        if ($arguments === 2) {
            [$operator, $value] = ['=', $operator];
        }
        if (!is_string($operator)) {
            throw new InvalidIdentifierException('The SQL operator must be a string.');
        }

        $condition = self::comparison($column, self::operator($operator), $value);

        return $this->condition($condition->sql, $condition->bindings, $boolean);
    }

    private static function comparison(string|Raw $column, string $operator, mixed $value): Raw
    {
        if ($value === null) {
            return match ($operator) {
                '=', 'IS NOT DISTINCT FROM' => self::nullCheck($column, 'IS NULL'),
                '!=', '<>', 'IS DISTINCT FROM' => self::nullCheck($column, 'IS NOT NULL'),
                default => throw new ConfigurationException('Operator ' . $operator . ' cannot be used with null.'),
            };
        }

        $path = is_string($column) ? Identifier::jsonPath($column) : null;
        if (
            $path !== null
            && (is_int($value) || is_float($value) || is_bool($value))
            && in_array($operator, self::COMPARISONS, true)
        ) {
            // Compare as JSON: as text, '9' would be greater than '18'.
            $json = '(' . Identifier::jsonAccess($path['column'], $path['keys'], false) . ')::jsonb';
            $sql = $json . ' ' . $operator . ' ?::jsonb';
            if (!in_array($operator, ['=', '!=', '<>'], true)) {
                // jsonb orders different types among themselves; only compare equal types.
                $sql = '(jsonb_typeof(' . $json . ') = \'' . (is_bool($value) ? 'boolean' : 'number') . '\' AND ' . $sql . ')';
            }

            return new Raw($sql, [Json::encode($value)]);
        }

        if ($path !== null && in_array($operator, ['@>', '<@'], true)) {
            return new Raw(self::jsonb((string) $column) . ' ' . $operator . ' ?::jsonb', [Json::encode($value)]);
        }

        $left = $column instanceof Raw ? $column : new Raw(self::textColumn($column));
        $right = self::operand($value);

        return new Raw(
            $left->sql . ' ' . $operator . ' ' . $right->sql,
            [...$left->bindings, ...$right->bindings],
        );
    }

    private static function nullCheck(string|Raw $column, string $check): Raw
    {
        return $column instanceof Raw
            ? new Raw('(' . $column->sql . ') ' . $check, $column->bindings)
            : new Raw(self::textColumn($column) . ' ' . $check);
    }

    /**
     * @param array<mixed>|self $values
     */
    private function membership(string $column, array|self $values, string $list, string $subquery): self
    {
        $name = self::textColumn($column);
        if ($values instanceof self) {
            $query = $values->compile();

            return $this->condition($name . $subquery . '(' . $query->sql . ')', $query->bindings);
        }

        return $this->condition($name . $list, [PgArray::of($values)]);
    }

    /**
     * @param list<mixed> $bindings
     */
    private function condition(string $sql, array $bindings = [], string $boolean = 'AND'): self
    {
        $this->wheres[] = [$boolean, new Raw($sql, $bindings)];

        return $this;
    }

    private function addJoin(string $type, string $table, string $left, string $operator, string $right): self
    {
        return $this->joinRaw(
            $type . ' JOIN ' . Identifier::table($table) . ' ON '
                . Identifier::column($left) . ' ' . self::operator($operator) . ' ' . Identifier::column($right),
        );
    }

    private function aggregate(string $expression): mixed
    {
        $query = clone $this;
        $query->lock = '';
        if ($query->limit === null && $query->offset === null) {
            $query->orders = [];
        }
        if (
            !$query->distinct && $query->groups === [] && $query->havings === []
            && $query->limit === null && $query->offset === null
        ) {
            $query->columns = [new Raw($expression)];
            $compiled = $query->compile();

            return $this->db->scalar($compiled->sql, $compiled->bindings);
        }
        $compiled = $query->compile();

        return $this->db->scalar(
            'SELECT ' . $expression . ' FROM (' . $compiled->sql . ') AS "aggregate"',
            $compiled->bindings,
        );
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function inChunks(array $rows, string $suffix): int
    {
        if ($rows === []) {
            return 0;
        }
        $columns = max(1, count(array_merge(...$rows)));
        $chunks = array_chunk($rows, max(1, min(1000, intdiv(self::MAX_PARAMETERS, $columns))));
        $insertAll = function () use ($chunks, $suffix): int {
            $affected = 0;
            foreach ($chunks as $chunk) {
                $query = $this->compileInsert($chunk);
                $affected += $this->db->execute($query->sql . $suffix, $query->bindings);
            }

            return $affected;
        };

        return count($chunks) === 1 ? $insertAll() : $this->db->transaction($insertAll);
    }

    private function hydrate(object $row): object
    {
        return $this->hydrator?->hydrate($row) ?? $row;
    }

    /**
     * @param array<string, mixed>|object $row
     * @return array<string, mixed>
     */
    private static function toRow(array|object $row): array
    {
        return is_object($row) ? get_object_vars($row) : $row;
    }

    /**
     * A placeholder, or the SQL of a Raw expression.
     */
    private static function operand(mixed $value): Raw
    {
        return match (true) {
            $value instanceof Raw => $value,
            $value instanceof self => (static function (Raw $query): Raw {
                return new Raw('(' . $query->sql . ')', $query->bindings);
            })($value->compile()),
            default => new Raw('?', [$value]),
        };
    }

    /**
     * Plain column, or the text (`->>`) found at a JSON path. JSON null reads as NULL.
     */
    private static function textColumn(string $column): string
    {
        $path = Identifier::jsonPath($column);

        return $path === null
            ? Identifier::column($column)
            : '(' . Identifier::jsonAccess($path['column'], $path['keys'], true) . ')';
    }

    private static function jsonb(string $column): string
    {
        $path = Identifier::jsonPath($column);

        // The cast costs nothing for jsonb and makes plain json columns work.
        return $path === null
            ? Identifier::column($column) . '::jsonb'
            : '(' . Identifier::jsonAccess($path['column'], $path['keys'], false) . ')::jsonb';
    }

    /**
     * Treats NULL and JSON null as an empty object.
     */
    private static function jsonObject(string $expression): string
    {
        return "coalesce(nullif(" . $expression . ", 'null'::jsonb), '{}'::jsonb)";
    }

    private static function operator(string $operator): string
    {
        $normalized = strtoupper((string) preg_replace('/\s+/', ' ', trim($operator)));
        if (!in_array($normalized, self::OPERATORS, true)) {
            throw new InvalidIdentifierException('Invalid SQL operator: ' . $operator, $operator);
        }

        return $normalized;
    }

    private static function atLeast(int $minimum, int $value, string $what): int
    {
        if ($value < $minimum) {
            throw new ConfigurationException($what . ' must be at least ' . $minimum . '.');
        }

        return $value;
    }

    /**
     * @param list<Raw> $parts
     */
    private static function implode(string $prefix, string $glue, array $parts): Raw
    {
        $bindings = [];
        foreach ($parts as $part) {
            array_push($bindings, ...$part->bindings);
        }

        return new Raw(
            $prefix . implode($glue, array_map(static fn (Raw $part): string => $part->sql, $parts)),
            $bindings,
        );
    }
}
