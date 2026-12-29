<?php

namespace Luany\Framework\Cache;

/**
 * What the code being recorded depends on: tags, each with the version it had
 * before it was first read. The result still holds while every version does.
 *
 * @internal
 */
final class Recording
{
    private bool $active = false;

    /** @var array<string, string> */
    private array $versions = [];

    private ?int $expires = null;

    public function __construct(private readonly FilePageStore $store) {}

    public function start(): void
    {
        $this->reset();
        $this->active = true;
    }

    public function stop(): void
    {
        $this->active = false;
    }

    public function reset(): void
    {
        $this->active   = false;
        $this->versions = [];
        $this->expires  = null;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    /** @return array<string, string> */
    public function versions(): array
    {
        return $this->versions;
    }

    /** When something it used expires, if anything does. */
    public function expires(): ?int
    {
        return $this->expires;
    }

    /** @param array<int, string> $tags about to be read */
    public function reading(array $tags): void
    {
        if (!$this->active) {
            return;
        }
        $new = array_values(array_filter($tags, fn (string $tag): bool => !isset($this->versions[$tag])));
        if ($new !== []) {
            $this->versions += $this->store->versions($new);
        }
    }

    /**
     * Something with dependencies and an expiry of its own was used.
     *
     * @param array<string, string> $versions
     */
    public function used(array $versions, ?int $expires): void
    {
        if (!$this->active) {
            return;
        }
        $this->versions += $versions;
        if ($expires !== null) {
            $this->expires = min($this->expires ?? $expires, $expires);
        }
    }

    /** This code replaced what $tag stands for, and goes on with the new value. */
    public function replaced(string $tag, string $version): void
    {
        if ($this->active && isset($this->versions[$tag])) {
            $this->versions[$tag] = $version;
        }
    }

    /**
     * Record $callback on its own. What it read also counts for the recording it is part of.
     *
     * @template T
     * @param \Closure(): T $callback
     * @return array{T, array<string, string>, ?int} its result, versions and expiry
     */
    public function capture(\Closure $callback): array
    {
        [$active, $versions, $expires] = [$this->active, $this->versions, $this->expires];
        $this->start();
        try {
            $result = $callback();

            return [$result, $this->versions, $this->expires];
        } finally {
            [$inner, $innerExpires] = [$this->versions, $this->expires];
            [$this->active, $this->versions, $this->expires] = [$active, $versions, $expires];
            $this->used($inner, $innerExpires);
        }
    }
}
