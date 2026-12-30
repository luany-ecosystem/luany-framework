<?php

namespace Luany\Framework\Providers;

use Luany\Framework\Application;
use Luany\Framework\Cache\ArrayStore;
use Luany\Framework\Cache\Cache;
use Luany\Framework\Cache\FileStore;
use Luany\Framework\Cache\PageCache;
use Luany\Framework\Cache\Store;
use Luany\Framework\Support\Config;

/**
 * app('cache') / cache(): values kept between requests.
 *
 *   default  cache.default    | CACHE_STORE  file (default) | array (tests)
 *   path     cache.data.path  | CACHE_PATH   (default storage/cache/data)
 *
 * A provider can bind [cache.store] to a Store of its own.
 */
final class CacheProvider extends Provider
{
    public function register(): void
    {
        $this->default('cache.store', Store::class, function (Application $app): Store {
            $config = $app->make('config');
            $get    = fn (string $key, string $env, string $default): string => (string) (($config instanceof Config ? $config->get($key) : null) ?? env($env, $default));

            return match ($name = $get('cache.default', 'CACHE_STORE', 'file')) {
                'file'  => new FileStore(self::storagePath($app, $get('cache.data.path', 'CACHE_PATH', ''), 'cache/data')),
                'array' => new ArrayStore(),
                default => throw new \InvalidArgumentException("Unknown cache store [{$name}]: use file or array, or bind [cache.store] in a provider."),
            };
        });

        $this->default('cache', Cache::class, function (Application $app): Cache {
            $store = $app->make('cache.store');
            if (!$store instanceof Store) {
                throw new \RuntimeException('Container entry [cache.store] must implement ' . Store::class . '.');
            }
            $reported = false;

            return new Cache(
                $store,
                fn (): ?PageCache => $this->kernel->pageCache(),
                function (): ?string {
                    $pages      = $this->kernel->pageCache();
                    $connection = $this->resolvedInstance('connection');

                    return match (true) {
                        $pages === null => 'the page cache is off',
                        $connection instanceof \Luany\Database\Connection && $connection->transactionLevel() > 0 => 'inside a transaction',
                        default => $this->untrackedDatabase($pages),
                    };
                },
                function (\Throwable $e) use (&$reported): void {
                    if (!$reported) {
                        $reported = true;
                        ($this->report)($e);
                    }
                },
            );
        });
        $this->default(\Psr\SimpleCache\CacheInterface::class, null, fn (Application $app): mixed => $app->make('cache'));
    }
}
