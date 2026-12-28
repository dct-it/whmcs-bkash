<?php

declare(strict_types=1);

namespace DCTIT\Bkash\Tools;

use DCTIT\Bkash\Api\KeyValueStore;

/** In-memory KeyValueStore so the API layer can be exercised without WHMCS. */
final class ArrayKeyValueStore implements KeyValueStore
{
    private array $data = [];

    public function get(string $key): ?array
    {
        return $this->data[$key] ?? null;
    }

    public function put(string $key, array $value): void
    {
        $this->data[$key] = $value;
    }

    public function forget(string $key): void
    {
        unset($this->data[$key]);
    }

    public function all(): array
    {
        return $this->data;
    }
}
