<?php

namespace Luany\Framework\Storage;

use Luany\Core\Http\FileResponse;
use Luany\Core\Http\Response;
use Luany\Framework\Exceptions\HttpException;
use Luany\Framework\Validation\Validator;

/**
 * A place that keeps files: a directory, an S3 bucket.
 *
 *   storage()->put('reports/2026.csv', $csv);
 *   $path = storage()->putUpload('avatars', $request->file('avatar'));
 *   return storage()->download($path, 'photo.jpg');
 *
 * Paths are relative and use "/". One that leaves the disk ("../") is refused.
 */
abstract class Disk
{
    // ── What each kind of disk does ───────────────────────────────────────────

    /** @param resource $stream */
    abstract protected function write(string $path, $stream): void;

    /**
     * @return resource|null null: there is no such file
     */
    abstract protected function read(string $path);

    /** @return array{size: int, modified: int}|null null: there is no such file */
    abstract protected function info(string $path): ?array;

    abstract protected function remove(string $path): void;

    abstract protected function duplicate(string $from, string $to): void;

    /** @return list<string> */
    abstract protected function list(string $directory, bool $recursive): array;

    /** The address anyone can open, for disks that are public. */
    abstract public function url(string $path): string;

    /**
     * An address for a private file, that stops working after some seconds.
     *
     * @param string|null $download the name to save it with; null: the browser shows it when it can
     */
    abstract public function temporaryUrl(string $path, int $seconds, ?string $download = null): string;

    // ── Writing ───────────────────────────────────────────────────────────────

    /** @param string|resource $contents */
    public function put(string $path, mixed $contents): void
    {
        $path = self::path($path);
        if (is_resource($contents)) {
            $this->write($path, $contents);

            return;
        }
        $stream = self::temporary();
        try {
            // Above 2 MB it is a file: a full disk must not cut what is stored.
            if (@fwrite($stream, $contents) !== strlen($contents) || !fflush($stream)) {
                throw new StorageException("File [{$path}] cannot be written: the temporary directory is full.");
            }
            rewind($stream);
            $this->write($path, $stream);
        } finally {
            fclose($stream);
        }
    }

    /**
     * Store an uploaded file (an entry of $request->files()) and return its path.
     *
     * It gets a random name, with the extension of what it really contains. The
     * name the visitor gave is never used: keep $upload['name'] in the database to
     * show it. Validate the file first (file, image, mimes and max rules).
     *
     * @param array<string, mixed>|null $upload
     * @param string|null $name a name of your own, instead of the random one
     */
    public function putUpload(string $directory, ?array $upload, ?string $name = null): string
    {
        $file = $upload['tmp_name'] ?? null;
        if (!is_string($file) || ($upload['error'] ?? null) !== UPLOAD_ERR_OK || !Validator::isUploadedFile($file)) {
            throw new StorageException('There is no uploaded file to store. Validate it first: [\'avatar\' => \'required|image|max:2048\'].');
        }
        $path   = self::path(trim($directory, '/') . '/' . ($name ?? bin2hex(random_bytes(20)) . '.' . FileType::extensionOf($file)));
        $stream = fopen($file, 'rb');
        if ($stream === false) {
            throw new StorageException('The uploaded file cannot be read.');
        }
        try {
            $this->write($path, $stream);
        } finally {
            fclose($stream);
        }

        return $path;
    }

    /** Delete files. One that does not exist is not an error. */
    public function delete(string ...$paths): void
    {
        foreach ($paths as $path) {
            $this->remove(self::path($path));
        }
    }

    public function copy(string $from, string $to): void
    {
        $this->duplicate(self::path($from), self::path($to));
    }

    public function move(string $from, string $to): void
    {
        [$from, $to] = [self::path($from), self::path($to)];
        if ($from !== $to) {
            $this->duplicate($from, $to);
            $this->remove($from);
        }
    }

    // ── Reading ───────────────────────────────────────────────────────────────

    /** @throws FileNotFound */
    public function get(string $path): string
    {
        $stream   = $this->stream($path);
        $contents = stream_get_contents($stream);
        fclose($stream);

        return $contents === false ? throw new StorageException("File [{$path}] cannot be read.") : $contents;
    }

    /**
     * For files that may not fit in memory.
     *
     * @return resource
     * @throws FileNotFound
     * @throws \InvalidArgumentException the path leaves the disk
     */
    public function stream(string $path)
    {
        return $this->read(self::path($path)) ?? throw new FileNotFound($path);
    }

    public function exists(string $path): bool
    {
        return $this->info(self::path($path)) !== null;
    }

    /** In bytes. */
    public function size(string $path): int
    {
        return ($this->info(self::path($path)) ?? throw new FileNotFound($path))['size'];
    }

    /** Unix time. */
    public function lastModified(string $path): int
    {
        return ($this->info(self::path($path)) ?? throw new FileNotFound($path))['modified'];
    }

    /**
     * Paths of the files in a directory, in alphabetical order.
     *
     * @return list<string>
     */
    public function files(string $directory = '', bool $recursive = false): array
    {
        $files = $this->list(trim($directory, '/') === '' ? '' : self::path($directory), $recursive);
        sort($files, SORT_STRING);

        return $files;
    }

    // ── Sending to the visitor ────────────────────────────────────────────────

    /**
     * The file as a response, sent in pieces: the browser shows images, video,
     * audio, PDF and plain text, and saves the rest. 404 if it does not exist.
     *
     * Check that this visitor may see it first.
     *
     * @param array<string, string> $headers
     */
    public function response(string $path, array $headers = []): FileResponse
    {
        $type = FileType::ofName($path);
        $headers += ['Content-Type' => $type, 'Cache-Control' => 'private, max-age=0, must-revalidate'];
        if (!FileType::canBeShown($type)) {
            $headers += ['Content-Disposition' => Response::disposition('attachment', basename($path))];
        }
        if (str_starts_with($type, 'image/svg')) {
            $headers += ['Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; sandbox"]; // no scripts
        }

        return Response::file($this->found($path), $headers);
    }

    /**
     * The file for the browser to save.
     *
     * @param string|null $name the name to save it with
     */
    public function download(string $path, ?string $name = null): FileResponse
    {
        return Response::download($this->found($path), $name ?? basename($path), [
            'Content-Type'  => FileType::ofName($path),
            'Cache-Control' => 'private, max-age=0, must-revalidate',
        ]);
    }

    /** @return resource */
    private function found(string $path)
    {
        try {
            return $this->stream($path);
        } catch (FileNotFound | \InvalidArgumentException) {
            throw new HttpException(404, 'Not Found');
        }
    }

    // ── Help for each kind of disk ────────────────────────────────────────────

    /**
     * A clean relative path.
     *
     * @throws \InvalidArgumentException it leaves the disk, or is not a path
     */
    final protected static function path(string $path): string
    {
        $parts = array_filter(explode('/', $path), static fn (string $part): bool => $part !== '' && $part !== '.');
        // "\" is a separator on Windows, and ":" leaves the disk there (C:, streams).
        if ($parts === [] || in_array('..', $parts, true) || preg_match('/[\x00-\x1F\x7F\\\\:]/', $path) === 1) {
            throw new \InvalidArgumentException('Invalid storage path [' . addcslashes($path, "\0..\37\177") . '].');
        }

        return implode('/', $parts);
    }

    /** @return resource in memory while it is small, then in a temporary file */
    final protected static function temporary()
    {
        $stream = fopen('php://temp', 'w+b');

        return $stream === false ? throw new StorageException('A temporary file cannot be created.') : $stream;
    }
}
