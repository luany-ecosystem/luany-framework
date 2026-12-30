<?php

namespace Luany\Framework\Providers;

use Luany\Core\RateLimit\FileRateLimiter;
use Luany\Framework\Application;
use Luany\Framework\Auth\ApiTokens;
use Luany\Framework\Auth\AuthManager;
use Luany\Framework\Auth\DatabaseTokenRepository;
use Luany\Framework\Auth\EmailVerification;
use Luany\Framework\Auth\Gate;
use Luany\Framework\Auth\Hasher;
use Luany\Framework\Auth\ModelUserProvider;
use Luany\Framework\Auth\PasswordBroker;
use Luany\Framework\Contracts\SessionInterface;
use Luany\Framework\Http\Middleware\Authenticate;
use Luany\Framework\Security\CsrfToken;
use Luany\Framework\Security\SignedUrl;
use Luany\Framework\Support\AfterResponse;
use Luany\Framework\Support\Config;

/**
 * Session authentication — auth(), app('hash').
 *
 * Optional config/auth.php: model (default App\Models\User), login
 * (path guests are sent to, default /login), home (default /).
 */
final class AuthProvider extends Provider
{
    public function register(): void
    {
        $this->default('hash', Hasher::class, fn () => new Hasher());

        $this->default('auth', AuthManager::class, function (Application $app) {
            $config = $app->make('config');
            $model  = $config instanceof Config ? $config->get('auth.model', 'App\\Models\\User') : 'App\\Models\\User';

            $session = $app->make('session');
            $hasher  = $app->make('hash');
            if (!$session instanceof SessionInterface || !$hasher instanceof Hasher) {
                throw new \RuntimeException('auth needs the [session] and [hash] services.');
            }

            $auth = new AuthManager($session, new ModelUserProvider(is_string($model) ? $model : 'App\\Models\\User'), $hasher);
            // A new session gets a new CSRF token.
            $auth->onSessionChange(function () use ($app): void {
                $csrf = $app->make('csrf');
                if ($csrf instanceof CsrfToken) {
                    $csrf->regenerate();
                }
            });

            return $auth;
        }, scoped: true); // remembers the logged-in user: one per request

        $this->default('gate', Gate::class, static fn (Application $app): Gate => new Gate(
            static fn (): ?object => auth()->user(),
            static function (string $policy) use ($app): object {
                $made = $app->make($policy);

                return is_object($made) ? $made : throw new \RuntimeException("The policy [{$policy}] cannot be built.");
            },
        ));

        // API tokens in the api_tokens table of the 'db' connection.
        $this->default('auth.tokens', ApiTokens::class, fn (): ApiTokens => new ApiTokens(fn (): object => $this->database(), auth()->provider()));

        // Signed URLs with the APP_KEY (resolved on first use).
        $this->default('url.signer', SignedUrl::class, function (Application $app) {
            $config = $app->make('config');
            $key = $config instanceof Config ? $config->get('app.key') : null;

            return new SignedUrl((string) ($key ?? env('APP_KEY', '')));
        });

        $this->default('auth.verification', EmailVerification::class, function (Application $app) {
            $signer = $app->make('url.signer');
            if (!$signer instanceof SignedUrl) {
                throw new \RuntimeException('Container entry [url.signer] must be a ' . SignedUrl::class . ' instance.');
            }

            return new EmailVerification($signer, Authenticate::setting('auth.verify_path', '/email/verify'));
        });

        // Password reset tokens in the password_reset_tokens table of the 'db' connection.
        $this->default('auth.passwords', PasswordBroker::class, function (Application $app) {
            $auth   = $app->make('auth');
            $hasher = $app->make('hash');
            if (!$auth instanceof AuthManager || !$hasher instanceof Hasher) {
                throw new \RuntimeException('auth.passwords needs the [auth] and [hash] services.');
            }

            return new PasswordBroker(
                $auth->provider(),
                $hasher,
                new DatabaseTokenRepository(fn (): object => $this->database()),
                new FileRateLimiter($app->storagePath('rate-limits')),
                defer: static fn (callable $job) => AfterResponse::run($job),
            );
        });
    }
}
