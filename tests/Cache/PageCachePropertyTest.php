<?php

namespace Luany\Framework\Tests\Cache;

use Luany\Database\Connection;
use Luany\Database\QueryBuilder;
use Luany\Framework\Cache\FilePageStore;
use Luany\Framework\Cache\QueryRecorder;

/**
 * 10 000 random operations — page views, and writes through the ORM, the query
 * builder, transactions (committed and rolled back) and "another process" —
 * and every page served must match what the database holds at that moment.
 *
 * PAGE_CACHE_SEED=<n> replays a run; PAGE_CACHE_OPERATIONS=<n> changes its length.
 */
class PageCachePropertyTest extends PageCacheTestCase
{
    private \PDO $truth;

    private Connection $other;

    public function test_pages_are_never_stale_after_writes_through_the_application(): void
    {
        $seed = (int) (getenv('PAGE_CACHE_SEED') ?: random_int(1, PHP_INT_MAX >> 1));
        $operations = (int) (getenv('PAGE_CACHE_OPERATIONS') ?: 10000);
        mt_srand($seed);

        $this->truth = new \PDO('sqlite:' . $this->base . '/shop.sqlite');
        $this->other = Connection::make(['driver' => 'sqlite', 'database' => $this->base . '/shop.sqlite']);
        $this->other->observe(new QueryRecorder(new FilePageStore($this->base . '/storage/cache/pages')));

        $views = $hits = $writes = 0;
        for ($i = 1; $i <= $operations; $i++) {
            if (mt_rand(1, 100) <= 75) {
                $uri = $this->randomPage();
                $before = self::$renders;
                $response = $this->get($uri);
                $hits += self::$renders === $before ? 1 : 0;
                $views++;

                [$status, $body] = $this->expected($uri);
                $this->assertSame(
                    [$status, $body],
                    [$response->getStatusCode(), $response->getBody()],
                    "Stale or wrong page at operation {$i}: GET {$uri} (seed {$seed})"
                );
                continue;
            }

            $this->randomWrite();
            $writes++;
        }

        // The cache must really have been in play, or the test proves nothing.
        $this->assertGreaterThan($views * 0.2, $hits, "only {$hits} of {$views} views came from the cache (seed {$seed})");
        fwrite(STDERR, sprintf("\n  page cache property: %d operations, %d views (%d from the cache), %d writes, seed %d\n", $operations, $views, $hits, $writes, $seed));
    }

    private function randomPage(): string
    {
        return match (mt_rand(1, 3)) {
            1 => '/products',
            2 => '/products/' . mt_rand(1, 8),
            default => '/categories/' . mt_rand(1, 4),
        };
    }

    /** @return array{0: int, 1: string} */
    private function expected(string $uri): array
    {
        $q = fn (string $sql, array $b = []): array => ($s = $this->truth->prepare($sql)) && $s->execute($b) ? $s->fetchAll(\PDO::FETCH_ASSOC) : [];

        if ($uri === '/products') {
            return [200, implode("\n", array_map(static fn (array $r): string => "{$r['id']}:{$r['name']}:{$r['price']}", $q('SELECT * FROM products ORDER BY id')))];
        }
        if (preg_match('#^/products/(\d+)$#', $uri, $m)) {
            $p = $q('SELECT * FROM products WHERE id = ?', [(int) $m[1]])[0] ?? null;
            if ($p === null) {
                return [404, 'not found'];
            }
            $c = $p['category_id'] === null ? null : ($q('SELECT name FROM categories WHERE id = ?', [$p['category_id']])[0]['name'] ?? null);
            return [200, "{$p['name']}|{$p['price']}|" . ($c ?? '-')];
        }
        preg_match('#^/categories/(\d+)$#', $uri, $m);
        $c = $q('SELECT * FROM categories WHERE id = ?', [(int) $m[1]])[0] ?? null;
        if ($c === null) {
            return [404, 'not found'];
        }
        $names = array_column($q('SELECT name FROM products WHERE category_id = ? ORDER BY id', [(int) $m[1]]), 'name');
        return [200, $c['name'] . '|' . implode(',', $names)];
    }

    private function randomWrite(): void
    {
        $app = $this->app->make('connection');
        \assert($app instanceof Connection);
        $connection = mt_rand(1, 4) === 1 ? $this->other : $app; // a quarter of the writes come from "another process"
        $table = static fn (string $name): QueryBuilder => (new QueryBuilder($connection))->table($name);
        $product = mt_rand(1, 8);
        $category = mt_rand(1, 4);
        $name = 'n' . mt_rand(1, 999);

        switch (mt_rand(1, 10)) {
            case 1: // create through the ORM (or the builder, for the other process)
                $connection === $app
                    ? CacheProduct::create(['name' => $name, 'price' => mt_rand(1, 99), 'category_id' => mt_rand(0, 1) ? $category : null])
                    : $table('products')->insert(['name' => $name, 'price' => mt_rand(1, 99), 'category_id' => $category]);
                break;
            case 2: // edit one product
                $connection === $app
                    ? CacheProduct::find($product)?->update(['name' => $name, 'price' => mt_rand(1, 99)])
                    : $table('products')->where('id', $product)->update(['name' => $name]);
                break;
            case 3: // move a product to another category
                $table('products')->where('id', $product)->update(['category_id' => mt_rand(0, 3) ? $category : null]);
                break;
            case 4: // delete one product
                $connection === $app ? CacheProduct::find($product)?->delete() : $table('products')->where('id', $product)->delete();
                break;
            case 5: // rename a category
                $connection === $app ? CacheCategory::find($category)?->update(['name' => $name]) : $table('categories')->where('id', $category)->update(['name' => $name]);
                break;
            case 6: // create a category
                $table('categories')->insert(['name' => $name]);
                break;
            case 7: // mass update, not by key
                $table('products')->where('category_id', $category)->update(['price' => mt_rand(1, 99)]);
                break;
            case 8: // raw SQL by key
                $table('products')->statement('UPDATE products SET price = price + 1 WHERE id = ?', [$product]);
                break;
            case 9: // a committed transaction with two writes
                $connection->transaction(function () use ($table, $product, $category, $name): void {
                    $table('products')->where('id', $product)->update(['name' => $name . 't']);
                    $table('categories')->where('id', $category)->update(['name' => $name . 'c']);
                });
                break;
            default: // a transaction rolled back: nothing changes
                try {
                    $connection->transaction(function () use ($table, $product): void {
                        $table('products')->where('id', $product)->update(['name' => 'never seen']);
                        throw new \RuntimeException('rollback');
                    });
                } catch (\RuntimeException) {
                }
        }
    }
}
