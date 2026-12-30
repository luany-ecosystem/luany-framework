<?php

namespace Luany\Framework\Tests;

use Luany\Core\Http\Request;
use Luany\Core\Http\Response;
use Luany\Core\Middleware\MiddlewareInterface;
use Luany\Core\Routing\Route;
use Luany\Database\Connection;
use Luany\Database\Model;
use Luany\Framework\Application;
use Luany\Framework\Exceptions\Handler;
use Luany\Framework\Http\Kernel;
use Luany\Framework\Http\Middleware\CsrfMiddleware;
use Luany\Framework\ServiceProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Application::create() and the error pages of the application, through the Kernel. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class ApplicationCreateTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/luany-create-' . bin2hex(random_bytes(4));
        mkdir($this->base . '/views/errors', 0755, true);
        $this->env();
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->base));
    }

    private function env(string $more = ''): void
    {
        file_put_contents($this->base . '/.env', "APP_ENV=testing\nAPP_URL=http://localhost\nAPP_DEBUG=false\nDB_CONNECTION=sqlite\nDB_NAME=data.sqlite\n" . $more);
    }

    private function view(string $name, string $content): void
    {
        file_put_contents($this->base . "/views/errors/{$name}.lte", $content);
    }

    /** @param array<string, mixed> $options */
    private function kernel(array $options = []): Kernel
    {
        $kernel = Application::create($this->base, ...$options)->make(Kernel::class);
        $kernel->boot();

        return $kernel;
    }

    public function test_the_database_of_env_is_ready_and_opens_on_first_use(): void
    {
        $kernel = $this->kernel();
        $this->assertFileDoesNotExist($this->base . '/data.sqlite', 'no query yet');

        $this->assertSame(1, (int) Model::getConnection()->getPdo()->query('SELECT 1')->fetchColumn());
        $this->assertFileExists($this->base . '/data.sqlite', 'a relative path is inside the project');
        $this->assertInstanceOf(\PDO::class, app('db'));
        $this->assertInstanceOf(Kernel::class, $kernel);
    }

    public function test_a_provider_replaces_the_connection(): void
    {
        $own = Connection::make(['driver' => 'sqlite', 'database' => ':memory:']);
        $this->kernel(['providers' => [new class ($own) extends ServiceProvider {
            public function __construct(private readonly Connection $own) {}
            public function register(Application $app): void { $app->singleton('connection', fn () => $this->own); }
        }]]);

        $this->assertSame($own, app('connection'));
        $this->assertSame($own, Model::getConnection());
        $this->assertSame($own->getPdo(), app('db'), 'validation rules use it too');
    }

    public function test_forms_are_protected_unless_the_middleware_list_says_otherwise(): void
    {
        $post = new Request('POST', '/f');

        $kernel = $this->kernel();
        Route::post('/f', fn () => 'saved');
        $this->assertSame(419, $kernel->handle($post)->getStatusCode());

        $kernel = $this->kernel(['middleware' => [new CsrfMiddleware(except: ['/f']), new class implements MiddlewareInterface {
            public function handle(Request $request, callable $next): Response { return $next($request)->header('X-Mine', '1'); }
        }]]);
        Route::post('/f', fn () => 'saved');
        $response = $kernel->handle($post);
        $this->assertSame([200, '1'], [$response->getStatusCode(), $response->getHeaders()['X-Mine'] ?? null]);
    }

    public function test_error_pages_are_the_views_of_the_application(): void
    {
        $this->view('404', 'own 404');
        $this->view('419', 'expired: {{ $message }}');
        $this->view('500', 'own 500: {{ $status }} {{ $message }}');
        $kernel = $this->kernel();
        Route::get('/boom', fn () => throw new \RuntimeException('secret detail'));
        Route::get('/busy', fn () => abort(503, 'secret host'));
        Route::get('/no', fn () => abort(403, '<b>no</b>'));

        $page = fn (string $uri, string $method = 'GET', array $headers = []): array => [($r = $kernel->handle(new Request($method, $uri, headers: $headers)))->getStatusCode(), $r->getBody()];
        $this->assertSame([404, 'own 404'], $page('/missing'));
        $this->assertSame([419, 'expired: CSRF token mismatch.'], $page('/boom', 'POST'));
        $this->assertSame([500, 'own 500: 500 Server Error'], $page('/boom'));
        $this->assertSame([503, 'own 500: 503 Server Error'], $page('/busy'), 'the text of a 5xx is never shown');
        $this->assertSame([403, '<h1>403 — &lt;b&gt;no&lt;/b&gt;</h1>'], $page('/no'), 'no view for 403');
        $this->assertSame([404, '{"message":"Not Found"}'], $page('/missing', headers: ['Accept' => 'application/json']));

        $this->view('error', '{{ $status }}: {{ $message }}');
        $this->assertSame([403, '403: &lt;b&gt;no&lt;/b&gt;'], $page('/no'), 'one view for the others');
    }

    public function test_a_broken_error_view_gives_the_minimal_page_and_is_logged(): void
    {
        $this->view('404', '{{ no_such_function() }}');

        $response = $this->kernel()->handle(new Request('GET', '/missing'));

        $this->assertSame([404, '<h1>404 — Not Found</h1>'], [$response->getStatusCode(), $response->getBody()]);
        $this->assertNotEmpty(glob($this->base . '/storage/logs/*.log'));
    }

    public function test_debug_mode_shows_the_debug_page_for_server_errors(): void
    {
        $this->env("APP_DEBUG=true\n");
        file_put_contents($this->base . '/.env', str_replace("APP_DEBUG=false\n", '', (string) file_get_contents($this->base . '/.env')));
        $this->view('500', 'own 500');
        $kernel = $this->kernel();
        Route::get('/boom', fn () => throw new \RuntimeException('what happened'));

        $this->assertStringContainsString('what happened', $kernel->handle(new Request('GET', '/boom'))->getBody());
    }

    public function test_the_application_can_bring_its_own_handler_and_kernel(): void
    {
        $kernel = $this->kernel(['handler' => CreateTestHandler::class, 'kernel' => CreateTestKernel::class]);

        $this->assertInstanceOf(CreateTestKernel::class, $kernel);
        $this->assertSame('mine', $kernel->handle(new Request('GET', '/missing'))->getBody());
    }

    public function test_the_middleware_of_a_kernel_of_the_application_run(): void
    {
        Route::post('/form', fn () => 'saved');
        $post = new Request('POST', '/form');

        $own = $this->kernel(['kernel' => CreateTestKernelWithMiddleware::class])->handle($post);
        $this->assertSame([401, 'log in'], [$own->getStatusCode(), $own->getBody()]);

        // Without a list of its own, or with a constructor of its own, forms stay protected.
        $this->assertSame(419, $this->kernel(['kernel' => CreateTestKernel::class])->handle($post)->getStatusCode());
        $this->assertSame(419, $this->kernel(['kernel' => CreateTestKernelWithConstructor::class])->handle($post)->getStatusCode());

        $this->assertSame('saved', $this->kernel(['kernel' => CreateTestKernelWithMiddleware::class, 'middleware' => []])->handle($post)->getBody());
    }

    public function test_the_error_of_a_middleware_keeps_the_headers_of_those_before_it(): void
    {
        $kernel = $this->kernel(['middleware' => [new CreateTestHeaders(), CsrfMiddleware::class]]);

        $response = $kernel->handle(new Request('POST', '/form'));

        $this->assertSame(419, $response->getStatusCode());
        $this->assertSame('DENY', $response->getHeaders()['X-Frame-Options'] ?? null);
    }

    public function test_run_answers_the_request_of_php(): void
    {
        $app = Application::create($this->base);
        $app->make(Kernel::class)->boot();
        Route::get('/hello', fn () => 'hello from run()');
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/hello';

        ob_start();
        $app->run();
        $this->assertSame('hello from run()', ob_get_clean());
    }

    public function test_run_serves_many_requests_as_a_frankenphp_worker(): void
    {
        // FrankenPHP's function: calls the handler for each request, false when the worker must stop.
        eval('function frankenphp_handle_request(callable $handler): bool { $handler(); return ++$GLOBALS["served"] < 3; }');
        $GLOBALS['served'] = 0;
        $_SERVER['FRANKENPHP_WORKER'] = '1';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/n';
        $boots = 0;
        $app = Application::create($this->base, [new class ($boots) extends ServiceProvider {
            public function __construct(private int &$boots) {}
            public function boot(Application $app): void
            {
                $this->boots++;
                Route::get('/n', fn () => 'ok ');
            }
        }]);

        ob_start();
        $app->run();
        $this->assertSame('ok ok ok ', ob_get_clean());
        $this->assertSame(1, $boots);
    }
}

class CreateTestHandler extends Handler
{
    public function render(\Throwable $e): Response
    {
        return Response::make('mine', 404);
    }
}

class CreateTestKernel extends Kernel {}

class CreateTestKernelWithConstructor extends Kernel
{
    public function __construct(Application $app)
    {
        parent::__construct($app);
    }
}

class CreateTestLogin implements MiddlewareInterface
{
    public function handle(Request $request, callable $next): Response
    {
        return Response::make('log in', 401);
    }
}

class CreateTestKernelWithMiddleware extends Kernel
{
    protected array $middleware = [CreateTestLogin::class];
}

class CreateTestHeaders implements MiddlewareInterface
{
    public function handle(Request $request, callable $next): Response
    {
        return $next($request)->header('X-Frame-Options', 'DENY');
    }
}
