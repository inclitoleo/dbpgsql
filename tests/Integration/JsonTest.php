<?php

declare(strict_types=1);

namespace Inclitoleo\Pgsql\Tests\Integration;

use Inclitoleo\Pgsql\Database;
use Inclitoleo\Pgsql\Exception\ConfigurationException;
use Inclitoleo\Pgsql\Query\QueryBuilder;
use Inclitoleo\Pgsql\Tests\TestDatabase;
use Inclitoleo\Pgsql\Value\Json;
use PHPUnit\Framework\Attributes\DataProvider;

final class JsonTest extends DatabaseTestCase
{
    private const ADA = [
        'age' => 9,
        'vip' => true,
        'nick' => null,
        'address' => ['city' => 'Recife', "it's" => 'x'],
        'tags' => ['php', 'pg'],
        'items' => [['sku' => 'A', 'price' => 5], ['sku' => 'B', 'price' => 50]],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->table('account')->insertMany([
            ['name' => 'Ada', 'data' => self::ADA, 'legacy' => self::ADA],
            ['name' => 'Bob', 'data' => ['age' => 18, 'vip' => false], 'legacy' => ['age' => 18, 'vip' => false]],
            ['name' => 'Cid', 'data' => ['age' => 'unknown'], 'legacy' => ['age' => 'unknown']],
            ['name' => 'Dan'],
        ]);
    }

    public function testRoundTrip(): void
    {
        $row = $this->db->table('account')->findOrFail(1);

        self::assertEquals(self::ADA, $row->data);
        self::assertSame(self::ADA, $row->legacy);
        self::assertNull($this->db->table('account')->findOrFail(4)->data);
    }

    public function testOnlyJsonColumnsAreDecoded(): void
    {
        $row = $this->db->selectOne(
            <<<'SQL'
            SELECT '{"a":1}'::text AS text, '123'::text AS digits, 1.50::numeric AS number,
                   '{"a":1}'::jsonb AS object, '"s"'::jsonb AS string, '5'::json AS int, 'null'::jsonb AS nothing
            SQL,
        );

        self::assertEquals((object) [
            'text' => '{"a":1}', 'digits' => '123', 'number' => '1.50',
            'object' => ['a' => 1], 'string' => 's', 'int' => 5, 'nothing' => null,
        ], $row);
        self::assertSame('123', $row->digits);
    }

    public function testDecodesWithRepeatedColumnNamesAndLateValues(): void
    {
        $rows = $this->db->select(
            "SELECT * FROM (VALUES (1, NULL, 'x'), (2, '{\"a\":1}'::jsonb, 'y')) AS v(id, data, id) ORDER BY 1",
        );

        self::assertSame(['x', 'y'], array_column($rows, 'id'));
        self::assertNull($rows[0]->data);
        self::assertSame(['a' => 1], $rows[1]->data);
    }

    public function testDecodingCanBeTurnedOff(): void
    {
        $db = Database::connect(TestDatabase::url(), decodeJson: false);

        self::assertSame('{"a": 1}', $db->scalar('SELECT ?::jsonb', [['a' => 1]]));
    }

    public function testScalarsAndEmptyObjects(): void
    {
        $table = $this->db->table('account')->where('id', 1);
        $table->update(['data' => Json::of('text')]);
        self::assertSame('text', $table->value('data'));
        $table->update(['data' => Json::of((object) [])]);
        self::assertSame('{}', $this->db->scalar('SELECT data::text FROM account WHERE id = 1'));
    }

    /**
     * Runs against jsonb and json columns alike.
     *
     * @param callable(QueryBuilder, string): mixed $filter
     * @param list<string> $expected
     */
    #[DataProvider('filters')]
    public function testFilters(callable $filter, array $expected): void
    {
        foreach (['data', 'legacy'] as $column) {
            $query = $this->db->table('account')->orderBy('id');
            $filter($query, $column);
            self::assertSame($expected, $query->pluck('name'), $column);
        }
    }

    /**
     * @return iterable<string, array{callable(QueryBuilder, string): mixed, list<string>}>
     */
    public static function filters(): iterable
    {
        yield 'text' => [static fn ($q, $c) => $q->where($c . '->address->city', 'Recife'), ['Ada']];
        yield 'quote in key' => [static fn ($q, $c) => $q->where($c . "->address->it's", 'x'), ['Ada']];
        yield 'array index' => [static fn ($q, $c) => $q->where($c . '->items->1->sku', 'B'), ['Ada']];
        yield 'number' => [static fn ($q, $c) => $q->where($c . '->age', 9), ['Ada']];
        yield 'numeric order, not text' => [static fn ($q, $c) => $q->where($c . '->age', '>', 10), ['Bob']];
        yield 'numeric order with text rows' => [static fn ($q, $c) => $q->where($c . '->age', '<', 10), ['Ada']];
        yield 'boolean' => [static fn ($q, $c) => $q->where($c . '->vip', false), ['Bob']];
        yield 'json null and missing' => [static fn ($q, $c) => $q->whereNull($c . '->nick'), ['Ada', 'Bob', 'Cid', 'Dan']];
        yield 'like' => [static fn ($q, $c) => $q->where($c . '->address->city', 'like', 'Rec%'), ['Ada']];
        yield 'in' => [static fn ($q, $c) => $q->whereIn($c . '->age', [9, 18]), ['Ada', 'Bob']];
        yield 'contains' => [static fn ($q, $c) => $q->whereJson($c, ['address' => ['city' => 'Recife']]), ['Ada']];
        yield 'contains in array' => [static fn ($q, $c) => $q->whereJson($c . '->tags', ['php']), ['Ada']];
        yield 'has key' => [static fn ($q, $c) => $q->whereJsonHas($c, 'nick'), ['Ada']];
        yield 'has nested key' => [static fn ($q, $c) => $q->whereJsonHas($c . '->address', 'city'), ['Ada']];
        yield 'json path' => [
            static fn ($q, $c) => $q->whereJsonPath($c, '$.items[*] ? (@.price > $min)', ['min' => 10]),
            ['Ada'],
        ];
        yield 'json path without variables' => [static fn ($q, $c) => $q->whereJsonPath($c, '$.items[*]'), ['Ada']];
    }

    public function testSelectsAndSortsByPath(): void
    {
        $row = $this->db->table('account')->select('data->age', 'data->>age as text', 'data->tags')->first();
        self::assertEquals((object) ['age' => 9, 'text' => '9', 'tags' => ['php', 'pg']], $row);

        self::assertSame(
            ['Bob', 'Ada'],
            $this->db->table('account')->whereIn('id', [1, 2])->orderBy('data->age', 'desc')->pluck('name'),
        );
    }

    public function testUpdatesOnlyTheGivenPaths(): void
    {
        foreach (['data', 'legacy'] as $column) {
            $this->db->table('account')->where('id', 1)->update([
                $column . '->address->city' => 'Olinda',
                $column . '->address->zip->main' => '53000',
                $column . '->age' => 10,
                $column . '->tags' => ['x'],
                $column . '->nick->first' => 'A',
                'name' => 'Ada L.',
            ]);
            $expected = [
                'age' => 10,
                'nick' => ['first' => 'A'],
                'address' => ['city' => 'Olinda', "it's" => 'x', 'zip' => ['main' => '53000']],
                'tags' => ['x'],
            ] + self::ADA;
            self::assertEquals($expected, $this->db->table('account')->where('id', 1)->value($column));
        }

        // From a NULL column, creating every level.
        $this->db->table('account')->where('id', 4)->update(['data->a->b' => 1, 'data->a->c' => null]);
        self::assertSame(['a' => ['b' => 1, 'c' => null]], $this->db->table('account')->where('id', 4)->value('data'));
    }

    public function testMergeAndRemove(): void
    {
        $bob = $this->db->table('account')->where('id', 2);
        $bob->mergeJson('data', ['age' => 19, 'city' => 'Natal']);
        self::assertEquals(['age' => 19, 'vip' => false, 'city' => 'Natal'], $bob->value('data'));
        $bob->removeJson('data->vip');
        self::assertEquals(['age' => 19, 'city' => 'Natal'], $bob->value('data'));

        $dan = $this->db->table('account')->where('id', 4);
        $dan->mergeJson('data', []);
        self::assertSame('{}', $this->db->scalar('SELECT data::text FROM account WHERE id = 4'));
        $this->db->table('account')->where('id', 1)->removeJson('data->items->0');
        self::assertSame('B', $this->db->table('account')->where('id', 1)->value('data->items->0->sku'));
    }

    public function testRejectsConflictingPaths(): void
    {
        $rejected = 0;
        foreach (
            [
                ['data->a' => 1, 'data->a->b' => 2],
                ['data->a' => 1, 'data->>a' => 2],
                ['data' => [], 'data->a' => 2],
            ] as $values
        ) {
            try {
                $this->db->table('account')->where('id', 1)->update($values);
            } catch (ConfigurationException) {
                $rejected++;
            }
        }
        self::assertSame(3, $rejected);
    }

    public function testContainmentUsesGinIndex(): void
    {
        $this->db->execute('CREATE INDEX account_data_idx ON account USING gin (data)');
        $this->db->execute('SET enable_seqscan = off');
        $plan = json_encode($this->db->table('account')->whereJson('data', ['age' => 9])->explain());

        self::assertStringContainsString('account_data_idx', (string) $plan);
    }
}
