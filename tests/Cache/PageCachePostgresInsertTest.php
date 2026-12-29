<?php

namespace Luany\Framework\Tests\Cache;

use Luany\Database\Cache\Dependencies;
use Luany\Database\Connection;
use Luany\Framework\Cache\FilePageStore;
use Luany\Framework\Cache\QueryRecorder;
use PHPUnit\Framework\TestCase;

/** SQLite that says it is PostgreSQL, where LASTVAL() can fail and abort the transaction. */
final class PostgresLikePdo extends \PDO
{
    public int $asked = 0;

    public function getAttribute(int $attribute): mixed
    {
        return $attribute === \PDO::ATTR_DRIVER_NAME ? 'pgsql' : parent::getAttribute($attribute);
    }

    public function lastInsertId(?string $name = null): string|false
    {
        $this->asked++;
        throw new \PDOException('SQLSTATE[55000]: lastval is not yet defined in this session');
    }
}

class PageCachePostgresInsertTest extends TestCase
{
    public function test_an_insert_on_postgresql_does_not_ask_for_the_last_id(): void
    {
        $path  = sys_get_temp_dir() . '/luany-pg-insert-' . uniqid();
        $store = new FilePageStore($path);
        $pdo   = new PostgresLikePdo('sqlite::memory:');
        $pdo->exec('CREATE TABLE tokens (user_id TEXT PRIMARY KEY)');
        $db = Connection::fromPdo($pdo);
        $db->observe(new QueryRecorder($store));

        $rows   = Dependencies::rows('tokens');
        $before = $store->versions([$rows]);
        $db->transaction(fn () => $db->execute('INSERT INTO tokens (user_id) VALUES (?)', ['7']));

        $this->assertSame(0, $pdo->asked);
        $this->assertNotSame($before, $store->versions([$rows])); // every row of the table, as the new key is not known
        exec('rm -rf ' . escapeshellarg($path));
    }
}
