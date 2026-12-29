<?php

namespace Luany\Framework\Testing;

use Luany\Core\Http\Response;
use Luany\Framework\Application;
use Luany\Framework\Cache\ArrayStore;
use Luany\Framework\Cache\FilePageStore;
use Luany\Framework\Http\Kernel;
use Luany\Framework\Session\FileSession;

/**
 * Proves that nothing from one request reaches the next one served by the
 * same process (worker mode).
 *
 * It boots the application once and plays a scenario three times, like a
 * worker serving request after request: round 1 warms up every code path,
 * then round 2 (different data) and round 1 again. After each round it takes
 * a fingerprint of
 *
 *   - every static property and static variable of the loaded classes in the
 *     watched namespaces (Luany\ and App\ by default), and
 *   - every instance the container resolved, walked property by property;
 *   - PHP's session state ($_SESSION, session_id(), session_status()).
 *
 * Values under keys that look secret (password, token, secret, key) are
 * compared but never printed.
 *
 * Process state (config, routes, caches) is the same after round 2 and round
 * 3, because both ran the same code. Request state that survived
 * Kernel::reset() is not: it still holds round 2's visitor in one fingerprint
 * and round 1's in the other. Every difference is reported with its path,
 * e.g. `container[auth] ->user ->attributes[email]: 'bob@…' ≠ 'alice@…'`.
 *
 * The scenario receives the round (1 or 2) and returns visits; use the round
 * to vary the data (a different user, locale, flash message):
 *
 *   $report = (new StateLeakDetector($app))->check(fn (int $round) => [
 *       Visit::as('member', new Request('POST', '/login', body: $round === 1 ? $alice : $bob)),
 *       Visit::as('member', new Request('GET', '/dashboard')),
 *       Visit::as('guest',  new Request('GET', '/'), fn (Response $r) => ...),
 *   ]);
 */
final class StateLeakDetector
{
    /**
     * State that is meant to live for the whole process, with the reason.
     * Matched as a prefix of the reported path.
     */
    public const PROCESS_STATE = [
        'Luany\\Database\\Relations\\Relation::$aliasCounter' => 'counter that keeps SQL aliases unique',
        'Luany\\Core\\RateLimit\\InMemoryRateLimiter::$store' => 'rate limits are per process by design',
        'Luany\\Database\\Cache\\SqlDependencies::$memo' => 'shapes of SQL statements already analysed',
        'container[view] ->parser ->source' => 'the last template compiled, the same for every visitor',
        'container[view] ->parser ->position' => 'the last template compiled, the same for every visitor',
        'container[view] ->parser ->length' => 'the last template compiled, the same for every visitor',
        'container[view] ->parser ->line' => 'the last template compiled, the same for every visitor',
        'container[view] ->parser ->directiveEnd' => 'the last template compiled, the same for every visitor',
    ];

    private const MAX_DEPTH = 8;

    private Kernel $kernel;

    /** @var array<string, string> visitor => session id */
    private array $jar = [];

    /**
     * @param list<string> $namespaces namespace prefixes whose static state is watched
     * @param list<string> $ignore     extra path prefixes that are process state
     */
    public function __construct(
        private Application $app,
        ?Kernel $kernel = null,
        private array $namespaces = ['Luany\\', 'App\\'],
        private array $ignore = [],
    ) {
        $kernel ??= $app->make(Kernel::class);
        if (!$kernel instanceof Kernel) {
            throw new \RuntimeException('The container entry [' . Kernel::class . '] must be a Kernel.');
        }
        $this->kernel = $kernel;
    }

    /**
     * @param callable(int): iterable<Visit> $scenario
     */
    public function check(callable $scenario): LeakReport
    {
        $this->kernel->boot();

        $this->play($scenario, 1);
        $this->play($scenario, 2);
        $second = $this->fingerprint();
        $this->play($scenario, 1);
        $third = $this->fingerprint();

        $leaks = [];
        foreach (array_keys($second + $third) as $path) {
            $a = $second[$path] ?? '(absent)';
            $b = $third[$path] ?? '(absent)';
            if ($a !== $b && !$this->ignored($path)) {
                $leaks[$path] = [$a, $b];
            }
        }
        ksort($leaks);

        return new LeakReport($leaks);
    }

    /**
     * @param callable(int): iterable<Visit> $scenario
     */
    private function play(callable $scenario, int $round): void
    {
        $this->jar = [];
        foreach ($scenario($round) as $visit) {
            if (!$visit instanceof Visit) {
                throw new \InvalidArgumentException('A scenario returns Visit objects (Visit::as()).');
            }
            $this->visit($visit, $round);
        }
    }

    private function visit(Visit $visit, int $round): void
    {
        $cookie = $this->sessionCookieName();
        $id     = $this->jar[$visit->visitor] ?? null;

        if ($id !== null) {
            $_COOKIE[$cookie] = $id;
            if (session_status() !== PHP_SESSION_ACTIVE) {
                session_id($id);
            }
        } else {
            unset($_COOKIE[$cookie]);
        }

        try {
            $request  = $visit->request();
            $response = $this->kernel->handle($request);
            $this->kernel->terminate($request, $response);
            $sid = session_id();
            if ($sid !== '') {
                $this->jar[$visit->visitor] = $sid;
            }
        } finally {
            $this->kernel->reset();
            unset($_COOKIE[$cookie]);
        }

        if ($visit->assert !== null) {
            try {
                ($visit->assert)($response);
            } catch (\Throwable $e) {
                throw new \RuntimeException(sprintf(
                    'Round %d, %s %s as "%s": %s',
                    $round,
                    $request->method(),
                    $request->uri(),
                    $visit->visitor,
                    $e->getMessage()
                ), 0, $e);
            }
        }
    }

    private function sessionCookieName(): string
    {
        $session = $this->app->bound('session') ? $this->app->make('session') : null;
        $name    = $session instanceof FileSession ? (string) ($session->getOptions()['name'] ?? '') : '';

        return $name !== '' ? $name : session_name();
    }

    private function ignored(string $path): bool
    {
        foreach (array_merge(array_keys(self::PROCESS_STATE), $this->ignore) as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, string> leaf path => value
     */
    public function fingerprint(): array
    {
        $out  = [];
        $seen = [spl_object_id($this->app) => '(the application)', spl_object_id($this->kernel) => '(the kernel)'];

        foreach (get_declared_classes() as $class) {
            if (!$this->watched($class)) {
                continue;
            }
            $reflection = new \ReflectionClass($class);
            if (!$reflection->isUserDefined()) {
                continue;
            }
            foreach ($reflection->getProperties(\ReflectionProperty::IS_STATIC) as $property) {
                if ($property->getDeclaringClass()->getName() !== $class || !$property->isInitialized()) {
                    continue;
                }
                $this->walk($property->getValue(), $class . '::$' . $property->getName(), 0, $out, $seen);
            }
            foreach ($reflection->getMethods() as $method) {
                if ($method->getDeclaringClass()->getName() !== $class) {
                    continue;
                }
                foreach ($method->getStaticVariables() as $name => $value) {
                    $this->walk($value, $class . '::' . $method->getName() . '()::$' . $name, 0, $out, $seen);
                }
            }
        }

        foreach ($this->app->resolvedInstances() as $key => $instance) {
            $this->walk($instance, 'container[' . $key . ']', 0, $out, $seen);
        }

        // PHP's own per-request state that survives in a worker.
        $out['php:session_status()'] = (string) session_status();
        $out['php:session_id()']     = session_id() === '' ? "''" : '(a session id)';
        $this->walk($_SESSION ?? [], 'php:$_SESSION', 0, $out, $seen);

        return $out;
    }

    private function watched(string $class): bool
    {
        if (str_starts_with($class, __NAMESPACE__ . '\\')) {
            return false;
        }
        foreach ($this->namespaces as $prefix) {
            if (str_starts_with($class, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, string> $out
     * @param array<int, string>    $seen object id => first path
     */
    private function walk(mixed $value, string $path, int $depth, array &$out, array &$seen): void
    {
        if (is_array($value)) {
            if ($value === []) {
                $out[$path] = '[]';
                return;
            }
            if ($depth >= self::MAX_DEPTH) {
                $out[$path] = 'array(' . count($value) . ')';
                return;
            }
            foreach ($value as $key => $item) {
                $this->walk($item, $path . '[' . $key . ']', $depth + 1, $out, $seen);
            }
            return;
        }

        if ($value instanceof \Closure) {
            $out[$path] = 'Closure';
            return;
        }

        if ($value instanceof \UnitEnum) {
            $out[$path] = $value::class . '::' . $value->name;
            return;
        }

        if ($value instanceof FilePageStore || $value instanceof ArrayStore) {
            // Stored pages and cached values are shared by every visitor on purpose. Reached from the
            // page cache, its recorder or any connection, so not matched by path.
            $out[$path] = '(the cache)';
            return;
        }

        if (is_object($value)) {
            $id = spl_object_id($value);
            if (isset($seen[$id])) {
                // Same object reached twice: compare where it was first seen, not its id.
                $out[$path] = '→ ' . $seen[$id];
                return;
            }
            $seen[$id] = $path;
            if ($depth >= self::MAX_DEPTH || $value instanceof \PDO || $value instanceof \DateTimeInterface && $depth > 0) {
                $out[$path] = $value instanceof \DateTimeInterface ? $value->format(DATE_ATOM) : $value::class;
                return;
            }
            $props = (array) $value;
            if ($props === []) {
                $out[$path] = $value::class . ' {}';
                return;
            }
            foreach ($props as $name => $item) {
                $name = (string) $name;
                $clean = str_contains($name, "\0") ? substr($name, strrpos($name, "\0") + 1) : $name;
                $this->walk($item, $path . ' ->' . $clean, $depth + 1, $out, $seen);
            }
            return;
        }

        if (is_resource($value)) {
            $out[$path] = 'resource(' . get_resource_type($value) . ')';
            return;
        }

        $export = var_export($value, true);
        if (preg_match('/(password|passwd|secret|token|api_?key|private)[^>\[]*$/i', $path) === 1) {
            // Compared by hash, printed hidden.
            $out[$path] = '(hidden ' . substr(hash('sha256', $export), 0, 8) . ')';
            return;
        }
        $out[$path] = strlen($export) > 120 ? substr($export, 0, 117) . '…' : $export;
    }
}
