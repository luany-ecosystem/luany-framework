<?php

namespace Luany\Framework\Auth;

/** A token of an API client. The secret itself is not kept anywhere. */
final class ApiToken
{
    /**
     * @param list<string> $abilities
     * @param int|null $expiresAt  Unix time; null: never
     * @param int|null $lastUsedAt Unix time, to the minute
     */
    public function __construct(
        public readonly string $id,
        public readonly string $userId,
        public readonly string $name,
        public readonly array $abilities,
        public readonly int $createdAt,
        public readonly ?int $expiresAt = null,
        public readonly ?int $lastUsedAt = null,
    ) {}

    public function can(string $ability): bool
    {
        return in_array('*', $this->abilities, true) || in_array($ability, $this->abilities, true);
    }

    public function expired(): bool
    {
        return $this->expiresAt !== null && $this->expiresAt <= time();
    }
}
