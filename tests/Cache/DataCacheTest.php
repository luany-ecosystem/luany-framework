<?php

namespace Luany\Framework\Tests\Cache;

use Luany\Core\Http\Response;
use Luany\Core\Routing\Route;
use Luany\Database\Model;
use Luany\Framework\Application;
use Luany\Framework\Cache\ArrayStore;
use Luany\Framework\Cache\Cache;
use Luany\Framework\Cache\FileStore;
use Luany\Framework\Cache\InvalidCacheKey;
use Luany\Framework\Cache\Store;
use PHPUnit\Framework\Attributes\DataProvider;

final class DataCacheTest extends PageCacheTestCase
{
    /** @return array<string, array{string}> */
    public static function stores(): array
    {
        return ['file' => ['file'], 'array' => ['array']];
    }

    private function cache(string $store): Cache
    {
        return new Cache($store === 'file' ? new FileStore($this->base . '/data') : new ArrayStore());
    }

    #[DataProvider('stores')]
    public function test_values_come_back_as_they_were(string $store): void
    {
        $cache = $this->cache($store);
        foreach ([null, false, 0, '', "a\nb", 1.5, ['x' => [1]], new \DateTimeImmutable('2026-01-01')] as $value) {
            $this->assertTrue($cache->put('k/{1}:ã', $value));
            $this->assertTrue($cache->has('k/{1}:ã'));
            $this->assertEquals($value, $cache->get('k/{1}:ã', 'default'));
        }
        $this->assertTrue($cache->forget('k/{1}:ã'));
        $this->assertSame('default', $cache->get('k/{1}:ã', 'default'));

        $calls = 0;
        $null  = function () use (&$calls) {
            $calls++;
            return null;
        };
        $cache->remember('null', 60, $null);
        $cache->remember('null', 60, $null);
        $this->assertSame(1, $calls, 'null is a value');

        $this->assertSame(1, $cache->put('p', 1) ? $cache->pull('p') : 0);
        $this->assertFalse($cache->has('p'));
        $this->assertTrue($cache->add('a', 1));
        $this->assertFalse($cache->add('a', 2));
        $this->assertSame(1, $cache->get('a'));
        $cache->flush();
        $this->assertFalse($cache->has('a'));
    }

    #[DataProvider('stores')]
    public function test_values_expire(string $store): void
    {
        $cache = $this->cache($store);
        $cache->put('one', 1, 1);
        $cache->put('interval', 1, new \DateInterval('PT1H'));
        $cache->put('gone', 1);
        $cache->put('gone', 2, 0);
        $this->assertFalse($cache->has('gone'));
        $this->assertSame(3, $cache->increment('n', 3, 1));
        $this->assertSame(1, $cache->decrement('n', 2, 600));
        sleep(2);
        $this->assertFalse($cache->has('one'));
        $this->assertTrue($cache->has('interval'));
        $this->assertTrue($cache->add('one', 2));
        $this->assertSame(5, $cache->increment('n', 5), 'an expired number starts again, and kept its first expiry');

        $files = new FileStore($this->base . '/data', pruneEvery: PHP_INT_MAX); // only when the test asks
        $files->put('data:old', 'x', time() - 1);
        $files->put('data:new', 'x', time() + 60);
        $this->assertSame(1, $files->prune());
        $always = new FileStore($this->base . '/data', pruneEvery: 1);
        $files->put('data:old', 'x', time() - 1);
        $always->replace('data:counter', null, 'x', time() + 60);
        $this->assertNull($files->get('data:old'), 'counters clean up too');
        $this->assertNotNull($files->get('data:new'));
    }

    #[DataProvider('stores')]
    public function test_a_lock_has_one_owner(string $store): void
    {
        $cache = $this->cache($store);
        $first = $cache->lock('import', 1);
        $other = $cache->lock('import', 60);
        $this->assertTrue($first->acquire());
        $this->assertFalse($other->acquire());
        $this->assertFalse($other->release(), 'only the owner frees it');
        $this->assertTrue($other->acquire(wait: 3), 'it frees itself when it expires');
        $this->assertFalse($first->release(), 'it is not ours any more');
        $this->assertFalse($cache->lock('import', 60)->acquire());
        $this->assertTrue($other->release());
        $this->assertTrue($first->acquire());
    }

    public function test_psr_16(): void
    {
        $cache = $this->app->make(\Psr\SimpleCache\CacheInterface::class);
        $this->assertSame(cache(), $cache);
        $this->assertTrue($cache->setMultiple(['a' => 1, 'b' => 2], 60));
        $this->assertSame(['a' => 1, 'b' => 2, 'c' => 0], [...$cache->getMultiple(['a', 'b', 'c'], 0)]);
        $this->assertTrue($cache->deleteMultiple(['a']));
        $this->assertTrue($cache->delete('missing'));
        $this->assertTrue($cache->set('b', 3));
        $this->assertTrue($cache->clear());
        $this->assertNull($cache->get('b'));
        $this->expectException(InvalidCacheKey::class);
        $cache->get('');
    }

    public function test_what_cannot_be_stored_says_so(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Closure cannot be cached');
        cache()->put('f', fn () => 1);
    }

    public function test_a_store_that_fails_does_not_break_the_request(): void
    {
        file_put_contents($this->base . '/blocked', '');
        $errors = [];
        $cache  = new Cache(new FileStore($this->base . '/blocked/data'), report: function (\Throwable $e) use (&$errors): void {
            $errors[] = $e->getMessage();
        });
        $this->assertSame(7, $cache->remember('k', 60, fn () => 7));
        $this->assertFalse($cache->put('k', 1));
        $this->assertNull($cache->get('k'));
        $this->assertCount(2, $errors);
    }

    public function test_processes_at_the_same_time_lose_nothing(): void
    {
        $autoload = var_export(dirname((string) (new \ReflectionClass(\Composer\Autoload\ClassLoader::class))->getFileName(), 2) . '/autoload.php', true);
        file_put_contents($this->base . '/worker.php', <<<PHP
            <?php
            require {$autoload};
            \$cache = new Luany\\Framework\\Cache\\Cache(new Luany\\Framework\\Cache\\FileStore({$this->quoted('/data')}, 20));
            for (\$i = 0; \$i < 200; \$i++) {
                \$cache->increment('hits');
                \$lock = \$cache->lock('file', 30);
                if (!\$lock->acquire(wait: 20)) { exit(3); }
                \$n = (int) file_get_contents({$this->quoted('/n')});
                file_put_contents({$this->quoted('/n')}, \$n + 1);
                \$lock->release();
            }
            PHP);
        file_put_contents($this->base . '/n', '0');
        $workers = [];
        for ($i = 0; $i < 4; $i++) {
            $workers[] = proc_open([PHP_BINARY, $this->base . '/worker.php'], [], $pipes);
        }
        foreach ($workers as $worker) {
            $this->assertSame(0, proc_close($worker));
        }

        $this->assertSame(800, (new Cache(new FileStore($this->base . '/data')))->get('hits'));
        $this->assertSame('800', file_get_contents($this->base . '/n'), 'the lock let one process at a time change the file');
    }

    private function quoted(string $path): string
    {
        return var_export($this->base . $path, true);
    }

    // ── watch: true ───────────────────────────────────────────────────────────

    /** @return array{int, int} the value and how many times it was calculated */
    private function watched(int &$calls): int
    {
        return cache()->remember('total', 600, function () use (&$calls): int {
            $calls++;
            return (int) CacheProduct::query()->where('id', 1)->first()->price;
        }, watch: true);
    }

    public function test_a_watched_value_lasts_until_its_data_changes(): void
    {
        $calls = 0;
        $this->assertSame(10, $this->watched($calls));
        CacheProduct::query()->where('id', 2)->update(['price' => 99]);
        CacheCategory::query()->where('id', 1)->update(['name' => 'x']);
        $this->assertSame(10, $this->watched($calls));
        $this->assertSame(1, $calls, 'other rows and tables do not matter');

        CacheProduct::query()->where('id', 1)->update(['price' => 11]);
        $this->assertSame(11, $this->watched($calls));

        page_cache()?->flush(); // as migrations and deploys do
        $this->watched($calls);
        $this->assertSame(3, $calls);
    }

    public function test_a_watched_value_never_keeps_what_was_rolled_back(): void
    {
        $calls = 0;
        $db    = $this->app->make('connection');
        $db->beginTransaction();
        CacheProduct::query()->where('id', 1)->update(['price' => 50]);
        $this->assertSame(50, $this->watched($calls));
        $db->rollBack();
        $this->assertSame(10, $this->watched($calls));

        $db->beginTransaction();
        CacheProduct::query()->where('id', 1)->update(['price' => 60]);
        $this->assertSame(60, $this->watched($calls), 'its own changes are seen before the commit');
        $db->commit();
        $this->assertSame(60, $this->watched($calls));
    }

    public function test_without_a_way_to_watch_nothing_is_stored(): void
    {
        putenv('PAGE_CACHE=false');
        $_ENV['PAGE_CACHE'] = 'false';
        try {
            $this->boot();
            $calls = 0;
            $this->watched($calls);
            $this->watched($calls);
            $this->assertSame(2, $calls);
        } finally {
            putenv('PAGE_CACHE');
            unset($_ENV['PAGE_CACHE']);
        }
    }

    // ── With the page cache ───────────────────────────────────────────────────

    private function page(\Closure $value): void
    {
        Route::get('/cached-value', function () use ($value) {
            self::$renders++;
            return Response::make((string) json_encode($value()));
        })->cache(ttl: 600);
    }

    public function test_a_page_is_forgotten_when_a_value_it_used_changes(): void
    {
        $this->page(fn () => cache()->get('news', 'none'));
        $this->assertSame('"none"', $this->get('/cached-value')->getBody());
        $this->assertTrue($this->served('/cached-value'));

        cache()->put('news', 'first');
        $this->assertSame('"first"', $this->get('/cached-value')->getBody());
        $this->assertTrue($this->served('/cached-value'));
        cache()->put('other', 1);
        $this->assertTrue($this->served('/cached-value'));
        cache()->forget('news');
        $this->assertSame('"none"', $this->get('/cached-value')->getBody());
        cache()->increment('news');
        $this->assertSame('1', $this->get('/cached-value')->getBody());
        cache()->flush();
        $this->assertSame('"none"', $this->get('/cached-value')->getBody());
    }

    public function test_a_page_that_calculates_a_value_is_stored_at_once(): void
    {
        $this->page(fn () => cache()->remember('v', 600, fn () => 1));
        $this->get('/cached-value');
        $this->assertTrue($this->served('/cached-value'));
    }

    public function test_a_page_with_a_watched_value_follows_its_data_even_when_the_value_was_stored_before(): void
    {
        $calls = 0;
        $this->watched($calls); // outside the page
        $this->page(fn () => $this->watched($calls));
        $this->assertSame('10', $this->get('/cached-value')->getBody());
        $this->assertTrue($this->served('/cached-value'));
        $this->assertSame(1, $calls);

        CacheProduct::query()->where('id', 1)->update(['price' => 12]);
        $this->assertSame('12', $this->get('/cached-value')->getBody());
        $this->assertTrue($this->served('/cached-value'));
    }

    public function test_a_page_does_not_outlive_a_value_it_used(): void
    {
        $this->page(fn () => cache()->remember('short', 1, fn () => microtime(true)));
        $first = $this->get('/cached-value')->getBody();
        sleep(2);
        $this->assertNotSame($first, $this->get('/cached-value')->getBody());
    }

    public function test_files_of_someone_else_are_never_deleted(): void
    {
        $dir   = $this->base . '/shared';
        $files = ['db/app.sqlite', 'js/app.js', 'ab/notes', 'ab/ab.tmp', 'pages/ab/index.html'];
        foreach ($files as $file) {
            @mkdir(dirname("{$dir}/{$file}"), 0777, true);
            file_put_contents("{$dir}/{$file}", "0\nnot ours");
        }
        $store = new FileStore($dir, pruneEvery: 1);
        $store->put('k', 'x', time() - 1);
        $store->flush();
        $pages = new \Luany\Framework\Cache\FilePageStore($dir);
        $pages->epoch();
        $pages->prune();
        foreach ($files as $file) {
            $this->assertFileExists("{$dir}/{$file}");
        }
    }

    public function test_a_lock_lasts_the_whole_time(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $lock = cache()->lock("whole{$i}", 1);
            $lock->acquire();
            usleep(900_000);
            $this->assertFalse(cache()->lock("whole{$i}", 1)->acquire());
        }
    }

    public function test_many_keys_do_not_leave_a_file_each(): void
    {
        for ($i = 0; $i < 600; $i++) {
            cache()->increment("hits:{$i}", ttl: 60);
        }
        cache()->flush();
        $this->assertLessThan(600, count(glob($this->base . '/storage/cache/pages/tags/*/*') ?: []));
        $this->assertSame([], glob($this->base . '/storage/cache/data/??/*[0-9a-f]') ?: []);
    }

    public function test_the_caches_stay_out_of_git(): void
    {
        cache()->put('k', 1);
        $this->get('/products');
        foreach (['data', 'pages'] as $cache) {
            $this->assertSame("*\n", file_get_contents("{$this->base}/storage/cache/{$cache}/.gitignore"));
        }
        cache()->flush();
        $this->assertFileExists($this->base . '/storage/cache/data/.gitignore');
    }

    public function test_an_application_can_bring_its_own_store(): void
    {
        $store = new ArrayStore();
        $app   = new Application($this->base);
        $app->instance('cache.store', $store);
        (new \Luany\Framework\Http\Kernel($app))->boot();
        $app->make('cache')->put('k', 1);
        $this->assertNotNull($store->get('data:k'));
        $this->assertSame($store, $app->make(Store::class));
    }
}
