<?php

namespace Luany\Framework\Tests\Queue;

use Luany\Framework\Application;
use Luany\Framework\Queue\Job;

/** What the jobs below did. */
final class Done
{
    /** @var list<mixed> */
    public static array $log = [];
}

final class RecordJob extends Job
{
    public function __construct(private readonly string $text, protected ?\DateTimeImmutable $when = null) {}

    public function handle(Application $app): void
    {
        Done::$log[] = $this->text . ($this->when?->format('Y') ?? '') . ($app->has('config') ? '' : '!');
    }
}

final class FailingJob extends Job
{
    public int $tries = 2;

    public function handle(): void
    {
        app('db')->beginTransaction();
        config(['leak' => 'yes']);
        throw new \DomainException("no\0 good: " . config('leak'));
    }

    public function failed(\Throwable $error): void
    {
        Done::$log[] = 'failed: ' . $error::class;
    }
}

final class SlowJob extends Job
{
    public int $tries = 1;
    public int $timeout = 1;

    public function handle(): void
    {
        try {
            $end = microtime(true) + 4;
            while (microtime(true) < $end) {
                usleep(20000);
            }
        } catch (\Exception) {
            Done::$log[] = 'swallowed';
        }
        Done::$log[] = 'finished';
    }
}

final class ModelJob extends Job
{
    /** @param array<mixed> $list */
    public function __construct(public QueueNote $note, public array $list = []) {}

    public function handle(): void
    {
        Done::$log[] = $this->note->body . count($this->list);
        $this->note->body = 'changed by the job';
        $this->note->save();
    }
}

class QueueNote extends \Luany\Database\Model
{
    protected string $table = 'queue_notes';
    /** @var array<int, string> */
    protected array $fillable = ['body'];
    protected bool $timestamps = false;
}

final class ClosureJob extends Job
{
    public function __construct(public \Closure $work) {}

    public function handle(): void {}
}

final class BadBackoffJob extends Job
{
    public function handle(): void
    {
        throw new \DomainException('the job');
    }

    public function backoff(int $attempt): int
    {
        throw new \LogicException('the wait');
    }
}
