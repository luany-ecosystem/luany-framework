<?php

namespace Luany\Framework\Queue;

/**
 * Runs each job at once, where it was dispatched: no worker, no retries, no
 * delay. What it throws reaches the caller. For development and tests.
 */
final class SyncQueue implements Queue
{
    /** @param \Closure(Job): void $run */
    public function __construct(private readonly \Closure $run) {}

    public function push(Job $job, int $delay = 0, string $queue = 'default'): string
    {
        // Through the same format, so that a job that cannot be stored fails here too.
        $job = unserialize(serialize($job));
        \assert($job instanceof Job);
        try {
            ($this->run)($job);
        } catch (\Throwable $e) {
            $job->failed($e);
            throw $e;
        }

        return bin2hex(random_bytes(12));
    }
}
