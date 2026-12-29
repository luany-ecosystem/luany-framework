<?php

namespace Luany\Framework\Schedule;

use Luany\Framework\Cache\Cache;
use Luany\Framework\Queue\Job;

/**
 * Tasks that run at set times, in bootstrap/schedule.php:
 *
 *   schedule()->call('prune tokens', fn () => apiTokens()->prune())->daily('03:00');
 *   schedule()->job(new SendReport())->weekdays('08:00');
 *
 * One line of cron runs them all:
 *
 *   * * * * * cd /var/www/app && vendor/bin/luany schedule:run >> /dev/null 2>&1
 */
final class Schedule
{
    /** @var array<string, Task> */
    private array $tasks = [];

    /**
     * @param \Closure(): Cache $cache
     * @param \Closure(): void  $reset
     * @param (\Closure(\Throwable): void)|null $log what a task throws: nobody reads the output of cron
     */
    public function __construct(private readonly \Closure $cache, private readonly \Closure $reset, private readonly ?\Closure $log = null) {}

    /** @param callable(): mixed $work */
    public function call(string $name, callable $work): Task
    {
        if (isset($this->tasks[$name])) {
            throw new \InvalidArgumentException("There are two scheduled tasks named [{$name}].");
        }

        return $this->tasks[$name] = new Task($name, \Closure::fromCallable($work));
    }

    /** Dispatch a job: the way for work that takes long, as tasks run one after the other. */
    public function job(Job $job, string $queue = 'default', ?string $name = null): Task
    {
        return $this->call($name ?? $job::class, static fn () => dispatch($job, queue: $queue));
    }

    /** @return list<Task> */
    public function tasks(): array
    {
        return array_values($this->tasks);
    }

    /**
     * Run what is due at $now. One that fails does not stop the others.
     *
     * @param callable(string, Task, ?\Throwable, float): void $report what happened: done, failed, skipped, running
     * @return int how many failed
     */
    public function run(\DateTimeImmutable $now, callable $report): int
    {
        // Decided first: a slow task must not make the next ones miss their minute.
        $due    = array_filter($this->tasks, static fn (Task $task): bool => $task->isDue($now));
        $failed = 0;
        foreach ($due as $task) {
            $start = microtime(true);
            $lock  = null;
            try {
                if (!$task->allowed()) {
                    $report('skipped', $task, null, 0.0);
                    continue;
                }
                if ($task->lockSeconds() !== null) {
                    $lock = ($this->cache)()->lock('luany.schedule.' . $task->name, $task->lockSeconds());
                    if (!$lock->acquire()) {
                        $lock = null;
                        $report('running', $task, null, 0.0);
                        continue;
                    }
                }
                ($task->run)();
                $report('done', $task, null, microtime(true) - $start);
            } catch (\Throwable $e) {
                $failed++;
                if ($this->log !== null) {
                    ($this->log)($e);
                }
                $report('failed', $task, $e, microtime(true) - $start);
            } finally {
                $lock?->release();
                try {
                    ($this->reset)();
                } catch (\Throwable $e) {
                    $report('failed', $task, $e, 0.0);
                }
            }
        }

        return $failed;
    }
}
