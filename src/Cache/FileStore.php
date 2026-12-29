<?php

namespace Luany\Framework\Cache;

/**
 * One file per entry, shared by every process of the application:
 *
 *   {dir}/ab/{sha1}   the expiry on the first line, then the entry
 *   {dir}/ab/lock     held while a file of that directory changes
 */
final class FileStore implements Store
{
    public function __construct(
        private readonly string $directory,
        private readonly int $pruneEvery = 500,
    ) {}

    public function get(string $key): ?string
    {
        $content = @file_get_contents($this->file($key));
        $line    = is_string($content) ? strpos($content, "\n") : false;

        return $line === false ? null : substr((string) $content, $line + 1);
    }

    public function put(string $key, string $entry, ?int $expires): void
    {
        $this->locked(dirname($this->file($key)), fn () => AtomicFile::write($this->file($key), $expires . "\n" . $entry));

        $this->sometimesPrune();
    }

    public function replace(string $key, ?string $expected, string $entry, ?int $expires): bool
    {
        $replaced = $this->locked(dirname($this->file($key)), function () use ($key, $expected, $entry, $expires): bool {
            if ($this->get($key) !== $expected) {
                return false;
            }
            AtomicFile::write($this->file($key), $expires . "\n" . $entry);

            return true;
        });
        $this->sometimesPrune();

        return $replaced;
    }

    public function forget(string $key, ?string $expected = null): bool
    {
        if (!is_file($this->file($key))) {
            return false;
        }

        return $this->locked(dirname($this->file($key)), fn (): bool => ($expected === null || $this->get($key) === $expected) && @unlink($this->file($key)));
    }

    public function flush(): void
    {
        foreach ($this->files() as $file) {
            @unlink($file);
        }
    }

    /** Delete the entries that expired. */
    public function prune(?int $now = null): int
    {
        $now ??= time();
        $deleted = 0;
        foreach ($this->files() as $file) {
            if (self::expired($file, $now)) {
                // Looked at again with the lock: another process may have just replaced it.
                $deleted += $this->locked(dirname($file), static fn (): bool => self::expired($file, $now) && @unlink($file)) ? 1 : 0;
            }
        }

        return $deleted;
    }

    /** About once in $pruneEvery writes (0: never), delete what expired. */
    private function sometimesPrune(): void
    {
        if ($this->pruneEvery > 0 && random_int(1, $this->pruneEvery) === 1) {
            $this->prune();
        }
    }

    private static function expired(string $file, int $now): bool
    {
        $handle = @fopen($file, 'r');
        if ($handle === false) {
            return false;
        }
        $expires = trim((string) fgets($handle, 32));
        fclose($handle);

        return $expires !== '' && (int) $expires <= $now;
    }

    /** @return list<string> */
    private function files(): array
    {
        return array_values(array_filter(
            glob($this->directory . '/??/*') ?: [],
            static fn (string $file): bool => basename($file) !== 'lock'
        ));
    }

    private function file(string $key): string
    {
        $hash = sha1($key);

        return $this->directory . '/' . substr($hash, 0, 2) . '/' . $hash;
    }

    /**
     * @template T
     * @param \Closure(): T $change
     * @return T
     */
    private function locked(string $dir, \Closure $change): mixed
    {
        AtomicFile::makeRoot($this->directory);
        AtomicFile::makeDirectory($dir);
        $new  = !is_file($dir . '/lock');
        $lock = @fopen($dir . '/lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException("Cache directory cannot be written: {$dir}");
        }
        if ($new) {
            @chmod($dir . '/lock', (int) @fileperms($dir) & 0666); // the CLI and the web server may be different users
        }
        try {
            return $change();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
