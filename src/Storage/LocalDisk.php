<?php

namespace Luany\Framework\Storage;

use Luany\Framework\Cache\AtomicFile;

/** Files in a directory of the server. */
final class LocalDisk extends Disk
{
    private readonly string $root;

    /**
     * @param string|null $url where the files are public; null: the disk is private
     * @param (\Closure(string, int, ?string): string)|null $temporaryUrl
     */
    public function __construct(
        string $root,
        private readonly ?string $url = null,
        private readonly ?\Closure $temporaryUrl = null,
    ) {
        $this->root = rtrim($root, '/\\');
    }

    public function url(string $path): string
    {
        if ($this->url === null) {
            throw new \LogicException('This disk is private: use temporaryUrl(), or response() in a route that checks who is asking.');
        }

        return rtrim($this->url, '/') . '/' . implode('/', array_map('rawurlencode', explode('/', self::path($path))));
    }

    public function temporaryUrl(string $path, int $seconds, ?string $download = null): string
    {
        if ($this->temporaryUrl === null) {
            throw new \LogicException('This disk has no temporary URLs.');
        }

        return ($this->temporaryUrl)(self::path($path), $seconds, $download);
    }

    protected function write(string $path, $stream): void
    {
        $file = $this->file($path);
        AtomicFile::makeRoot($this->root);
        AtomicFile::makeDirectory(dirname($file));

        // Whole or not at all: a reader never sees half a file.
        $temporary = dirname($file) . '/.' . bin2hex(random_bytes(8)) . '.tmp';
        $target    = @fopen($temporary, 'xb');
        $copied    = $target !== false && @stream_copy_to_stream($stream, $target) !== false;
        $copied    = $target !== false && fclose($target) && $copied; // a full disk may only show here
        if (!$copied || !@rename($temporary, $file)) {
            @unlink($temporary);
            throw new StorageException("File [{$path}] cannot be written.");
        }
    }

    protected function read(string $path)
    {
        $file = $this->file($path);
        if (!is_file($file)) {
            return null;
        }

        return @fopen($file, 'rb') ?: throw new StorageException("File [{$path}] cannot be read.");
    }

    protected function info(string $path): ?array
    {
        $file = $this->file($path);
        clearstatcache(true, $file);

        return is_file($file) ? ['size' => (int) filesize($file), 'modified' => (int) filemtime($file)] : null;
    }

    protected function remove(string $path): void
    {
        $file = $this->file($path);
        if (is_file($file) && !@unlink($file) && is_file($file)) {
            throw new StorageException("File [{$path}] cannot be deleted.");
        }
    }

    protected function duplicate(string $from, string $to): void
    {
        $stream = $this->read($from) ?? throw new FileNotFound($from);
        $this->write($to, $stream);
        fclose($stream);
    }

    protected function list(string $directory, bool $recursive): array
    {
        $files = [];
        foreach (@scandir($this->file($directory)) ?: [] as $name) {
            $path = ltrim($directory . '/' . $name, '/');
            if ($name[0] === '.') {
                continue; // ".", "..", .gitignore, a file being written
            }
            if (is_file($this->file($path))) {
                $files[] = $path;
            } elseif ($recursive && !is_link($this->file($path))) {
                array_push($files, ...$this->list($path, true));
            }
        }

        return $files;
    }

    private function file(string $path): string
    {
        return $path === '' ? $this->root : $this->root . '/' . $path;
    }
}
