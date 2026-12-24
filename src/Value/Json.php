<?php

declare(strict_types=1);

namespace Inclitoleo\Pgsql\Value;

use Inclitoleo\Pgsql\Exception\ConfigurationException;
use JsonException;
use JsonSerializable;

/**
 * Forces a value to be sent as JSON. Arrays already are; use it for scalars
 * (`Json::of('text')`) and for empty objects (`Json::of((object) [])`).
 */
final class Json implements JsonSerializable
{
    private function __construct(public readonly mixed $value)
    {
    }

    public static function of(mixed $value): self
    {
        return new self($value);
    }

    public static function encode(mixed $value): string
    {
        try {
            return json_encode(
                $value,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION,
            );
        } catch (JsonException $e) {
            throw new ConfigurationException('Value cannot be encoded as JSON: ' . $e->getMessage(), previous: $e);
        }
    }

    public function jsonSerialize(): mixed
    {
        return $this->value;
    }

    /**
     * Objects become associative arrays; integers beyond PHP's range stay as strings.
     */
    public static function decode(string $json): mixed
    {
        return json_decode($json, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
    }
}
