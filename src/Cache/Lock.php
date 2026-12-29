<?php

namespace Luany\Framework\Cache;

/**
 * Lets one process at a time do something: cache()->lock('import', 300).
 *
 *   $lock = cache()->lock('import', seconds: 300);
 *   if ($lock->acquire()) {
 *       try { … } finally { $lock->release(); }
 *   }
 *
 * It frees itself after the given seconds, in case the process stops: give more
 * than the work can take.
 */
final class Lock
{
    private ?string $entry = null;

    public function __construct(
        private readonly Store $store,
        private readonly string $key,
        private readonly int $seconds,
    ) {
        if ($seconds < 1) {
            throw new \InvalidArgumentException('A lock lasts at least 1 second.');
        }
    }

    /** @param float $wait seconds to keep trying when another process holds it */
    public function acquire(float $wait = 0): bool
    {
        $until = microtime(true) + $wait;
        do {
            $current = $this->store->get($this->key);
            if ($current === null || (int) $current <= time()) {
                $expires = time() + $this->seconds + 1; // time() has lost the fraction of the current second
                $entry   = $expires . ':' . bin2hex(random_bytes(12));
                if ($this->store->replace($this->key, $current, $entry, $expires)) {
                    $this->entry = $entry;

                    return true;
                }
            }
            $left = $until - microtime(true);
            if ($left > 0) {
                usleep((int) (min($left, 0.05) * 1_000_000));
            }
        } while ($left > 0);

        return false;
    }

    /** Free it. False if it was not ours any more: it expired and may be another process's. */
    public function release(): bool
    {
        if ($this->entry === null) {
            return false;
        }
        $entry       = $this->entry;
        $this->entry = null;

        return $this->store->forget($this->key, $entry) && (int) $entry > time();
    }
}
