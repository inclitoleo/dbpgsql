<?php

declare(strict_types=1);

namespace Inclitoleo\Pgsql\Tests\Integration;

use DateTimeImmutable;
use Inclitoleo\Pgsql\Database;
use Inclitoleo\Pgsql\Exception\ConfigurationException;
use Inclitoleo\Pgsql\Exception\InvalidIdentifierException;
use Inclitoleo\Pgsql\Exception\NotFoundException;
use Inclitoleo\Pgsql\Query\QueryBuilder;
use Inclitoleo\Pgsql\Tests\Fixtures\Account;
use Inclitoleo\Pgsql\Tests\Fixtures\Status;
use Inclitoleo\Pgsql\Value\PgArray;
use PHPUnit\Framework\Attributes\DataProvider;

final class QueryBuilderTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->db->table('account')->insertMany([
            ['name' => 'Ada', 'email' => 'ada@example.com', 'balance' => 10.5],
            ['name' => 'Bob', 'email' => 'bob@example.com', 'active' => false],
            ['name' => 'Cid', 'email' => null, 'balance' => 30],
        ]);
        $this->db->table('orders')->insertMany([
            ['account_id' => 1, 'total' => 100],
            ['account_id' => 1, 'total' => 50],
            ['account_id' => 2, 'total' => 7],
        ]);
    }

    public function testInsertReturnsTheStoredRow(): void
    {
        $row = $this->db->table('account')->insert(['email' => 'new@example.com', 'active' => false]);

        self::assertSame(4, $row->id);
        self::assertSame('anonymous', $row->name);
        self::assertFalse($row->active);
        self::assertSame(5, $this->db->table('account')->insert([])->id);
    }

    public function testBindsPhpTypes(): void
    {
        $photo = fopen('php://memory', 'r+b');
        self::assertIsResource($photo);
        fwrite($photo, "\0\xff\x01");
        rewind($photo);

        $row = $this->db->table('account')->insert([
            'status' => Status::Blocked,
            'created_at' => new DateTimeImmutable('2026-01-02 03:04:05.678901+00:00'),
            'tags' => PgArray::of(['a "b"', 'c,d', null]),
            'balance' => 0.1 + 0.2,
            'photo' => $photo,
        ]);

        self::assertSame('blocked', $row->status);
        self::assertEquals(new DateTimeImmutable('2026-01-02 03:04:05.678901Z'), new DateTimeImmutable($row->created_at));
        self::assertSame(['a "b"', 'c,d', null], PgArray::parse($row->tags));
        self::assertSame('0.30', $row->balance);
        self::assertSame("\0\xff\x01", stream_get_contents($row->photo));
        self::assertSame('0.30000000000000004', $this->db->scalar('SELECT ?::numeric', [0.1 + 0.2]));
    }

    public function testInsertManyIsAtomicAcrossChunks(): void
    {
        $rows = array_map(static fn (int $i): array => ['name' => 'n' . $i], range(1, 2500));
        self::assertSame(2500, $this->db->table('account')->insertMany($rows));
        self::assertSame(2503, $this->db->table('account')->count());

        $rows[2400] = ['name' => null];
        try {
            $this->db->table('account')->insertMany($rows);
            self::fail('NOT NULL was not enforced');
        } catch (\Inclitoleo\Pgsql\Exception\ConstraintViolationException $e) {
            self::assertTrue($e->isNotNull());
        }
        self::assertSame(2503, $this->db->table('account')->count());
        self::assertSame(0, $this->db->table('account')->insertMany([]));
    }

    public function testInsertOrIgnoreAndUpsert(): void
    {
        $table = $this->db->table('account');
        self::assertNull($table->insertOrIgnore(['email' => 'ada@example.com']));
        self::assertSame('dan@example.com', $table->insertOrIgnore(['email' => 'dan@example.com'])?->email);

        $affected = $table->upsert([
            ['email' => 'ada@example.com', 'name' => 'Ada L.', 'balance' => 99],
            ['email' => 'eve@example.com', 'name' => 'Eve', 'balance' => 1],
        ], 'email', ['name']);
        self::assertSame(2, $affected);

        $ada = $table->find('ada@example.com', 'email');
        self::assertSame(['Ada L.', '10.50'], [$ada?->name, $ada?->balance]);
        self::assertSame(1, $table->upsert(['email' => 'ada@example.com', 'balance' => 5], 'email'));
        self::assertSame('5.00', $table->find(1)?->balance);

        $this->expectException(ConfigurationException::class);
        $table->upsert([['email' => 'a', 'name' => 'a'], ['email' => 'b', 'balance' => 1]], 'email');
    }

    /**
     * @param callable(QueryBuilder): mixed $filter
     * @param list<string> $expected
     */
    #[DataProvider('filters')]
    public function testFilters(callable $filter, array $expected): void
    {
        $query = $this->db->table('account')->orderBy('id');
        $filter($query);

        self::assertSame($expected, $query->pluck('name'));
    }

    /**
     * @return iterable<string, array{callable(QueryBuilder): mixed, list<string>}>
     */
    public static function filters(): iterable
    {
        yield 'equals' => [static fn ($q) => $q->where('name', 'Ada'), ['Ada']];
        yield 'false' => [static fn ($q) => $q->where('active', false), ['Bob']];
        yield 'operator' => [static fn ($q) => $q->where('balance', '>=', 10.5), ['Ada', 'Cid']];
        yield 'ilike' => [static fn ($q) => $q->where('name', 'ilike', 'a%'), ['Ada']];
        yield 'null' => [static fn ($q) => $q->where('email', null), ['Cid']];
        yield 'not null' => [static fn ($q) => $q->where('email', '!=', null), ['Ada', 'Bob']];
        yield 'array' => [static fn ($q) => $q->where(['name' => 'Ada', 'active' => true]), ['Ada']];
        yield 'empty array' => [static fn ($q) => $q->where([]), ['Ada', 'Bob', 'Cid']];
        yield 'group' => [
            static fn ($q) => $q->where('active', true)->where(static fn ($g) => $g->where('name', 'Bob')->orWhere('name', 'Cid')),
            ['Cid'],
        ];
        yield 'raw keeps its parentheses' => [
            static fn ($q) => $q->whereRaw('name = ? OR name = ?', ['Ada', 'Bob'])->where('active', false),
            ['Bob'],
        ];
        yield 'or raw' => [static fn ($q) => $q->where('id', 1)->orWhere(Database::raw('id = ?', 3)), ['Ada', 'Cid']];
        yield 'in' => [static fn ($q) => $q->whereIn('id', [1, '3']), ['Ada', 'Cid']];
        yield 'in with commas and quotes' => [static fn ($q) => $q->whereIn('name', ['Ada', 'x","Bob']), ['Ada']];
        yield 'in empty' => [static fn ($q) => $q->whereIn('id', []), []];
        yield 'not in' => [static fn ($q) => $q->whereNotIn('id', [1]), ['Bob', 'Cid']];
        yield 'not in empty' => [static fn ($q) => $q->whereNotIn('id', []), ['Ada', 'Bob', 'Cid']];
        yield 'between' => [static fn ($q) => $q->whereBetween('id', 2, 3), ['Bob', 'Cid']];
        yield 'columns' => [static fn ($q) => $q->whereColumn('id', '<', 'balance'), ['Ada', 'Cid']];
        yield 'injection stays a value' => [static fn ($q) => $q->where('name', "' OR 1=1 --"), []];
        yield 'when' => [static fn ($q) => $q->when('Bob', static fn ($w, $name) => $w->where('name', $name))
            ->when(null, static fn ($w) => $w->where('id', 0)), ['Bob']];
    }

    public function testSubqueryInWhereInAndCte(): void
    {
        $big = $this->db->table('orders')->select('account_id')->where('total', '>', 60);
        self::assertSame(['Ada'], $this->db->table('account')->whereIn('id', $big)->pluck('name'));

        $spent = $this->db->table('orders')
            ->select('account_id', Database::raw('sum(total) AS spent'))
            ->where('total', '>', 5)
            ->groupBy('account_id')
            ->havingRaw('sum(total) > ?', [10]);
        $rows = $this->db->table('account as a')
            ->with('s', $spent)
            ->join('s', 's.account_id', '=', 'a.id')
            ->select('a.name', 's.spent')
            ->where('a.active', true)
            ->get();
        self::assertEquals([(object) ['name' => 'Ada', 'spent' => 150]], $rows);
    }

    public function testLeftJoinAggregatesAndPagination(): void
    {
        $orders = $this->db->table('orders');
        self::assertSame(3, $orders->count());
        self::assertSame(157, $orders->sum('total'));
        self::assertSame(0, $this->db->table('orders')->where('id', 0)->sum('total'));
        self::assertSame(7, $orders->min('total'));
        self::assertSame(100, $orders->max('total'));
        self::assertTrue($orders->exists());
        self::assertSame(2, $this->db->table('orders')->select('account_id')->distinct()->count());

        $without = $this->db->table('account as a')
            ->leftJoin('orders as o', 'o.account_id', '=', 'a.id')
            ->whereNull('o.id');
        self::assertSame('Cid', $without->value('a.name'));

        $page = $this->db->table('account')->orderBy('id')->paginate(page: 2, perPage: 2);
        self::assertSame([3, 2, 2, false], [$page->total, $page->lastPage, $page->currentPage, $page->hasMore()]);
        self::assertSame(['Cid'], array_column($page->items, 'name'));
    }

    public function testRunningAQueryDoesNotChangeIt(): void
    {
        $query = $this->db->table('account')->orderBy('id', 'desc');
        $query->first();
        $query->find(1);
        $query->count();
        $query->value('name');

        self::assertSame('SELECT * FROM "account" ORDER BY "id" DESC', $query->toSql());
        self::assertSame([], $query->bindings());
    }

    public function testPluckWithKeyAndRepeatedNames(): void
    {
        self::assertSame([1 => 'Ada', 2 => 'Bob', 3 => 'Cid'], $this->db->table('account')->orderBy('id')->pluck('name', 'id'));
        self::assertSame([1 => 1], $this->db->table('account')->where('id', 1)->pluck('id', 'id'));
    }

    public function testUpdateDeleteAndReturning(): void
    {
        $table = fn (): QueryBuilder => $this->db->table('account');

        self::assertSame(1, $table()->where('id', 1)->update(['name' => 'Ada L.', 'active' => false]));
        self::assertSame(1, $table()->where('id', 1)->increment('balance', -0.5));
        self::assertSame('10.00', $table()->where('id', 1)->value('balance'));

        $rows = $table()->where('id', 3)->updateReturning(['name' => Database::raw('upper(name)')]);
        self::assertSame(['CID'], array_column($rows, 'name'));
        self::assertSame([3], array_column($table()->where('id', 3)->deleteReturning(), 'id'));
        self::assertSame(0, $table()->where('id', 3)->delete());
    }

    /**
     * @param callable(QueryBuilder): mixed $write
     */
    #[DataProvider('unsafeWrites')]
    public function testRefusesUnsafeWrites(callable $write): void
    {
        try {
            $write($this->db->table('account'));
            self::fail('The write was allowed');
        } catch (ConfigurationException) {
            self::assertSame(['Ada', 'Bob', 'Cid'], $this->names());
        }
    }

    /**
     * @return iterable<string, array{callable(QueryBuilder): mixed}>
     */
    public static function unsafeWrites(): iterable
    {
        yield 'delete everything' => [static fn ($q) => $q->delete()];
        yield 'update everything' => [static fn ($q) => $q->update(['name' => 'x'])];
        yield 'empty conditions' => [static fn ($q) => $q->where([])->delete()];
        yield 'ignored limit' => [static fn ($q) => $q->where('id', '>', 0)->limit(1)->delete()];
        yield 'forgotten value' => [static fn ($q) => $q->where('id')->delete()];
        yield 'operator with null' => [static fn ($q) => $q->where('id', '>', null)->delete()];
    }

    public function testRejectsUserControlledNames(): void
    {
        $rejected = 0;
        foreach (
            [
                static fn ($q) => $q->orderBy('id; DROP TABLE account'),
                static fn ($q) => $q->orderBy('id', 'desc; --'),
                static fn ($q) => $q->orderByAllowed('email', ['id', 'name']),
                static fn ($q) => $q->where('id', '= 1 OR 1 =', 1),
                static fn ($q) => $q->select('id, (select 1)'),
                static fn ($q) => $q->insert(['id") --' => 1]),
                static fn ($q) => $q->join('orders o', 'o.id', '=', 'id'),
            ] as $attack
        ) {
            try {
                $attack($this->db->table('account'));
            } catch (InvalidIdentifierException) {
                $rejected++;
            }
        }
        self::assertSame(7, $rejected);
        self::assertSame('Cid', $this->db->table('account')->orderByAllowed('name', ['name'], 'desc')->first()?->name);
    }

    public function testHydratesTypedObjects(): void
    {
        $this->db->table('account')->where('id', 1)->update(['data' => ['a' => 1]]);
        $account = $this->db->table('account')->as(Account::class)->findOrFail(1);

        self::assertInstanceOf(Account::class, $account);
        self::assertSame(Status::Active, $account->status);
        self::assertSame(10.5, $account->balance);
        self::assertSame(['a' => 1], $account->data);
        self::assertSame('default', $account->extra);
        self::assertSame(date('Y'), $account->createdAt->format('Y'));

        $this->expectException(ConfigurationException::class);
        $this->db->table('account')->select('id')->as(Account::class)->first();
    }

    public function testNotFound(): void
    {
        self::assertNull($this->db->table('account')->find(99));
        $this->expectException(NotFoundException::class);
        $this->db->table('account')->findOrFail(99);
    }
}
