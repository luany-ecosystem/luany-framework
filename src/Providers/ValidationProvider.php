<?php

namespace Luany\Framework\Providers;

use Luany\Framework\Validation\DatabasePresenceVerifier;
use Luany\Framework\Validation\Validator;

/**
 * The unique and exists rules, on the application's database. No connection is
 * opened until a rule needs it, and a verifier set by the application stays.
 *
 * Runs after the application's providers have booted: one may set its own.
 */
final class ValidationProvider extends Provider
{
    public function register(): void
    {
        if (Validator::getPresenceVerifier() !== null) {
            return;
        }

        if (!$this->app->has('db') && !$this->app->has('connection') && !$this->app->has(\PDO::class)) {
            return;
        }

        Validator::setPresenceVerifier(new DatabasePresenceVerifier(fn (): object => $this->database()));
    }
}
