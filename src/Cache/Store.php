<?php

namespace Luany\Framework\Cache;

/**
 * Where the data cache keeps its entries. Implement it to use another place
 * (Redis, Memcached, a table) and bind it as [cache.store] in a provider.
 *
 * Entries are strings that carry their own expiry: a store may return one that
 * has expired, and $expires only tells when it can be deleted.
 */
interface Store
{
    public function get(string $key): ?string;

    /** @param int|null $expires Unix time; null: never */
    public function put(string $key, string $entry, ?int $expires): void;

    /**
     * Store only if the current entry is still $expected (null: there is none),
     * in one step that no other process can interrupt.
     */
    public function replace(string $key, ?string $expected, string $entry, ?int $expires): bool;

    /**
     * Delete, only if the entry is still $expected when it is given.
     *
     * @return bool whether an entry was deleted
     */
    public function forget(string $key, ?string $expected = null): bool;

    public function flush(): void;
}
