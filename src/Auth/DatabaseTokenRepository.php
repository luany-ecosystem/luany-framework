<?php

namespace Luany\Framework\Auth;

/**
 * Password reset tokens in a database table:
 *
 *   CREATE TABLE password_reset_tokens (
 *       user_id              VARCHAR(64) PRIMARY KEY,
 *       token_hash           CHAR(64)    NOT NULL,
 *       password_fingerprint CHAR(64)    NOT NULL,
 *       created_at           INTEGER     NOT NULL
 *   );
 *
 * (DatabaseTokenRepository::createTableSql() returns this statement.)
 */
final class DatabaseTokenRepository implements TokenRepository
{
    /**
     * @param \PDO|\Closure(): (\PDO|\Luany\Database\Connection) $database a connection, or a closure that returns the
     *        current one: a worker's connection may be opened again
     */
    public function __construct(private \PDO|\Closure $database, private string $table = 'password_reset_tokens')
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $table) !== 1) {
            throw new \InvalidArgumentException("Invalid table name [{$table}].");
        }
    }

    public static function createTableSql(string $table = 'password_reset_tokens'): string
    {
        return "CREATE TABLE {$table} (user_id VARCHAR(64) PRIMARY KEY, token_hash CHAR(64) NOT NULL, "
            . 'password_fingerprint CHAR(64) NOT NULL, created_at INTEGER NOT NULL)';
    }

    public function save(string $userId, string $tokenHash, string $passwordFingerprint, int $createdAt): void
    {
        $write = function () use ($userId, $tokenHash, $passwordFingerprint, $createdAt): void {
            $this->delete($userId);
            $this->execute(
                "INSERT INTO {$this->table} (user_id, token_hash, password_fingerprint, created_at) VALUES (?, ?, ?, ?)",
                [$userId, $tokenHash, $passwordFingerprint, $createdAt]
            );
        };

        $database = $this->database();
        if (!$database instanceof \PDO) {
            $database->transaction($write);
            return;
        }

        $database->beginTransaction();
        try {
            $write();
            $database->commit();
        } catch (\Throwable $e) {
            $database->rollBack();
            throw $e;
        }
    }

    public function find(string $userId): ?array
    {
        $row = $this->execute("SELECT token_hash, password_fingerprint, created_at FROM {$this->table} WHERE user_id = ?", [$userId])
            ->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? [
            'token_hash'           => (string) $row['token_hash'],
            'password_fingerprint' => (string) $row['password_fingerprint'],
            'created_at'           => (int) $row['created_at'],
        ] : null;
    }

    public function delete(string $userId): void
    {
        $this->execute("DELETE FROM {$this->table} WHERE user_id = ?", [$userId]);
    }

    private function database(): \PDO|\Luany\Database\Connection
    {
        return $this->database instanceof \Closure ? ($this->database)() : $this->database;
    }

    /** @param array<int, string|int> $bindings */
    private function execute(string $sql, array $bindings): \PDOStatement
    {
        $database = $this->database();
        if (!$database instanceof \PDO) {
            return $database->execute($sql, $bindings);
        }
        $statement = $database->prepare($sql);
        $statement->execute($bindings);

        return $statement;
    }
}
