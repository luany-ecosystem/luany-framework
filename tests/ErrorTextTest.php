<?php

namespace Luany\Framework\Tests;

use Luany\Core\Exceptions\RouteNotFoundException;
use Luany\Core\Http\Request;
use Luany\Core\Http\Response;
use Luany\Framework\Application;
use Luany\Framework\Exceptions\Handler;
use Luany\Framework\Exceptions\HttpException;
use Luany\Framework\Http\Middleware\CsrfMiddleware;
use Luany\Framework\Security\CsrfToken;
use Luany\Framework\Support\ErrorText;
use Luany\Framework\Support\Translator;
use Luany\Framework\Testing\ArraySession;
use PHPUnit\Framework\TestCase;

final class ErrorTextTest extends TestCase
{
    private string $lang;
    private Application $app;

    protected function setUp(): void
    {
        $this->lang = sys_get_temp_dir() . '/luany-lang-' . bin2hex(random_bytes(5));
        mkdir($this->lang);
        $this->app = new Application($this->lang);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->lang . '/*.php') ?: []);
        rmdir($this->lang);
        new Application(sys_get_temp_dir());
    }

    private function language(string $locale): void
    {
        $this->app->instance('translator', new Translator($this->lang, $locale, 'en', [$locale, 'en'], [dirname(__DIR__) . '/resources/lang']));
    }

    private function handler(): Handler
    {
        return new class extends Handler {};
    }

    public function test_the_portuguese_table_has_every_text(): void
    {
        $table = require dirname(__DIR__) . '/resources/lang/pt.php';
        foreach (ErrorText::KEYS as $key) {
            $this->assertArrayHasKey($key, $table);
        }
        $keys = array_filter(array_keys($table), static fn (string $key): bool => str_starts_with($key, 'http.'));
        $this->assertSame([], array_diff($keys, ErrorText::KEYS), 'none that nothing uses');
        // The default text of every status is one of them.
        foreach ([400, 401, 403, 404, 405, 418, 422, 429, 500] as $status) {
            $this->assertArrayHasKey((new HttpException($status))->getMessage(), ErrorText::KEYS);
        }
    }

    public function test_pages_follow_the_language(): void
    {
        $page = fn (\Throwable $e): string => $this->handler()->render($e)->getBody();
        $this->assertSame('<h1>404 — Not Found</h1>', $page(new HttpException(404)), 'no translator');

        $this->language('en');
        $this->assertSame('<h1>404 — Not Found</h1>', $page(new RouteNotFoundException('GET', '/x')));
        $this->assertSame('<h1>500 — Server Error</h1>', $page(new \RuntimeException('secret')));

        $this->language('pt_AO');
        $this->assertSame('<h1>404 — Página não encontrada</h1>', $page(new RouteNotFoundException('GET', '/x')));
        $this->assertSame('<h1>403 — Não tem permissão para fazer isto.</h1>', $page(new HttpException(403, 'This action is not allowed.')));
        $this->assertSame('<h1>500 — Erro no servidor</h1>', $page(new \RuntimeException('secret')));
        $this->assertSame('<h1>404 — Sold &lt;out&gt;</h1>', $page(new HttpException(404, 'Sold <out>')), 'the text of the application');
        $this->assertSame('{"message":"Not Found"}', $this->handler()->renderJson(new HttpException(404))->getBody());
    }

    public function test_the_application_may_change_them_in_any_language(): void
    {
        file_put_contents($this->lang . '/en.php', '<?php return ["http.404" => "Nothing <here>"];');
        file_put_contents($this->lang . '/pt.php', '<?php return ["http.404" => "Nada aqui"];');
        $this->language('en');
        $this->assertSame('<h1>404 — Nothing &lt;here&gt;</h1>', $this->handler()->render(new HttpException(404))->getBody());
        $this->language('pt_AO');
        $this->assertSame('<h1>404 — Nada aqui</h1>', $this->handler()->render(new HttpException(404))->getBody());
    }

    public function test_an_expired_form(): void
    {
        $this->language('pt');
        $middleware = new CsrfMiddleware(new CsrfToken(new ArraySession()));
        $send = static fn (array $headers): Response => $middleware->handle(new Request('POST', '/x', headers: $headers), static fn () => Response::make('ok'));
        $this->assertStringContainsString('Esta página expirou.', $send([])->getBody());
        $this->assertStringContainsString('CSRF token mismatch.', $send(['Accept' => 'application/json'])->getBody());
    }

    public function test_a_broken_translator_does_not_break_the_page(): void
    {
        $this->app->singleton('translator', static fn () => throw new \RuntimeException('broken'));
        $this->assertSame('Not Found', ErrorText::translate('Not Found'));
    }
}
