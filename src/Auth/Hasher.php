<?php

namespace Luany\Framework\Auth;

/**
 * Password hashing: Argon2id when PHP has it, bcrypt otherwise.
 *
 *   $hash = app('hash')->make($password);
 *   app('hash')->check($password, $hash);
 */
class Hasher
{
    /** @param array<string, int> $options password_hash() options (cost, memory_cost …) */
    public function __construct(
        private ?string $algorithm = null,
        private array $options = [],
    ) {
        $this->algorithm ??= defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
    }

    public function make(string $password): string
    {
        return password_hash($password, $this->algorithm, $this->options);
    }

    public function check(string $password, string $hash): bool
    {
        return $hash !== '' && password_verify($password, $hash);
    }

    /**
     * A hash no password matches, as slow to check as those of make(): what a
     * login compares with when the user does not exist. Not computed, so even
     * the first login of a process takes the same time.
     */
    public function dummy(): string
    {
        $random = static fn (int $length): string => substr(strtr(base64_encode(random_bytes(64)), '+=', '..'), 0, $length);

        if ($this->algorithm === PASSWORD_BCRYPT) {
            return sprintf('$2y$%02d$', $this->options['cost'] ?? PASSWORD_BCRYPT_DEFAULT_COST) . $random(21) . 'e' . $random(30) . 'e';
        }
        if (defined('PASSWORD_ARGON2ID') && in_array($this->algorithm, [PASSWORD_ARGON2ID, PASSWORD_ARGON2I], true)) {
            $encode = static fn (int $bytes): string => rtrim(base64_encode(random_bytes($bytes)), '=');

            return sprintf(
                '$%s$v=19$m=%d,t=%d,p=%d$%s$%s',
                $this->algorithm,
                $this->options['memory_cost'] ?? PASSWORD_ARGON2_DEFAULT_MEMORY_COST,
                $this->options['time_cost'] ?? PASSWORD_ARGON2_DEFAULT_TIME_COST,
                $this->options['threads'] ?? PASSWORD_ARGON2_DEFAULT_THREADS,
                $encode(16),
                $encode(32)
            );
        }

        return $this->make(bin2hex(random_bytes(8)));
    }

    /** True when the hash was made with another algorithm or cost (rehash after login). */
    public function needsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, $this->algorithm, $this->options);
    }
}
