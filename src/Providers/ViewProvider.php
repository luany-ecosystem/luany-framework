<?php

namespace Luany\Framework\Providers;

use Luany\Core\Routing\Route;
use Luany\Framework\Auth\AuthManager;
use Luany\Lte\Engine;

/** app('view'): luany/lte, also behind Route::view(). */
final class ViewProvider extends Provider
{
    public function register(): void
    {
        $this->default('view', Engine::class, function () {
            return new Engine(
                viewsPath:  $this->app->viewsPath(),
                cachePath:  $this->app->cachePath('views'),
                autoReload: (bool) env('APP_DEBUG', false),
            );
        });

        $this->configureRuntime();

        // Connect the bound view engine to Route::view()
        Route::setViewRenderer(function (string $name, array $data) {
            return app('view')->render($name, $data);
        });
    }

    /** Tell luany/lte whether @dump / @dd are active, and who @auth and @guest ask. */
    private function configureRuntime(): void
    {
        if (class_exists(\Luany\Lte\Runtime::class)) {
            \Luany\Lte\Runtime::setDebug($this->isDebug());
            // @auth / @guest follow auth()->check().
            $app = $this->app;
            \Luany\Lte\Runtime::setAuthResolver(static function () use ($app): bool {
                $auth = $app->make('auth');

                return $auth instanceof AuthManager && $auth->check();
            });
        }
    }
}
