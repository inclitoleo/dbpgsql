<?php

declare(strict_types=1);

namespace Inclitoleo\Pgsql\Result;

use BackedEnum;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Inclitoleo\Pgsql\Exception\ConfigurationException;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;
use ReflectionType;

/**
 * Builds typed objects from rows. Column `created_at` fills `$createdAt` or `$created_at`.
 *
 * @template T of object
 */
final class Hydrator
{
    /** @var ReflectionClass<T> */
    private readonly ReflectionClass $class;

    /** @var array<ReflectionParameter|ReflectionProperty> */
    private readonly array $targets;

    private readonly bool $usesConstructor;

    /**
     * @param class-string<T> $class
     */
    public function __construct(string $class)
    {
        if (!class_exists($class)) {
            throw new ConfigurationException('Class does not exist: ' . $class);
        }
        $this->class = new ReflectionClass($class);
        $parameters = $this->class->getConstructor()?->getParameters() ?? [];
        $this->usesConstructor = $parameters !== [];
        $this->targets = $this->usesConstructor
            ? $parameters
            : array_filter(
                $this->class->getProperties(ReflectionProperty::IS_PUBLIC),
                static fn (ReflectionProperty $p): bool => !$p->isStatic(),
            );
    }

    /**
     * @return T
     */
    public function hydrate(object $row): object
    {
        $columns = get_object_vars($row);
        $values = [];
        foreach ($this->targets as $target) {
            $name = $target->getName();
            $snake = strtolower((string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '_', $name));
            $column = array_key_exists($name, $columns) ? $name : $snake;
            if (array_key_exists($column, $columns)) {
                $values[$name] = $this->convert($columns[$column], $target->getType());
            } elseif ($target instanceof ReflectionParameter && !$target->isOptional()) {
                throw new ConfigurationException(
                    'Column "' . $snake . '" was not selected but ' . $this->class->getName() . '::$' . $name . ' requires it.',
                );
            }
        }

        if ($this->usesConstructor) {
            return $this->class->newInstance(...$values);
        }
        $instance = $this->class->newInstance();
        foreach ($values as $name => $value) {
            $instance->{$name} = $value;
        }

        return $instance;
    }

    private function convert(mixed $value, ?ReflectionType $type): mixed
    {
        if ($value === null || !$type instanceof ReflectionNamedType) {
            return $value;
        }
        $name = $type->getName();

        return match (true) {
            // numeric arrives as string from PDO
            $name === 'float' && is_numeric($value) => (float) $value,
            $name === 'int' && is_string($value) && preg_match('/^-?\d+$/', $value) === 1 => (int) $value,
            $name === 'string' && (is_int($value) || is_float($value)) => (string) $value,
            is_subclass_of($name, BackedEnum::class) && (is_int($value) || is_string($value)) => $name::from($value),
            !is_string($value) => $value,
            $name === DateTimeInterface::class, $name === DateTimeImmutable::class => new DateTimeImmutable($value),
            $name === DateTime::class => new DateTime($value),
            default => $value,
        };
    }
}
