<?php

namespace Luany\Framework\Providers;

use Luany\Framework\Application;
use Luany\Framework\Security\SignedUrl;
use Luany\Framework\Storage\Disk;
use Luany\Framework\Storage\LocalDisk;
use Luany\Framework\Storage\S3Disk;
use Luany\Framework\Storage\Storage;
use Luany\Framework\Storage\StoredFile;
use Luany\Framework\Support\Config;

/**
 * app('storage') / storage(). Settings: config/storage.php, then .env —
 *   default  STORAGE_DISK   local (default) | public | s3 | one of yours
 *   disks    name => ['driver' => 'local', 'root' => …, 'public' => bool, 'url' => …]
 *            or      ['driver' => 's3', bucket, region, key, secret, endpoint, path_style, prefix, url]
 *
 * Without the file: local (storage/app/private), public (storage/app/public,
 * served at /storage) and s3 (S3_BUCKET, S3_REGION, S3_KEY, S3_SECRET…).
 */
final class StorageProvider extends Provider
{
    public function register(): void
    {
        $this->default('storage', Storage::class, function (Application $app): Storage {
            $config = $app->make('config');
            $get    = static fn (string $key): mixed => $config instanceof Config ? $config->get($key) : null;
            $disks  = $get('storage.disks');
            $disks  = (is_array($disks) ? $disks : []) + [
                'local'  => ['driver' => 'local', 'root' => 'storage/app/private'],
                'public' => ['driver' => 'local', 'root' => 'storage/app/public', 'public' => true],
                's3'     => ['driver' => 's3'],
            ];

            $factories = $served = [];
            foreach ($disks as $name => $settings) {
                if (($settings['driver'] ?? 'local') === 'local' && filter_var($settings['public'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                    $served[] = (string) $name;
                }
                $factories[(string) $name] = fn (): Disk => $this->makeDisk($app, (string) $name, (array) $settings);
            }

            return new Storage($factories, (string) ($get('storage.default') ?? env('STORAGE_DISK', 'local')), $served);
        });
    }

    /** @param array<string, mixed> $settings */
    private function makeDisk(Application $app, string $name, array $settings): Disk
    {
        $driver = (string) ($settings['driver'] ?? 'local');
        if ($driver === 's3') {
            $get = static fn (string $key, string $default = ''): string => (string) ($settings[$key] ?? env('S3_' . strtoupper($key), $default));

            return new S3Disk(
                $get('bucket'), $get('region', 'us-east-1'), $get('key'), $get('secret'), $get('endpoint'),
                filter_var($get('path_style', 'false'), FILTER_VALIDATE_BOOLEAN), $get('prefix'), $get('url'),
            );
        }
        if ($driver !== 'local') {
            throw new \InvalidArgumentException("Unknown driver [{$driver}] of the disk [{$name}]: use local or s3, or add the disk in a provider with app('storage')->set().");
        }

        $public = filter_var($settings['public'] ?? false, FILTER_VALIDATE_BOOLEAN);

        return new LocalDisk(
            self::storagePath($app, (string) ($settings['root'] ?? ''), "app/{$name}"),
            $public ? (string) ($settings['url'] ?? url($name === 'public' ? '/storage' : "/storage/{$name}")) : null,
            static function (string $path, int $seconds, ?string $download) use ($app, $name): string {
                $signer = $app->make('url.signer');
                \assert($signer instanceof SignedUrl);

                return url($signer->sign(StoredFile::PRIVATE_FILES . $name, ['path' => $path] + ($download === null ? [] : ['download' => $download]), $seconds));
            },
        );
    }
}
