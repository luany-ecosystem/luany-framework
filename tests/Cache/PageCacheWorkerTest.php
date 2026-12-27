<?php

namespace Luany\Framework\Tests\Cache;

use Luany\Core\Http\Request;
use Luany\Core\Http\Response;
use Luany\Framework\Testing\AssertsNoStateLeaks;
use Luany\Framework\Testing\Visit;

/** Worker mode: cached pages are shared on purpose, nothing else of a request survives it. */
class PageCacheWorkerTest extends PageCacheTestCase
{
    use AssertsNoStateLeaks;

    public function test_no_state_leaks_with_cached_pages(): void
    {
        $this->assertNoStateLeaks($this->app, function (int $round): array {
            $id = $round === 1 ? 1 : 2;
            $expected = $round === 1 ? 'Atlas|10|Books' : 'Bolero|20|Music';

            return [
                Visit::as('guest', new Request('GET', "/products/{$id}", headers: ['Host' => 'shop.test']),
                    fn (Response $r) => $this->assertSame($expected, $r->getBody())),
                Visit::as('guest', new Request('GET', "/products/{$id}", headers: ['Host' => 'shop.test']),
                    fn (Response $r) => $this->assertSame($expected, $r->getBody())),
                Visit::as('guest', new Request('GET', '/products', headers: ['Host' => 'shop.test'])),
            ];
        });
    }
}
