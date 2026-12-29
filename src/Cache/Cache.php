<?php

namespace Luany\Framework\Cache;

use Psr\SimpleCache\CacheInterface;

/**
 * Keeps values between requests: the result of a slow calculation, the answer
 * of an external API.
 *
 *   cache()->remember('rates', 3600, fn () => $api->rates());
 *   cache()->remember('stats', 3600, fn () => Order::query()->count(), watch: true);
 *
 * With watch: true the value is also forgotten when the data it was calculated
 * from changes through the application, as the page cache does with pages.
 *
 * It is a PSR-16 cache: set() and delete() are put() and forget(). Unlike the
 * standard, any key is accepted.
 *
 * A stored page that used a value is forgotten with it. A store that cannot be
 * used is reported and behaves as empty; it never breaks a request.
 */
final class Cache implements CacheInterface
{
    /**
     * @param (\Closure(): ?PageCache)|null      $pages     the page cache, when it is on
     * @param (\Closure(): ?string)|null         $unwatched why database reads cannot be watched now, or null
     * @param (\Closure(\Throwable): void)|null  $report    told when the store cannot be used
     */
    public function __construct(
        private readonly Store $store,
        private readonly ?\Closure $pages = null,
        private readonly ?\Closure $unwatched = null,
        private readonly ?\Closure $report = null,
    ) {}

    public function store(): Store
    {
        return $this->store;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $entry = $this->entry($key);

        return $entry === null ? $default : $entry['value'];
    }

    public function has(string $key): bool
    {
        return $this->entry($key) !== null;
    }

    /**
     * @param \DateInterval|int|null $ttl seconds; null: until it is forgotten
     */
    public function put(string $key, mixed $value, null|int|\DateInterval $ttl = null): bool
    {
        return $this->write($key, $value, self::expiry($ttl));
    }

    /**
     * Store only if the key has no value.
     */
    public function add(string $key, mixed $value, null|int|\DateInterval $ttl = null): bool
    {
        $expires = self::expiry($ttl);
        if ($expires !== null && $expires <= time()) {
            return false;
        }

        return (bool) $this->attempt(function () use ($key, $value, $expires): bool {
            $current = $this->store->get(self::key($key));

            return $this->live($current) === null
                && $this->store->replace(self::key($key), $current, self::pack($value, $expires), $expires)
                && $this->changed($key);
        });
    }

    /**
     * The stored value, or the result of $callback, which is then stored.
     *
     * With $watch, it is also forgotten when the rows and tables the callback
     * read change. Where that cannot be known (inside a transaction, with
     * PAGE_CACHE=false or a PDO of your own), nothing is stored and the callback
     * runs each time.
     *
     * @template T
     * @param \Closure(): T $callback
     * @return T
     */
    public function remember(string $key, null|int|\DateInterval $ttl, \Closure $callback, bool $watch = false): mixed
    {
        self::key($key);
        $recording = $watch ? $this->recording() : null;
        if ($watch && ($recording === null || ($this->unwatched !== null && ($this->unwatched)() !== null))) {
            return $callback();
        }

        $entry = $this->entry($key);
        if ($entry !== null) {
            return $entry['value'];
        }

        if ($recording === null) {
            $value = $callback();
            $this->write($key, $value, self::expiry($ttl), calculated: true);

            return $value;
        }

        $epoch = $this->attempt(fn (): ?string => $this->pages()?->store()->epoch());
        [$value, $versions, $inner] = $recording->capture($callback);
        if ($epoch !== null && ($this->unwatched === null || ($this->unwatched)() === null)) {
            $expires = self::expiry($ttl);
            $expires = $inner === null ? $expires : min($expires ?? $inner, $inner);
            $this->write($key, $value, $expires, $epoch, $versions, true);
        }

        return $value;
    }

    /** The value, which is then forgotten. */
    public function pull(string $key, mixed $default = null): mixed
    {
        $value = $this->get($key, $default);
        $this->forget($key);

        return $value;
    }

    public function forget(string $key): bool
    {
        return (bool) $this->attempt(function () use ($key): bool {
            $this->store->forget(self::key($key));

            return $this->changed($key);
        });
    }

    /** Forget everything, locks included. */
    public function flush(): bool
    {
        return (bool) $this->attempt(function (): bool {
            $this->store->flush();
            $this->pages()?->flush(); // any page may show a value

            return true;
        });
    }

    /**
     * Add to a number, or start from zero. Two processes at the same time both count.
     * A stored page that shows the result does not follow the number: read it with
     * get() for that. It throws when the store cannot be used, because there is no number to return.
     *
     * @param \DateInterval|int|null $ttl of a number that starts now; one that exists keeps its expiry
     */
    public function increment(string $key, int $by = 1, null|int|\DateInterval $ttl = null): int
    {
        for ($try = 0; $try < 200; $try++) {
            $current = $this->store->get(self::key($key));
            $entry   = $this->live($current);
            $value   = $entry['value'] ?? 0;
            if (!is_int($value)) {
                throw new \LogicException("The cache key [{$key}] holds a " . get_debug_type($value) . ', not an integer.');
            }
            $expires = $entry === null ? self::expiry($ttl) : $entry['expires'];
            if ($this->store->replace(self::key($key), $current, self::pack($value + $by, $expires), $expires)) {
                $this->changed($key);

                return $value + $by;
            }
            usleep(random_int(100, 2000));
        }

        throw new \RuntimeException("The cache key [{$key}] could not be changed: too many processes are changing it.");
    }

    public function decrement(string $key, int $by = 1, null|int|\DateInterval $ttl = null): int
    {
        return $this->increment($key, -$by, $ttl);
    }

    /** A lock other processes respect: see Lock. */
    public function lock(string $name, int $seconds): Lock
    {
        return new Lock($this->store, 'lock:' . $name, $seconds);
    }

    // ── PSR-16 ────────────────────────────────────────────────────────────────

    public function set(string $key, mixed $value, null|int|\DateInterval $ttl = null): bool
    {
        return $this->put($key, $value, $ttl);
    }

    public function delete(string $key): bool
    {
        return $this->forget($key);
    }

    public function clear(): bool
    {
        return $this->flush();
    }

    /**
     * @param iterable<string> $keys
     * @return array<string, mixed>
     */
    public function getMultiple(iterable $keys, mixed $default = null): array
    {
        $values = [];
        foreach ($keys as $key) {
            $values[$key] = $this->get((string) $key, $default);
        }

        return $values;
    }

    /** @param iterable<string, mixed> $values */
    public function setMultiple(iterable $values, null|int|\DateInterval $ttl = null): bool
    {
        $stored = true;
        foreach ($values as $key => $value) {
            $stored = $this->put((string) $key, $value, $ttl) && $stored;
        }

        return $stored;
    }

    /** @param iterable<string> $keys */
    public function deleteMultiple(iterable $keys): bool
    {
        $deleted = true;
        foreach ($keys as $key) {
            $deleted = $this->forget((string) $key) && $deleted;
        }

        return $deleted;
    }

    // ── Entries ───────────────────────────────────────────────────────────────

    /**
     * The entry while it holds. Whatever is being recorded depends on it from now on.
     *
     * @return array{value: mixed, expires: ?int, epoch: ?string, versions: array<string, string>}|null
     */
    private function entry(string $key): ?array
    {
        self::key($key);
        $this->recording()?->reading([self::tag($key)]); // before the read, so a change during it is noticed

        $entry = $this->attempt(fn (): ?array => $this->live($this->store->get(self::key($key))));
        if ($entry !== null) {
            $this->recording()?->used($entry['versions'], $entry['expires']);
        }

        return $entry;
    }

    /**
     * @return array{value: mixed, expires: ?int, epoch: ?string, versions: array<string, string>}|null
     */
    private function live(?string $stored): ?array
    {
        if ($stored === null) {
            return null;
        }
        try {
            $entry = @unserialize($stored);
        } catch (\Throwable) {
            return null; // a class changed since it was stored
        }
        if (!is_array($entry) || !array_key_exists('value', $entry) || ($entry['expires'] !== null && $entry['expires'] <= time())) {
            return null;
        }
        if ($entry['epoch'] !== null) {
            $store = $this->pages()?->store();
            if ($store === null || $store->epoch() !== $entry['epoch']
                || $store->versions(array_map('strval', array_keys($entry['versions']))) !== $entry['versions']) {
                return null; // the data it came from changed
            }
        }

        /** @var array{value: mixed, expires: ?int, epoch: ?string, versions: array<string, string>} */
        return $entry;
    }

    /** @param array<string, string> $versions */
    private function write(string $key, mixed $value, ?int $expires, ?string $epoch = null, array $versions = [], bool $calculated = false): bool
    {
        $name = self::key($key);
        if ($expires !== null && $expires <= time()) {
            return $this->forget($key);
        }
        $entry = self::pack($value, $expires, $epoch, $versions);

        return (bool) $this->attempt(function () use ($name, $key, $entry, $expires, $calculated): bool {
            $this->store->put($name, $entry, $expires);
            if ($calculated) {
                $this->recording()?->used([], $expires);
            }

            return $this->changed($key, $calculated);
        });
    }

    /**
     * Stored pages that used the key are out of date.
     *
     * @param bool $shown the page being rendered goes on with the new value
     */
    private function changed(string $key, bool $shown = false): bool
    {
        $pages = $this->pages();
        if ($pages !== null) {
            $tag     = self::tag($key);
            $version = $pages->store()->bump([$tag])[$tag];
            if ($shown) {
                $pages->recording()->replaced($tag, $version);
            }
        }

        return true;
    }

    /** @param array<string, string> $versions */
    private static function pack(mixed $value, ?int $expires, ?string $epoch = null, array $versions = []): string
    {
        try {
            return serialize(['value' => $value, 'expires' => $expires, 'epoch' => $epoch, 'versions' => $versions]);
        } catch (\Throwable $e) {
            throw new \InvalidArgumentException('This ' . get_debug_type($value) . ' cannot be cached: ' . $e->getMessage(), 0, $e);
        }
    }

    private function pages(): ?PageCache
    {
        return $this->pages === null ? null : ($this->pages)();
    }

    private function recording(): ?Recording
    {
        return $this->pages()?->recording();
    }

    /**
     * @template T
     * @param \Closure(): T $use
     * @return T|null
     */
    private function attempt(\Closure $use): mixed
    {
        try {
            return $use();
        } catch (\InvalidArgumentException $e) {
            throw $e;
        } catch (\Exception $e) {
            if ($this->report !== null) {
                ($this->report)($e);
            }

            return null;
        }
    }

    private static function key(string $key): string
    {
        return $key === '' ? throw new InvalidCacheKey('A cache key cannot be empty.') : 'data:' . $key;
    }

    /**
     * Each tag leaves a small file behind, so keys share 4096 of them: a key per
     * visitor must not fill the disk. At worst a page is rendered once more.
     */
    private static function tag(string $key): string
    {
        return 'cache:' . substr(sha1($key), 0, 3);
    }

    private static function expiry(null|int|\DateInterval $ttl): ?int
    {
        return match (true) {
            $ttl === null => null,
            is_int($ttl)  => time() + $ttl,
            default       => (new \DateTimeImmutable())->add($ttl)->getTimestamp(),
        };
    }
}
