<?php

namespace Luany\Framework\Http;

use Luany\Core\Http\Request;
use Luany\Framework\Application;

/**
 * Worker mode: boot once, serve many requests (FrankenPHP).
 *
 * The skeleton's public/index.php calls Worker::run() when it runs as a
 * FrankenPHP worker and keeps the classic path otherwise:
 *
 *   if (Worker::active()) {
 *       Worker::run($app);
 *       return;
 *   }
 *
 * Each request: handle → send → terminate → reset. Kernel::reset() forgets
 * the request's state (logged-in user, session, locale, template stacks,
 * open transaction), so nothing reaches the next visitor; StateLeakDetector
 * checks that in tests.
 *
 * The worker exits after LUANY_WORKER_MAX_REQUESTS requests (default 1000)
 * or when memory passes LUANY_WORKER_MAX_MEMORY megabytes (default 128), and
 * FrankenPHP starts a fresh one, so a slow leak in app code cannot grow
 * forever.
 */
final class Worker
{
    public const DEFAULT_MAX_REQUESTS = 1000;
    public const DEFAULT_MAX_MEMORY_MB = 128;

    /** Whether this script runs as a FrankenPHP worker. */
    public static function active(): bool
    {
        return function_exists('frankenphp_handle_request') && !empty($_SERVER['FRANKENPHP_WORKER']);
    }

    /**
     * Serve requests until FrankenPHP stops the worker or a limit is reached.
     *
     * @param (callable(callable(): void): bool)|null $next for tests: replaces frankenphp_handle_request($handler)
     * @return int number of requests served
     */
    public static function run(Application $app, ?int $maxRequests = null, ?int $maxMemoryMb = null, ?callable $next = null): int
    {
        ignore_user_abort(true);

        $maxRequests ??= self::setting('LUANY_WORKER_MAX_REQUESTS', self::DEFAULT_MAX_REQUESTS);
        $maxMemoryMb ??= self::setting('LUANY_WORKER_MAX_MEMORY', self::DEFAULT_MAX_MEMORY_MB);

        $kernel = $app->make(Kernel::class);
        if (!$kernel instanceof Kernel) {
            throw new \RuntimeException('The container entry [' . Kernel::class . '] must be a Kernel.');
        }
        $kernel->boot();

        $handler = static function () use ($kernel): void {
            try {
                $request = Request::fromGlobals();
                $response = $kernel->handle($request);
                $response->send();
                $kernel->terminate($request, $response);
            } finally {
                $kernel->reset();
            }
        };

        $next ??= static fn (callable $handler): bool => \frankenphp_handle_request($handler);

        $served = 0;
        while ($next($handler)) {
            $served++;
            if ($served >= $maxRequests || memory_get_usage() > $maxMemoryMb * 1024 * 1024) {
                break;
            }
            if ($served % 100 === 0) {
                gc_collect_cycles();
            }
        }

        return $served;
    }

    private static function setting(string $name, int $default): int
    {
        $value = $_SERVER[$name] ?? $_ENV[$name] ?? getenv($name);

        return is_numeric($value) && (int) $value > 0 ? (int) $value : $default;
    }
}
