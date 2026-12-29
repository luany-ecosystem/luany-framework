<?php

namespace Luany\Framework\Tests\Storage;

use Luany\Framework\Storage\Disk;
use Luany\Framework\Storage\FileNotFound;
use Luany\Framework\Storage\LocalDisk;
use Luany\Framework\Storage\S3Disk;
use Luany\Framework\Storage\StorageException;
use Luany\Framework\Validation\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The same tests for every kind of disk. S3 needs a server:
 * LUANY_S3_ENDPOINT, LUANY_S3_KEY and LUANY_S3_SECRET (MinIO in CI).
 */
final class DiskTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/luany_disk_' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        Validator::setUploadedFileVerifier(null);
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    /** @return array<string, array{string}> */
    public static function disks(): array
    {
        return ['local' => ['local'], 's3' => ['s3']];
    }

    private function disk(string $kind): Disk
    {
        if ($kind === 'local') {
            return new LocalDisk($this->root);
        }
        $endpoint = (string) getenv('LUANY_S3_ENDPOINT');
        if ($endpoint === '') {
            $this->markTestSkipped('LUANY_S3_ENDPOINT is not set.');
        }
        $key    = (string) getenv('LUANY_S3_KEY');
        $secret = (string) getenv('LUANY_S3_SECRET');
        // The bucket is made with the same signed request.
        $bucket = new S3Disk('luany-tests', 'us-east-1', $key, $secret, $endpoint, true);
        try {
            (new \ReflectionMethod($bucket, 'send'))->invoke($bucket, 'PUT', null);
        } catch (StorageException $e) {
            $this->assertStringContainsString('BucketAlreadyOwnedByYou', $e->getMessage());
        }

        return new S3Disk('luany-tests', 'us-east-1', $key, $secret, $endpoint, true, prefix: basename($this->root));
    }

    #[DataProvider('disks')]
    public function test_files_are_written_read_and_deleted(string $kind): void
    {
        $disk  = $this->disk($kind);
        $paths = ['a.txt', 'dir/b c+d&e=f%20.txt', 'dir/sub/São Tomé (1).txt', "it's ~*!.txt"];
        foreach ($paths as $path) {
            $this->assertFalse($disk->exists($path));
            $disk->put($path, "contents of {$path}\0\n");
            $this->assertSame("contents of {$path}\0\n", $disk->get($path), $path);
            $this->assertSame(strlen("contents of {$path}\0\n"), $disk->size($path));
            $this->assertEqualsWithDelta(time(), $disk->lastModified($path), 5);
        }
        $disk->put('a.txt', 'new');
        $this->assertSame('new', $disk->get('/a.txt'), 'replaced; a leading / is the same path');
        $disk->put('empty', '');
        $this->assertSame('', $disk->get('empty'));
        $this->assertSame(0, $disk->size('empty'));
        $disk->delete('empty', 'missing');

        $this->assertSame(['a.txt', "it's ~*!.txt"], $disk->files());
        $this->assertSame(['dir/b c+d&e=f%20.txt'], $disk->files('dir'));
        $expected = $paths;
        sort($expected, SORT_STRING);
        $this->assertSame($expected, $disk->files(recursive: true));
        $this->assertSame([], $disk->files('nothing'));

        $disk->copy('dir/sub/São Tomé (1).txt', 'copy ã.txt');
        $disk->move('a.txt', 'moved/a.txt');
        $this->assertSame("contents of dir/sub/São Tomé (1).txt\0\n", $disk->get('copy ã.txt'));
        $this->assertSame('new', $disk->get('moved/a.txt'));
        $this->assertFalse($disk->exists('a.txt'));
        $disk->move('moved/a.txt', 'moved//a.txt');
        $this->assertSame('new', $disk->get('moved/a.txt'), 'moving a file to where it is keeps it');

        $disk->delete(...$disk->files(recursive: true));
        $this->assertSame([], $disk->files(recursive: true));
    }

    #[DataProvider('disks')]
    public function test_what_does_not_exist(string $kind): void
    {
        $disk = $this->disk($kind);
        foreach (['get', 'stream', 'size', 'lastModified'] as $method) {
            try {
                $disk->{$method}('missing.txt');
                $this->fail($method);
            } catch (FileNotFound $e) {
                $this->assertStringContainsString('missing.txt', $e->getMessage());
            }
        }
        $this->expectException(FileNotFound::class);
        $disk->copy('missing.txt', 'x');
    }

    #[DataProvider('disks')]
    public function test_a_stream_of_any_kind(string $kind): void
    {
        $disk = $this->disk($kind);
        $pipe = popen('head -c 6000000 /dev/zero', 'r');
        $this->assertIsResource($pipe);
        $disk->put('big.bin', $pipe);
        pclose($pipe);
        $this->assertSame(6_000_000, $disk->size('big.bin'));
        $stream = $disk->stream('big.bin');
        $this->assertSame(str_repeat("\0", 10), fread($stream, 10));
        $disk->delete('big.bin');
    }

    /** The size of a file is limited to 1 MB, as when the disk is full. */
    #[DataProvider('disks')]
    public function test_a_file_is_never_cut(string $kind): void
    {
        if (!function_exists('posix_setrlimit') || !function_exists('pcntl_signal') || PHP_VERSION_ID < 80300) {
            $this->markTestSkipped('Needs posix_setrlimit().');
        }
        $this->disk($kind); // skips without a server, makes the bucket
        $code = sprintf(<<<'PHP'
            require %s;
            pcntl_signal(SIGXFSZ, SIG_IGN);
            $disk = %s;
            $disk->put('f', 'good');
            posix_setrlimit(POSIX_RLIMIT_FSIZE, 1048576, 1048576);
            $pipe = popen('head -c 3145728 /dev/zero 2>/dev/null', 'r');
            foreach ([str_repeat('x', 3145728), $pipe] as $contents) {
                try {
                    $disk->put('f', $contents);
                    echo 'stored ';
                } catch (Luany\Framework\Storage\StorageException) {
                    echo 'refused ';
                }
            }
            echo $disk->get('f');
            $disk->delete('f');
            PHP,
            var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true),
            $kind === 'local'
                ? 'new Luany\Framework\Storage\LocalDisk(' . var_export($this->root, true) . ')'
                : 'new Luany\Framework\Storage\S3Disk("luany-tests", "us-east-1", getenv("LUANY_S3_KEY"), getenv("LUANY_S3_SECRET"), getenv("LUANY_S3_ENDPOINT"), true, "cut")'
        );
        exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1', $output);
        $this->assertSame('refused refused good', implode("\n", $output));
    }

    public function test_a_path_cannot_leave_the_disk(): void
    {
        $disk = new LocalDisk($this->root);
        file_put_contents($this->root . '.secret', 'x');
        $name = basename($this->root) . '.secret';
        foreach (["../{$name}", "a/../../{$name}", '..', '', '/', "a\0b", 'a\\..\\b', 'C:/x', '.', "a\nb"] as $path) {
            foreach (['get', 'exists', 'delete'] as $method) {
                try {
                    $disk->{$method}($path);
                    $this->fail($method . ' ' . addcslashes($path, "\0..\37"));
                } catch (\InvalidArgumentException) {
                    $this->addToAssertionCount(1);
                }
            }
        }
        $this->assertFileExists($this->root . '.secret');
        unlink($this->root . '.secret');
    }

    /** @return array<string, array{string, string}> */
    public static function uploads(): array
    {
        return [
            'png'               => [(string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='), 'png'],
            'gif'               => ["GIF89a\x01\x00\x01\x00\x00\x00\x00;", 'gif'],
            'pdf'               => ["%PDF-1.4\n%\xE2\xE3\xCF\xD3\n", 'pdf'],
            'text'              => ['hello there', 'txt'],
            'a script'          => ['<?php system($_GET["c"]);', 'bin'],
            'a page'            => ['<!DOCTYPE html><html><script>alert(1)</script></html>', 'bin'],
            'an image with js'  => ['<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'bin'],
        ];
    }

    #[DataProvider('uploads')]
    public function test_an_upload_is_named_by_what_it_contains(string $contents, string $extension): void
    {
        $disk = new LocalDisk($this->root);
        $file = $this->root . '.upload';
        file_put_contents($file, $contents);
        $upload = ['name' => '../../shell.php', 'type' => 'image/png', 'tmp_name' => $file, 'error' => 0, 'size' => 1];
        try {
            $disk->putUpload('avatars', $upload);
            $this->fail('PHP did not receive this file');
        } catch (StorageException $e) {
            $this->assertStringContainsString('no uploaded file', $e->getMessage());
        }

        Validator::setUploadedFileVerifier(fn (string $path): bool => $path === $file);
        $path = $disk->putUpload('/avatars/', $upload);
        $this->assertMatchesRegularExpression('~^avatars/[0-9a-f]{40}\.' . $extension . '$~', $path);
        $this->assertSame($contents, $disk->get($path));
        $this->assertSame('avatars/me.png', $disk->putUpload('avatars', $upload, 'me.png'));
        unlink($file);
    }

    public function test_s3_signs_as_amazon_documents(): void
    {
        // https://docs.aws.amazon.com/AmazonS3/latest/API/sigv4-query-string-auth.html
        $disk  = new S3Disk('examplebucket', 'us-east-1', 'AKIAIOSFODNN7EXAMPLE', 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY', 'https://s3.amazonaws.com');
        $query = [
            'X-Amz-Algorithm'     => 'AWS4-HMAC-SHA256',
            'X-Amz-Credential'    => 'AKIAIOSFODNN7EXAMPLE/20130524/us-east-1/s3/aws4_request',
            'X-Amz-Date'          => '20130524T000000Z',
            'X-Amz-Expires'       => '86400',
            'X-Amz-SignedHeaders' => 'host',
        ];
        $sign = new \ReflectionMethod($disk, 'signature');
        $this->assertSame(
            'aeeed9bbccd4d02ee5c0109b86d86835f995330da4c265957d157751f604d404',
            $sign->invoke($disk, 'GET', $disk->url('test.txt'), $query, ['host' => 'examplebucket.s3.amazonaws.com'], 'UNSIGNED-PAYLOAD', 1369353600)
        );
        $this->assertSame('https://examplebucket.s3.amazonaws.com/a%20b/%C3%A3.txt', $disk->url('a b/ã.txt'));
        $cdn = new S3Disk('b', 'auto', 'k', 's', url: 'https://cdn.example.com/', prefix: 'app');
        $this->assertSame('https://cdn.example.com/x.png', $cdn->url('x.png'));
    }

    public function test_s3_temporary_addresses_work_and_wrong_settings_are_explained(): void
    {
        $disk = $this->disk('s3');
        $disk->put('dir/relatório.txt', 'secret');
        $get = function (string $url): array {
            $body = (string) @file_get_contents($url, false, stream_context_create(['http' => ['ignore_errors' => true]]));
            /** @var list<string> $http_response_header */
            return [$http_response_header, $body];
        };
        [$headers, $body] = $get($disk->temporaryUrl('dir/relatório.txt', 60, 'o relatório.txt'));
        $this->assertSame('secret', $body);
        $this->assertStringContainsString("filename*=UTF-8''o%20relat%C3%B3rio.txt", implode("\n", $headers));
        $this->assertStringContainsString('403', $get($disk->url('dir/relatório.txt'))[0][0]);
        $this->assertStringContainsString('403', $get(str_replace('Expires=60', 'Expires=600', $disk->temporaryUrl('dir/relatório.txt', 60)))[0][0]);
        $disk->delete('dir/relatório.txt');

        $endpoint = (string) getenv('LUANY_S3_ENDPOINT');
        foreach (['SignatureDoesNotMatch' => ['luany-tests', (string) getenv('LUANY_S3_KEY'), 'wrong'], 'NoSuchBucket' => ['luany-missing', (string) getenv('LUANY_S3_KEY'), (string) getenv('LUANY_S3_SECRET')]] as $code => [$bucket, $key, $secret]) {
            try {
                (new S3Disk($bucket, 'us-east-1', $key, $secret, $endpoint, true))->get('x');
                $this->fail($code);
            } catch (StorageException $e) {
                $this->assertStringContainsString($code, $e->getMessage());
            }
        }
    }
}
