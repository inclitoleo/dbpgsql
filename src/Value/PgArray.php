<?php

declare(strict_types=1);

namespace Inclitoleo\Pgsql\Value;

use Inclitoleo\Pgsql\Exception\ConfigurationException;

/**
 * Native PostgreSQL array (text[], int[], uuid[]...). Plain PHP arrays are sent as JSON.
 */
final class PgArray
{
    /**
     * @param array<mixed> $items
     */
    private function __construct(public readonly array $items)
    {
    }

    /**
     * @param array<mixed> $items
     */
    public static function of(array $items): self
    {
        return new self(array_values($items));
    }

    public function toLiteral(): string
    {
        return '{' . implode(',', array_map(self::item(...), $this->items)) . '}';
    }

    /**
     * Reads a value returned by the database: `{a,"b c",NULL}` becomes ['a', 'b c', null].
     *
     * @return list<mixed> items are strings, nulls or nested lists
     */
    public static function parse(string $literal): array
    {
        // Arrays with custom bounds are prefixed: [0:2]={1,2,3}
        $text = (string) preg_replace('/^(\[[-\d:]+\])+=/', '', $literal);
        $stack = [];
        $current = [];
        $offset = 0;
        $length = strlen($text);
        while ($offset < $length) {
            $char = $text[$offset];
            if ($char === '{') {
                $stack[] = $current;
                $current = [];
                $offset++;
            } elseif ($char === '}') {
                $parent = array_pop($stack);
                if ($parent === null) {
                    break;
                }
                $parent[] = $current;
                $current = $parent;
                $offset++;
            } elseif ($char === ',') {
                $offset++;
            } elseif (
                $stack !== []
                && preg_match('/\G(?:"((?:[^"\\\\]++|\\\\.)*+)"|([^",{}]+))/s', $text, $m, 0, $offset) === 1
            ) {
                $current[] = isset($m[2])
                    ? (strtoupper($m[2]) === 'NULL' ? null : $m[2])
                    : preg_replace('/\\\\(.)/s', '$1', $m[1]);
                $offset += strlen($m[0]);
            } else {
                break;
            }
        }
        if ($offset < $length || $stack !== [] || !isset($current[0])) {
            throw new ConfigurationException('Invalid PostgreSQL array literal.');
        }

        /** @var list<mixed> */
        return $current[0];
    }

    private static function item(mixed $item): string
    {
        if (is_array($item)) {
            return self::of($item)->toLiteral();
        }
        $value = ValueBinder::normalize($item);
        if ($value === null) {
            return 'NULL';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_resource($value)) {
            throw new ConfigurationException('Streams are not supported inside PostgreSQL arrays.');
        }

        return '"' . addcslashes((string) $value, '"\\') . '"';
    }
}
