<?php

namespace Luany\Framework\Auth;

/**
 * Tokens for API clients, in the api_tokens table:
 *
 *   $token = apiTokens()->create($user, 'Mobile app', ['orders.read'], expiresIn: 90 * 86400);
 *   // show $token now: only its SHA-256 is stored, so it cannot be shown again
 *
 *   apiTokens()->of($user);  apiTokens()->revoke($user, $id);  apiTokens()->revokeAll($user);
 *
 * Routes with the AuthenticateToken middleware accept them.
 */
final class ApiTokens
{
    private const COLUMNS = 'id, user_id, name, abilities, created_at, expires_at, last_used_at';

    /** @param \Closure(): (\PDO|\Luany\Database\Connection) $database the current connection: a worker may open it again */
    public function __construct(
        private readonly \Closure $database,
        private readonly UserProvider $users,
        private readonly string $table = 'api_tokens',
    ) {
        self::checkTable($table);
    }

    /**
     * For a migration.
     *
     * @return list<string>
     */
    public static function createTableSql(string $table = 'api_tokens'): array
    {
        self::checkTable($table);

        return [
            "CREATE TABLE {$table} (id CHAR(16) PRIMARY KEY, user_id VARCHAR(64) NOT NULL, name VARCHAR(255) NOT NULL, "
                . 'token_hash CHAR(64) NOT NULL UNIQUE, abilities TEXT NOT NULL, created_at BIGINT NOT NULL, expires_at BIGINT NULL, last_used_at BIGINT NULL)',
            "CREATE INDEX {$table}_user_id_index ON {$table} (user_id)",
        ];
    }

    /**
     * @param string       $name      for the user to recognise it
     * @param list<string> $abilities what it may be used for; ['*'] is everything the user may do
     * @param int|null     $expiresIn seconds; null: until it is revoked
     * @return string the token, to show once
     */
    public function create(object $user, string $name, array $abilities = ['*'], ?int $expiresIn = null): string
    {
        if ($expiresIn !== null && $expiresIn < 1) {
            throw new \InvalidArgumentException('A token must last at least 1 second.');
        }
        foreach ($abilities as $ability) {
            if (!is_string($ability) || $ability === '') {
                throw new \InvalidArgumentException('The abilities of a token are names, such as orders.read.');
            }
        }
        $token = 'luany_' . bin2hex(random_bytes(32));
        $now   = time();
        $this->execute(
            "INSERT INTO {$this->table} (id, user_id, name, token_hash, abilities, created_at, expires_at) VALUES (?, ?, ?, ?, ?, ?, ?)",
            [bin2hex(random_bytes(8)), (string) $this->users->idOf($user), $name, hash('sha256', $token), json_encode(array_values($abilities), JSON_THROW_ON_ERROR), $now, $expiresIn === null ? null : $now + $expiresIn]
        );

        return $token;
    }

    /**
     * The token and its user; null when it does not exist, expired, or the user is gone.
     *
     * @return array{ApiToken, object}|null
     */
    public function authenticate(#[\SensitiveParameter] string $token): ?array
    {
        if (preg_match('/^luany_[0-9a-f]{64}$/D', $token) !== 1) {
            return null;
        }
        $row   = $this->execute('SELECT ' . self::COLUMNS . " FROM {$this->table} WHERE token_hash = ?", [hash('sha256', $token)])->fetch(\PDO::FETCH_ASSOC);
        $found = is_array($row) ? self::fromRow($row) : null;
        $user  = $found === null || $found->expired() ? null : $this->users->retrieveById($found->userId);
        if ($found === null || $user === null) {
            return null;
        }

        // Once a minute is enough to know whether it is in use.
        $now = time();
        if ($found->lastUsedAt === null || $found->lastUsedAt <= $now - 60) {
            $this->execute("UPDATE {$this->table} SET last_used_at = ? WHERE id = ?", [$now, $found->id]);
        }

        return [$found, $user];
    }

    /**
     * The user's tokens, newest first, expired ones included.
     *
     * @return list<ApiToken>
     */
    public function of(object $user): array
    {
        $rows = $this->execute('SELECT ' . self::COLUMNS . " FROM {$this->table} WHERE user_id = ? ORDER BY created_at DESC, id", [(string) $this->users->idOf($user)])
            ->fetchAll(\PDO::FETCH_ASSOC);

        return array_values(array_map(self::fromRow(...), $rows));
    }

    /** Only if it belongs to $user, so the id can come from a form. False: there is no such token. */
    public function revoke(object $user, string $id): bool
    {
        return $this->execute("DELETE FROM {$this->table} WHERE id = ? AND user_id = ?", [$id, (string) $this->users->idOf($user)])->rowCount() > 0;
    }

    /** For example after the user changes the password. */
    public function revokeAll(object $user): int
    {
        return $this->execute("DELETE FROM {$this->table} WHERE user_id = ?", [(string) $this->users->idOf($user)])->rowCount();
    }

    /** Delete the tokens that expired. */
    public function prune(): int
    {
        return $this->execute("DELETE FROM {$this->table} WHERE expires_at IS NOT NULL AND expires_at <= ?", [time()])->rowCount();
    }

    /** @param array<string, mixed> $row */
    private static function fromRow(array $row): ApiToken
    {
        $abilities = json_decode((string) $row['abilities'], true);

        return new ApiToken(
            trim((string) $row['id']),
            (string) $row['user_id'],
            (string) $row['name'],
            is_array($abilities) ? array_values(array_filter($abilities, 'is_string')) : [],
            (int) $row['created_at'],
            $row['expires_at'] === null ? null : (int) $row['expires_at'],
            $row['last_used_at'] === null ? null : (int) $row['last_used_at'],
        );
    }

    private static function checkTable(string $table): void
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $table) !== 1) {
            throw new \InvalidArgumentException("Invalid table name [{$table}].");
        }
    }

    /** @param list<string|int|null> $bindings */
    private function execute(string $sql, array $bindings): \PDOStatement
    {
        $database = ($this->database)();
        if (!$database instanceof \PDO) {
            return $database->execute($sql, $bindings);
        }
        $statement = $database->prepare($sql);
        $statement->execute($bindings);

        return $statement;
    }
}
