<?php

namespace Luany\Framework\Cache;

/** In memory, for tests: gone when the process ends. */
final class ArrayStore implements Store
{
    /** @var array<string, string> */
    private array $entries = [];

    public function get(string $key): ?string
    {
        return $this->entries[$key] ?? null;
    }

    public function put(string $key, string $entry, ?int $expires): void
    {
        $this->entries[$key] = $entry;
    }

    public function replace(string $key, ?string $expected, string $entry, ?int $expires): bool
    {
        if ($this->get($key) !== $expected) {
            return false;
        }
        $this->entries[$key] = $entry;

        return true;
    }

    public function forget(string $key, ?string $expected = null): bool
    {
        $current = $this->get($key);
        if ($current === null || ($expected !== null && $current !== $expected)) {
            return false;
        }
        unset($this->entries[$key]);

        return true;
    }

    public function flush(): void
    {
        $this->entries = [];
    }
}
