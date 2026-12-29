<?php

namespace Luany\Framework\Queue;

/**
 * Runs the jobs of a DatabaseQueue, one at a time (luany queue:work).
 *
 * After each job the application is reset, as between two requests of a
 * worker: no user, configuration or open transaction passes to the next.
 */
final class Worker
{
    private bool $stop = false;

    /**
     * @param \Closure(Job): void                                       $run
     * @param \Closure(): void                                          $reset
     * @param \Closure(string, StoredJob, ?\Throwable, float): void     $report what happened: done, retry, failed; and the seconds it took
     * @param \Closure(): bool                                          $shouldStop asked between jobs (luany queue:restart)
     */
    public function __construct(
        private readonly DatabaseQueue $queue,
        private readonly \Closure $run,
        private readonly \Closure $reset,
        private readonly \Closure $report,
        private readonly \Closure $shouldStop,
    ) {}

    /**
     * @param list<string> $queues  the first ones first
     * @param bool $untilEmpty      stop when there is nothing to do
     * @param int  $sleep           seconds to wait when there is nothing to do
     * @param int  $maxJobs         stop after this many (0: no limit)
     * @param int  $maxSeconds      stop after this long (0: no limit)
     * @param int  $memory          stop above this many MB
     * @return int jobs run
     */
    public function work(array $queues = ['default'], bool $untilEmpty = false, int $sleep = 1, int $maxJobs = 0, int $maxSeconds = 0, int $memory = 128): int
    {
        $this->listenToSignals();
        $start = microtime(true);
        $count = 0;
        while (!$this->stop && !($this->shouldStop)()) {
            $job = $this->queue->take($queues);
            if ($job !== null) {
                $this->process($job);
                $count++;
            } elseif ($untilEmpty) {
                break;
            } else {
                sleep(max(1, $sleep)); // a signal interrupts it
            }
            if (($maxJobs > 0 && $count >= $maxJobs)
                || ($maxSeconds > 0 && microtime(true) - $start >= $maxSeconds)
                || memory_get_usage(true) > $memory * 1048576) {
                break;
            }
        }

        return $count;
    }

    /** Finish the job it is doing, then stop. */
    public function stop(): void
    {
        $this->stop = true;
    }

    private function process(StoredJob $stored): void
    {
        $start = microtime(true);
        $job   = null;
        $error = null;
        $final = false;
        try {
            if ($stored->attempt > $stored->tries) {
                $final = true;
                throw new QueueException('The worker stopped while it was running this job, on its last try (out of memory, killed or over its time).');
            }
            try {
                $job = $this->queue->open($stored);
            } catch (QueueException $e) {
                $final = true;
                throw $e;
            }
            $this->within($stored->timeout, fn () => ($this->run)($job));
        } catch (\Throwable $e) {
            $error = $e;
        }

        // First: a transaction the job left open would take what follows with it.
        try {
            ($this->reset)();
        } catch (\Throwable $e) {
            $error ??= $e;
        }

        if ($error === null) {
            $this->queue->done($stored);
            ($this->report)('done', $stored, null, microtime(true) - $start);

            return;
        }
        if (!$final && $stored->attempt < $stored->tries) {
            $wait = 60;
            $wrong = null;
            try {
                $wait = $job?->backoff($stored->attempt) ?? $wait;
            } catch (\Throwable $wrong) {
            }
            $this->queue->retryLater($stored, $wait);
            ($this->report)('retry', $stored, $error, microtime(true) - $start);
            if ($wrong !== null) {
                ($this->report)('retry', $stored, $wrong, 0.0);
                ($this->reset)();
            }

            return;
        }
        if ($this->queue->fail($stored, self::describe($error))) {
            ($this->report)('failed', $stored, $error, microtime(true) - $start);
            try {
                $job ??= $final && $stored->attempt > $stored->tries ? $this->queue->open($stored) : null;
                $job?->failed($error);
            } catch (\Throwable $e) {
                ($this->report)('failed', $stored, $e, 0.0);
            }
            ($this->reset)();
        }
    }

    /** @param \Closure(): void $work */
    private function within(int $seconds, \Closure $work): void
    {
        if (!function_exists('pcntl_alarm')) {
            $work();

            return;
        }
        pcntl_signal(SIGALRM, static fn () => throw new TimedOut("It took more than {$seconds} seconds."));
        pcntl_alarm($seconds);
        try {
            $work();
        } finally {
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, SIG_DFL);
        }
    }

    private function listenToSignals(): void
    {
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            foreach ([SIGTERM, SIGINT, SIGQUIT] as $signal) {
                pcntl_signal($signal, fn () => $this->stop());
            }
        }
    }

    /** Without the arguments of each call: they may be passwords or tokens. */
    private static function describe(\Throwable $error): string
    {
        $text = $error::class . ': ' . $error->getMessage() . "\n  at {$error->getFile()}:{$error->getLine()}";
        foreach (array_slice($error->getTrace(), 0, 20) as $call) {
            $text .= "\n  " . ($call['class'] ?? '') . ($call['type'] ?? '') . $call['function'] . '()'
                . (isset($call['file']) ? " {$call['file']}:" . ($call['line'] ?? 0) : '');
        }

        return $text;
    }
}
