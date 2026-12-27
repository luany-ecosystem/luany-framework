<?php

namespace Luany\Framework\Support;

/**
 * ArrayCache
 *
 * Reads and writes the PHP-array cache files written by `luany optimize`
 * (storage/cache/env.php, storage/cache/config.php). A cached file is plain
 * `<?php return [...];`, so opcache keeps it in shared memory and loading it
 * costs microseconds.
 */
final class ArrayCache
{
    /**
     * The array stored in $file, or null when it is missing or not an array.
     *
     * @return array<mixed>|null
     */
    public static function read(string $file): ?array
    {
        if (!is_file($file)) {
            return null;
        }
        $data = require $file;

        return is_array($data) ? $data : null;
    }

    /**
     * Whether $file is at least as recent as every one of $sources (missing
     * sources are ignored).
     *
     * @param list<string> $sources
     */
    public static function isFresh(string $file, array $sources): bool
    {
        $built = @filemtime($file);
        if ($built === false) {
            return false;
        }
        foreach ($sources as $source) {
            $changed = @filemtime($source);
            if ($changed !== false && $changed > $built) {
                return false;
            }
        }

        return true;
    }

    /**
     * Write $data atomically (temporary file + rename) with the given mode.
     *
     * @param array<mixed> $data
     * @throws \InvalidArgumentException a value cannot be cached (object, closure, resource)
     * @throws \RuntimeException         the file cannot be written
     */
    public static function write(string $file, array $data, int $mode = 0644): void
    {
        self::assertExportable($data, '');

        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create the directory {$dir}.");
        }

        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $php = "<?php\n\n// Written by `luany optimize`. Run `luany optimize:clear` to remove it.\n\nreturn " . var_export($data, true) . ";\n";
        if (@file_put_contents($tmp, $php, LOCK_EX) === false) {
            throw new \RuntimeException("Cannot write {$tmp}.");
        }
        @chmod($tmp, $mode);
        if (!@rename($tmp, $file)) {
            @unlink($tmp);
            throw new \RuntimeException("Cannot move the cache into place at {$file}.");
        }
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($file, true);
        }
    }

    /**
     * @param array<mixed> $data
     */
    private static function assertExportable(array $data, string $prefix): void
    {
        foreach ($data as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix . '.' . $key;
            if (is_array($value)) {
                self::assertExportable($value, $path);
            } elseif (!is_scalar($value) && $value !== null) {
                throw new \InvalidArgumentException(sprintf(
                    '[%s] holds a %s, which cannot be cached. Keep config values to strings, numbers, booleans, null and arrays.',
                    $path,
                    get_debug_type($value)
                ));
            }
        }
    }
}
