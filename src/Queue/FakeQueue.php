<?php

namespace Luany\Framework\Queue;

/** Keeps the jobs without running them (TestCase::fakeQueue()). */
final class FakeQueue implements Queue
{
    /** @var list<array{job: Job, delay: int, queue: string}> */
    public array $pushed = [];

    public function push(Job $job, int $delay = 0, string $queue = 'default'): string
    {
        serialize($job); // one that cannot be stored fails in the test too
        $this->pushed[] = ['job' => $job, 'delay' => $delay, 'queue' => $queue];

        return (string) count($this->pushed);
    }

    /**
     * The jobs of a class that were dispatched.
     *
     * @template T of Job
     * @param class-string<T> $class
     * @return list<T>
     */
    public function jobs(string $class): array
    {
        $jobs = [];
        foreach ($this->pushed as $pushed) {
            if ($pushed['job'] instanceof $class) {
                $jobs[] = $pushed['job'];
            }
        }

        return $jobs;
    }
}
