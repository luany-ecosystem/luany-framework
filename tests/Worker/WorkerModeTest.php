<?php

namespace Luany\Framework\Tests\Worker;

use Luany\Core\Http\Request;
use Luany\Core\Http\Response;
use Luany\Core\Routing\Route;
use Luany\Framework\Application;
use Luany\Framework\Auth\Hasher;
use Luany\Framework\Http\Kernel;
use Luany\Framework\Http\Worker;
use Luany\Framework\Support\AfterResponse;
use Luany\Framework\Support\Env;
use Luany\Framework\Testing\AssertsNoStateLeaks;
use Luany\Framework\Testing\StateLeakDetector;
use Luany\Framework\Testing\Visit;
use Luany\Framework\Tests\Auth\FakeUser;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * Worker mode: one booted application serving many requests. A small app
 * with login, flash messages, a locale switch and a view with @section and
 * @push is played by StateLeakDetector. Each test runs in its own process
 * (native sessions, static state).
 */
class WorkerModeTest extends TestCase
{
    use AssertsNoStateLeaks;

    private string $base;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/luany-worker-' . uniqid();
        foreach (['config', 'routes', 'views/layouts', 'lang', 'storage/cache/views', 'storage/sessions', 'storage/logs'] as $dir) {
            mkdir($this->base . '/' . $dir, 0777, true);
        }
        $this->write('config/app.php', "<?php return ['locale' => 'en', 'fallback_locale' => 'en', 'supported_locales' => ['en', 'pt'], 'debug' => true];");
        $this->write('config/auth.php', "<?php return ['model' => " . var_export(FakeUser::class, true) . '];');
        $this->write('lang/en.php', "<?php return ['hello' => 'Hello'];");
        $this->write('lang/pt.php', "<?php return ['hello' => 'Olá'];");
        $this->write('views/layouts/main.lte', "<title>@yield('title')</title>@stack('scripts')<main>@yield('content')</main>");
        $this->write('views/page.lte', "@extends('layouts.main')\n@section('title', \$who)\n@section('content')<p>{{ \$greeting }}, {{ \$who }}</p>@endsection\n@push('scripts')<script>{{ \$who }}</script>@endpush\n");
        $this->write('routes/http.php', <<<'PHP'
<?php
use Luany\Core\Http\Request;
use Luany\Core\Http\Response;
use Luany\Core\Routing\Route;

Route::post('/login', function (Request $request) {
    if (!auth()->attempt(['email' => $request->input('email'), 'password' => $request->input('password')])) {
        return Response::make('fail', 401);
    }
    session()->flash('status', 'Welcome ' . $request->input('email'));
    return Response::make('ok');
});

Route::get('/me', fn () => Response::json([
    'user'   => auth()->user()?->email,
    'status' => session()->get('status'),
    'locale' => app('translator')->getLocale(),
]));

Route::get('/page', function (Request $request) {
    if (is_string($request->query('lang'))) {
        app('translator')->setLocale($request->query('lang'));
    }
    return Response::make(app('view')->render('page', [
        'who'      => auth()->user()?->email ?? 'guest',
        'greeting' => app('translator')->get('hello'),
    ]));
});
PHP);
        $hasher = new Hasher(PASSWORD_BCRYPT, ['cost' => 4]);
        FakeUser::$rows = [
            1 => ['id' => 1, 'email' => 'alice@luany.dev', 'password' => $hasher->make('alice-pass')],
            2 => ['id' => 2, 'email' => 'bob@luany.dev', 'password' => $hasher->make('bob-pass')],
        ];
        $_COOKIE = [];
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->base));
    }

    private function write(string $file, string $contents): void
    {
        file_put_contents($this->base . '/' . $file, $contents);
    }

    private function app(): Application
    {
        Env::reset();
        Route::reset();
        $app = new Application($this->base);
        $app->singleton(Kernel::class, function (Application $app): Kernel {
            $kernel = new Kernel($app);
            $kernel->useMiddleware([]);
            return $kernel;
        });

        return $app;
    }

    /**
     * @return \Closure(int): list<Visit>
     */
    private function scenario(): \Closure
    {
        return function (int $round): array {
            [$email, $password, $locale] = $round === 1 ? ['alice@luany.dev', 'alice-pass', 'pt'] : ['bob@luany.dev', 'bob-pass', 'en'];
            $json = fn (Response $r): array => json_decode($r->getBody(), true);

            return [
                Visit::as('member', new Request('POST', '/login', body: ['email' => $email, 'password' => $password]),
                    fn (Response $r) => $this->assertSame('ok', $r->getBody())),
                Visit::as('member', new Request('GET', '/me'), function (Response $r) use ($json, $email) {
                    $this->assertSame(['user' => $email, 'status' => 'Welcome ' . $email, 'locale' => 'en'], $json($r));
                }),
                Visit::as('member', new Request('GET', '/page', query: ['lang' => $locale]), fn (Response $r) => $this->assertStringContainsString($email, $r->getBody())),
                // A new visitor right after: must see nothing of the member.
                Visit::as('guest', new Request('GET', '/me'), function (Response $r) use ($json) {
                    $this->assertSame(['user' => null, 'status' => null, 'locale' => 'en'], $json($r));
                }),
                Visit::as('guest', new Request('GET', '/page'), function (Response $r) use ($email) {
                    $this->assertStringNotContainsString($email, $r->getBody());
                    $this->assertSame(1, substr_count($r->getBody(), '<script>'), 'the member\'s @push is gone');
                    $this->assertStringContainsString('Hello, guest', $r->getBody());
                }),
                // The member is still logged in on their next request; the flash is gone.
                Visit::as('member', new Request('GET', '/me'), function (Response $r) use ($json, $email) {
                    $this->assertSame(['user' => $email, 'status' => null, 'locale' => 'en'], $json($r));
                }),
            ];
        };
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_no_state_leaks_between_visitors(): void
    {
        $this->assertNoStateLeaks($this->app(), $this->scenario(), ignore: [FakeUser::class . '::$rows']);
    }

    /** A template edited in the current second is compiled again: its text stays in the parser. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_a_template_compiled_again_is_not_a_leak(): void
    {
        $scenario = $this->scenario();
        $calls    = 0;
        $now      = time(); // read once: a new second between two calls would compile the layout again too
        $this->assertNoStateLeaks($this->app(), function (int $round) use ($scenario, $now, &$calls): array {
            foreach (['layouts/main', 'page'] as $view) { // the last time, only the page
                touch($this->base . "/views/{$view}.lte", $now - ($view === 'page' && $calls === 2 ? 50 : 100));
            }
            $calls++;
            clearstatcache();

            return $scenario($round);
        }, ignore: [FakeUser::class . '::$rows']);
        $this->assertSame(3, $calls);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_the_detector_finds_a_leak(): void
    {
        $app = $this->app();
        // A careless app service: remembers the last user in a singleton.
        $app->singleton('last.visitor', fn () => new \ArrayObject());
        $this->write('routes/extra.php', "<?php\nLuany\\Core\\Routing\\Route::get('/remember', function () { app('last.visitor')['email'] = auth()->user()?->email; return Luany\\Core\\Http\\Response::make('ok'); });");

        $report = (new StateLeakDetector($app, ignore: [FakeUser::class . '::$rows']))->check(function (int $round) {
            $email = $round === 1 ? 'alice@luany.dev' : 'bob@luany.dev';
            return [
                Visit::as('member', new Request('POST', '/login', body: ['email' => $email, 'password' => $round === 1 ? 'alice-pass' : 'bob-pass'])),
                Visit::as('member', new Request('GET', '/remember')),
            ];
        });

        $this->assertFalse($report->isClean());
        $this->assertSame(['container[last.visitor]'], $report->roots());
        $this->assertStringContainsString("'bob@luany.dev' ≠ 'alice@luany.dev'", (string) $report);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_scoped_services_are_rebuilt_per_request(): void
    {
        $app = $this->app();
        $app->scoped('cart', fn () => new \ArrayObject());
        $first = $app->make('cart');
        $this->assertSame($first, $app->make('cart'), 'shared within the request');

        $app->resetScope();

        $this->assertNotSame($first, $app->make('cart'));
        $this->assertTrue($app->isScoped('cart'));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_worker_loop_serves_requests_and_stops_at_the_limit(): void
    {
        $app = $this->app();
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/me';

        ob_start();
        $served = Worker::run($app, maxRequests: 3, next: static function (callable $handler): bool {
            $handler();
            return true;
        });
        $output = (string) ob_get_clean();

        $this->assertSame(3, $served);
        $this->assertSame(3, substr_count($output, '"user":null'));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_after_response_jobs_run_in_terminate_and_never_leak(): void
    {
        $app = $this->app();
        $kernel = $app->make(Kernel::class);
        $kernel->boot();
        $ran = [];

        AfterResponse::run(function () use (&$ran) { $ran[] = 'job'; });
        $request = new Request('GET', '/me');
        $kernel->terminate($request, $kernel->handle($request));
        $this->assertSame(['job'], $ran, 'run after the response, not at process exit');

        AfterResponse::run(function () use (&$ran) { $ran[] = 'stale'; });
        $kernel->reset();
        $this->assertSame(0, AfterResponse::pending(), 'a job left over is dropped by reset');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_reset_rolls_back_a_forgotten_transaction(): void
    {
        $app = $this->app();
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE t (v TEXT)');
        $app->instance('connection', new class ($pdo) {
            public function __construct(private \PDO $pdo) {}
            public function getPdo(): \PDO { return $this->pdo; }
        });
        $kernel = $app->make(Kernel::class);
        $kernel->boot();

        $pdo->beginTransaction();
        $pdo->exec("INSERT INTO t VALUES ('half-done')");
        $kernel->reset();

        $this->assertFalse($pdo->inTransaction());
        $this->assertSame('0', (string) $pdo->query('SELECT COUNT(*) FROM t')->fetchColumn());
        $this->assertStringContainsString('still open at the end of the request', (string) file_get_contents($this->latestLog()));
    }

    private function latestLog(): string
    {
        $logs = glob($this->base . '/storage/logs/*.log') ?: [];
        $this->assertNotEmpty($logs, 'a warning was logged');

        return (string) end($logs);
    }
}
