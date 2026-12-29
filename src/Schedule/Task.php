<?php

namespace Luany\Framework\Schedule;

/** One task of the schedule and when it runs. Without a time, every minute. */
final class Task
{
    private Cron $cron;
    private ?\DateTimeZone $timezone = null;
    private ?int $lockSeconds = null;
    /** @var list<\Closure(): bool> */
    private array $conditions = [];

    /** @param \Closure(): mixed $run */
    public function __construct(public readonly string $name, public readonly \Closure $run)
    {
        $this->cron = new Cron('* * * * *');
    }

    /** Minute, hour, day of the month, month, day of the week. */
    public function cron(string $expression): self
    {
        $this->cron = new Cron($expression);

        return $this;
    }

    public function everyMinute(): self
    {
        return $this->cron('* * * * *');
    }

    /** At the minutes of the hour that are multiples of $minutes: 5, 10, 15, 30… */
    public function everyMinutes(int $minutes): self
    {
        if ($minutes < 1 || $minutes > 30 || 60 % $minutes !== 0) {
            throw new \InvalidArgumentException('everyMinutes() takes a number that divides 60: 2, 5, 10, 15, 20, 30…');
        }

        return $this->cron("*/{$minutes} * * * *");
    }

    public function hourly(int $minute = 0): self
    {
        return $this->cron("{$minute} * * * *");
    }

    /** @param string $time 'HH:MM' */
    public function daily(string $time = '00:00'): self
    {
        return $this->cron(self::time($time) . ' * * *');
    }

    /** Monday to Friday. */
    public function weekdays(string $time = '00:00'): self
    {
        return $this->cron(self::time($time) . ' * * 1-5');
    }

    /** @param int $day 0 (Sunday) to 6 (Saturday) */
    public function weekly(int $day = 1, string $time = '00:00'): self
    {
        return $this->cron(self::time($time) . " * * {$day}");
    }

    /** @param int $day of the month; one that a month does not have is skipped */
    public function monthly(int $day = 1, string $time = '00:00'): self
    {
        return $this->cron(self::time($time) . " {$day} * *");
    }

    /** The time zone of its times; by default the application's. */
    public function timezone(string $timezone): self
    {
        $this->timezone = new \DateTimeZone($timezone);

        return $this;
    }

    /** @param callable(): bool $condition asked when it is time */
    public function when(callable $condition): self
    {
        $this->conditions[] = \Closure::fromCallable($condition);

        return $this;
    }

    /**
     * Skip it while the time before is still running.
     *
     * @param int $seconds after which the time before is taken for dead
     */
    public function withoutOverlapping(int $seconds = 3600): self
    {
        $this->lockSeconds = $seconds;

        return $this;
    }

    public function lockSeconds(): ?int
    {
        return $this->lockSeconds;
    }

    public function expression(): string
    {
        return $this->cron->expression;
    }

    public function isDue(\DateTimeImmutable $now): bool
    {
        return $this->cron->matches($this->local($now));
    }

    public function allowed(): bool
    {
        foreach ($this->conditions as $condition) {
            if ($condition() !== true) {
                return false;
            }
        }

        return true;
    }

    public function next(\DateTimeImmutable $now): ?\DateTimeImmutable
    {
        return $this->cron->next($this->local($now));
    }

    private function local(\DateTimeImmutable $time): \DateTimeImmutable
    {
        return $time->setTimezone($this->timezone ?? new \DateTimeZone(date_default_timezone_get()));
    }

    private static function time(string $time): string
    {
        if (preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/D', $time, $m) !== 1) {
            throw new \InvalidArgumentException("Invalid time [{$time}]: use HH:MM.");
        }

        return (int) $m[2] . ' ' . (int) $m[1];
    }
}
