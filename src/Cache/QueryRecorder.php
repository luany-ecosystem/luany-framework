<?php

namespace Luany\Framework\Cache;

use Luany\Database\Cache\Dependencies;
use Luany\Database\Cache\SqlDependencies;
use Luany\Database\Connection;
use Luany\Database\QueryObserver;

/**
 * Watches the application's Connection for the page cache.
 *
 * Every write, in any request or command that booted the Kernel, invalidates
 * the tags it touched once the data is committed. While a page is recorded,
 * every read adds its tags, with the tag versions taken BEFORE the statement
 * runs: a write that lands while the page is built changes a version the page
 * already holds, so the stored page is stale from the start and never served.
 */
final class QueryRecorder implements QueryObserver
{
    private bool $recording = false;

    /** @var array<string, string> tag → version seen before the first read of it */
    private array $versions = [];

    private bool $wrote = false;

    private ?Dependencies $last = null;

    private ?string $lastSql = null;

    /** @param (\Closure(\Throwable): void)|null $report told when a write could not invalidate its pages */
    public function __construct(
        private readonly FilePageStore $store,
        private readonly ?\Closure $report = null,
    ) {}

    public function start(): void
    {
        $this->recording = true;
        $this->versions = [];
        $this->wrote = false;
    }

    /** Only what is written from now on counts for wrote(). */
    public function forgetWrites(): void
    {
        $this->wrote = false;
    }

    /** Stop recording (the versions stay available until reset() or the next start()). */
    public function stop(): void
    {
        $this->recording = false;
    }

    public function isRecording(): bool
    {
        return $this->recording;
    }

    /** @return array<string, string> */
    public function versions(): array
    {
        return $this->versions;
    }

    /** Whether the recorded request wrote to the database. */
    public function wrote(): bool
    {
        return $this->wrote;
    }

    public function reset(): void
    {
        $this->recording = false;
        $this->versions = [];
        $this->wrote = false;
        $this->last = null;
        $this->lastSql = null;
    }

    public function querying(string $sql, array $bindings, Connection $connection): void
    {
        $deps = SqlDependencies::analyse($sql, $bindings);
        $this->last = $deps;
        $this->lastSql = $sql;

        if (!$this->recording || $deps->reads === []) {
            return;
        }

        $new = array_values(array_filter($deps->reads, fn (string $tag): bool => !isset($this->versions[$tag])));
        if ($new !== []) {
            $this->versions += $this->store->versions($new); // never throws: a tag that cannot be read has the initial version
        }
    }

    public function queried(string $sql, array $bindings, Connection $connection): void
    {
        $deps = $this->lastSql === $sql && $this->last !== null ? $this->last : SqlDependencies::analyse($sql, $bindings);
        $this->last = null;
        $this->lastSql = null;

        if (!$deps->writes) {
            return;
        }

        if ($this->recording) {
            $this->wrote = true;
        }

        $lastInsertId = null;
        // Without the new key, every row of the table is invalidated. PostgreSQL is not asked: LASTVAL()
        // may be the key of another table, and fails when there is none, which aborts the transaction.
        if ($deps->insertedInto !== null && $connection->getDriverName() !== 'pgsql') {
            try {
                $lastInsertId = $connection->lastInsertId();
            } catch (\Throwable) {
                // no key available
            }
        }
        $tags = $deps->invalidatesAfter($lastInsertId);
        $connection->afterCommit(function () use ($tags): void {
            $this->invalidate($tags);
        });
    }

    /**
     * The data is already committed: whatever happens here must not reach the
     * code that wrote it.
     *
     * @param array<int, string> $tags
     */
    public function invalidate(array $tags): void
    {
        try {
            if (in_array(Dependencies::EVERYTHING, $tags, true)) {
                $this->store->newEpoch();
                return;
            }
            $this->store->bump($tags);
        } catch (\Throwable $e) {
            // A lost invalidation would serve stale pages: forget them all instead.
            try {
                $this->store->newEpoch();
            } catch (\Throwable) {
                // Pages stored by a process that can write stay until their TTL.
            }
            if ($this->report !== null) {
                ($this->report)($e);
            }
        }
    }
}
