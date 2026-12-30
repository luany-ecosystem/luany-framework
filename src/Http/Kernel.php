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
use Luany\Framework\Cache\ArrayStore;
use Luany\Framework\Cache\Cache;
use Luany\Framework\Cache\FilePageStore;
use Luany\Framework\Cache\FileStore;
use Luany\Framework\Cache\PageCache;
use Luany\Framework\Cache\Store;
use Luany\Framework\Cache\QueryRecorder;
use Luany\Framework\Http\Middleware\CsrfMiddleware;
use Luany\Framework\Http\Middleware\LiveReloadMiddleware;
use Luany\Framework\Http\Middleware\LocaleMiddleware;
use Luany\Framework\Container\MissingModelException;
use Luany\Framework\Contracts\KernelInterface;
use Luany\Framework\Contracts\SessionInterface;
use Luany\Framework\Exceptions\Handler;
use Luany\Framework\Exceptions\HttpException;
use Luany\Framework\Exceptions\ValidationException;
use Luany\Framework\Security\CsrfToken;
use Luany\Framework\Session\FileSession;
use Luany\Framework\Log\FileLogger;
use Luany\Framework\Support\ErrorText;
use Luany\Framework\Support\AfterResponse;
use Luany\Framework\Support\Config;
use Luany\Framework\Support\Translator;
use Luany\Framework\Validation\DatabasePresenceVerifier;
use Luany\Framework\Validation\Validator;
use Luany\Lte\Engine;
use Luany\Framework\Auth\ApiTokens;
use Luany\Framework\Auth\AuthManager;
use Luany\Framework\Auth\Gate;
use Luany\Framework\Auth\Hasher;
use Luany\Framework\Auth\DatabaseTokenRepository;
use Luany\Framework\Auth\EmailVerification;
use Luany\Framework\Auth\ModelUserProvider;
use Luany\Framework\Auth\PasswordBroker;
use Luany\Framework\Http\Middleware\Authenticate;
use Luany\Framework\Queue\DatabaseQueue;
use Luany\Framework\Queue\Job;
use Luany\Framework\Queue\Queue;
use Luany\Framework\Queue\StoredJob;
use Luany\Framework\Queue\SyncQueue;
use Luany\Framework\Queue\Worker as QueueWorker;
use Luany\Framework\Schedule\Schedule;
use Luany\Framework\Security\SignedUrl;
use Luany\Framework\Storage\Disk;
use Luany\Framework\Storage\LocalDisk;
use Luany\Framework\Storage\S3Disk;
use Luany\Framework\Storage\Storage;
use Luany\Core\RateLimit\FileRateLimiter;
use Luany\Framework\Mail\Address;
use Luany\Framework\Mail\MailException;
use Luany\Framework\Mail\Mailer;
use Luany\Framework\Mail\Transport\ArrayTransport;
use Luany\Framework\Mail\Transport\LogTransport;
use Luany\Framework\Mail\Transport\SmtpTransport;
use Psr\Log\LoggerInterface;

/**
 * Kernel
 *
 * The HTTP request lifecycle controller.
 *
 * Responsibilities:
 *   boot()     → register framework defaults (config, session, csrf, view,
 *                translator, logger) unless a service provider already bound
 *                them, wire the container resolver, load routes, boot providers
 *   handle()   → run global middleware pipeline → Route::handle()
 *   terminate()→ post-send cleanup
 *
 * Global middleware is applied to every request before routing.
 * Route-level middleware is applied inside Router::handle().
 *
 * Usage (public/index.php):
 *   $app    = new Application(__DIR__ . '/..');
 *   $kernel = $app->make(Kernel::class);
 *   $kernel->boot();
 *   $request  = Request::fromGlobals();
 *   $response = $kernel->handle($request);
 *   $response->send();
 *   $kernel->terminate($request, $response);
 */
class Kernel implements KernelInterface
{
    /**
     * Global middleware — applied to every request.
     * Override in your application's Kernel extension.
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

    /** Where signed addresses of private files point: /storage/_signed/{disk}. */
    private const PRIVATE_FILES = '/storage/_signed/';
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
        $this->registerConfig();
        $this->configureTrustedProxies();
        $this->registerSession();
        $this->registerCsrf();
        $this->registerAuth();
        $this->registerLte();
        $this->registerTranslator();
        $this->registerLogger();
        $this->registerMail();
        $this->registerResolver();
        $this->registerPageCache();
        $this->registerCache();
        $this->registerStorage();
        $this->registerQueue();
        $this->loadRoutes();
        $this->app->bootProviders();
        $this->configurePresenceVerifier(); // after providers: they may bind 'db' or set their own

        // What a request changes with config([...]) ends with the request.
        $config = $this->app->make('config');
        if ($config instanceof Config) {
            $config->keep();
        }
        $this->timezone = date_default_timezone_get();

        $this->booted = true;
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
        // The page itself comes from the cache around the route's action: see registerPageCache().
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

        return $this->storedFile($request) ?? Route::handle($request);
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

    /**
     * Why the database reads of this request could not be recorded, or null
     * when they were (or there were none).
     */
    private function untrackedDatabase(PageCache $pages): ?string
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

    /**
     * The container instance for $key if it was resolved during this request,
     * without building it.
     */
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
    protected function registerDefault(string $key, ?string $class, callable $factory, bool $scoped = false): void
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

    private function registerConfig(): void
    {
        $this->registerDefault('config', Config::class, function (Application $app) {
            return new Config($app->configPath(), $this->configCachePath());
        });
    }

    /**
     * Proxies whose X-Forwarded-For is trusted for $request->ip() (rate limits,
     * logs): config('app.trusted_proxies') or TRUSTED_PROXIES — IPs or CIDR
     * ranges, comma-separated. Empty (default): the connecting address is used.
     */
    private function configureTrustedProxies(): void
    {
        $config  = $this->app->make('config');
        $proxies = $config instanceof Config ? $config->get('app.trusted_proxies') : null;
        $proxies ??= env('TRUSTED_PROXIES', '');

        if (is_string($proxies)) {
            $proxies = explode(',', $proxies);
        }
        if (!is_array($proxies)) {
            return;
        }

        $proxies = array_values(array_filter(array_map(fn ($p): string => trim((string) $p), $proxies), fn (string $p): bool => $p !== ''));
        if ($proxies !== []) {
            Request::setTrustedProxies($proxies);
        }
    }

    private function registerSession(): void
    {
        $this->registerDefault('session', SessionInterface::class, function (Application $app) {
            // Optional config/session.php — keys: save_path, name, lifetime (seconds),
            // path, domain, secure (null = auto on HTTPS), httponly, samesite,
            // strict_mode, only_cookies. See FileSession::DEFAULTS.
            $config  = $app->make('config');
            $options = $config instanceof Config ? $config->get('session', []) : [];
            $options = is_array($options) ? $options : [];

            $savePath = $options['save_path'] ?? $app->storagePath('sessions');

            $session = new FileSession(is_string($savePath) ? $savePath : $app->storagePath('sessions'), $options);
            // Started on first use: requests that never touch the session cost no file and no cookie.
            $session->startLazily();
            return $session;
        });
    }

    private function registerCsrf(): void
    {
        $this->registerDefault('csrf', CsrfToken::class, function (Application $app) {
            return new CsrfToken($app->make('session'));
        });
    }

    /**
     * Session authentication — auth(), app('hash').
     *
     * Optional config/auth.php: model (default App\Models\User), login
     * (path guests are sent to, default /login), home (default /).
     */
    private function registerAuth(): void
    {
        $this->registerDefault('hash', Hasher::class, fn () => new Hasher());

        $this->registerDefault('auth', AuthManager::class, function (Application $app) {
            $config = $app->make('config');
            $model  = $config instanceof Config ? $config->get('auth.model', 'App\\Models\\User') : 'App\\Models\\User';

            $session = $app->make('session');
            $hasher  = $app->make('hash');
            if (!$session instanceof SessionInterface || !$hasher instanceof Hasher) {
                throw new \RuntimeException('auth needs the [session] and [hash] services.');
            }

            $auth = new AuthManager($session, new ModelUserProvider(is_string($model) ? $model : 'App\\Models\\User'), $hasher);
            // A new session gets a new CSRF token.
            $auth->onSessionChange(function () use ($app): void {
                $csrf = $app->make('csrf');
                if ($csrf instanceof CsrfToken) {
                    $csrf->regenerate();
                }
            });

            return $auth;
        }, scoped: true); // remembers the logged-in user: one per request

        $this->registerDefault('gate', Gate::class, static fn (Application $app): Gate => new Gate(
            static fn (): ?object => auth()->user(),
            static function (string $policy) use ($app): object {
                $made = $app->make($policy);

                return is_object($made) ? $made : throw new \RuntimeException("The policy [{$policy}] cannot be built.");
            },
        ));

        // API tokens in the api_tokens table of the 'db' connection.
        $this->registerDefault('auth.tokens', ApiTokens::class, fn (): ApiTokens => new ApiTokens(fn (): object => $this->database(), auth()->provider()));

        // Signed URLs with the APP_KEY (resolved on first use).
        $this->registerDefault('url.signer', SignedUrl::class, function (Application $app) {
            $config = $app->make('config');
            $key = $config instanceof Config ? $config->get('app.key') : null;

            return new SignedUrl((string) ($key ?? env('APP_KEY', '')));
        });

        $this->registerDefault('auth.verification', EmailVerification::class, function (Application $app) {
            $signer = $app->make('url.signer');
            if (!$signer instanceof SignedUrl) {
                throw new \RuntimeException('Container entry [url.signer] must be a ' . SignedUrl::class . ' instance.');
            }

            return new EmailVerification($signer, Authenticate::setting('auth.verify_path', '/email/verify'));
        });

        // Password reset tokens in the password_reset_tokens table of the 'db' connection.
        $this->registerDefault('auth.passwords', PasswordBroker::class, function (Application $app) {
            $auth   = $app->make('auth');
            $hasher = $app->make('hash');
            if (!$auth instanceof AuthManager || !$hasher instanceof Hasher) {
                throw new \RuntimeException('auth.passwords needs the [auth] and [hash] services.');
            }

            return new PasswordBroker(
                $auth->provider(),
                $hasher,
                new DatabaseTokenRepository(fn (): object => $this->database()),
                new FileRateLimiter($app->storagePath('rate-limits')),
                defer: static fn (callable $job) => AfterResponse::run($job),
            );
        });
    }

    /** The application's database, asked for each time it is used: a Connection, or a PDO. */
    private function database(): object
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

    /**
     * app('mailer') / mailer(). Settings: config/mail.php, then .env —
     *   default  MAIL_MAILER        log (default) | smtp | array
     *   from     MAIL_FROM_ADDRESS, MAIL_FROM_NAME
     *   mailers.smtp: host MAIL_HOST, port MAIL_PORT (587), username
     *   MAIL_USERNAME, password MAIL_PASSWORD, encryption MAIL_ENCRYPTION (tls)
     */
    private function registerMail(): void
    {
        $this->registerDefault('mailer', Mailer::class, function (Application $app) {
            $config = $app->make('config');
            $get = function (string $key, string $env, mixed $default) use ($config): mixed {
                $value = $config instanceof Config ? $config->get($key) : null;

                return $value ?? env($env, $default);
            };

            $mailer = (string) $get('mail.default', 'MAIL_MAILER', 'log');
            $transport = match ($mailer) {
                'log'   => new LogTransport($this->logger($app)),
                'array' => new ArrayTransport(),
                'smtp'  => new SmtpTransport(
                    host:       (string) $get('mail.mailers.smtp.host', 'MAIL_HOST', ''),
                    port:       (int) $get('mail.mailers.smtp.port', 'MAIL_PORT', 587),
                    username:   (string) $get('mail.mailers.smtp.username', 'MAIL_USERNAME', ''),
                    password:   (string) $get('mail.mailers.smtp.password', 'MAIL_PASSWORD', ''),
                    encryption: (string) $get('mail.mailers.smtp.encryption', 'MAIL_ENCRYPTION', 'tls'),
                ),
                default => throw new MailException('LUANY-MAIL-005', "Unknown mailer [{$mailer}]: use log, smtp or array."),
            };

            $address = (string) $get('mail.from.address', 'MAIL_FROM_ADDRESS', '');
            $from = $address !== '' ? new Address($address, (string) $get('mail.from.name', 'MAIL_FROM_NAME', '')) : null;

            return new Mailer(
                $transport,
                $from,
                fn (string $view, array $data): string => $this->viewEngine($app)->render($view, $data),
                fn (string $view): bool => $this->viewEngine($app)->findView($view) !== null,
            );
        });
    }

    private function logger(Application $app): LoggerInterface
    {
        $logger = $app->make('log');
        if (!$logger instanceof LoggerInterface) {
            throw new \RuntimeException('Container entry [log] must implement ' . LoggerInterface::class . '.');
        }

        return $logger;
    }

    private function viewEngine(Application $app): Engine
    {
        $engine = $app->make('view');
        if (!$engine instanceof Engine) {
            throw new \RuntimeException('Container entry [view] must be a ' . Engine::class . ' instance.');
        }

        return $engine;
    }

    private function registerLte(): void
    {
        $this->registerDefault('view', Engine::class, function () {
            return new Engine(
                viewsPath:  $this->app->viewsPath(),
                cachePath:  $this->app->cachePath('views'),
                autoReload: (bool) env('APP_DEBUG', false),
            );
        });

        $this->configureLteRuntime();
        $this->configureTimezone();

        // Connect the bound view engine to Route::view()
        Route::setViewRenderer(function (string $name, array $data) {
            return app('view')->render($name, $data);
        });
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

    /**
     * Tell luany/lte's runtime whether debug directives (@dump/@dd) are active.
     * Luany\Lte\Runtime exists from luany/lte 1.1; on 1.0 this is a no-op.
     */
    /**
     * Wire the unique / exists validation rules to the application database:
     * the 'db' binding (PDO, as registered by the skeleton's
     * DatabaseServiceProvider), or an object exposing getPdo() bound as
     * 'connection'. Resolved lazily — no connection is opened until a rule
     * needs it. An explicitly configured verifier is left untouched.
     */
    private function configurePresenceVerifier(): void
    {
        if (Validator::getPresenceVerifier() !== null) {
            return;
        }

        if (!$this->app->has('db') && !$this->app->has('connection') && !$this->app->has(\PDO::class)) {
            return;
        }

        Validator::setPresenceVerifier(new DatabasePresenceVerifier(fn (): object => $this->database()));
    }

    /**
     * Default timezone from config('app.timezone'), then APP_TIMEZONE
     * (left untouched when neither is set).
     */
    private function configureTimezone(): void
    {
        $timezone = null;
        try {
            $timezone = config('app.timezone');
        } catch (\Throwable) {
        }
        $timezone ??= env('APP_TIMEZONE');

        if (is_string($timezone) && $timezone !== '' && in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
            date_default_timezone_set($timezone);
        }
    }

    private function configureLteRuntime(): void
    {
        if (class_exists(\Luany\Lte\Runtime::class)) {
            \Luany\Lte\Runtime::setDebug($this->isDebug());
            // @auth / @guest (and @autenticado / @visitante) follow auth()->check().
            $app = $this->app;
            \Luany\Lte\Runtime::setAuthResolver(static function () use ($app): bool {
                $auth = $app->make('auth');

                return $auth instanceof AuthManager && $auth->check();
            });
        }
    }

    /**
     * Automatic page cache (routes with ->cache(ttl: …)).
     *
     * Settings (config/cache.php first, then .env):
     *   enabled  cache.pages.enabled  | PAGE_CACHE         (default true)
     *   path     cache.pages.path     | PAGE_CACHE_PATH    (default storage/cache/pages)
     *   max_mb   cache.pages.max_mb   | PAGE_CACHE_MAX_MB  (default 256)
     *
     * It stays on by default even when no route is cached: then it only
     * records writes, so that turning on ->cache() later never serves pages
     * made stale by writes it did not see.
     */
    private function registerPageCache(): void
    {
        $config = $this->app->make('config');
        $get = fn (string $key, string $env, mixed $default): mixed => ($config instanceof Config ? $config->get($key) : null) ?? env($env, $default);

        $enabled = filter_var($get('cache.pages.enabled', 'PAGE_CACHE', true), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        Route::router()->aroundAction(null);
        if ($enabled === false) {
            return;
        }

        Route::router()->aroundAction(function (Request $request, \Closure $action): Response {
            $settings = $request->attribute('route')['cache'] ?? null;
            $pages    = is_array($settings) ? $this->pageCache() : null;

            return $pages === null
                ? $action()
                : $pages->around($request, $settings, $action, fn (): ?string => $this->untrackedDatabase($pages));
        });
        $reported = false;
        $report   = function (\Throwable $e) use (&$reported): void {
            if (!$reported) { // once per process: every request would say the same
                $reported = true;
                $this->logException($e);
            }
        };

        $this->registerDefault('page_cache', PageCache::class, function (Application $app) use ($get, $report): PageCache {
            $path  = self::storagePath($app, (string) $get('cache.pages.path', 'PAGE_CACHE_PATH', ''), 'cache/pages');
            $store = new FilePageStore($path, max(1, (int) $get('cache.pages.max_mb', 'PAGE_CACHE_MAX_MB', 256)) * 1024 * 1024);

            $recorder = interface_exists(\Luany\Database\QueryObserver::class) ? new QueryRecorder($store, $report) : null;
            [$locale, , $supported] = $this->localeSettings($app);

            return new PageCache(
                $store,
                $recorder,
                static fn (Request $request): string => LocaleMiddleware::resolve($request, $supported, $locale),
                $this->isDebug(),
                fn (): ?string => $this->personalSession(),
                static function () use ($app): ?CsrfToken {
                    $csrf = $app->has('csrf') ? $app->make('csrf') : null;
                    return $csrf instanceof CsrfToken ? $csrf : null;
                },
                $this->sessionCookieName($app),
                $report,
            );
        });

        // Every write through the app's Connection invalidates what it changed.
        if (interface_exists(\Luany\Database\QueryObserver::class)) {
            $this->app->afterResolving('connection', function (mixed $connection, Application $app): void {
                $pages = $app->make('page_cache');
                if ($connection instanceof \Luany\Database\Connection && $pages instanceof PageCache && $pages->recorder() !== null) {
                    $connection->observe($pages->recorder());
                }
            });
        }
    }

    /**
     * app('cache') / cache(): values kept between requests.
     *
     *   default  cache.default    | CACHE_STORE  file (default) | array (tests)
     *   path     cache.data.path  | CACHE_PATH   (default storage/cache/data)
     *
     * A provider can bind [cache.store] to a Store of its own.
     */
    private function registerCache(): void
    {
        $this->registerDefault('cache.store', Store::class, function (Application $app): Store {
            $config = $app->make('config');
            $get    = fn (string $key, string $env, string $default): string => (string) (($config instanceof Config ? $config->get($key) : null) ?? env($env, $default));

            return match ($name = $get('cache.default', 'CACHE_STORE', 'file')) {
                'file'  => new FileStore(self::storagePath($app, $get('cache.data.path', 'CACHE_PATH', ''), 'cache/data')),
                'array' => new ArrayStore(),
                default => throw new \InvalidArgumentException("Unknown cache store [{$name}]: use file or array, or bind [cache.store] in a provider."),
            };
        });

        $this->registerDefault('cache', Cache::class, function (Application $app): Cache {
            $store = $app->make('cache.store');
            if (!$store instanceof Store) {
                throw new \RuntimeException('Container entry [cache.store] must implement ' . Store::class . '.');
            }
            $reported = false;

            return new Cache(
                $store,
                fn (): ?PageCache => $this->pageCache(),
                function (): ?string {
                    $pages      = $this->pageCache();
                    $connection = $this->resolvedInstance('connection');

                    return match (true) {
                        $pages === null => 'the page cache is off',
                        $connection instanceof \Luany\Database\Connection && $connection->transactionLevel() > 0 => 'inside a transaction',
                        default => $this->untrackedDatabase($pages),
                    };
                },
                function (\Throwable $e) use (&$reported): void {
                    if (!$reported) {
                        $reported = true;
                        $this->logException($e);
                    }
                },
            );
        });
        $this->registerDefault(\Psr\SimpleCache\CacheInterface::class, null, fn (Application $app): mixed => $app->make('cache'));
    }

    /**
     * app('queue') / dispatch(). Settings: queue.default | QUEUE_DRIVER
     *   sync (default)  the job runs at once, where it is dispatched
     *   database        the `jobs` table; run a worker: luany queue:work
     *
     * A provider can bind [queue] to a Queue of its own.
     */
    private function registerQueue(): void
    {
        $this->registerDefault('queue.database', DatabaseQueue::class, function (Application $app): DatabaseQueue {
            $config = $app->make('config');

            return new DatabaseQueue(fn (): object => $this->database(), (string) (($config instanceof Config ? $config->get('app.key') : null) ?? env('APP_KEY', '')));
        });
        $this->registerDefault('queue', Queue::class, function (Application $app): object {
            $config = $app->make('config');
            $driver = (string) (($config instanceof Config ? $config->get('queue.default') : null) ?? env('QUEUE_DRIVER', 'sync'));

            return match ($driver) {
                'sync'     => new SyncQueue($this->runJob(...)),
                'database' => (object) $app->make('queue.database'),
                default    => throw new \InvalidArgumentException("Unknown queue driver [{$driver}]: use sync or database, or bind [queue] in a provider."),
            };
        });
        $this->registerDefault('schedule', Schedule::class, fn (): Schedule => new Schedule(
            static fn (): Cache => cache(),
            function (): void {
                AfterResponse::flush();
                $this->reset();
            },
            $this->logException(...),
        ));
    }

    private function runJob(Job $job): void
    {
        if (!method_exists($job, 'handle')) {
            throw new \LogicException($job::class . ' needs a handle() method.');
        }
        $this->app->call([$job, 'handle']);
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
            $this->runJob(...),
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

    /**
     * app('storage') / storage(). Settings: config/storage.php, then .env —
     *   default  STORAGE_DISK   local (default) | public | s3 | one of yours
     *   disks    name => ['driver' => 'local', 'root' => …, 'public' => bool, 'url' => …]
     *            or      ['driver' => 's3', bucket, region, key, secret, endpoint, path_style, prefix, url]
     *
     * Without the file: local (storage/app/private), public (storage/app/public,
     * served at /storage) and s3 (S3_BUCKET, S3_REGION, S3_KEY, S3_SECRET…).
     */
    private function registerStorage(): void
    {
        $this->registerDefault('storage', Storage::class, function (Application $app): Storage {
            $config = $app->make('config');
            $get    = static fn (string $key): mixed => $config instanceof Config ? $config->get($key) : null;
            $disks  = $get('storage.disks');
            $disks  = (is_array($disks) ? $disks : []) + [
                'local'  => ['driver' => 'local', 'root' => 'storage/app/private'],
                'public' => ['driver' => 'local', 'root' => 'storage/app/public', 'public' => true],
                's3'     => ['driver' => 's3'],
            ];

            $factories = $served = [];
            foreach ($disks as $name => $settings) {
                if (($settings['driver'] ?? 'local') === 'local' && filter_var($settings['public'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                    $served[] = (string) $name;
                }
                $factories[(string) $name] = fn (): Disk => $this->makeDisk($app, (string) $name, (array) $settings);
            }

            return new Storage($factories, (string) ($get('storage.default') ?? env('STORAGE_DISK', 'local')), $served);
        });
    }

    /** @param array<string, mixed> $settings */
    private function makeDisk(Application $app, string $name, array $settings): Disk
    {
        $driver = (string) ($settings['driver'] ?? 'local');
        if ($driver === 's3') {
            $get = static fn (string $key, string $default = ''): string => (string) ($settings[$key] ?? env('S3_' . strtoupper($key), $default));

            return new S3Disk(
                $get('bucket'), $get('region', 'us-east-1'), $get('key'), $get('secret'), $get('endpoint'),
                filter_var($get('path_style', 'false'), FILTER_VALIDATE_BOOLEAN), $get('prefix'), $get('url'),
            );
        }
        if ($driver !== 'local') {
            throw new \InvalidArgumentException("Unknown driver [{$driver}] of the disk [{$name}]: use local or s3, or add the disk in a provider with app('storage')->set().");
        }

        $public = filter_var($settings['public'] ?? false, FILTER_VALIDATE_BOOLEAN);

        return new LocalDisk(
            self::storagePath($app, (string) ($settings['root'] ?? ''), "app/{$name}"),
            $public ? (string) ($settings['url'] ?? url($name === 'public' ? '/storage' : "/storage/{$name}")) : null,
            static function (string $path, int $seconds, ?string $download) use ($app, $name): string {
                $signer = $app->make('url.signer');
                \assert($signer instanceof SignedUrl);

                return url($signer->sign(self::PRIVATE_FILES . $name, ['path' => $path] + ($download === null ? [] : ['download' => $download]), $seconds));
            },
        );
    }

    /**
     * A file of a public local disk (/storage/…), or of any local disk with a
     * signed address. The web server does not see these directories, so nothing
     * a visitor uploads can ever run as PHP. A route of the application wins.
     */
    private function storedFile(Request $request): ?Response
    {
        $uri = $request->uri();
        if (!str_starts_with($uri, '/storage/') || !in_array($request->method(), ['GET', 'HEAD'], true) || Route::router()->match($request) !== null) {
            return null;
        }
        $storage = $this->app->make('storage');
        if (!$storage instanceof Storage) {
            return null;
        }

        if (str_starts_with($uri, self::PRIVATE_FILES)) {
            $signer = $this->app->make('url.signer');
            $query  = $request->queryParams();
            if (!$signer instanceof SignedUrl || !$signer->hasValidSignature($request) || !is_string($query['path'] ?? null)) {
                throw new HttpException(403, 'This link is not valid or has expired.');
            }
            $disk = $storage->disk(substr($uri, strlen(self::PRIVATE_FILES)));

            return isset($query['download']) ? $disk->download($query['path'], (string) $query['download']) : $disk->response($query['path']);
        }

        // /storage/{disk}/… for the public disks with a name of their own, else the disk [public].
        $path  = rawurldecode(substr($uri, strlen('/storage/')));
        $parts = explode('/', $path, 2);
        [$name, $path] = isset($parts[1]) && $parts[0] !== 'public' && in_array($parts[0], $storage->served(), true) ? $parts : ['public', $path];
        if (!in_array($name, $storage->served(), true) || preg_match('~(^|/)\.~', $path) === 1) {
            return null;
        }

        return $storage->disk($name)->response($path, ['Cache-Control' => 'public, max-age=3600']);
    }

    /** $path relative to the project or absolute; empty: $default in storage/. */
    private static function storagePath(Application $app, string $path, string $default): string
    {
        return match (true) {
            $path === '' => $app->storagePath($default),
            str_starts_with($path, '/') || preg_match('#^[A-Za-z]:[\\\\/]#', $path) === 1 => $path,
            default => $app->basePath($path),
        };
    }

    /**
     * Why this visitor's session makes their page personal, or null when it
     * holds nothing but the CSRF token, or there is none. Without an open
     * session or the session cookie, nothing is read and nothing is created.
     */
    private function personalSession(): ?string
    {
        if (!$this->app->has('session')) {
            return null;
        }
        $session = $this->resolvedInstance('session');
        $open = $session instanceof FileSession ? $session->isStarted() : $session !== null;
        if (!$open && !isset($_COOKIE[$this->sessionCookieName($this->app)])) {
            return null;
        }
        $session ??= $this->app->make('session');
        if (!$session instanceof SessionInterface) {
            return null;
        }

        $data = $session->all();
        unset($data[CsrfToken::SESSION_KEY]);
        if (method_exists($session, 'hasNewFlash') && $session->hasNewFlash()) {
            return 'flashes a message';
        }

        return $data === [] ? null : 'session holds data';
    }

    private function sessionCookieName(Application $app): string
    {
        $session = $app->has('session') ? $app->make('session') : null;
        if ($session instanceof FileSession) {
            $name = (string) ($session->getOptions()['name'] ?? '');
            if ($name !== '') {
                return $name;
            }
        }

        return (string) (session_name() ?: 'PHPSESSID');
    }

    /**
     * locale, fallback and supported locales, from config/app.php then .env.
     *
     * @return array{0: string, 1: string, 2: array<int, string>}
     */
    private function localeSettings(Application $app): array
    {
        $config = $app->make('config');
        $get = fn (string $key, mixed $default) => $config instanceof Config ? $config->get($key, $default) : $default;

        $locale   = (string) $get('app.locale', env('APP_LOCALE', 'en'));
        $fallback = (string) $get('app.fallback_locale', env('APP_FALLBACK_LOCALE', 'en'));

        $supported = $get('app.supported_locales', env('APP_SUPPORTED_LOCALES'));
        if (is_string($supported)) {
            $supported = array_map('trim', explode(',', $supported));
        }
        if (!is_array($supported) || $supported === []) {
            $supported = [$locale, $fallback];
        }
        $supported = array_values(array_unique(array_filter(array_map('strval', $supported), fn ($l) => $l !== '')));

        return [$locale, $fallback, $supported];
    }

    /**
     * Default translator — lang/{locale}.php files.
     *
     * Settings (config/app.php first, then .env):
     *   locale            app.locale            | APP_LOCALE            (default 'en')
     *   fallback_locale   app.fallback_locale   | APP_FALLBACK_LOCALE   (default 'en')
     *   supported_locales app.supported_locales | APP_SUPPORTED_LOCALES (comma list,
     *                                              default [locale, fallback])
     */
    private function registerTranslator(): void
    {
        $this->registerDefault('translator', Translator::class, function (Application $app) {
            [$locale, $fallback, $supported] = $this->localeSettings($app);

            return new Translator($app->langPath(), $locale, $fallback, $supported);
        });

        // Validation messages follow the app's locale (validation.* keys).
        $app = $this->app;
        Validator::setTranslator(static function (string $key, array $replace) use ($app): ?string {
            $translator = $app->make('translator');

            return $translator instanceof Translator && $translator->has($key) ? $translator->get($key, $replace) : null;
        });
    }

    /**
     * Default PSR-3 logger — daily files in storage/logs.
     *
     * Settings (config/logging.php first, then .env):
     *   path    logging.path    (default storage/logs)
     *   channel logging.channel (default 'luany')
     *   level   logging.level   | LOG_LEVEL (default 'debug')
     *   daily   logging.daily   (default true)
     */
    private function registerLogger(): void
    {
        $this->registerDefault('log', LoggerInterface::class, function (Application $app) {
            $config = $app->make('config');
            $get = fn (string $key, mixed $default) => $config instanceof Config ? $config->get($key, $default) : $default;

            return new FileLogger(
                (string) $get('logging.path', $app->storagePath('logs')),
                (string) $get('logging.channel', 'luany'),
                strtolower((string) $get('logging.level', env('LOG_LEVEL', 'debug'))),
                (bool) $get('logging.daily', true),
            );
        });
    }

    /**
     * Absolute path of the route cache file, or null when disabled.
     *
     * Generate it after loading the route files, e.g. in a deploy script:
     *   Route::cache($kernel->routeCachePath());
     * Delete it (Route::clearCache()) whenever routes change.
     */
    public function configCachePath(): ?string
    {
        return $this->configCacheFile === '' ? null : $this->app->basePath($this->configCacheFile);
    }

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