<?php

namespace Luany\Framework\Tests\Cache;

use Luany\Framework\Cache\PageCache;

/** APP_DEBUG=true: pages are checked but always rendered; the headers say why. */
class PageCacheDebugTest extends PageCacheTestCase
{
    protected function debug(): bool
    {
        return true;
    }

    public function test_a_valid_page_is_rendered_anyway_and_the_header_says_it_would_hit(): void
    {
        $first = $this->get('/products/1');
        $this->assertSame('miss', $first->getHeaders()[PageCache::HEADER]);
        $this->assertSame('row:categories:1, row:products:1, rows:categories, rows:products', $first->getHeaders()[PageCache::HEADER . '-Tags']);

        $before = self::$renders;
        $second = $this->get('/products/1');
        $this->assertSame($before + 1, self::$renders, 'rendered: a template may have changed');
        $this->assertSame('hit (rendered anyway: debug mode)', $second->getHeaders()[PageCache::HEADER]);

        CacheProduct::find(1)?->update(['price' => 12]);
        $this->assertSame('miss', $this->get('/products/1')->getHeaders()[PageCache::HEADER]);
    }

    public function test_bypass_reasons(): void
    {
        $reason = fn (string $uri, array $headers = [], array $cookies = []): array => array_intersect_key(
            $this->get($uri, $headers, $cookies)->getHeaders(),
            [PageCache::HEADER => 1, PageCache::HEADER . '-Reason' => 1]
        );

        $this->assertSame([PageCache::HEADER => 'bypass', PageCache::HEADER . '-Reason' => 'status 404'], $reason('/products/99'));
        $this->assertSame('wrote to the database', $reason('/counter')[PageCache::HEADER . '-Reason']);
        $this->assertSame('sets a cookie', $reason('/cookie')[PageCache::HEADER . '-Reason']);
        $this->assertSame('authorization header', $reason('/products', ['Authorization' => 'Bearer t'])[PageCache::HEADER . '-Reason']);
        $this->assertSame([], $reason('/plain'), 'routes without ->cache() get no header');
    }

    public function test_a_connection_the_cache_does_not_observe_is_never_trusted(): void
    {
        $this->app->make('connection')->observe(null); // e.g. an app that replaced the observer

        $response = $this->get('/products/1');

        $this->assertSame('database connection is not observed', $response->getHeaders()[PageCache::HEADER . '-Reason']);
    }
}
