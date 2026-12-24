<?php

declare(strict_types=1);

namespace Inclitoleo\Pgsql\Value;

use BackedEnum;
use DateTimeInterface;
use Inclitoleo\Pgsql\Exception\ConfigurationException;
use JsonSerializable;
use PDO;
use PDOStatement;
use stdClass;
use Stringable;

final class ValueBinder
{
    /**
     * @param array<int|string, mixed> $bindings already normalized
     */
    public static function bind(PDOStatement $statement, array $bindings): void
    {
        foreach ($bindings as $key => $value) {
            $statement->bindValue(
                is_int($key) ? $key + 1 : $key,
                $value,
                match (true) {
                    $value === null => PDO::PARAM_NULL,
                    is_bool($value) => PDO::PARAM_BOOL,
                    is_int($value) => PDO::PARAM_INT,
                    is_resource($value) => PDO::PARAM_LOB,
                    default => PDO::PARAM_STR,
                },
            );
        }
    }

    /**
     * Converts a PHP value into something PDO can bind.
     *
     * @return string|int|bool|resource|null
     */
    public static function normalize(mixed $value): mixed
    {
        return match (true) {
            $value === null, is_bool($value), is_int($value), is_string($value), is_resource($value) => $value,
            // (string) would lose digits; var_export() keeps the exact value.
            is_float($value) => var_export($value, true),
            $value instanceof BackedEnum => $value->value,
            $value instanceof DateTimeInterface => $value->format('Y-m-d H:i:s.uP'),
            $value instanceof PgArray => $value->toLiteral(),
            $value instanceof Stringable => (string) $value,
            is_array($value),
            $value instanceof Json,
            $value instanceof stdClass,
            $value instanceof JsonSerializable => Json::encode($value),
            default => throw new ConfigurationException('Cannot bind a value of type ' . get_debug_type($value) . '.'),
        };
    }
}
