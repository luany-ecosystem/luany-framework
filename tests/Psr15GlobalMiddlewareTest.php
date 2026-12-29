<?php

namespace Luany\Framework\Tests;

use Luany\Core\Http\Request;
use Luany\Core\Routing\Route;
use Luany\Framework\Application;
use Luany\Framework\Http\Kernel;
use PHPUnit\Framework\TestCase;

class Psr15TestKernel extends Kernel
{
    /** @param array<int, class-string|object> $middleware */
    public function setMiddleware(array $middleware): void
    {
        $this->middleware = $middleware;
    }
}

/**
 * Global (Kernel) middleware accepts PSR-15 middleware, like route middleware.
 */
class Psr15GlobalMiddlewareTest extends TestCase
{
    protected function setUp(): void
    {
        Route::reset();
    }

    protected function tearDown(): void
    {
        Route::reset();
    }

    private function kernel(): Psr15TestKernel
    {
        $kernel = new Psr15TestKernel(new Application(sys_get_temp_dir() . '/luany-psr15-' . uniqid()));
        $kernel->boot();
        Route::get('/ping', fn () => 'pong');
        return $kernel;
    }

    public function test_psr15_global_middleware_runs(): void
    {
        if (!class_exists('Luany\Core\Psr\Psr15Middleware') || !interface_exists('Psr\Http\Server\MiddlewareInterface')) {
            $this->markTestSkipped('Requires luany/core 1.3+ (PSR-15 support).');
        }
        if (!class_exists('Nyholm\Psr7\Factory\Psr17Factory') && !class_exists('GuzzleHttp\Psr7\HttpFactory')) {
            $this->markTestSkipped('Requires a PSR-7 implementation (nyholm/psr7 or guzzlehttp/psr7).');
        }

        $psr15 = new class implements \Psr\Http\Server\MiddlewareInterface {
            public function process(
                \Psr\Http\Message\ServerRequestInterface $request,
                \Psr\Http\Server\RequestHandlerInterface $handler
            ): \Psr\Http\Message\ResponseInterface {
                return $handler->handle($request)->withHeader('X-Psr15', 'yes');
            }
        };

        $kernel = $this->kernel();
        $kernel->setMiddleware([$psr15]);

        $response = $kernel->handle(new Request('GET', '/ping'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('pong', $response->getBody());
        $this->assertSame('yes', $response->getHeaders()['X-Psr15'] ?? null);
    }

    public function test_an_invalid_host_header_answers_400_and_is_not_logged(): void
    {
        if (!class_exists('Luany\Core\Exceptions\BadRequestException')) {
            $this->markTestSkipped('Requires luany/core 1.6.1.');
        }
        $handler = new class extends \Luany\Framework\Exceptions\Handler {};
        $error   = new \Luany\Core\Exceptions\BadRequestException('Unable to parse URI: http://foo:99999');

        $this->assertFalse($handler->shouldReport($error));
        $this->assertSame(400, $handler->render($error)->getStatusCode());
        $this->assertStringNotContainsString('99999', $handler->render($error)->getBody());
        $this->assertSame('{"message":"Bad Request"}', $handler->renderJson($error)->getBody());

        if (!class_exists('Nyholm\Psr7\Factory\Psr17Factory') && !class_exists('GuzzleHttp\Psr7\HttpFactory')) {
            return;
        }
        $kernel = $this->kernel();
        Route::get('/psr', fn (Request $request) => (string) $request->toPsr()->getUri());
        $this->assertSame(400, $kernel->handle(new Request('GET', '/psr', server: ['HTTP_HOST' => 'foo:99999']))->getStatusCode());
        $json = $kernel->handle(new Request('GET', '/psr', headers: ['Accept' => 'application/json'], server: ['HTTP_HOST' => 'foo:99999']));
        $this->assertSame(400, $json->getStatusCode());
        $this->assertSame('Bad Request', json_decode($json->getBody(), true)['message']);
        $this->assertSame(200, $kernel->handle(new Request('GET', '/psr', server: ['HTTP_HOST' => 'foo:8080']))->getStatusCode());
    }

    public function test_invalid_global_middleware_is_still_rejected(): void
    {
        $kernel = $this->kernel();
        $kernel->setMiddleware([new \stdClass()]);

        $response = $kernel->handle(new Request('GET', '/ping'));

        $this->assertSame(500, $response->getStatusCode());
    }
}
