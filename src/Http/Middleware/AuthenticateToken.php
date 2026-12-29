<?php

namespace Luany\Framework\Http\Middleware;

use Luany\Core\Http\Request;
use Luany\Core\Http\Response;
use Luany\Core\Middleware\MiddlewareInterface;

/**
 * Only requests with a valid API token pass (Authorization: Bearer …). Then
 * auth()->user() is its user and auth()->token() the token.
 *
 *   Route::middleware(AuthenticateToken::class)->group(…);
 *   Route::post('/api/orders', …)->middleware(new AuthenticateToken('orders.write'));
 *
 * 401 without a valid token, 403 when it lacks one of the abilities. The
 * session is never used here, even if the browser sent its cookie.
 */
final class AuthenticateToken implements MiddlewareInterface
{
    /** @var array<string> */
    private array $abilities;

    public function __construct(string ...$abilities)
    {
        $this->abilities = $abilities;
    }

    public function handle(Request $request, callable $next): Response
    {
        $auth = auth();
        $auth->ignoreSession();

        $token = self::bearer($request);
        $found = $token === null ? null : apiTokens()->authenticate($token);
        if ($found === null) {
            return Response::json(['message' => 'Unauthenticated.'], 401)
                ->header('WWW-Authenticate', $token === null ? 'Bearer' : 'Bearer error="invalid_token"');
        }
        foreach ($this->abilities as $ability) {
            if (!$found[0]->can($ability)) {
                // Without WWW-Authenticate: PHP turns the status into 401 when it sends that header.
                return Response::json(['message' => "This token does not have the ability [{$ability}]."], 403);
            }
        }
        $auth->useToken(...$found);

        return $next($request);
    }

    /** The token of the Authorization header; null when there is none. */
    public static function bearer(Request $request): ?string
    {
        $header = $request->header('Authorization');

        return is_string($header) && preg_match('/^Bearer +(\S+) *$/Di', $header, $match) === 1 ? $match[1] : null;
    }
}
