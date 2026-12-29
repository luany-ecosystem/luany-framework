<?php

namespace Luany\Framework\Http\Middleware;

use Luany\Core\Http\Request;
use Luany\Core\Http\Response;
use Luany\Core\Middleware\MiddlewareInterface;

/**
 * Only users allowed by a rule pass; the others get 403.
 *
 *   Route::middleware([Authenticate::class, new Can('see-reports')])->group(…);
 *   Route::get('/posts/new', …)->middleware(new Can('create', Post::class));
 *
 * For a rule about one record, call authorize('update', $post) in the controller.
 */
final class Can implements MiddlewareInterface
{
    /** @param class-string|null $model */
    public function __construct(private readonly string $ability, private readonly ?string $model = null) {}

    public function handle(Request $request, callable $next): Response
    {
        $this->model === null ? authorize($this->ability) : authorize($this->ability, $this->model);

        return $next($request);
    }
}
