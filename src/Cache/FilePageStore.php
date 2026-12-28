<?php

namespace Luany\Framework\Cache;

/**
 * Pages and tag versions in files, shared by every process of the app (php-fpm
 * workers, FrankenPHP threads, CLI commands, queue workers).
 *
 *   {dir}/epoch            a token every page depends on; a new one forgets them all
 *   {dir}/tags/ab/{sha1}   the current version of one tag (a random token)
 *   {dir}/pages/ab/{sha1}  one stored page: status, headers, body, the tag versions it saw
 *
 * A version is a random token, never a counter, so a page can only match the
 * versions it saw itself. Every write is atomic (temporary file + rename).
 *
 * A long-lived process (worker mode) also keeps recently used pages in memory;
 * their tag versions are still checked against the files on every hit.
 */
final class FilePageStore
{
    /** Versions of tags that have never been invalidated. */
    public const INITIAL = '0';

    private const MEMORY_PAGES = 256;

    /** @var array<string, array<string, mixed>> key → page, most recently used last */
    private array $memory = [];

    public function __construct(
        private readonly string $directory,
        private readonly int $maxBytes = 256 * 1024 * 1024,
        private readonly int $pruneEvery = 200,
    ) {}

    public function directory(): string
    {
        return $this->directory;
    }

    /** The current epoch: created on first use, so a fresh directory starts with a new one. */
    public function epoch(): string
    {
        $file = $this->directory . '/epoch';
        $epoch = @file_get_contents($file);
        if (is_string($epoch) && $epoch !== '') {
            return $epoch;
        }

        $epoch = self::token();
        $this->write($file, $epoch);

        // Another process may have created it first: keep whichever is on disk.
        $onDisk = @file_get_contents($file);
        return is_string($onDisk) && $onDisk !== '' ? $onDisk : $epoch;
    }

    /** Forget every stored page at once. */
    public function newEpoch(): void
    {
        $this->write($this->directory . '/epoch', self::token());
        $this->memory = [];
    }

    /**
     * @param array<int, string> $tags
     * @return array<string, string> tag → current version
     */
    public function versions(array $tags): array
    {
        $versions = [];
        foreach ($tags as $tag) {
            $version = @file_get_contents($this->tagFile($tag));
            $versions[$tag] = is_string($version) && $version !== '' ? $version : self::INITIAL;
        }

        return $versions;
    }

    /** @param array<int, string> $tags */
    public function bump(array $tags): void
    {
        foreach (array_unique($tags) as $tag) {
            $this->write($this->tagFile($tag), self::token());
        }
    }

    /**
     * @return array{status: int, headers: array<string, string>, body: string, csrf: ?string, expires: int, epoch: string, versions: array<string, string>}|null
     */
    public function get(string $key): ?array
    {
        $page = $this->memory[$key] ?? null;
        if ($page === null) {
            $raw = @file_get_contents($this->pageFile($key));
            if (!is_string($raw)) {
                return null;
            }
            $page = @unserialize($raw, ['allowed_classes' => false]);
            if (!self::isPage($page)) {
                return null;
            }
        }

        unset($this->memory[$key]);
        $this->memory[$key] = $page;
        if (count($this->memory) > self::MEMORY_PAGES) {
            unset($this->memory[array_key_first($this->memory)]);
        }

        return $page;
    }

    /**
     * @param array{status: int, headers: array<string, string>, body: string, csrf: ?string, expires: int, epoch: string, versions: array<string, string>} $page
     */
    public function put(string $key, array $page): void
    {
        $this->write($this->pageFile($key), serialize($page));
        unset($this->memory[$key]);

        // About once in $pruneEvery writes (0: never), drop expired pages and keep the directory under its limit.
        if ($this->pruneEvery > 0 && random_int(1, $this->pruneEvery) === 1) {
            $this->prune();
        }
    }

    public function forget(string $key): void
    {
        @unlink($this->pageFile($key));
        unset($this->memory[$key]);
    }

    /**
     * Delete expired pages; when the pages still take more than the limit,
     * delete the oldest until they fit.
     *
     * @return int pages deleted
     */
    public function prune(?int $now = null): int
    {
        $now ??= time();
        $deleted = 0;
        $kept = [];
        $bytes = 0;

        foreach (glob($this->directory . '/pages/*/*') ?: [] as $file) {
            $size = (int) @filesize($file);
            $page = @unserialize((string) @file_get_contents($file), ['allowed_classes' => false]);
            if (!self::isPage($page) || $page['expires'] <= $now) {
                $deleted += @unlink($file) ? 1 : 0;
                continue;
            }
            $kept[] = [$file, (int) @filemtime($file), $size];
            $bytes += $size;
        }

        if ($bytes > $this->maxBytes) {
            usort($kept, static fn (array $a, array $b): int => $a[1] <=> $b[1]);
            foreach ($kept as [$file, , $size]) {
                if ($bytes <= $this->maxBytes) {
                    break;
                }
                $deleted += @unlink($file) ? 1 : 0;
                $bytes -= $size;
            }
        }

        $this->memory = [];
        return $deleted;
    }

    private function tagFile(string $tag): string
    {
        $hash = sha1($tag);
        return $this->directory . '/tags/' . substr($hash, 0, 2) . '/' . $hash;
    }

    private function pageFile(string $key): string
    {
        $hash = sha1($key);
        return $this->directory . '/pages/' . substr($hash, 0, 2) . '/' . $hash;
    }

    private function write(string $file, string $content): void
    {
        $dir = dirname($file);
        self::makeDirectory($dir);

        $tmp = $file . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (@file_put_contents($tmp, $content) === false || !@rename($tmp, $file)) {
            @unlink($tmp);
            throw new \RuntimeException("Page cache file could not be written: {$file}");
        }
    }

    /**
     * With the permissions and group of the directory above, whatever the
     * umask: `luany migrate` run by the deploy user must not leave a directory
     * the web server cannot write to.
     */
    private static function makeDirectory(string $dir): void
    {
        if (is_dir($dir)) {
            return;
        }
        $parent = dirname($dir);
        if ($parent !== $dir) {
            self::makeDirectory($parent);
        }
        if (@mkdir($dir, 0775)) {
            @chgrp($dir, (int) @filegroup($parent));
            @chmod($dir, ((int) @fileperms($parent) & 07777) | 0700);
        } elseif (!is_dir($dir)) {
            throw new \RuntimeException("Page cache directory could not be created: {$dir}");
        }
    }

    private static function token(): string
    {
        return bin2hex(random_bytes(8));
    }

    private static function isPage(mixed $page): bool
    {
        return is_array($page)
            && is_int($page['status'] ?? null)
            && is_array($page['headers'] ?? null)
            && is_string($page['body'] ?? null)
            && array_key_exists('csrf', $page) // stored before 1.18: another placeholder
            && is_int($page['expires'] ?? null)
            && is_string($page['epoch'] ?? null)
            && is_array($page['versions'] ?? null);
    }
}
