<?php

namespace Luany\Framework\Contracts;

/**
 * A service that keeps state from the current request and must forget it
 * before the next one.
 *
 * In worker mode (FrankenPHP) the application boots once and serves many
 * requests from the same objects. After every request the Kernel calls
 * resetAfterRequest() on each resolved container instance that implements
 * this interface, so nothing from one visitor reaches the next.
 *
 * Classic PHP (one process per request) never needs it, and calling it there
 * is harmless.
 */
interface ResetsAfterRequest
{
    public function resetAfterRequest(): void;
}
