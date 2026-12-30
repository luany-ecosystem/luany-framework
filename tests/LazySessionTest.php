<?php

namespace Luany\Framework\Tests;

use Luany\Core\Http\Request;
use Luany\Core\Http\Response;
use Luany\Framework\Http\Middleware\CsrfMiddleware;
use Luany\Framework\Security\CsrfToken;
use Luany\Framework\Session\FileSession;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * Lazy sessions: a visitor without a session costs no file and no cookie until
 * something is written. Each test runs in its own process (native sessions).
 */
class LazySessionTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/luany-lazy-' . uniqid();
        $_COOKIE = [];
    }

    private function session(): FileSession
    {
        $session = new FileSession($this->path);
        $session->startLazily();

        return $session;
    }

    /** @return list<string> */
    private function files(): array
    {
        return glob($this->path . '/sess_*') ?: [];
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_reads_without_a_session_create_nothing(): void
    {
        $session = $this->session();

        $this->assertSame('fallback', $session->get('user_id', 'fallback'));
        $this->assertFalse($session->has('user_id'));
        $this->assertSame([], $session->all());
        $session->forget('user_id');
        $session->save();

        $this->assertFalse($session->isStarted());
        $this->assertSame(PHP_SESSION_NONE, session_status());
        $this->assertSame([], $this->files());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_the_first_write_starts_the_session(): void
    {
        $session = $this->session();
        $session->flash('status', 'Saved.');

        $this->assertTrue($session->isStarted());
        $this->assertNotSame('', $session->getId());
        $session->save();
        $this->assertCount(1, $this->files());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_a_returning_visitor_reads_their_session(): void
    {
        // Request 1 writes; request 2 arrives with the session cookie.
        $first = $this->session();
        $first->set('user_id', 7);
        $id = $first->getId();
        $first->save();
        session_id('');

        $_COOKIE[session_name()] = $id;
        session_id($id);
        $second = $this->session();

        $this->assertSame(7, $second->get('user_id'));
        $this->assertTrue($second->isStarted());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_csrf_on_a_get_request_does_not_start_the_session(): void
    {
        $session = $this->session();
        $csrf    = new CsrfToken($session);
        $response = (new CsrfMiddleware($csrf))->handle(new Request('GET', '/'), fn () => Response::make('ok'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertFalse($session->isStarted(), 'a GET without a form touches no session');

        $token = $csrf->token(); // a page renders @csrf
        $this->assertTrue($session->isStarted());
        $this->assertTrue($csrf->validate($token));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_a_post_without_a_session_still_fails_csrf(): void
    {
        $session  = $this->session();
        try {
            (new CsrfMiddleware(new CsrfToken($session)))
                ->handle(new Request('POST', '/f', body: ['_token' => 'forged']), fn () => Response::make('ok'));
            $this->fail('the request passed');
        } catch (\Luany\Framework\Exceptions\HttpException $e) {
            $this->assertSame(419, $e->getStatusCode());
        }
        $this->assertFalse($session->isStarted());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_explicit_start_keeps_its_old_contract(): void
    {
        $session = new FileSession($this->path);

        $this->expectException(\RuntimeException::class);
        $session->get('x');
    }
}
