<?php

namespace Luany\Framework\Providers;

use Luany\Framework\Application;
use Luany\Framework\Contracts\SessionInterface;
use Luany\Framework\Security\CsrfToken;
use Luany\Framework\Session\FileSession;
use Luany\Framework\Support\Config;

/** app('session') and app('csrf'). */
final class SessionProvider extends Provider
{
    public function register(): void
    {
        $this->default('session', SessionInterface::class, function (Application $app) {
            // Optional config/session.php — keys: save_path, name, lifetime (seconds),
            // path, domain, secure (null = auto on HTTPS), httponly, samesite,
            // strict_mode, only_cookies. See FileSession::DEFAULTS.
            $config  = $app->make('config');
            $options = $config instanceof Config ? $config->get('session', []) : [];
            $options = is_array($options) ? $options : [];

            $savePath = $options['save_path'] ?? $app->storagePath('sessions');

            $session = new FileSession(is_string($savePath) ? $savePath : $app->storagePath('sessions'), $options);
            // Started on first use: requests that never touch the session cost no file and no cookie.
            $session->startLazily();
            return $session;
        });

        $this->default('csrf', CsrfToken::class, function (Application $app) {
            return new CsrfToken($app->make('session'));
        });
    }
}
