<?php

namespace Luany\Framework\Providers;

use Luany\Framework\Application;
use Luany\Framework\Cache\Cache;
use Luany\Framework\Queue\DatabaseQueue;
use Luany\Framework\Queue\Job;
use Luany\Framework\Queue\Queue;
use Luany\Framework\Queue\SyncQueue;
use Luany\Framework\Schedule\Schedule;
use Luany\Framework\Support\AfterResponse;
use Luany\Framework\Support\Config;

/**
 * app('queue') / dispatch(). Settings: queue.default | QUEUE_DRIVER
 *   sync (default)  the job runs at once, where it is dispatched
 *   database        the `jobs` table; run a worker: luany queue:work
 *
 * A provider can bind [queue] to a Queue of its own.
 */
final class QueueProvider extends Provider
{
    public function register(): void
    {
        $this->default('queue.database', DatabaseQueue::class, function (Application $app): DatabaseQueue {
            $config = $app->make('config');

            return new DatabaseQueue(fn (): object => $this->database(), (string) (($config instanceof Config ? $config->get('app.key') : null) ?? env('APP_KEY', '')));
        });
        $this->default('queue', Queue::class, function (Application $app): object {
            $config = $app->make('config');
            $driver = (string) (($config instanceof Config ? $config->get('queue.default') : null) ?? env('QUEUE_DRIVER', 'sync'));

            return match ($driver) {
                'sync'     => new SyncQueue(fn (Job $job) => self::run($this->app, $job)),
                'database' => (object) $app->make('queue.database'),
                default    => throw new \InvalidArgumentException("Unknown queue driver [{$driver}]: use sync or database, or bind [queue] in a provider."),
            };
        });
        $this->default('schedule', Schedule::class, fn (): Schedule => new Schedule(
            static fn (): Cache => cache(),
            function (): void {
                AfterResponse::flush();
                $this->kernel->reset();
            },
            $this->report,
        ));
    }

    /** Call handle() of $job with its dependencies. */
    public static function run(Application $app, Job $job): void
    {
        if (!method_exists($job, 'handle')) {
            throw new \LogicException($job::class . ' needs a handle() method.');
        }
        $app->call([$job, 'handle']);
    }
}
