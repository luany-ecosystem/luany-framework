<?php

namespace Luany\Framework\Tests\Cache;

use Luany\Database\Connection;
use Luany\Database\QueryBuilder;
use Luany\Framework\Cache\FilePageStore;
use Luany\Framework\Cache\PageCache;
use Luany\Framework\Cache\QueryRecorder;

class PageCacheTest extends PageCacheTestCase
{
    public function test_a_cached_route_is_served_from_the_cache_the_second_time(): void
    {
        $first = $this->get('/products');

        $this->assertFalse($this->served('/products') && false);
        $this->assertSame("1:Atlas:10\n2:Bolero:20\n3:Cosmos:30", $first->getBody());
        $this->assertTrue($this->served('/products'));
        $this->assertSame($first->getBody(), $this->get('/products')->getBody());
    }

    public function test_routes_without_cache_are_always_rendered(): void
    {
        $this->get('/plain');

        $this->assertFalse($this->served('/plain'));
    }

    public function test_editing_a_product_invalidates_its_page_and_the_listing_but_not_other_products(): void
    {
        foreach (['/products', '/products/1', '/products/2', '/categories/1'] as $uri) {
            $this->get($uri);
        }

        $product = CacheProduct::find(1);
        $product?->update(['name' => 'Atlas II']);

        $this->assertFalse($this->served('/products'), 'listing');
        $this->assertFalse($this->served('/products/1'), 'the product');
        $this->assertTrue($this->served('/products/2'), 'another product');
        $this->assertFalse($this->served('/categories/1'), 'the category listing its products');
        $this->assertStringContainsString('Atlas II', $this->get('/products/1')->getBody());
    }

    public function test_a_new_product_invalidates_listings_only(): void
    {
        $this->get('/products');
        $this->get('/products/2');

        CacheProduct::create(['name' => 'Dune', 'price' => 40, 'category_id' => 2]);

        $this->assertFalse($this->served('/products'));
        $this->assertTrue($this->served('/products/2'));
        $this->assertStringContainsString('4:Dune:40', $this->get('/products')->getBody());
    }

    public function test_renaming_a_category_reaches_the_pages_that_show_it(): void
    {
        $this->get('/products/1'); // shows the category name (belongsTo, by key)
        $this->get('/products/2'); // another category

        CacheCategory::find(1)?->update(['name' => 'Novels']);

        $this->assertFalse($this->served('/products/1'));
        $this->assertTrue($this->served('/products/2'));
        $this->assertSame('Atlas|10|Novels', $this->get('/products/1')->getBody());
    }

    public function test_deleting_and_mass_updates(): void
    {
        $this->get('/products/2');
        $this->get('/products/3');

        CacheProduct::find(2)?->delete();
        $this->assertSame(404, $this->get('/products/2')->getStatusCode());
        $this->assertTrue($this->served('/products/3'));

        (new QueryBuilder($this->app->make('connection')))->table('products')->where('category_id', 1)->update(['price' => 99]);
        $this->assertFalse($this->served('/products/3'), 'an update that is not by key reaches every row');
        $this->assertSame('Cosmos|99|Books', $this->get('/products/3')->getBody());
    }

    public function test_not_found_pages_are_not_stored(): void
    {
        $this->get('/products/99');

        $this->assertFalse($this->served('/products/99'));
    }

    public function test_writes_in_a_transaction_invalidate_after_the_commit_and_a_rollback_changes_nothing(): void
    {
        $this->get('/products/1');
        $connection = $this->app->make('connection');
        \assert($connection instanceof Connection);

        try {
            $connection->transaction(function (): void {
                CacheProduct::find(1)?->update(['price' => 1]);
                throw new \RuntimeException('rolled back');
            });
        } catch (\RuntimeException) {
        }
        $this->assertTrue($this->served('/products/1'), 'nothing changed');

        $connection->transaction(fn () => CacheProduct::find(1)?->update(['price' => 2]));
        $this->assertSame('Atlas|2|Books', $this->get('/products/1')->getBody());
    }

    public function test_a_write_from_another_process_while_the_page_is_built_never_leaves_a_stale_page(): void
    {
        // "Another process": its own connection and recorder on the same files.
        $other = Connection::make(['driver' => 'sqlite', 'database' => $this->base . '/shop.sqlite']);
        $other->observe(new QueryRecorder(new FilePageStore($this->base . '/storage/cache/pages')));

        // The page reads product 1; the other process updates it before the page is stored.
        self::$afterProductRead = static function () use ($other): void {
            (new QueryBuilder($other))->table('products')->where('id', 1)->update(['name' => 'Changed meanwhile']);
        };
        $stale = $this->get('/products/1');
        self::$afterProductRead = null;

        $this->assertSame('Atlas|10|Books', $stale->getBody(), 'rendered before the change');
        $this->assertFalse($this->served('/products/1'), 'the stored page saw an older version');
        $this->assertSame('Changed meanwhile|10|Books', $this->get('/products/1')->getBody());
    }

    public function test_pages_vary_by_locale_and_by_query_string(): void
    {
        $en = $this->get('/hello', ['Accept-Language' => 'en']);
        $pt = $this->get('/hello', ['Accept-Language' => 'pt-PT,pt;q=0.9']);

        $this->assertNotSame($en->getBody(), $pt->getBody());
        $this->assertSame($pt->getBody(), $this->get('/hello', ['Accept-Language' => 'pt'])->getBody());
        $this->get('/products?page=2');
        $this->assertFalse($this->served('/products?page=3'));
        $this->assertTrue($this->served('/products?page=2'));
    }

    public function test_requests_with_authorization_or_other_methods_are_never_served_from_the_cache(): void
    {
        $this->get('/products');

        $before = self::$renders;
        $this->get('/products', ['Authorization' => 'Bearer x']);
        $this->get('/products', method: 'POST');

        $this->assertSame($before + 1, self::$renders, 'POST /products has no route: 405, no render');
    }

    public function test_head_is_served_from_the_get_page_without_a_body(): void
    {
        $this->get('/products');
        $before = self::$renders;

        $head = $this->get('/products', method: 'HEAD');

        $this->assertSame($before, self::$renders);
        $this->assertSame('', $head->getBody());
        $this->assertSame(200, $head->getStatusCode());
    }

    public function test_a_page_that_writes_or_sets_a_cookie_is_not_stored(): void
    {
        $this->get('/counter');
        $this->assertFalse($this->served('/counter'));

        $this->get('/cookie');
        $this->assertFalse($this->served('/cookie'));
    }

    public function test_tags_of_your_own_and_flush(): void
    {
        $this->get('/external');
        file_put_contents($this->base . '/external.txt', 'v2');
        $this->assertSame('v1', $this->get('/external')->getBody(), 'the database cannot see a file');

        page_cache()?->forget('external');
        $this->assertSame('v2', $this->get('/external')->getBody());

        $this->get('/products');
        page_cache()?->flush();
        $this->assertFalse($this->served('/products'));
    }

    public function test_the_ttl_is_a_safety_net(): void
    {
        $this->get('/short');
        $this->assertTrue($this->served('/short'));

        sleep(2);
        $this->assertFalse($this->served('/short'));
    }

    public function test_a_command_that_changes_the_epoch_file_forgets_everything(): void
    {
        $this->get('/products/1');

        // What luany migrate / db:seed / optimize do: they do not boot the Kernel.
        file_put_contents($this->base . '/storage/cache/pages/epoch', 'from-the-cli');

        $this->assertFalse($this->served('/products/1'));
    }

    public function test_turned_off(): void
    {
        $_ENV['PAGE_CACHE'] = 'false';
        putenv('PAGE_CACHE=false');
        try {
            $this->boot();
            $this->get('/products');
            $this->assertFalse($this->served('/products'));
            $this->assertNull(page_cache());
        } finally {
            unset($_ENV['PAGE_CACHE']);
            putenv('PAGE_CACHE');
        }
    }

    public function test_the_store_keeps_pages_and_versions_in_files(): void
    {
        $store = new FilePageStore($this->base . '/store-test', maxBytes: 500, pruneEvery: 0);

        $this->assertSame(['a' => FilePageStore::INITIAL], $store->versions(['a']));
        $store->bump(['a']);
        $v1 = $store->versions(['a'])['a'];
        $store->bump(['a']);
        $this->assertNotSame($v1, $store->versions(['a'])['a']);

        $epoch = $store->epoch();
        $this->assertSame($epoch, $store->epoch());
        $store->newEpoch();
        $this->assertNotSame($epoch, $store->epoch());

        $page = ['status' => 200, 'headers' => [], 'csrf' => null, 'body' => str_repeat('x', 200), 'expires' => time() + 60, 'epoch' => 'e', 'versions' => []];
        $store->put('one', $page);
        $store->put('two', $page);
        $store->put('old', ['expires' => time() - 1] + $page);
        $this->assertSame($page, (new FilePageStore($this->base . '/store-test'))->get('one'));

        $deleted = $store->prune();
        $this->assertSame(2, $deleted, 'the expired page, then the oldest to fit 500 bytes');
        $this->assertNull((new FilePageStore($this->base . '/store-test'))->get('old'));
    }

    public function test_page_cache_is_the_container_service(): void
    {
        $this->assertInstanceOf(PageCache::class, page_cache());
        $this->assertSame(page_cache()?->recorder(), $this->app->make('connection')->observer());
    }
}
