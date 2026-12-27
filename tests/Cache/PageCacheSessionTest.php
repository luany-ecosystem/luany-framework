<?php

namespace Luany\Framework\Tests\Cache;

use Luany\Framework\Application;
use Luany\Framework\Cache\PageCache;
use Luany\Framework\Contracts\SessionInterface;
use Luany\Framework\Security\CsrfToken;

/**
 * Anonymous visitors with a session (it holds only the CSRF token) share the
 * stored pages; each gets their own CSRF token in them. Anything else in the
 * session makes the page personal.
 */
class PageCacheSessionTest extends PageCacheTestCase
{
    protected function bindings(Application $app): void
    {
        ArraySession::$store = [];
        ArraySession::$issued = null;
        $app->singleton('session', fn () => new ArraySession());
        $app->singleton(SessionInterface::class, fn (Application $app) => $app->make('session'));
    }

    /** @return array{0: string, 1: ?string} the token in the page, and the session id it was issued with */
    private function form(?string $session = null): array
    {
        ArraySession::$issued = null;
        $body = $this->get('/form', cookies: $session !== null ? ['PHPSESSID' => $session] : [])->getBody();
        $this->assertSame(1, preg_match('/value="([^"]*)"/', $body, $m), $body);

        return [$m[1], ArraySession::$issued];
    }

    public function test_every_visitor_gets_their_own_token_in_the_shared_page(): void
    {
        [$first, $sessionA] = $this->form();
        $this->assertNotNull($sessionA, 'the token started a session');
        $this->assertSame($first, ArraySession::$store[$sessionA][CsrfToken::SESSION_KEY] ?? null);
        $this->assertNotSame(PageCache::CSRF_PLACEHOLDER, $first);
        $this->assertSame(64, strlen($first));

        $renders = self::$renders;
        [$second, $sessionB] = $this->form();
        $this->assertSame($renders, self::$renders, 'served from the cache');
        $this->assertNotSame($first, $second, 'another visitor, another token');
        $this->assertSame($second, ArraySession::$store[(string) $sessionB][CsrfToken::SESSION_KEY] ?? null);

        [$again] = $this->form($sessionA);
        $this->assertSame($renders, self::$renders, 'a session with only the token is still anonymous');
        $this->assertSame($first, $again, 'the same visitor keeps their token');
    }

    public function test_the_stored_page_holds_the_placeholder_not_a_token(): void
    {
        $this->form();

        $found = false;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->base . '/storage/cache/pages/pages', \FilesystemIterator::SKIP_DOTS)) as $file) {
            $page = unserialize((string) file_get_contents((string) $file), ['allowed_classes' => false]);
            $found = $found || (is_array($page) && str_contains((string) $page['body'], 'value="' . PageCache::CSRF_PLACEHOLDER . '"'));
        }
        $this->assertTrue($found);
    }

    public function test_a_flash_message_is_shown_once_then_the_shared_page_comes_back(): void
    {
        $this->assertSame('greet:none', $this->get('/greet')->getBody()); // stored
        $this->get('/flash', cookies: ['PHPSESSID' => 'visitor']);

        $renders = self::$renders;
        $this->assertSame('greet:Saved!', $this->get('/greet', cookies: ['PHPSESSID' => 'visitor'])->getBody());
        $this->assertSame($renders + 1, self::$renders, 'rendered: the session holds a flash message');
        $this->assertSame('greet:none', $this->get('/greet', cookies: ['PHPSESSID' => 'visitor'])->getBody());
        $this->assertSame($renders + 1, self::$renders, 'the flash was shown: anonymous again');
    }

    public function test_a_session_with_data_is_never_served_from_the_cache(): void
    {
        $this->get('/products');
        ArraySession::$store['signed-in'] = ['user_id' => 7];

        $this->assertFalse($this->served('/products') === false, 'anonymous: from the cache');
        $renders = self::$renders;
        $this->get('/products', cookies: ['PHPSESSID' => 'signed-in']);

        $this->assertSame($renders + 1, self::$renders);
    }

    public function test_a_page_that_puts_data_in_the_session_is_not_stored(): void
    {
        $this->get('/session');

        $this->assertFalse($this->served('/session'));
    }

    public function test_routes_without_cache_never_open_the_session_for_the_page_cache(): void
    {
        $this->get('/plain', cookies: ['PHPSESSID' => 'untouched']);
        $this->get('/products/1', cookies: ['PHPSESSID' => 'first-visit']); // nothing stored yet: rendered

        $this->assertArrayNotHasKey('untouched', ArraySession::$store);
        $this->assertArrayHasKey('first-visit', ArraySession::$store, 'cached route: the session is checked');
    }
}
