<?php

namespace Luany\Framework\Providers;

use Luany\Framework\Application;
use Luany\Framework\Cache\PageCache;
use Luany\Framework\Http\Kernel;
use Luany\Framework\Support\Config;
use Psr\Log\LoggerInterface;

/**
 * One group of the services the framework registers when no provider of the
 * application did. The Kernel runs them after the application's providers have
 * registered and before the routes are loaded.
 *
 * @internal An application extends Luany\Framework\ServiceProvider.
 */
abstract class Provider
{
    /** @param \Closure(\Throwable): void $report logs an exception */
    public function __construct(
        protected readonly Application $app,
        protected readonly Kernel $kernel,
        protected readonly \Closure $report,
    ) {}

    abstract public function register(): void;

    /**
     * Register a framework default under a container key and a class alias.
     *
     * Bindings made by service providers (which register before the Kernel
     * boots) always win:
     *   - neither bound   → $key gets the default, $class aliases $key
     *   - only $key bound → $class aliases the provider's $key
     *   - only $class bound → $key aliases the provider's $class
     *   - both bound      → nothing is touched
     *
     * @param callable(Application): mixed $factory
     */
    protected function default(string $key, ?string $class, callable $factory, bool $scoped = false): void
    {
        $app      = $this->app;
        $keyBound = $app->bound($key);
        $register = $scoped
            ? static fn (string $abstract, callable $concrete) => $app->scoped($abstract, $concrete)
            : static fn (string $abstract, callable $concrete) => $app->singleton($abstract, $concrete);

        if ($class === null) {
            if (!$keyBound) {
                $register($key, $factory);
            }
            return;
        }

        $classBound = $app->bound($class);

        if (!$keyBound) {
            $register($key, $classBound ? fn (Application $app) => $app->make($class) : $factory);
        }

        if (!$classBound) {
            $register($class, fn (Application $app) => $app->make($key));
        }
    }

    /**
     * Whether the application runs in debug mode: config('app.debug'),
     * falling back to APP_DEBUG.
     */
    protected function isDebug(): bool
    {
        try {
            $config = $this->app->make('config');
            if ($config instanceof Config && $config->has('app.debug')) {
                return (bool) $config->get('app.debug');
            }
        } catch (\Throwable) {
        }

        return (bool) env('APP_DEBUG', false);
    }

    /** The application's database, asked for each time it is used: a Connection, or a PDO. */
    protected function database(): object
    {
        // The Connection first: it opens itself again when the server closed it (worker mode).
        foreach (['connection', 'db', \PDO::class] as $id) {
            $entry = $this->app->has($id) ? $this->app->make($id) : null;
            if ($entry instanceof \PDO || $entry instanceof \Luany\Database\Connection) {
                return $entry;
            }
            if (is_object($entry) && method_exists($entry, 'getPdo')) {
                return $entry->getPdo();
            }
        }

        throw new \LogicException('No database connection available: bind [connection] or [db] to use the unique / exists rules and password reset tokens.');
    }

    protected function logger(Application $app): LoggerInterface
    {
        $logger = $app->make('log');
        if (!$logger instanceof LoggerInterface) {
            throw new \RuntimeException('Container entry [log] must implement ' . LoggerInterface::class . '.');
        }

        return $logger;
    }

    /**
     * The container instance for $key if it was resolved during this request,
     * without building it.
     */
    protected function resolvedInstance(string $key): mixed
    {
        return $this->app->resolvedInstances()[$key] ?? null;
    }

    /** $path relative to the project or absolute; empty: $default in storage/. */
    protected static function storagePath(Application $app, string $path, string $default): string
    {
        return match (true) {
            $path === '' => $app->storagePath($default),
            str_starts_with($path, '/') || preg_match('#^[A-Za-z]:[\\\\/]#', $path) === 1 => $path,
            default => $app->basePath($path),
        };
    }

    /**
     * Why the database reads of this request could not be recorded, or null
     * when they were (or there were none).
     */
    protected function untrackedDatabase(PageCache $pages): ?string
    {
        $connection = $this->resolvedInstance('connection');
        if ($connection === null) {
            return $this->resolvedInstance('db') instanceof \PDO ? 'raw PDO connection is not observed' : null;
        }
        if (!$connection instanceof \Luany\Database\Connection || $pages->recorder() === null
            || $connection->observer() !== $pages->recorder()) {
            return 'database connection is not observed';
        }

        return null;
    }
}
