<?php

namespace Luany\Framework\Cache;

/**
 * Files other processes may be reading: written whole or not at all.
 *
 * @internal
 */
final class AtomicFile
{
    public static function write(string $file, string $content): void
    {
        self::makeDirectory(dirname($file));

        $tmp = $file . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (@file_put_contents($tmp, $content) !== strlen($content) || !@rename($tmp, $file)) {
            @unlink($tmp);
            throw new \RuntimeException("Cache file could not be written: {$file}");
        }
    }

    /**
     * The files a cache wrote in $directory/{two characters}/, temporary ones left
     * behind included. The directory comes from the settings and may hold files of
     * someone else, which a cache must never delete.
     *
     * @return list<string>
     */
    public static function in(string $directory): array
    {
        return array_values(array_filter(
            glob($directory . '/??/*') ?: [],
            static fn (string $file): bool => preg_match('/^[0-9a-f]{40}(\.[0-9a-f]{12}\.tmp)?$/', basename($file)) === 1
                && str_starts_with(basename($file), basename(dirname($file))) && is_file($file)
        ));
    }

    /** The root of a cache: what it holds does not belong in the project's git repository. */
    public static function makeRoot(string $dir): void
    {
        if (!is_dir($dir)) {
            self::makeDirectory($dir);
            @file_put_contents($dir . '/.gitignore', "*\n");
        }
    }

    /**
     * With the permissions and group of the directory above, whatever the
     * umask: `luany migrate` run by the deploy user must not leave a directory
     * the web server cannot write to.
     */
    public static function makeDirectory(string $dir): void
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
            throw new \RuntimeException("Cache directory could not be created: {$dir}");
        }
    }
}
