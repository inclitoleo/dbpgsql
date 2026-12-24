<?php

declare(strict_types=1);

namespace Inclitoleo\Pgsql\Tests\Unit;

use Inclitoleo\Pgsql\Exception\ConfigurationException;
use Inclitoleo\Pgsql\Value\PgArray;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class PgArrayTest extends TestCase
{
    public function testLiteral(): void
    {
        self::assertSame(
            '{"a","b\"c\\\\",NULL,"1",true,{"x"}}',
            PgArray::of(['a', 'b"c\\', null, 1, true, ['x']])->toLiteral(),
        );
    }

    public function testParse(): void
    {
        self::assertSame([], PgArray::parse('{}'));
        self::assertSame(['1', null, 'NULL', 'b, "c\\'], PgArray::parse('{1,NULL,"NULL","b, \"c\\\\"}'));
        self::assertSame([['1', '2'], ['3', '4']], PgArray::parse('{{1,2},{3,4}}'));
        self::assertSame(['1', '2'], PgArray::parse('[0:1]={1,2}'));
    }

    #[TestWith([''])]
    #[TestWith(['a'])]
    #[TestWith(['{a'])]
    #[TestWith(['{"a}'])]
    public function testRejectsInvalidLiterals(string $literal): void
    {
        $this->expectException(ConfigurationException::class);
        PgArray::parse($literal);
    }
}
