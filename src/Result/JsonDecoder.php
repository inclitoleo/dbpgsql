<?php

declare(strict_types=1);

namespace Inclitoleo\Pgsql\Result;

use Inclitoleo\Pgsql\Value\Json;
use JsonException;
use PDOStatement;

/**
 * Decodes the json/jsonb columns of one result set, by their real database type.
 *
 * PDO needs extra catalog queries to report a column type, so it is only asked about
 * columns whose first non-null value is valid JSON. Any other column cannot be JSON,
 * and text that merely looks like JSON is still told apart by its type.
 */
final class JsonDecoder
{
    /** @var array<int|string, bool> decided for this result set */
    private array $isJson = [];

    /** @var array<int|string, int>|null column position by name */
    private ?array $positions = null;

    /**
     * @param array<int|string, bool> $known types already looked up for this SQL, shared between runs
     */
    public function __construct(private readonly PDOStatement $statement, private array &$known)
    {
    }

    /**
     * @param array<int|string, mixed> $row
     * @return array<int|string, mixed>
     */
    public function decode(array $row): array
    {
        foreach ($row as $name => $value) {
            if (!is_string($value) || ($this->isJson[$name] ?? true) === false) {
                continue;
            }

            try {
                $decoded = Json::decode($value);
            } catch (JsonException) {
                $this->isJson[$name] = false;
                continue;
            }

            if ($this->isJson[$name] ??= $this->known[$name] ??= $this->lookUp($name, $row)) {
                $row[$name] = $decoded;
            }
        }

        return $row;
    }

    /**
     * @param array<int|string, mixed> $row
     */
    private function lookUp(int|string $name, array $row): bool
    {
        $this->positions ??= $this->positions($row);
        $meta = $this->statement->getColumnMeta($this->positions[$name]) ?: [];

        return in_array($meta['native_type'] ?? '', ['json', 'jsonb'], true);
    }

    /**
     * @param array<int|string, mixed> $row
     * @return array<int|string, int>
     */
    private function positions(array $row): array
    {
        $count = $this->statement->columnCount();
        if (count($row) === $count) {
            return array_flip(array_keys($row));
        }

        // Repeated names (SELECT a.*, b.*): the last one wins, as in PDO.
        $positions = [];
        for ($i = 0; $i < $count; $i++) {
            $positions[($this->statement->getColumnMeta($i) ?: [])['name'] ?? $i] = $i;
        }

        return $positions;
    }
}
