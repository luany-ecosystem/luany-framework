<?php

namespace Luany\Framework\Providers;

use Luany\Core\Http\Request;
use Luany\Core\Http\Response;
use Luany\Core\Routing\Route;
use Luany\Framework\Application;
use Luany\Framework\Cache\FilePageStore;
use Luany\Framework\Cache\PageCache;
use Luany\Framework\Cache\QueryRecorder;
use Luany\Framework\Contracts\SessionInterface;
use Luany\Framework\Http\Middleware\LocaleMiddleware;
use Luany\Framework\Security\CsrfToken;
use Luany\Framework\Session\FileSession;
use Luany\Framework\Support\Config;

/**
 * Automatic page cache (routes with ->cache(ttl: …)).
 *
 * Settings (config/cache.php first, then .env):
 *   enabled  cache.pages.enabled  | PAGE_CACHE         (default true)
 *   path     cache.pages.path     | PAGE_CACHE_PATH    (default storage/cache/pages)
 *   max_mb   cache.pages.max_mb   | PAGE_CACHE_MAX_MB  (default 256)
 *
 * It stays on by default even when no route is cached: then it only
 * records writes, so that turning on ->cache() later never serves pages
 * made stale by writes it did not see.
 */
final class PageCacheProvider extends Provider
{
    public function register(): void
    {
        $config = $this->app->make('config');
        $get = fn (string $key, string $env, mixed $default): mixed => ($config instanceof Config ? $config->get($key) : null) ?? env($env, $default);

        $enabled = filter_var($get('cache.pages.enabled', 'PAGE_CACHE', true), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        Route::router()->aroundAction(null);
        if ($enabled === false) {
            return;
        }

        Route::router()->aroundAction(function (Request $request, \Closure $action): Response {
            $settings = $request->attribute('route')['cache'] ?? null;
            $pages    = is_array($settings) ? $this->kernel->pageCache() : null;

            return $pages === null
                ? $action()
                : $pages->around($request, $settings, $action, fn (): ?string => $this->untrackedDatabase($pages));
        });
        $reported = false;
        $report   = function (\Throwable $e) use (&$reported): void {
            if (!$reported) { // once per process: every request would say the same
                $reported = true;
                ($this->report)($e);
            }
        };

        $this->default('page_cache', PageCache::class, function (Application $app) use ($get, $report): PageCache {
            $path  = self::storagePath($app, (string) $get('cache.pages.path', 'PAGE_CACHE_PATH', ''), 'cache/pages');
            $store = new FilePageStore($path, max(1, (int) $get('cache.pages.max_mb', 'PAGE_CACHE_MAX_MB', 256)) * 1024 * 1024);

            $recorder = interface_exists(\Luany\Database\QueryObserver::class) ? new QueryRecorder($store, $report) : null;
            [$locale, , $supported] = LocaleProvider::settings($app);

            return new PageCache(
                $store,
                $recorder,
                static fn (Request $request): string => LocaleMiddleware::resolve($request, $supported, $locale),
                $this->isDebug(),
                fn (): ?string => $this->personalSession(),
                static function () use ($app): ?CsrfToken {
                    $csrf = $app->has('csrf') ? $app->make('csrf') : null;
                    return $csrf instanceof CsrfToken ? $csrf : null;
                },
                $this->sessionCookieName($app),
                $report,
            );
        });

        // Every write through the app's Connection invalidates what it changed.
        if (interface_exists(\Luany\Database\QueryObserver::class)) {
            $this->app->afterResolving('connection', function (mixed $connection, Application $app): void {
                $pages = $app->make('page_cache');
                if ($connection instanceof \Luany\Database\Connection && $pages instanceof PageCache && $pages->recorder() !== null) {
                    $connection->observe($pages->recorder());
                }
            });
        }
    }

    /**
     * Why this visitor's session makes their page personal, or null when it
     * holds nothing but the CSRF token, or there is none. Without an open
     * session or the session cookie, nothing is read and nothing is created.
     */
    private function personalSession(): ?string
    {
        if (!$this->app->has('session')) {
            return null;
        }
        $session = $this->resolvedInstance('session');
        $open = $session instanceof FileSession ? $session->isStarted() : $session !== null;
        if (!$open && !isset($_COOKIE[$this->sessionCookieName($this->app)])) {
            return null;
        }
        $session ??= $this->app->make('session');
        if (!$session instanceof SessionInterface) {
            return null;
        }

        $data = $session->all();
        unset($data[CsrfToken::SESSION_KEY]);
        if (method_exists($session, 'hasNewFlash') && $session->hasNewFlash()) {
            return 'flashes a message';
        }

        return $data === [] ? null : 'session holds data';
    }

    private function sessionCookieName(Application $app): string
    {
        $session = $app->has('session') ? $app->make('session') : null;
        if ($session instanceof FileSession) {
            $name = (string) ($session->getOptions()['name'] ?? '');
            if ($name !== '') {
                return $name;
            }
        }

        return (string) (session_name() ?: 'PHPSESSID');
    }
}
