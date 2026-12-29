<?php

namespace Luany\Framework\Tests\Queue;

use Luany\Framework\Application;
use Luany\Framework\Http\Kernel;
use Luany\Framework\Mail\SendMessage;
use Luany\Framework\Queue\DatabaseQueue;
use Luany\Framework\Queue\QueueException;
use Luany\Framework\Testing\TestCase;

require_once __DIR__ . '/Jobs.php';

final class QueueTest extends TestCase
{
    /** @var list<string> */
    private array $events = [];

    protected function createApplication(): Application
    {
        $app = require dirname(__DIR__) . '/Fixtures/http-app/bootstrap/app.php';
        $app->singleton('queue.database', fn (Application $app) => new DatabaseQueue(fn () => $app->make('connection'), str_repeat('k', 32)));

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        Done::$log = [];
        config(['queue.default' => 'database']);
        app('config')->keep();
        DatabaseQueue::dropTables(app('db'));
        DatabaseQueue::createTables(app('db'));
        app('db')->exec('DROP TABLE IF EXISTS queue_notes');
        app('db')->exec('CREATE TABLE queue_notes (id INTEGER PRIMARY KEY, body TEXT)');
    }

    private function queue(): DatabaseQueue
    {
        $queue = app('queue.database');
        $this->assertInstanceOf(DatabaseQueue::class, $queue);

        return $queue;
    }

    /** @param list<string> $queues */
    private function work(array $queues = ['default'], int $maxJobs = 0): int
    {
        $kernel = $this->app->make(Kernel::class);
        \assert($kernel instanceof Kernel);

        return $kernel->queueWorker(function (string $event, $job, ?\Throwable $e): void {
            $this->events[] = $event . ($e === null ? '' : ' ' . $e::class);
        })->work($queues, untilEmpty: true, maxJobs: $maxJobs);
    }

    public function test_jobs_run_in_order_with_what_they_were_given(): void
    {
        dispatch(new RecordJob('a', new \DateTimeImmutable('2020-01-01')));
        dispatch(new RecordJob('b'));
        $this->assertSame([], Done::$log);
        $this->assertSame(2, $this->queue()->count());
        $this->assertSame(2, $this->work());
        $this->assertSame(['a2020', 'b'], Done::$log);
        $this->assertSame(0, $this->queue()->count());
    }

    public function test_delays_and_queues(): void
    {
        dispatch(new RecordJob('later'), delay: 60);
        dispatch(new RecordJob('low'), queue: 'low');
        dispatch(new RecordJob('normal'));
        $this->assertSame(1, $this->work(['default']));
        dispatch(new RecordJob('high'), queue: 'high');
        $this->work(['high', 'low']);
        $this->assertSame(['normal', 'high', 'low'], Done::$log);
        app('db')->exec('UPDATE jobs SET available_at = 0');
        $this->work();
        $this->assertSame('later', end(Done::$log));
    }

    public function test_a_failure_is_tried_again_and_then_kept(): void
    {
        dispatch(new FailingJob());
        $this->work();
        $this->assertSame(['retry DomainException'], $this->events);
        $wait = (int) app('db')->query('SELECT available_at FROM jobs')->fetchColumn() - time();
        $this->assertEqualsWithDelta(10, $wait, 2);
        $this->assertFalse(app('db')->inTransaction(), 'the transaction it left open');
        $this->assertNull(config('leak'), 'the configuration it changed');

        app('db')->exec('UPDATE jobs SET available_at = 0');
        $this->work();
        $this->assertSame(['retry DomainException', 'failed DomainException'], $this->events);
        $this->assertSame(['failed: DomainException'], Done::$log);
        [$failed] = $this->queue()->failed();
        $this->assertSame(FailingJob::class, $failed['name']);
        $this->assertStringContainsString('no good: yes', $failed['error']);

        $this->assertSame(0, $this->queue()->retry('nope'));
        $this->assertSame(1, $this->queue()->retry($failed['id']));
        $this->assertSame([[], 1], [$this->queue()->failed(), $this->queue()->count()]);
        $this->work();
        $this->assertSame('retry DomainException', end($this->events), 'its tries start again');
    }

    public function test_a_job_that_takes_too_long_is_stopped(): void
    {
        if (!function_exists('pcntl_alarm')) {
            $this->markTestSkipped('Needs pcntl.');
        }
        dispatch(new SlowJob());
        dispatch(new RecordJob('next'));
        $this->work();
        $this->assertSame(['next'], Done::$log);
        $this->assertStringContainsString('more than 1 seconds', $this->queue()->failed()[0]['error']);
    }

    public function test_a_job_whose_worker_died_is_taken_again_and_not_for_ever(): void
    {
        dispatch(new FailingJob());
        $first = $this->queue()->take(['default']);
        $this->assertNotNull($first);
        $this->assertNull($this->queue()->take(['default']), 'it is running');
        app('db')->exec('UPDATE jobs SET available_at = 0');
        $second = $this->queue()->take(['default']);
        $this->assertSame(2, $second?->attempt);

        // The first worker was only slow: what it says does not count any more.
        $this->queue()->done($first);
        $this->queue()->retryLater($first, 0);
        $this->assertFalse($this->queue()->fail($first, 'x'));
        $this->assertSame([1, []], [$this->queue()->count(), $this->queue()->failed()]);

        app('db')->exec('UPDATE jobs SET available_at = 0');
        $this->work();
        $this->assertSame(['failed ' . QueueException::class], $this->events);
        $this->assertSame(['failed: ' . QueueException::class], Done::$log, 'failed() is called, handle() is not');
    }

    public function test_a_job_dispatched_in_a_transaction_that_is_undone_does_not_exist(): void
    {
        try {
            app('connection')->transaction(function (): void {
                dispatch(new RecordJob('x'));
                throw new \RuntimeException();
            });
        } catch (\RuntimeException) {
        }
        $this->assertSame(0, $this->queue()->count());
    }

    public function test_a_row_written_by_someone_else_is_not_read(): void
    {
        dispatch(new RecordJob('x'));
        $payload = (string) app('db')->query('SELECT payload FROM jobs')->fetchColumn();
        $forged  = substr($payload, 0, 64) . base64_encode(serialize(new RecordJob('forged')));
        app('db')->prepare('UPDATE jobs SET payload = ?')->execute([$forged]);
        $this->work();
        $this->assertSame([], Done::$log);
        $this->assertStringContainsString('signature', $this->queue()->failed()[0]['error']);
    }

    public function test_models_are_read_again(): void
    {
        $note = QueueNote::create(['body' => 'old']);
        dispatch(new ModelJob($note, [$note, 'x']));
        $this->assertStringNotContainsString('old', (string) base64_decode(substr((string) app('db')->query('SELECT payload FROM jobs')->fetchColumn(), 64)));
        app('db')->exec("UPDATE queue_notes SET body = 'new'");
        $this->work();
        $this->assertSame(['new2'], Done::$log);

        dispatch(new ModelJob($note));
        app('db')->exec('DELETE FROM queue_notes');
        $this->work();
        $this->assertStringContainsString('was deleted', $this->queue()->failed()[0]['error']);
    }

    public function test_a_job_changes_what_the_cache_keeps(): void
    {
        $note = QueueNote::create(['body' => 'old']);
        $read = fn () => cache()->remember('note', 600, fn () => QueueNote::find($note->getKey())?->body, watch: true);
        $this->assertSame('old', $read());
        dispatch(new ModelJob($note));
        $this->work();
        $this->assertSame('changed by the job', $read());
    }

    public function test_what_cannot_be_kept_is_refused_when_it_is_dispatched(): void
    {
        foreach (['database', 'sync'] as $driver) {
            config(['queue.default' => $driver]);
            $this->app->forgetInstance('queue');
            foreach ([new ClosureJob(fn () => 1), new ModelJob(new QueueNote())] as $job) {
                try {
                    dispatch($job);
                    $this->fail($driver);
                } catch (\InvalidArgumentException) {
                    $this->addToAssertionCount(1);
                }
            }
        }
    }

    public function test_workers_stop_when_asked(): void
    {
        $kernel = $this->app->make(Kernel::class);
        \assert($kernel instanceof Kernel);
        dispatch(new RecordJob('a'));
        dispatch(new RecordJob('b'));
        $worker = $kernel->queueWorker(function () use ($kernel): void {
            $kernel->restartQueueWorkers();
        });
        $this->assertSame(1, $worker->work());
        $this->assertSame(1, $this->work(), 'one that starts afterwards works');
        dispatch(new RecordJob('c'));
        dispatch(new RecordJob('d'));
        $this->assertSame(1, $this->work(maxJobs: 1));
    }

    public function test_clearing_the_cache_does_not_undo_a_restart(): void
    {
        $kernel = $this->app->make(Kernel::class);
        \assert($kernel instanceof Kernel);
        foreach (['first restart', 'later one'] as $case) {
            dispatch(new RecordJob('a'));
            dispatch(new RecordJob('b'));
            $worker = $kernel->queueWorker(function () use ($kernel): void {
                $kernel->restartQueueWorkers();
                cache()->clear();
            });
            $this->assertSame(1, $worker->work(untilEmpty: true), $case);
            $this->assertSame(1, $this->work(), $case);
            $kernel->restartQueueWorkers();
        }
    }

    public function test_an_error_in_backoff_does_not_stop_the_worker(): void
    {
        dispatch(new BadBackoffJob());
        dispatch(new RecordJob('next'));
        $kernel = $this->app->make(Kernel::class);
        \assert($kernel instanceof Kernel);
        $seen = [];
        $worker = $kernel->queueWorker(function (string $event, $job, ?\Throwable $e) use (&$seen): void {
            $seen[] = [$event, $e?->getMessage()];
        });
        $this->assertSame(2, $worker->work(untilEmpty: true));
        $this->assertSame([['retry', 'the job'], ['retry', 'the wait'], ['done', null]], $seen);
        $this->assertSame(['next'], Done::$log);
    }

    public function test_sync_runs_at_once_and_fake_only_keeps(): void
    {
        config(['queue.default' => 'sync']);
        dispatch(new RecordJob('now'), delay: 100);
        $this->assertSame(['now'], Done::$log);
        try {
            dispatch(new FailingJob());
            $this->fail();
        } catch (\DomainException) {
            app('db')->rollBack();
            $this->assertSame('failed: DomainException', end(Done::$log));
        }
        $queue = $this->fakeQueue();
        dispatch(new RecordJob('kept'), queue: 'mail');
        $this->assertCount(1, $queue->jobs(RecordJob::class));
        $this->assertSame('mail', $queue->pushed[0]['queue']);
        $this->assertNotContains('kept', Done::$log);
    }

    public function test_an_email_is_sent_by_the_worker(): void
    {
        $views = $this->app->viewsPath('queue-mail.lte');
        file_put_contents($views, '<p>Olá {{ $name }}</p>');
        try {
            config(['mail.transport' => 'array', 'mail.default' => 'array', 'mail.from' => ['address' => 'a@example.com', 'name' => 'A']]);
            $transport = new \Luany\Framework\Mail\Transport\ArrayTransport();
            $mailer    = new \Luany\Framework\Mail\Mailer($transport, new \Luany\Framework\Mail\Address('a@example.com'), fn ($v, $d) => app('view')->render($v, $d));
            $this->app->instance('mailer', $mailer);
            $this->app->instance(\Luany\Framework\Mail\Mailer::class, $mailer);
            $mailer->to('b@example.com', 'São')->subject('Olá')->queue('queue-mail', ['name' => 'Ana']);
            $this->assertCount(0, $transport->messages);
            $this->assertSame(SendMessage::class, app('db')->query('SELECT name FROM jobs')->fetchColumn());
            $this->work();
            $this->assertCount(1, $transport->messages);
            $this->assertStringContainsString('Olá Ana', $transport->messages[0]->html);
        } finally {
            unlink($views);
        }
    }

    public function test_the_key_is_required(): void
    {
        $this->expectException(QueueException::class);
        new DatabaseQueue(fn () => app('db'), '');
    }
}
