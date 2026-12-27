<?php

namespace Luany\Framework\Testing;

use Luany\Core\Http\Request;
use Luany\Core\Http\Response;

/**
 * One request in a StateLeakDetector scenario, made by a named visitor.
 *
 * Each visitor keeps its own session cookie between visits, like a browser.
 *
 *   Visit::as('alice', new Request('POST', '/login', body: [...]));
 *   Visit::as('guest', new Request('GET', '/'), fn (Response $r) => ...);
 *
 * The request can also be built at visit time, when it needs the visitor's
 * session, e.g. their CSRF token:
 *
 *   Visit::as('alice', fn () => new Request('POST', '/login', body: ['_token' => csrf_token(), ...]));
 */
final class Visit
{
    /**
     * @param (\Closure(Response): mixed)|null $assert runs on the response; throw (or fail an assertion) to report a problem
     */
    private function __construct(
        public readonly string $visitor,
        private readonly Request|\Closure $request,
        public readonly ?\Closure $assert,
    ) {
    }

    /**
     * @param (callable(Response): mixed)|null $assert
     */
    /**
     * @param Request|(callable(): Request) $request
     */
    public static function as(string $visitor, Request|callable $request, ?callable $assert = null): self
    {
        return new self(
            $visitor,
            $request instanceof Request ? $request : \Closure::fromCallable($request),
            $assert === null ? null : \Closure::fromCallable($assert),
        );
    }

    /**
     * The request, built now if it was given as a callable (the visitor's
     * session cookie is already in place).
     */
    public function request(): Request
    {
        if ($this->request instanceof Request) {
            return $this->request;
        }
        $request = ($this->request)();
        if (!$request instanceof Request) {
            throw new \InvalidArgumentException('A Visit callable must return a ' . Request::class . '.');
        }

        return $request;
    }
}
