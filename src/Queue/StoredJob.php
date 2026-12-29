<?php

namespace Luany\Framework\Queue;

/** @internal A job that a worker took from the table. */
final class StoredJob
{
    public function __construct(
        public readonly string $id,
        public readonly string $queue,
        public readonly string $payload,
        public readonly string $name,
        public readonly int $attempt,
        public readonly int $tries,
        public readonly int $timeout,
    ) {}
}
