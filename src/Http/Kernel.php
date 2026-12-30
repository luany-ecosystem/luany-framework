<?php

namespace Luany\Framework\Http;

use Luany\Core\Exceptions\MethodNotAllowedException;
use Luany\Core\Exceptions\RouteNotFoundException;
use Luany\Core\Http\FileResponse;
use Luany\Core\Http\Request;
use Luany\Core\Http\Response;
use Luany\Core\Middleware\MiddlewareInterface;
use Luany\Core\Middleware\Pipeline;
use Luany\Core\Routing\Route;
use Luany\Framework\Application;
use Luany\Framework\Cache\PageCache;
use Luany\Framework\Container\MissingModelException;
use Luany\Framework\Contracts\KernelInterface;
use Luany\Framework\Contracts\SessionInterface;
use Luany\Framework\Exceptions\Handler;
use Luany\Framework\Exceptions\HttpException;
use Luany\Framework\Exceptions\ValidationException;
use Luany\Framework\Http\Middleware\CsrfMiddleware;
use Luany\Framework\Http\Middleware\LiveReloadMiddleware;
use Luany\Framework\Providers\AuthProvider;
use Luany\Framework\Providers\CacheProvider;
use Luany\Framework\Providers\ConfigProvider;
use Luany\Framework\Providers\LocaleProvider;
use Luany\Framework\Providers\LogProvider;
use Luany\Framework\Providers\MailProvider;
use Luany\Framework\Providers\PageCacheProvider;
use Luany\Framework\Providers\Provider;
use Luany\Framework\Providers\QueueProvider;
use Luany\Framework\Providers\SessionProvider;
use Luany\Framework\Providers\StorageProvider;
use Luany\Framework\Providers\ValidationProvider;
use Luany\Framework\Providers\ViewProvider;
use Luany\Framework\Queue\DatabaseQueue;
use Luany\Framework\Queue\Job;
use Luany\Framework\Queue\StoredJob;
use Luany\Framework\Queue\Worker as QueueWorker;
use Luany\Framework\Schedule\Schedule;
use Luany\Framework\Storage\StoredFile;
use Luany\Framework\Support\AfterResponse;
use Luany\Framework\Support\Config;
use Luany\Framework\Support\ErrorText;
use Psr\Log\LoggerInterface;

/**
 * Kernel
 *
 * The HTTP request lifecycle controller.
 *
 * Responsibilities:
 *   boot()     → register the services of the framework (Providers\*) that no
 *                service provider of the application bound, wire the container
 *                resolver, load routes, boot providers
 *   handle()   → run global middleware pipeline → Route::handle()
 *   terminate()→ post-send cleanup
 *
 * Global middleware is applied to every request before routing.
 * Route-level middleware is applied inside Router::handle().
 *
 * Usage (public/index.php):
 *   (require dirname(__DIR__) . '/bootstrap/app.php')->run();
 */
class Kernel implements KernelInterface
{
    /**
     * Global middleware — applied to every request.
     * Application::create(middleware: [...]) sets it.
     *
     * Entries are class names (resolved through the container, so constructor
     * dependencies are injected) or instances of Luany's MiddlewareInterface
     * or PSR-15's Psr\Http\Server\MiddlewareInterface — like route
     * middleware. PSR-15 middleware requires luany/core 1.3+.
     *
     * @var array<int, class-string|object>
     */
    protected array $middleware = [LiveReloadMiddleware::class, CsrfMiddleware::class];

    /**
     * Routes file path.
     * Defaults to routes/http.php relative to base path.
     */
    protected string $routesFile = 'routes/http.php';

    /**
     * Route cache file, relative to the base path. When it exists, routes are
     * loaded from it instead of routes/*.php. Set to '' to disable.
     */
    protected string $routeCacheFile = 'storage/cache/routes.php';

    /**
     * Config cache written by `luany optimize`, relative to the base path.
     * Set to '' to never read it.
     */
    protected string $configCacheFile = 'storage/cache/config.php';

    /** The services an application gets unless one of its providers bound its own. */
    private const PROVIDERS = [
        ConfigProvider::class,
        SessionProvider::class,
        AuthProvider::class,
        ViewProvider::class,
        LocaleProvider::class,
        LogProvider::class,
        MailProvider::class,
        PageCacheProvider::class,
        CacheProvider::class,
        StorageProvider::class,
        QueueProvider::class,
    ];

    private const RESTART_WORKERS = 'luany.queue.restart';

    private bool $scheduleLoaded = false;

    private bool $booted = false;

    private ?string $timezone = null;

    private int $reconnects = 0;

    /** Whether any route uses the page cache (known once the routes are loaded). */
    private ?bool $hasCachedRoutes = null;

    /** @var (\Closure(\Throwable): void)|null */
    private ?\Closure $exceptionCallback = null;

    /** PSR-15 middleware interface and luany/core's adapter (core 1.3+), referenced by name. */
    private const PSR15_MIDDLEWARE = 'Psr\\Http\\Server\\MiddlewareInterface';
    private const PSR15_ADAPTER    = 'Luany\\Core\\Psr\\Psr15Middleware';

    public function __construct(private Application $app) {}

    /**
     * Replace the global middleware. Call it before the first request.
     *
     * @param array<int, class-string|object> $middleware
     */
    public function useMiddleware(array $middleware): void
    {
        $this->middleware = $middleware;
    }

    // ── KernelInterface ───────────────────────────────────────────────────────

    public function boot(): void
    {
        if ($this->booted) {
            return;
        }

        $this->hideErrorsFromVisitors();
        $this->register(...self::PROVIDERS);
        $this->registerResolver();
        $this->loadRoutes();
        $this->app->bootProviders();
        $this->register(ValidationProvider::class); // after them: they may bind 'db' or set their own verifier

        // What a request changes with config([...]) ends with the request.
        $config = $this->app->make('config');
        if ($config instanceof Config) {
            $config->keep();
        }
        $this->timezone = date_default_timezone_get();

        $this->booted = true;
    }

    /** @param class-string<Provider> ...$providers */
    private function register(string ...$providers): void
    {
        foreach ($providers as $provider) {
            (new $provider($this->app, $this, $this->logException(...)))->register();
        }
    }

    /**
     * Outside debug mode, PHP must not print warnings and traces (paths, SQL)
     * in the page: display_errors is on when there is no php.ini. They go to
     * PHP's error log; what a request throws goes to the application's log.
     */
    private function hideErrorsFromVisitors(): void
    {
        if (in_array(PHP_SAPI, ['cli', 'phpdbg'], true) || env('APP_DEBUG', false)) {
            return;
        }
        ini_set('display_errors', '0');
        ini_set('log_errors', '1');

        // Thrown outside handle(): a provider, a route file, a response being sent.
        set_exception_handler(function (\Throwable $e): void {
            $this->logException($e);
            if (!headers_sent()) {
                Response::serverError()->send();
            }
        });
    }

    public function handle(Request $request): Response
    {
        if (!$this->booted) {
            $this->boot();
        }

        // Only routes marked ->cache() pay for the page cache; apps without one pay nothing.
        // The page itself comes from the cache around the route's action: see PageCacheProvider.
        if (($this->hasCachedRoutes ??= Route::router()->hasCachedRoutes())
            && (Route::router()->match($request)['cache'] ?? null) !== null) {
            $this->pageCache()?->prepare($request);
        }

        $response = $this->dispatch($request);
        if ($response instanceof FileResponse) {
            $response->prepare($request);
            // A long download must not keep the visitor's other requests waiting for the session.
            $session = $this->resolvedInstance('session');
            if ($session instanceof SessionInterface) {
                $session->save();
            }
        }

        return $response;
    }

    /**
     * The page cache, unless it is turned off (PAGE_CACHE=false or
     * config('cache.pages.enabled') false).
     */
    public function pageCache(): ?PageCache
    {
        if (!$this->app->has('page_cache')) {
            return null;
        }
        $pages = $this->app->make('page_cache');

        return $pages instanceof PageCache ? $pages : null;
    }

    /** Run the global middleware and the router. */
    private function dispatch(Request $request): Response
    {
        try {
            if (empty($this->middleware)) {
                return $this->route($request);
            }

            return (new Pipeline())
                ->send($request)
                ->through($this->resolveMiddleware($this->middleware))
                ->then(function (Request $req) {
                    try {
                        return $this->route($req);
                    } catch (\Throwable $e) {
                        return $this->handleException($e, $req);
                    }
                });
        } catch (\Throwable $e) {
            return $this->handleException($e, $request);
        }
    }

    private function route(Request $request): Response
    {
        if ($request->hasMalformedJson()) {
            throw new HttpException(400, 'The request body is not valid JSON.');
        }

        return (new StoredFile($this->app))->respond($request) ?? Route::handle($request);
    }

    /**
     * Convert an uncaught exception into a Response.
     *
     * Order:
     *   1. ValidationException → 422 JSON {message, errors} when the request
     *      expects JSON, otherwise a redirect (errors are already flashed).
     *   2. HTTP exceptions (abort(), 404, 405, luany/database's
     *      ModelNotFoundException → 404) for JSON clients → JSON with the
     *      exception's status and headers.
     *   3. Everything else, including HTML HTTP exceptions → the application
     *      Handler: report(), then render() — or renderJson() when the request
     *      expects JSON — so custom error pages apply to abort() as well as
     *      to unmatched routes.
     *   4. Without a bound Handler (or if it fails): HttpException → its
     *      status/headers, 405 with Allow, 404, otherwise 500.
     */
    protected function handleException(\Throwable $e, ?Request $request = null): Response
    {
        if ($this->exceptionCallback !== null) {
            ($this->exceptionCallback)($e);
        }

        $wantsJson = $request !== null && $request->expectsJson();

        if ($e instanceof ValidationException) {
            if ($wantsJson) {
                // validate() flashed them for the next page; a JSON client got them here.
                $session = $this->resolvedInstance('session');
                if ($session instanceof SessionInterface) {
                    $session->forget('errors');
                    $session->forget('_old_input');
                }
                return Response::json([
                    'message' => $e->getMessage(),
                    'errors'  => $e->getErrors(),
                ], 422);
            }
            return Response::redirect($e->getRedirectTo());
        }

        $http = $this->httpExceptionParts($e);

        // Handler::render() has no access to the request, so JSON clients
        // keep the Kernel's JSON shape for HTTP errors.
        if ($http !== null && $wantsJson) {
            return $this->httpResponse($http[0], $http[1], $http[2], true);
        }

        try {
            $handler = $this->app->make(Handler::class);
        } catch (\Throwable) {
            $handler = null;
        }

        if ($handler instanceof Handler) {
            try {
                $handler->report($e);
            } catch (\Throwable) {}

            try {
                return $wantsJson ? $handler->renderJson($e) : $handler->render($e);
            } catch (\Throwable) {
                // fall through to the built-in responses
            }
        }

        if ($http !== null) {
            return $this->httpResponse($http[0], $http[1], $http[2], $wantsJson);
        }

        if (!$handler instanceof Handler) {
            $this->logException($e);
        }

        return $wantsJson
            ? Response::json(['message' => 'Server Error'], 500)
            : Response::serverError('<h1>500 — ' . htmlspecialchars(ErrorText::translate('Server Error'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</h1>');
    }

    /**
     * Status, message and headers for exceptions that map to an HTTP error
     * (abort(), unmatched route, wrong method); null for anything else.
     *
     * @return array{0: int, 1: string, 2: array<string, string>}|null
     */
    private function httpExceptionParts(\Throwable $e): ?array
    {
        return match (true) {
            $e instanceof HttpException             => [$e->getStatusCode(), $e->getMessage(), $e->getHeaders()],
            // RFC 9110 §15.5.6 requires an Allow header on 405.
            $e instanceof MethodNotAllowedException => [405, 'Method Not Allowed', ['Allow' => $e->getAllowHeaderValue()]],
            $e instanceof RouteNotFoundException    => [404, 'Not Found', []],
            is_a($e, Handler::MODEL_NOT_FOUND)      => [404, 'Not Found', []],
            is_a($e, Handler::BAD_REQUEST)          => [400, 'Bad Request', []],
            default                                 => null,
        };
    }

    /**
     * Log an unhandled exception through the bound PSR-3 logger.
     * Never throws — falls back to error_log().
     */
    protected function logException(\Throwable $e): void
    {
        try {
            $logger = $this->app->make('log');
            if ($logger instanceof LoggerInterface) {
                $logger->error(sprintf('Unhandled %s: %s', get_class($e), $e->getMessage()), ['exception' => $e]);
                return;
            }
        } catch (\Throwable) {
        }

        error_log(sprintf('[%s] %s in %s on line %d', get_class($e), $e->getMessage(), $e->getFile(), $e->getLine()));
    }

    /**
     * Build a plain HTTP error response. The message is HTML-escaped.
     *
     * @param array<string, string> $headers
     */
    private function httpResponse(int $status, string $message, array $headers, bool $json): Response
    {
        if ($json) {
            return Response::json(['message' => $message], $status, $headers);
        }

        return Response::make(
            htmlspecialchars(ErrorText::translate($message), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            $status,
            ['Content-Type' => 'text/html; charset=UTF-8'] + $headers
        );
    }

    /**
     * Called with every exception a request throws, before it becomes a
     * response. If the callback throws, handle() throws too. For tests
     * (Testing\TestCase); production code belongs in the Handler.
     *
     * @param (\Closure(\Throwable): void)|null $callback
     */
    public function onException(?\Closure $callback): void
    {
        $this->exceptionCallback = $callback;
    }

    /**
     * After the response is sent: close the session (written to disk now,
     * not at process exit) and run the AfterResponse jobs.
     *
     * Override it to add post-send work, and call parent::terminate().
     */
    public function terminate(Request $request, Response $response): void
    {
        $session = $this->resolvedInstance('session');
        if ($session instanceof SessionInterface) {
            $session->save();
        }

        AfterResponse::flush();
    }

    /**
     * Forget everything the request left behind, so the next request served
     * by this process starts clean. Worker mode calls it after terminate();
     * classic PHP does not need it (the process ends).
     *
     *   - scoped() services are forgotten (auth: the logged-in user);
     *   - services implementing ResetsAfterRequest are reset (the session is
     *     closed and its id cleared, the translator goes back to the default
     *     locale), then the app's resetting() callbacks run;
     *   - the template stacks (sections, @push, components) are emptied;
     *   - AfterResponse jobs that did not run are dropped;
     *   - an open database transaction is rolled back and logged.
     *
     * Every step runs even if one fails; the first error is rethrown.
     */
    public function reset(): void
    {
        $error = null;

        try {
            $this->rollBackOpenTransaction();
        } catch (\Throwable $e) {
            $error = $e;
        }

        try {
            $this->app->resetScope();
        } catch (\Throwable $e) {
            $error ??= $e;
        }

        foreach (['Luany\\Lte\\SectionStack', 'Luany\\Lte\\AssetStack', 'Luany\\Lte\\ComponentStack'] as $stack) {
            if (class_exists($stack, false) && method_exists($stack, 'reset')) {
                $stack::reset();
            }
        }

        AfterResponse::discard();

        if ($this->timezone !== null && date_default_timezone_get() !== $this->timezone) {
            date_default_timezone_set($this->timezone);
        }

        // The connection was lost and opened again: [db] may still hold the old one.
        $connection = $this->resolvedInstance('connection');
        if ($connection instanceof \Luany\Database\Connection && $connection->reconnects() !== $this->reconnects) {
            $this->reconnects = $connection->reconnects();
            if ($this->resolvedInstance('db') instanceof \PDO) {
                $this->app->forgetInstance('db');
            }
        }

        if ($error !== null) {
            throw $error;
        }
    }

    /** The instance of $key if this request resolved it, without building it. */
    private function resolvedInstance(string $key): mixed
    {
        return $this->app->resolvedInstances()[$key] ?? null;
    }

    private function rollBackOpenTransaction(): void
    {
        $connection = $this->resolvedInstance('connection');
        if (!is_object($connection)) {
            return;
        }
        if (method_exists($connection, 'rollBackAll')) {
            // luany/database 1.11+: also resets its transaction level.
            if ($connection->rollBackAll() === 0) {
                return;
            }
        } else {
            $pdo = method_exists($connection, 'getPdo') ? $connection->getPdo() : null;
            if (!$pdo instanceof \PDO || !$pdo->inTransaction()) {
                return;
            }
            $pdo->rollBack();
        }

        $this->logException(new \RuntimeException(
            'A database transaction was still open at the end of the request; it was rolled back. Commit or roll back inside the request.'
        ));
    }

    // ── Private ───────────────────────────────────────────────────────────────────────

    /**
     * Resolve a class through the container (autowiring constructor dependencies).
     * Used as the luany/core resolver for controllers and middleware.
     */
    public function resolveClass(string $class): object
    {
        $object = $this->app->make($class);

        if (!is_object($object)) {
            throw new \RuntimeException("Container entry [{$class}] did not resolve to an object.");
        }

        return $object;
    }

    /**
     * Register the container as luany/core's class resolver so controllers and
     * class-name middleware get their constructor dependencies injected.
     *
     * The hook exists from luany/core 1.1; on 1.0 this is a no-op (global
     * middleware is still resolved through the container by the Kernel).
     */
    private function registerResolver(): void
    {
        $resolver = fn (string $class): object => $this->resolveClass($class);

        // Guarded so the framework stays installable with luany/core 1.0.
        self::callIfExists(Pipeline::class, 'setDefaultResolver', $resolver);
        self::callIfExists(Route::router(), 'setResolver', $resolver);

        // luany/core 1.2+: resolve action arguments through the container —
        // services by type, route parameters by name, the rest by position.
        self::callIfExists(Route::router(), 'setInvoker', $this->actionInvoker());
    }

    /**
     * @return \Closure(callable, Request, array<string, mixed>): mixed
     */
    private function actionInvoker(): \Closure
    {
        return function (callable $action, Request $request, array $params): mixed {
            try {
                return $this->app->call($action, array_merge([$request], $params));
            } catch (MissingModelException $e) {
                // A route-model binding found nothing (e.g. User::find($id) === null).
                throw new HttpException(404, 'Not Found', $e);
            }
        };
    }

    /**
     * Call $target->$method(...$args) only when the method exists
     * (optional hooks added in newer luany/core releases).
     */
    private static function callIfExists(object|string $target, string $method, mixed ...$args): void
    {
        if (!method_exists($target, $method)) {
            return;
        }

        $callable = [$target, $method];
        if (is_callable($callable)) {
            $callable(...$args);
        }
    }

    /**
     * Instantiate global middleware through the container, so constructor
     * injection works regardless of the installed luany/core version.
     * PSR-15 middleware is wrapped in luany/core's Psr15Middleware adapter,
     * as the route pipeline does.
     *
     * @param  array<int, class-string|object> $middleware
     * @return array<int, MiddlewareInterface>
     */
    private function resolveMiddleware(array $middleware): array
    {
        $resolved = [];

        foreach ($middleware as $entry) {
            $instance = is_string($entry) ? $this->resolveClass($entry) : $entry;
            $name     = is_string($entry) ? $entry : get_debug_type($entry);

            if (is_object($instance) && !$instance instanceof MiddlewareInterface && is_a($instance, self::PSR15_MIDDLEWARE)) {
                if (!class_exists(self::PSR15_ADAPTER)) {
                    throw new \RuntimeException("Middleware [{$name}] is PSR-15 middleware, which requires luany/core 1.3 or later");
                }
                $adapter  = self::PSR15_ADAPTER;
                $instance = new $adapter($instance);
            }

            if (!$instance instanceof MiddlewareInterface) {
                throw new \RuntimeException(
                    "Middleware [{$name}] must implement Luany\\Core\\Middleware\\MiddlewareInterface or PSR-15's Psr\\Http\\Server\\MiddlewareInterface"
                );
            }

            // What a middleware throws becomes a response right there, so the ones
            // before it still add their headers (CORS, security) to the error.
            $resolved[] = new class ($instance, $this->handleException(...)) implements MiddlewareInterface {
                /** @param \Closure(\Throwable, Request): Response $toResponse */
                public function __construct(private MiddlewareInterface $middleware, private \Closure $toResponse) {}

                public function handle(Request $request, callable $next): Response
                {
                    try {
                        return $this->middleware->handle($request, $next);
                    } catch (\Throwable $e) {
                        return ($this->toResponse)($e, $request);
                    }
                }
            };
        }

        return $resolved;
    }

    /**
     * What runs the jobs of the `jobs` table (luany queue:work).
     *
     * @param callable(string, StoredJob, ?\Throwable, float): void $report done, retry or failed; and the seconds it took
     */
    public function queueWorker(callable $report): QueueWorker
    {
        $this->boot();
        $queue = $this->app->make('queue.database');
        \assert($queue instanceof DatabaseQueue);
        // Always something to compare with: a cache cleared after queue:restart must not hide it.
        cache()->add(self::RESTART_WORKERS, bin2hex(random_bytes(8)));
        $started = cache()->get(self::RESTART_WORKERS);

        return new QueueWorker(
            $queue,
            fn (Job $job) => QueueProvider::run($this->app, $job),
            function (): void {
                AfterResponse::flush();
                $this->reset();
            },
            function (string $event, StoredJob $job, ?\Throwable $error, float $seconds) use ($report): void {
                if ($error !== null) {
                    $this->logException($error);
                }
                $report($event, $job, $error, $seconds);
            },
            static fn (): bool => cache()->get(self::RESTART_WORKERS) !== $started,
        );
    }

    /** Every worker stops after the job it is doing, for its supervisor to start it with the new code. */
    public function restartQueueWorkers(): void
    {
        $this->boot();
        cache()->put(self::RESTART_WORKERS, bin2hex(random_bytes(8)));
    }

    /** The tasks of bootstrap/schedule.php and of the providers. (Every file in routes/ is loaded on each request.) */
    public function schedule(): Schedule
    {
        $this->boot();
        $schedule = $this->app->make('schedule');
        \assert($schedule instanceof Schedule);
        $file = $this->app->basePath('bootstrap/schedule.php');
        if (!$this->scheduleLoaded && is_file($file)) {
            (static fn (string $file) => require $file)($file);
        }
        $this->scheduleLoaded = true;

        return $schedule;
    }

    /** Absolute path of the config cache file, or null when disabled. */
    public function configCachePath(): ?string
    {
        return $this->configCacheFile === '' ? null : $this->app->basePath($this->configCacheFile);
    }

    /**
     * Absolute path of the route cache file, or null when disabled.
     *
     * Generate it after loading the route files, e.g. in a deploy script:
     *   Route::cache($kernel->routeCachePath());
     * Delete it (Route::clearCache()) whenever routes change.
     */
    public function routeCachePath(): ?string
    {
        return $this->routeCacheFile === '' ? null : $this->app->basePath($this->routeCacheFile);
    }

    /**
     * Load the routes: from the route cache when the file exists, otherwise
     * from the route files.
     *
     * Cached routes contain controller / Route::view() actions and
     * Route::model() bindings only — closure Route::bind() resolvers are
     * not cached, so register those in a service provider.
     */
    private function loadRoutes(): void
    {
        $cache = $this->routeCachePath();

        if ($cache !== null && is_file($cache) && Route::loadCache($cache)) {
            return;
        }

        $this->loadRouteFiles();
    }

    /**
     * Load route files.
     *
     * Strategy — auto-discovery with deterministic order:
     *
     *   1. Load routes/http.php first (the "core" routes file — backward compatible).
     *      This file defines global routes: home, locale, error handling, etc.
     *
     *   2. Load every other *.php file in the routes/ directory, sorted alphabetically.
     *      Files are skipped if already loaded (http.php exclusion prevents double-loading).
     *
     * This means `luany make:feature Product` can generate routes/products.php
     * instead of appending to http.php — the Kernel picks it up automatically.
     *
     * Example routes/ directory in a scaled application:
     *   routes/
     *     http.php          ← core / global routes
     *     api.php           ← API routes
     *     auth.php          ← authentication routes
     *     products.php      ← generated by: luany make:feature Product
     *     users.php         ← generated by: luany make:feature User
     *
     * Override $routesFile in your application Kernel to change the primary file name.
     * Set $routesFile to '' to skip the primary file and rely solely on auto-discovery.
     */
    private function loadRouteFiles(): void
    {
        $routesDir = $this->app->routesPath();

        if (!is_dir($routesDir)) {
            return;
        }

        $loaded = [];

        // 1. Load the primary routes file first (default: routes/http.php)
        if ($this->routesFile !== '') {
            $primary = $routesDir . DIRECTORY_SEPARATOR . basename($this->routesFile);
            if (file_exists($primary)) {
                require $primary;
                $loaded[realpath($primary)] = true;
            }
        }

        // 2. Auto-discover and load remaining *.php files alphabetically
        $files = glob($routesDir . DIRECTORY_SEPARATOR . '*.php') ?: [];
        sort($files); // deterministic order across all platforms

        foreach ($files as $file) {
            $real = realpath($file);
            if ($real !== false && !isset($loaded[$real])) {
                require $file;
                $loaded[$real] = true;
            }
        }
    }
}
