<?php

declare(strict_types=1);

namespace Inclitoleo\Pgsql\Tests\Unit;

use Inclitoleo\Pgsql\Exception\InvalidIdentifierException;
use Inclitoleo\Pgsql\Query\Identifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class IdentifierTest extends TestCase
{
    #[TestWith(['id', '"id"'])]
    #[TestWith(['a.*', '"a".*'])]
    #[TestWith(['a.name AS label', '"a"."name" AS "label"'])]
    #[TestWith(['endereço', '"endereço"'])]
    #[TestWith(['data->address->city', '"data"->\'address\'->\'city\' AS "city"'])]
    #[TestWith(['d.data->items->0->>sku', '"d"."data"->\'items\'->0->>\'sku\' AS "sku"'])]
    #[TestWith(['data->it\'s', '"data"->\'it\'\'s\' AS "it\'s"'])]
    #[TestWith(['data->a\\', '"data"->E\'a\\\\\' AS "a\\"'])]
    public function testQuotesSelectedColumns(string $column, string $sql): void
    {
        self::assertSame($sql, Identifier::selected($column));
    }

    public function testQuotesTables(): void
    {
        self::assertSame('"public"."account" AS "a"', Identifier::table('public.account as a'));
    }

    #[DataProvider('malicious')]
    public function testRejectsAnythingThatIsNotAName(string $name): void
    {
        $this->expectException(InvalidIdentifierException::class);
        Identifier::column($name);
    }

    /**
     * @return iterable<array{string}>
     */
    public static function malicious(): iterable
    {
        foreach (
            [
                '', ' ', 'a b', 'a;b', 'a"b', "a'b", "id\n", "a\0", 'a.', '.a', '1a', 'a--', 'count(*)', '*',
                'id; DROP TABLE account', '"id"', 'data->', '->a', 'data->->b', "\xff", str_repeat('a', 64),
            ] as $name
        ) {
            yield [$name];
        }
    }
}
