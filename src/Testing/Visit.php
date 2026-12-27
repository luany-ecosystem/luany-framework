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
 */
final class Visit
{
    /**
     * @param (\Closure(Response): mixed)|null $assert runs on the response; throw (or fail an assertion) to report a problem
     */
    private function __construct(
        public readonly string $visitor,
        public readonly Request $request,
        public readonly ?\Closure $assert,
    ) {
    }

    /**
     * @param (callable(Response): mixed)|null $assert
     */
    public static function as(string $visitor, Request $request, ?callable $assert = null): self
    {
        return new self($visitor, $request, $assert === null ? null : \Closure::fromCallable($assert));
    }
}
