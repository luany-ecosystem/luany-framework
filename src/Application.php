<?php

namespace Luany\Framework;

use Luany\Framework\Container\CircularDependencyException;
use Luany\Framework\Container\MissingModelException;
use Luany\Framework\Container\ContainerException;
use Luany\Framework\Container\NotFoundException;
use Luany\Framework\Contracts\ApplicationInterface;
use Luany\Framework\Contracts\ResetsAfterRequest;
use Luany\Framework\Contracts\ServiceProviderInterface;
use Luany\Framework\Database\DatabaseServiceProvider;
use Luany\Framework\Exceptions\Handler;
use Luany\Framework\Http\Kernel;
use Luany\Framework\Http\Worker;
use Luany\Framework\Support\Env;
use Psr\Container\ContainerInterface;

/**
 * Application
 *
 * The Luany DI container and service registry.
 * Implements ApplicationInterface with bind, singleton, instance and make.
 *
 * Also acts as the global application instance — accessible via app().
 *
 * Service Provider lifecycle:
 *   1. $app->register(new FooServiceProvider()) — calls provider->register()
 *   2. $app->bootProviders()                    — calls provider->boot() on all registered
 *   (Kernel calls bootProviders() automatically during boot())
 *
 * Usage:
 *   $app = new Application(__DIR__);
 *   $app->register(new DatabaseServiceProvider());
 *   $app->singleton('cache', fn() => new Cache(env('CACHE_DRIVER')));
 *   $db = $app->make('db');
 *
 * The Application is itself bound in the container:
 *   $app->make(Application::class) === $app
 *
 * Autowiring:
 *   Unbound concrete classes are built via reflection. Constructor
 *   parameters are resolved from their class/interface type; scalar
 *   parameters use their default value, nullable parameters fall back to
 *   null. Interfaces are mapped to implementations with bind():
 *
 *   $app->bind(LoggerInterface::class, FileLogger::class);
 *   $app->singleton(Mailer::class);              // shared, autowired
 *   $app->make(ReportService::class, ['year' => 2026]);
 *
 * PSR-11: get()/has() implement Psr\Container\ContainerInterface.
 */
class Application implements ApplicationInterface, ContainerInterface
{
    /** @var array<string, \Closure(self, array<string, mixed>): mixed> Transient factory bindings */
    private array $bindings = [];

    /** @var array<string, \Closure(self, array<string, mixed>): mixed> Shared singleton factories */
    private array $singletonFactories = [];

    /** @var array<string, mixed> Resolved singleton instances */
    private array $instances = [];

    /** @var array<string, true> Entries that live for one request (scoped()) */
    private array $scoped = [];

    /** @var list<callable(self): void> Callbacks run by resetScope() */
    private array $resetCallbacks = [];

    /** @var array<string, list<callable(mixed, self): void>> Callbacks run when an entry is built */
    private array $afterResolving = [];

    /** @var array<int, \Luany\Framework\Contracts\ServiceProviderInterface> Registered service providers */
    private array $providers = [];

    /** Whether bootProviders() has been called */
    private bool $booted = false;

    /** @var array<string, true> Entries currently being resolved (circular dependency guard) */
    private array $resolving = [];

    /** Absolute path to the application root */
    private string $basePath;

    /** Global application instance */
    protected static ?self $instance = null;

    /**
     * The application of a project, for its bootstrap/app.php:
     *
     *   return Application::create(
     *       basePath:   dirname(__DIR__),
     *       providers:  [AppServiceProvider::class],
     *       middleware: [LiveReloadMiddleware::class, CsrfMiddleware::class],
     *   );
     *
     * Loads .env, registers the database (when luany/database is installed) and
     * the providers, in order. A provider can replace anything bound before it.
     *
     * @param array<int, class-string<ServiceProviderInterface>|ServiceProviderInterface> $providers
     * @param array<int, class-string|object>|null $middleware run on every request, in this order; null: the
     *        list of $kernel, which is live reload and CSRF unless the class has its own
     * @param class-string<Handler> $handler error pages and reporting
     * @param class-string<Kernel>  $kernel  for an application that extends the Kernel
     */
    public static function create(
        string $basePath,
        array $providers = [],
        ?array $middleware = null,
        string $handler = Handler::class,
        string $kernel = Kernel::class,
    ): self {
        $app = new self($basePath);

        Env::load($basePath);
        Env::required(['APP_ENV', 'APP_URL']);

        $app->singleton(Kernel::class, static function (self $app) use ($kernel, $middleware): Kernel {
            $instance = new $kernel($app);
            if ($middleware !== null) {
                $instance->useMiddleware($middleware);
            }

            return $instance;
        });
        $app->singleton(Handler::class, static fn (self $app): object => $app->build($handler, ['debug' => (bool) Env::get('APP_DEBUG', false)]));

        if (class_exists(\Luany\Database\Connection::class)) {
            $app->register(new DatabaseServiceProvider());
        }
        foreach ($providers as $provider) {
            $app->register(is_string($provider) ? new $provider() : $provider);
        }

        return $app;
    }

    /**
     * Answer the current request; as a FrankenPHP worker, every request until
     * the worker stops. For public/index.php.
     */
    public function run(): void
    {
        if (Worker::active()) {
            Worker::run($this);
            return;
        }

        $kernel = $this->make(Kernel::class);
        if (!$kernel instanceof Kernel) {
            throw new \RuntimeException('The container entry [' . Kernel::class . '] must be a Kernel.');
        }
        $kernel->boot();

        $request  = \Luany\Core\Http\Request::fromGlobals();
        $response = $kernel->handle($request);
        $response->send();

        $kernel->terminate($request, $response);
    }

    public function __construct(string $basePath)
    {
        $this->basePath = rtrim($basePath, '/\\');

        // Register self in the container
        $this->instance(self::class, $this);
        $this->instance(ApplicationInterface::class, $this);

        static::$instance = $this;
    }

    // ── Static accessor ────────────────────────────────────────────────────────

    /**
     * Get the global application instance.
     */
    public static function getInstance(): static
    {
        if (static::$instance === null) {
            throw new \RuntimeException('Application has not been instantiated.');
        }
        return static::$instance; // @phpstan-ignore return.type
    }

    // ── Service Providers ─────────────────────────────────────────────────────

    /**
     * Register a service provider.
     * Immediately calls register() on the provider.
     * boot() is deferred until bootProviders() is called.
     */
    public function register(ServiceProviderInterface $provider): void
    {
        $provider->register($this);
        $this->providers[] = $provider;
    }

    /**
     * Boot all registered service providers.
     * Called by Kernel::boot() — do not call manually.
     * Idempotent — safe to call multiple times.
     */
    public function bootProviders(): void
    {
        if ($this->booted) {
            return;
        }

        foreach ($this->providers as $provider) {
            $provider->boot($this);
        }

        $this->booted = true;
    }

    /**
     * Get all registered service providers.
     */
    /** @return array<int, \Luany\Framework\Contracts\ServiceProviderInterface> */
    public function getProviders(): array
    {
        return $this->providers;
    }

    // ── Container ─────────────────────────────────────────────────────────────

    /**
     * Register a transient binding.
     *
     * $concrete may be a factory callable (receives the Application),
     * a class name (built via autowiring — e.g. interface → implementation),
     * or null to autowire $abstract itself.
     */
    public function bind(string $abstract, callable|string|null $concrete = null): void
    {
        // The last binding wins, whatever the kind of the earlier one.
        unset($this->instances[$abstract], $this->scoped[$abstract], $this->singletonFactories[$abstract]);
        $this->bindings[$abstract] = $this->normalizeConcrete($abstract, $concrete);
    }

    /**
     * Register a shared binding — built once, then cached.
     * Accepts the same $concrete forms as bind().
     */
    public function singleton(string $abstract, callable|string|null $concrete = null): void
    {
        unset($this->instances[$abstract], $this->scoped[$abstract]);
        $this->singletonFactories[$abstract] = $this->normalizeConcrete($abstract, $concrete);
    }

    /** Forget a built service: the next make() builds it again. */
    public function forgetInstance(string $abstract): void
    {
        unset($this->instances[$abstract]);
    }

    /**
     * Shared within one request, built again for the next one.
     *
     * Behaves like singleton() until resetScope() runs (the Kernel runs it
     * after every request), which forgets the instance. Use it for services
     * that remember the visitor: the authenticated user, the request, a
     * per-request cache. In classic PHP it is the same as singleton().
     */
    public function scoped(string $abstract, callable|string|null $concrete = null): void
    {
        $this->singleton($abstract, $concrete);
        $this->scoped[$abstract] = true;
    }

    public function isScoped(string $abstract): bool
    {
        return isset($this->scoped[$abstract]);
    }

    /**
     * Run $callback after every request, in resetScope(). For state the
     * container does not own, such as a static property of an app class.
     *
     * @param callable(self): void $callback
     */
    public function resetting(callable $callback): void
    {
        $this->resetCallbacks[] = $callback;
    }

    /**
     * End the current request's scope: forget the scoped() instances, call
     * resetAfterRequest() on every other resolved instance that implements
     * ResetsAfterRequest (once per object, even when bound under two keys),
     * then run the resetting() callbacks.
     *
     * Every step runs even when an earlier one throws; the first error is
     * rethrown at the end.
     */
    public function resetScope(): void
    {
        $error = null;

        foreach (array_keys($this->scoped) as $abstract) {
            unset($this->instances[$abstract]);
        }

        $done = [];
        foreach ($this->instances as $instance) {
            if (!$instance instanceof ResetsAfterRequest || isset($done[spl_object_id($instance)])) {
                continue;
            }
            $done[spl_object_id($instance)] = true;
            try {
                $instance->resetAfterRequest();
            } catch (\Throwable $e) {
                $error ??= $e;
            }
        }

        foreach ($this->resetCallbacks as $callback) {
            try {
                $callback($this);
            } catch (\Throwable $e) {
                $error ??= $e;
            }
        }

        if ($error !== null) {
            throw $error;
        }
    }

    public function instance(string $abstract, mixed $instance): void
    {
        $this->instances[$abstract] = $instance;
    }

    /**
     * Run $callback with the entry each time it is built — once for a
     * singleton. When the entry is already built, $callback runs right away.
     *
     *   $app->afterResolving('connection', fn (Connection $c) => $c->observe($observer));
     *
     * @param callable(mixed, self): void $callback
     */
    public function afterResolving(string $abstract, callable $callback): void
    {
        $this->afterResolving[$abstract][] = $callback;

        if (array_key_exists($abstract, $this->instances)) {
            $callback($this->instances[$abstract], $this);
        }
    }

    private function resolved(string $abstract, mixed $object): mixed
    {
        foreach ($this->afterResolving[$abstract] ?? [] as $callback) {
            $callback($object, $this);
        }

        return $object;
    }

    /**
     * The resolved instances, by key. For diagnostics (StateLeakDetector).
     *
     * @return array<string, mixed>
     */
    public function resolvedInstances(): array
    {
        return $this->instances;
    }

    /**
     * Resolve an entry from the container.
     *
     * @param array<string, mixed> $parameters Named constructor arguments used
     *                                         when autowiring (override resolution)
     *
     * @throws NotFoundException           when nothing is bound and the class does not exist
     * @throws CircularDependencyException when the entry depends on itself
     * @throws ContainerException          when the entry cannot be built
     */
    public function make(string $abstract, array $parameters = []): mixed
    {
        // Pre-built instance
        if (array_key_exists($abstract, $this->instances)) {
            return $this->instances[$abstract];
        }

        if (isset($this->resolving[$abstract])) {
            $chain = implode(' -> ', array_keys($this->resolving)) . ' -> ' . $abstract;
            throw new CircularDependencyException("Circular dependency detected while resolving [{$abstract}]: {$chain}");
        }

        $this->resolving[$abstract] = true;

        try {
            // Singleton — resolve once, cache
            if (isset($this->singletonFactories[$abstract])) {
                $object = ($this->singletonFactories[$abstract])($this, $parameters);
                $this->instances[$abstract] = $object;
                return $this->resolved($abstract, $object);
            }

            // Transient — new instance every call
            if (isset($this->bindings[$abstract])) {
                return $this->resolved($abstract, ($this->bindings[$abstract])($this, $parameters));
            }

            // Autowire concrete class
            if (class_exists($abstract)) {
                return $this->build($abstract, $parameters);
            }
        } finally {
            unset($this->resolving[$abstract]);
        }

        throw new NotFoundException("No binding found for [{$abstract}] in the container.");
    }

    /**
     * PSR-11: find an entry of the container by its identifier.
     *
     * @throws NotFoundException
     * @throws ContainerException
     */
    public function get(string $id): mixed
    {
        return $this->make($id);
    }

    /**
     * Determine if an entry has been explicitly registered
     * (bind, singleton or instance). Autowirable classes that were never
     * registered return false — use make()/get() to build them.
     */
    public function has(string $id): bool
    {
        return array_key_exists($id, $this->instances)
            || isset($this->singletonFactories[$id])
            || isset($this->bindings[$id]);
    }

    /**
     * Alias of has() — explicit registration check.
     */
    public function bound(string $abstract): bool
    {
        return $this->has($abstract);
    }

    /**
     * Build a concrete class, autowiring its constructor dependencies.
     *
     * @param  string               $class
     * @param  array<string, mixed> $parameters Named overrides
     * @throws ContainerException
     */
    public function build(string $class, array $parameters = []): object
    {
        if (!class_exists($class)) {
            throw new NotFoundException("Class [{$class}] does not exist.");
        }

        $reflection = new \ReflectionClass($class);

        if (!$reflection->isInstantiable()) {
            throw new ContainerException("Target [{$class}] is not instantiable. Bind it to a concrete implementation.");
        }

        $constructor = $reflection->getConstructor();

        if ($constructor === null) {
            return $reflection->newInstance();
        }

        $arguments = [];
        foreach ($constructor->getParameters() as $parameter) {
            if ($parameter->isVariadic()) {
                break;
            }
            $arguments[] = $this->resolveParameter($class, $parameter, $parameters);
        }

        return $reflection->newInstanceArgs($arguments);
    }

    /**
     * Call a function, closure, invokable object or [object|class, method],
     * resolving its parameters:
     *
     *   1. by name      — string keys of $parameters (e.g. route parameters)
     *   2. by type      — a $parameters value that is an instance of the
     *                     declared class, otherwise the container (autowiring)
     *   3. by position  — the remaining $parameters values, in order
     *   4. default value, then null for nullable parameters
     *
     * Rule 3 keeps old positional signatures working: an action written as
     * show($request, $slug) for route /posts/{id} still receives the request
     * and the id in order.
     *
     * @param callable|array{0: object|string, 1: string} $callable
     * @param array<int|string, mixed>                    $parameters
     *
     * @throws MissingModelException When a named value is null but the parameter requires an object.
     * @throws ContainerException    When a required parameter cannot be resolved.
     */
    public function call(callable|array $callable, array $parameters = []): mixed
    {
        if (is_array($callable) && is_string($callable[0])) {
            $callable[0] = $this->make($callable[0]);
        }

        $reflection = $this->reflectCallable($callable);
        $label      = $this->describeCallable($reflection);

        // Ordered queue of candidates; string keys may also be matched by name.
        $queue     = $parameters;
        $arguments = [];

        foreach ($reflection->getParameters() as $parameter) {
            $name = $parameter->getName();

            if ($parameter->isVariadic()) {
                foreach ($queue as $value) {
                    $arguments[] = $value;
                }
                $queue = [];
                break;
            }

            // 1. By name
            if (array_key_exists($name, $queue)) {
                $value = $queue[$name];
                unset($queue[$name]);

                if ($value === null && !$parameter->allowsNull() && !$parameter->isDefaultValueAvailable()) {
                    $types = $this->classTypesOf($parameter);
                    if ($types !== []) {
                        throw new MissingModelException($name, $types[0]);
                    }
                }

                $arguments[] = $value ?? ($parameter->isDefaultValueAvailable() ? $parameter->getDefaultValue() : null);
                continue;
            }

            // 2. By type
            $types = $this->classTypesOf($parameter);
            if ($types !== []) {
                foreach ($queue as $key => $value) {
                    foreach ($types as $type) {
                        if ($value instanceof $type) {
                            unset($queue[$key]);
                            $arguments[] = $value;
                            continue 3;
                        }
                    }
                }

                $arguments[] = $this->resolveParameter($label, $parameter, []);
                continue;
            }

            // 3. By position
            foreach ($queue as $key => $value) {
                if (is_object($value) && $this->takesOnlyPlainValues($parameter)) {
                    continue; // the request is no value for `bool $draft = false` or `int $post`
                }
                $arguments[] = $value;
                unset($queue[$key]);
                continue 2;
            }

            // 4. Defaults
            if ($parameter->isDefaultValueAvailable()) {
                $arguments[] = $parameter->getDefaultValue();
                continue;
            }

            if ($parameter->allowsNull()) {
                $arguments[] = null;
                continue;
            }

            throw new ContainerException("Unresolvable parameter [\${$name}] of [{$label}].");
        }

        return $callable(...$arguments);
    }

    /** Whether the parameter is declared int, float, string, bool or array (nullable or not). */
    private function takesOnlyPlainValues(\ReflectionParameter $parameter): bool
    {
        $type = $parameter->getType();

        return $type instanceof \ReflectionNamedType
            && in_array($type->getName(), ['int', 'float', 'string', 'bool', 'array'], true);
    }

    // ── Path helpers ──────────────────────────────────────────────────────────

    public function basePath(string $path = ''): string
    {
        return $this->basePath . ($path ? DIRECTORY_SEPARATOR . ltrim($path, '/\\') : '');
    }

    public function configPath(string $path = ''): string
    {
        return $this->basePath('config') . ($path ? DIRECTORY_SEPARATOR . ltrim($path, '/\\') : '');
    }

    public function storagePath(string $path = ''): string
    {
        return $this->basePath('storage') . ($path ? DIRECTORY_SEPARATOR . ltrim($path, '/\\') : '');
    }

    public function viewsPath(string $path = ''): string
    {
        return $this->basePath('views') . ($path ? DIRECTORY_SEPARATOR . ltrim($path, '/\\') : '');
    }

    public function cachePath(string $path = ''): string
    {
        return $this->storagePath('cache') . ($path ? DIRECTORY_SEPARATOR . ltrim($path, '/\\') : '');
    }

    public function langPath(string $path = ''): string
    {
        return $this->basePath('lang') . ($path ? DIRECTORY_SEPARATOR . ltrim($path, '/\\') : '');
    }

    public function routesPath(string $path = ''): string
    {
        return $this->basePath('routes') . ($path ? DIRECTORY_SEPARATOR . ltrim($path, '/\\') : '');
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    /**
     * Turn a bind()/singleton() concrete into a uniform factory.
     *
     * @return \Closure(self, array<string, mixed>): mixed
     */
    private function normalizeConcrete(string $abstract, callable|string|null $concrete): \Closure
    {
        $concrete ??= $abstract;

        // A class name — autowire it (interface → implementation, or self-binding).
        if (is_string($concrete) && (class_exists($concrete) || interface_exists($concrete))) {
            if ($concrete === $abstract) {
                return fn (self $app, array $parameters) => $app->build($concrete, $parameters);
            }
            return fn (self $app, array $parameters) => $app->make($concrete, $parameters);
        }

        if (is_callable($concrete)) {
            $factory = \Closure::fromCallable($concrete);
            return fn (self $app, array $parameters) => $factory($app, $parameters);
        }

        throw new ContainerException("Invalid binding for [{$abstract}]: expected a callable or an existing class name.");
    }

    /**
     * Resolve a single constructor parameter.
     *
     * @param array<string, mixed> $parameters
     */
    private function resolveParameter(string $class, \ReflectionParameter $parameter, array $parameters): mixed
    {
        $name = $parameter->getName();

        if (array_key_exists($name, $parameters)) {
            return $parameters[$name];
        }

        foreach ($this->classTypesOf($parameter) as $type) {
            if ($type === Application::class || $type === ContainerInterface::class) {
                return $this;
            }

            if (!$this->has($type) && !class_exists($type)) {
                continue; // unbound interface — try defaults below
            }

            try {
                return $this->make($type);
            } catch (CircularDependencyException $e) {
                throw $e;
            } catch (ContainerException $e) {
                // Optional only when nothing is bound: a binding that fails is an error to see.
                if (!$this->has($type) && ($parameter->isDefaultValueAvailable() || $parameter->allowsNull())) {
                    break;
                }
                throw new ContainerException(
                    "Unresolvable dependency [\${$name}] of type [{$type}] in class [{$class}]: " . $e->getMessage(),
                    0,
                    $e
                );
            }
        }

        if ($parameter->isDefaultValueAvailable()) {
            return $parameter->getDefaultValue();
        }

        if ($parameter->allowsNull()) {
            return null;
        }

        throw new ContainerException("Unresolvable dependency [\${$name}] in class [{$class}].");
    }

    /**
     * @param callable|array{0: object, 1: string} $callable
     */
    private function reflectCallable(callable|array $callable): \ReflectionFunctionAbstract
    {
        if ($callable instanceof \Closure) {
            return new \ReflectionFunction($callable);
        }

        if (is_array($callable)) {
            return new \ReflectionMethod($callable[0], $callable[1]);
        }

        if (is_object($callable)) {
            return new \ReflectionMethod($callable, '__invoke');
        }

        if (is_string($callable) && str_contains($callable, '::')) {
            return new \ReflectionMethod($callable);
        }

        return new \ReflectionFunction(\Closure::fromCallable($callable));
    }

    private function describeCallable(\ReflectionFunctionAbstract $reflection): string
    {
        if ($reflection instanceof \ReflectionMethod) {
            return $reflection->getDeclaringClass()->getName() . '::' . $reflection->getName();
        }

        return $reflection->getName();
    }

    /**
     * Class/interface names declared on a parameter (named or union types).
     *
     * @return array<int, string>
     */
    private function classTypesOf(\ReflectionParameter $parameter): array
    {
        $type = $parameter->getType();

        $types = match (true) {
            $type instanceof \ReflectionNamedType => [$type],
            $type instanceof \ReflectionUnionType => $type->getTypes(),
            default => [],
        };

        $names = [];
        foreach ($types as $t) {
            if ($t instanceof \ReflectionNamedType && !$t->isBuiltin()) {
                $typeName = $t->getName();
                if ($typeName === 'self' || $typeName === 'static') {
                    $declaring = $parameter->getDeclaringClass();
                    if ($declaring === null) {
                        continue;
                    }
                    $typeName = $declaring->getName();
                }
                $names[] = $typeName;
            }
        }

        return $names;
    }
}
