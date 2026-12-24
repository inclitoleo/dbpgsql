<?php

declare(strict_types=1);

namespace Inclitoleo\Pgsql\Query;

use Inclitoleo\Pgsql\Exception\InvalidIdentifierException;

/**
 * Turns names into quoted SQL identifiers. Everything is validated and then quoted,
 * so a name can never become SQL.
 */
final class Identifier
{
    private const NAME = '/^[\p{L}_][\p{L}\p{N}_$]*$/Du';

    /** PostgreSQL silently truncates longer names, which could point at another object. */
    private const MAX_BYTES = 63;

    /**
     * One name: `email` => `"email"`.
     */
    public static function simple(string $name): string
    {
        if (preg_match(self::NAME, $name) !== 1 || strlen($name) > self::MAX_BYTES) {
            throw new InvalidIdentifierException('Invalid SQL identifier: ' . $name, $name);
        }

        return '"' . $name . '"';
    }

    /**
     * `account`, `public.account`, `account as a`.
     */
    public static function table(string $table): string
    {
        [$name, $alias] = self::splitAlias($table);
        $sql = implode('.', array_map(self::simple(...), explode('.', $name)));

        return $alias === null ? $sql : $sql . ' AS ' . self::simple($alias);
    }

    /**
     * `id`, `a.id`, `data->address->city`, `data->>name`.
     * As in PostgreSQL, `->` yields JSON and `->>` yields text.
     */
    public static function column(string $column): string
    {
        $path = self::jsonPath($column);
        if ($path === null) {
            return self::dotted($column);
        }

        return self::jsonAccess($path['column'], $path['keys'], $path['asText']);
    }

    /**
     * A column of a SELECT list: also accepts `*`, `a.*` and `name as alias`.
     */
    public static function selected(string $column): string
    {
        if ($column === '*') {
            return '*';
        }
        if (str_ends_with($column, '.*')) {
            return self::dotted(substr($column, 0, -2)) . '.*';
        }
        [$name, $alias] = self::splitAlias($column);
        if ($alias !== null) {
            return self::column($name) . ' AS ' . self::simple($alias);
        }

        $path = self::jsonPath($column);
        if ($path !== null) {
            // Name the result after the last key instead of "?column?".
            return self::column($column) . ' AS "' . str_replace('"', '""', (string) end($path['keys'])) . '"';
        }

        return self::column($column);
    }

    /**
     * @return array{column: string, keys: non-empty-list<string>, asText: bool}|null null for a plain column
     */
    public static function jsonPath(string $column): ?array
    {
        if (!str_contains($column, '->')) {
            return null;
        }
        $keys = preg_split('/->>?/', $column) ?: [];
        $name = (string) array_shift($keys);
        if ($keys === [] || in_array('', $keys, true) || str_contains($column, "\0")) {
            throw new InvalidIdentifierException('Invalid JSON path: ' . $column, $column);
        }

        return [
            'column' => self::dotted($name),
            'keys' => $keys,
            'asText' => preg_match('/->>(?!.*->)/s', $column) === 1,
        ];
    }

    /**
     * @param non-empty-list<string> $keys
     */
    public static function jsonAccess(string $quotedColumn, array $keys, bool $asText): string
    {
        $last = count($keys) - 1;
        $sql = $quotedColumn;
        foreach ($keys as $i => $key) {
            // Literals rather than bindings, so expression indexes and GROUP BY still match.
            $sql .= ($asText && $i === $last ? '->>' : '->')
                . (preg_match('/^(0|-?[1-9]\d{0,8})$/D', $key) === 1 ? $key : self::literal($key));
        }

        return $sql;
    }

    private static function literal(string $text): string
    {
        $quoted = "'" . str_replace(["'", '\\'], ["''", '\\\\'], $text) . "'";

        return str_contains($text, '\\') ? 'E' . $quoted : $quoted;
    }

    private static function dotted(string $name): string
    {
        return implode('.', array_map(self::simple(...), explode('.', $name)));
    }

    /**
     * @return array{string, string|null}
     */
    private static function splitAlias(string $name): array
    {
        $parts = preg_split('/\s+as\s+/i', trim($name)) ?: [$name];

        return match (count($parts)) {
            1 => [$parts[0], null],
            2 => [$parts[0], $parts[1]],
            default => throw new InvalidIdentifierException('Invalid SQL alias: ' . $name, $name),
        };
    }
}
