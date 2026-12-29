<?php

namespace Luany\Framework\Queue;

/**
 * Jobs in the `jobs` table, those that failed in `failed_jobs`.
 *
 * A job dispatched inside a transaction exists only if it is committed.
 *
 * Any number of workers may take jobs at the same time: the one whose UPDATE
 * changes the row has it. While it runs, the row says until when; if the
 * worker dies, another takes the job after that. The number of the attempt
 * is part of every later change, so a worker that comes back too late
 * changes nothing.
 *
 * What is stored is signed with APP_KEY: PHP builds objects from it, so a row
 * written by someone else must never be read.
 */
final class DatabaseQueue implements Queue
{
    /** Seconds after the timeout before a job is taken for abandoned. */
    private const GRACE = 30;

    /** @param \Closure(): (\PDO|\Luany\Database\Connection) $database the current connection: a worker may open it again */
    public function __construct(private readonly \Closure $database, #[\SensitiveParameter] private readonly string $key)
    {
        if (strlen($key) < 16) {
            throw new QueueException('The queue needs APP_KEY. Run: luany key:generate');
        }
    }

    // ── Tables ────────────────────────────────────────────────────────────────

    /** For a migration. */
    public static function createTables(\PDO $pdo): void
    {
        $text = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'MEDIUMTEXT' : 'TEXT'; // MySQL's TEXT stops at 64 KB
        $pdo->exec("CREATE TABLE jobs (id CHAR(32) PRIMARY KEY, queue VARCHAR(64) NOT NULL, name VARCHAR(255) NOT NULL, payload {$text} NOT NULL, "
            . 'attempts INTEGER NOT NULL, tries INTEGER NOT NULL, timeout INTEGER NOT NULL, available_at BIGINT NOT NULL, created_at BIGINT NOT NULL)');
        $pdo->exec('CREATE INDEX jobs_queue_available_at_index ON jobs (queue, available_at)');
        $pdo->exec("CREATE TABLE failed_jobs (id CHAR(32) PRIMARY KEY, queue VARCHAR(64) NOT NULL, name VARCHAR(255) NOT NULL, payload {$text} NOT NULL, "
            . "tries INTEGER NOT NULL, timeout INTEGER NOT NULL, error {$text} NOT NULL, failed_at BIGINT NOT NULL)");
    }

    public static function dropTables(\PDO $pdo): void
    {
        $pdo->exec('DROP TABLE IF EXISTS jobs');
        $pdo->exec('DROP TABLE IF EXISTS failed_jobs');
    }

    // ── Dispatching ───────────────────────────────────────────────────────────

    public function push(Job $job, int $delay = 0, string $queue = 'default'): string
    {
        if (preg_match('/^[\w.-]{1,64}$/D', $queue) !== 1) {
            throw new \InvalidArgumentException("Invalid queue name [{$queue}].");
        }
        if ($job->tries < 1 || $job->timeout < 1) {
            throw new \InvalidArgumentException($job::class . ' needs at least 1 try and 1 second.');
        }
        // In base64: a serialized object has NUL bytes, which PostgreSQL refuses.
        $data = base64_encode(serialize($job));
        $now  = time();
        $id   = sprintf('%014x', (int) (microtime(true) * 1e6)) . bin2hex(random_bytes(9)); // in order of arrival
        $this->execute(
            'INSERT INTO jobs (id, queue, name, payload, attempts, tries, timeout, available_at, created_at) VALUES (?, ?, ?, ?, 0, ?, ?, ?, ?)',
            [$id, $queue, substr($job::class, 0, 255), $this->sign($data) . $data, $job->tries, $job->timeout, $now + max(0, $delay), $now]
        );

        return $id;
    }

    // ── For the worker ────────────────────────────────────────────────────────

    /**
     * Take the next job of these queues, the first queue first.
     *
     * @param list<string> $queues
     */
    public function take(array $queues): ?StoredJob
    {
        foreach ($queues as $queue) {
            for ($round = 0; $round < 5; $round++) {
                $rows = $this->execute(
                    'SELECT id, queue, name, payload, attempts, tries, timeout FROM jobs WHERE queue = ? AND available_at <= ? ORDER BY available_at, id LIMIT 10',
                    [$queue, time()]
                )->fetchAll(\PDO::FETCH_ASSOC);
                foreach ($rows as $row) {
                    $attempt = (int) $row['attempts'] + 1;
                    // available_at is also until when it is taken.
                    $taken = $this->execute(
                        'UPDATE jobs SET attempts = ?, available_at = ? WHERE id = ? AND attempts = ? AND available_at <= ?',
                        [$attempt, time() + (int) $row['timeout'] + self::GRACE, $row['id'], $attempt - 1, time()]
                    )->rowCount() === 1;
                    if ($taken) {
                        return new StoredJob(trim((string) $row['id']), (string) $row['queue'], (string) $row['payload'], (string) $row['name'], $attempt, (int) $row['tries'], (int) $row['timeout']);
                    }
                }
                if ($rows === []) {
                    break;
                } // else other workers took them all: look again
            }
        }

        return null;
    }

    /** @throws QueueException it cannot be read; trying again will not help */
    public function open(StoredJob $stored): Job
    {
        [$signature, $data] = [substr($stored->payload, 0, 64), substr($stored->payload, 64)];
        if (!hash_equals($this->sign($data), $signature)) {
            throw new QueueException('The signature of the job is not valid: APP_KEY changed after it was dispatched, or its row was changed.');
        }
        $job = @unserialize((string) base64_decode($data, true));

        return $job instanceof Job ? $job : throw new QueueException("The class [{$stored->name}] of the job does not exist any more.");
    }

    public function done(StoredJob $job): void
    {
        $this->execute('DELETE FROM jobs WHERE id = ? AND attempts = ?', [$job->id, $job->attempt]);
    }

    public function retryLater(StoredJob $job, int $delay): void
    {
        $this->execute('UPDATE jobs SET available_at = ? WHERE id = ? AND attempts = ?', [time() + max(0, $delay), $job->id, $job->attempt]);
    }

    /** False: it is not this worker's any more. */
    public function fail(StoredJob $job, string $error): bool
    {
        return $this->together(function () use ($job, $error): bool {
            if ($this->execute('DELETE FROM jobs WHERE id = ? AND attempts = ?', [$job->id, $job->attempt])->rowCount() !== 1) {
                return false;
            }
            $this->execute(
                'INSERT INTO failed_jobs (id, queue, name, payload, tries, timeout, error, failed_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [$job->id, $job->queue, $job->name, $job->payload, $job->tries, $job->timeout, mb_scrub(str_replace("\0", '', $error)), time()]
            );

            return true;
        });
    }

    // ── Managing ──────────────────────────────────────────────────────────────

    /** Jobs waiting or running. */
    public function count(?string $queue = null): int
    {
        return (int) ($queue === null
            ? $this->execute('SELECT COUNT(*) FROM jobs', [])
            : $this->execute('SELECT COUNT(*) FROM jobs WHERE queue = ?', [$queue]))->fetchColumn();
    }

    /**
     * The jobs that failed, newest first.
     *
     * @return list<array{id: string, queue: string, name: string, error: string, failed_at: int}>
     */
    public function failed(int $limit = 100): array
    {
        $rows = $this->execute('SELECT id, queue, name, error, failed_at FROM failed_jobs ORDER BY failed_at DESC, id DESC LIMIT ' . max(1, $limit), [])->fetchAll(\PDO::FETCH_ASSOC);

        return array_values(array_map(static fn (array $row): array => [
            'id' => trim((string) $row['id']), 'queue' => (string) $row['queue'], 'name' => (string) $row['name'],
            'error' => (string) $row['error'], 'failed_at' => (int) $row['failed_at'],
        ], $rows));
    }

    /**
     * Put failed jobs back in their queues.
     *
     * @param string|null $id null: all
     * @return int how many
     */
    public function retry(?string $id = null): int
    {
        $ids   = $id !== null ? [$id] : $this->execute('SELECT id FROM failed_jobs ORDER BY id', [])->fetchAll(\PDO::FETCH_COLUMN);
        $count = 0;
        foreach ($ids as $one) {
            $count += $this->together(function () use ($one): int {
                $row = $this->execute('SELECT * FROM failed_jobs WHERE id = ?', [$one])->fetch(\PDO::FETCH_ASSOC);
                if (!is_array($row) || $this->execute('DELETE FROM failed_jobs WHERE id = ?', [$one])->rowCount() !== 1) {
                    return 0;
                }
                $this->execute(
                    'INSERT INTO jobs (id, queue, name, payload, attempts, tries, timeout, available_at, created_at) VALUES (?, ?, ?, ?, 0, ?, ?, ?, ?)',
                    [$row['id'], $row['queue'], $row['name'], $row['payload'], $row['tries'], $row['timeout'], time(), time()]
                );

                return 1;
            });
        }

        return $count;
    }

    /**
     * Delete failed jobs.
     *
     * @param string|null $id null: all
     */
    public function forget(?string $id = null): int
    {
        return ($id === null
            ? $this->execute('DELETE FROM failed_jobs', [])
            : $this->execute('DELETE FROM failed_jobs WHERE id = ?', [$id]))->rowCount();
    }

    private function sign(string $data): string
    {
        return hash_hmac('sha256', 'luany-job:' . $data, $this->key);
    }

    /**
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    private function together(\Closure $work): mixed
    {
        $database = ($this->database)();
        if (!$database instanceof \PDO) {
            return $database->transaction($work);
        }
        $database->beginTransaction();
        try {
            $result = $work();
            $database->commit();
        } catch (\Throwable $e) {
            $database->rollBack();
            throw $e;
        }

        return $result;
    }

    /** @param list<mixed> $bindings */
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
