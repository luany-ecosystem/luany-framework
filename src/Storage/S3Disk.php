<?php

namespace Luany\Framework\Storage;

use Luany\Core\Http\Response;

/**
 * Files in a bucket of Amazon S3 or a compatible service (Cloudflare R2, MinIO,
 * DigitalOcean Spaces, Backblaze B2). It speaks the S3 protocol itself: no SDK.
 *
 * Needs the curl and simplexml extensions. Files up to 5 GB.
 */
final class S3Disk extends Disk
{
    private const EMPTY = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

    private readonly string $endpoint;

    /**
     * @param string $endpoint  empty: Amazon; else https://… of the service
     * @param bool   $pathStyle the bucket goes in the path instead of the host name (MinIO)
     * @param string $prefix    keep everything under this directory of the bucket
     * @param string $url       where a public bucket, or its CDN, is served
     */
    public function __construct(
        private readonly string $bucket,
        private readonly string $region,
        private readonly string $key,
        #[\SensitiveParameter] private readonly string $secret,
        string $endpoint = '',
        private readonly bool $pathStyle = false,
        private readonly string $prefix = '',
        private readonly string $url = '',
        private readonly int $timeout = 300,
    ) {
        if ($bucket === '' || $key === '' || $secret === '') {
            throw new \InvalidArgumentException('The S3 disk needs a bucket, a key and a secret (S3_BUCKET, S3_KEY and S3_SECRET).');
        }
        if (!function_exists('curl_init') || !function_exists('simplexml_load_string')) {
            throw new StorageException('The S3 disk needs the curl and simplexml extensions.');
        }
        $this->endpoint = rtrim($endpoint === '' ? "https://s3.{$region}.amazonaws.com" : $endpoint, '/');
    }

    public function url(string $path): string
    {
        $key = self::encode(self::path($path));

        return $this->url !== '' ? rtrim($this->url, '/') . '/' . $key : $this->address($this->key(self::path($path)));
    }

    public function temporaryUrl(string $path, int $seconds, ?string $download = null): string
    {
        if ($seconds < 1 || $seconds > 604800) {
            throw new \InvalidArgumentException('S3 addresses last between 1 second and 7 days.');
        }
        $path  = self::path($path);
        $now   = time();
        $query = [
            'X-Amz-Algorithm'     => 'AWS4-HMAC-SHA256',
            'X-Amz-Credential'    => $this->key . '/' . $this->scope($now),
            'X-Amz-Date'          => gmdate('Ymd\THis\Z', $now),
            'X-Amz-Expires'       => (string) $seconds,
            'X-Amz-SignedHeaders' => 'host',
        ];
        $type = FileType::ofName($path);
        if ($download !== null || !FileType::canBeShown($type)) {
            $query['response-content-disposition'] = Response::disposition('attachment', $download ?? basename($path));
        }
        $address = $this->address($this->key($path));
        $query['X-Amz-Signature'] = $this->signature('GET', $address, $query, ['host' => self::host($address)], 'UNSIGNED-PAYLOAD', $now);

        return $address . '?' . self::query($query);
    }

    protected function write(string $path, $stream): void
    {
        // The size and the hash go before the contents: read it twice, from a copy if it cannot go back.
        if (!stream_get_meta_data($stream)['seekable']) {
            $copy = self::temporary();
            // Piece by piece, to know that every one was written.
            while (!feof($stream)) {
                $piece = fread($stream, 1048576);
                if ($piece === false || @fwrite($copy, $piece) !== strlen($piece)) {
                    throw new StorageException("File [{$path}] cannot be written: it could not be read, or the temporary directory is full.");
                }
            }
            if (!fflush($copy)) {
                throw new StorageException("File [{$path}] cannot be written: the temporary directory is full.");
            }
            rewind($copy);
            $stream = $copy;
        }
        $start = (int) ftell($stream);
        $hash  = hash_init('sha256');
        $size  = hash_update_stream($hash, $stream);
        fseek($stream, $start);

        $this->send('PUT', $path, headers: ['content-type' => FileType::ofName($path)], body: $stream, size: $size, hash: hash_final($hash));
    }

    protected function read(string $path)
    {
        $target = self::temporary();
        if ($this->send('GET', $path, into: $target)['status'] === 404) {
            return null;
        }
        rewind($target);

        return $target;
    }

    protected function info(string $path): ?array
    {
        $answer = $this->send('HEAD', $path);

        return $answer['status'] === 404 ? null : [
            'size'     => (int) ($answer['headers']['content-length'] ?? 0),
            'modified' => (int) strtotime($answer['headers']['last-modified'] ?? ''),
        ];
    }

    protected function remove(string $path): void
    {
        $this->send('DELETE', $path);
    }

    protected function duplicate(string $from, string $to): void
    {
        $answer = $this->send('PUT', $to, headers: ['x-amz-copy-source' => '/' . $this->bucket . '/' . self::encode($this->key($from))]);
        if ($answer['status'] === 404) {
            throw new FileNotFound($from);
        }
        // A copy that fails half-way answers 200 with an error inside.
        if (str_contains($answer['body'], '<Error>')) {
            throw self::failure($answer, "[{$from}] cannot be copied");
        }
    }

    protected function list(string $directory, bool $recursive): array
    {
        $base   = $this->prefix === '' ? '' : trim($this->prefix, '/') . '/';
        $prefix = $base . ($directory === '' ? '' : $directory . '/');
        $files  = [];
        $next   = null;
        do {
            $query = ['list-type' => '2', 'encoding-type' => 'url', 'prefix' => $prefix]
                + ($recursive ? [] : ['delimiter' => '/'])
                + ($next === null ? [] : ['continuation-token' => $next]);
            $answer = $this->send('GET', null, $query);
            $xml    = $answer['status'] === 200 ? @simplexml_load_string($answer['body'], options: LIBXML_NONET) : false;
            if ($xml === false) {
                throw self::failure($answer, "the bucket [{$this->bucket}] cannot be listed");
            }
            foreach ($xml->Contents as $object) {
                $key = urldecode((string) $object->Key);
                if (!str_ends_with($key, '/')) {
                    $files[] = substr($key, strlen($base));
                }
            }
            $next = (string) $xml->IsTruncated === 'true' ? (string) $xml->NextContinuationToken : null;
        } while ($next !== null);

        return $files;
    }

    // ── The protocol ──────────────────────────────────────────────────────────

    /**
     * @param string|null           $path null: the bucket itself
     * @param array<string, string> $query
     * @param array<string, string> $headers names in lower case
     * @param resource|null         $body
     * @param resource|null         $into where the contents go
     * @return array{status: int, headers: array<string, string>, body: string} 2xx or 404
     */
    private function send(string $method, ?string $path, array $query = [], array $headers = [], $body = null, int $size = 0, string $hash = self::EMPTY, $into = null): array
    {
        $now      = time();
        $address  = $this->address($path === null ? '' : $this->key($path));
        $headers += ['host' => self::host($address), 'x-amz-content-sha256' => $hash, 'x-amz-date' => gmdate('Ymd\THis\Z', $now)];
        ksort($headers);
        $headers['authorization'] = 'AWS4-HMAC-SHA256 Credential=' . $this->key . '/' . $this->scope($now)
            . ', SignedHeaders=' . implode(';', array_keys($headers))
            . ', Signature=' . $this->signature($method, $address, $query, $headers, $hash, $now);

        $received = [];
        $text     = '';
        $status   = 0;
        $curl     = curl_init($address . ($query === [] ? '' : '?' . self::query($query)));
        if ($curl === false) {
            throw new StorageException("The address of the S3 disk is not valid: {$address}");
        }
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST   => $method,
            CURLOPT_NOBODY          => $method === 'HEAD',
            CURLOPT_PROTOCOLS       => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION  => false,
            CURLOPT_CONNECTTIMEOUT  => 10,
            CURLOPT_TIMEOUT         => $this->timeout,
            CURLOPT_HTTPHEADER      => [...array_map(static fn (string $n, string $v): string => "{$n}: {$v}", array_keys($headers), $headers), 'Expect:'],
            CURLOPT_HEADERFUNCTION  => static function ($curl, string $line) use (&$received, &$status): int {
                if (preg_match('~^HTTP/\S+ (\d+)~', $line, $m) === 1) {
                    [$status, $received] = [(int) $m[1], []];
                } elseif (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $received[strtolower(trim($name))] = trim($value);
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION   => static function ($curl, string $data) use (&$text, &$status, $into): int {
                if ($into !== null && $status === 200) {
                    return (int) fwrite($into, $data);
                }
                $text .= $data;

                return strlen($data);
            },
        ]);
        if ($method === 'PUT') {
            curl_setopt_array($curl, [CURLOPT_UPLOAD => true, CURLOPT_INFILESIZE => $size]);
            curl_setopt($curl, CURLOPT_READFUNCTION, static fn ($curl, $file, int $length): string => $body === null ? '' : (string) fread($body, $length));
        }

        $done  = curl_exec($curl);
        $error = curl_error($curl);
        curl_close($curl);
        if ($done === false) {
            throw new StorageException("The S3 disk did not answer: {$error}");
        }

        $answer = ['status' => $status, 'headers' => $received, 'body' => $text];
        // 404 also means that the bucket does not exist, which is a mistake in the settings.
        if (($status < 200 || $status > 299) && ($status !== 404 || str_contains($text, 'NoSuchBucket'))) {
            throw self::failure($answer, $path === null ? "the bucket [{$this->bucket}] cannot be used" : "{$method} of [{$path}] failed");
        }

        return $answer;
    }

    /** @param array{status: int, headers: array<string, string>, body: string} $answer */
    private static function failure(array $answer, string $what): StorageException
    {
        preg_match('~<Code>([^<]*)</Code>~', $answer['body'], $code);
        preg_match('~<Message>([^<]*)</Message>~', $answer['body'], $message);

        return new StorageException("S3: {$what}. " . trim("{$answer['status']} " . ($code[1] ?? '') . ' ' . html_entity_decode($message[1] ?? '')));
    }

    /**
     * AWS Signature Version 4.
     *
     * @param array<string, string> $query
     * @param array<string, string> $headers
     */
    private function signature(string $method, string $address, array $query, array $headers, string $hash, int $now): string
    {
        ksort($headers);
        $lines = '';
        foreach ($headers as $name => $value) {
            $lines .= $name . ':' . trim((string) preg_replace('/\s+/', ' ', $value)) . "\n";
        }
        $request = implode("\n", [
            $method,
            (string) parse_url($address, PHP_URL_PATH) ?: '/',
            self::query($query),
            $lines,
            implode(';', array_keys($headers)),
            $hash,
        ]);
        $text = implode("\n", ['AWS4-HMAC-SHA256', gmdate('Ymd\THis\Z', $now), $this->scope($now), hash('sha256', $request)]);

        $key = 'AWS4' . $this->secret;
        foreach (explode('/', $this->scope($now)) as $part) {
            $key = hash_hmac('sha256', $part, $key, true);
        }

        return hash_hmac('sha256', $text, $key);
    }

    private function scope(int $now): string
    {
        return gmdate('Ymd', $now) . "/{$this->region}/s3/aws4_request";
    }

    private function key(string $path): string
    {
        return ltrim(trim($this->prefix, '/') . '/' . $path, '/');
    }

    private function address(string $key): string
    {
        $base = $this->pathStyle
            ? $this->endpoint . '/' . $this->bucket
            : (string) preg_replace('~^(https?://)~', '$1' . $this->bucket . '.', $this->endpoint);

        return $base . '/' . self::encode($key);
    }

    private static function host(string $address): string
    {
        $port = parse_url($address, PHP_URL_PORT);

        return parse_url($address, PHP_URL_HOST) . (is_int($port) ? ":{$port}" : '');
    }

    private static function encode(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    /** @param array<string, string> $query */
    private static function query(array $query): string
    {
        ksort($query, SORT_STRING);

        return http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }
}
