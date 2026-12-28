<?php

namespace Luany\Framework\Support;

use Dotenv\Dotenv;
use Dotenv\Loader\Loader;
use Dotenv\Repository\Adapter\ArrayAdapter;
use Dotenv\Repository\Adapter\EnvConstAdapter;
use Dotenv\Repository\Adapter\ServerConstAdapter;
use Dotenv\Parser\Parser;
use Dotenv\Repository\Adapter\PutenvAdapter;
use Dotenv\Repository\RepositoryBuilder;
use Dotenv\Repository\RepositoryInterface;
use Dotenv\Store\StringStore;

/**
 * Env
 *
 * Encapsulated wrapper around vlucas/phpdotenv.
 * The phpdotenv dependency never leaks outside this class.
 *
 * Usage (in Application bootstrap):
 *   Env::load($app->basePath());
 *
 * Usage (anywhere):
 *   Env::get('DB_HOST', 'localhost');
 *   Env::required(['DB_HOST', 'DB_NAME']); // throws if missing
 */
class Env
{
    /** Cache written by `luany optimize`, relative to the base path. */
    public const CACHE_FILE = 'storage/cache/env.php';

    private static bool $loaded = false;

    private static bool $fromCache = false;

    /**
     * Load the environment from the given base path.
     *
     *   0. storage/cache/env.php (`luany optimize`), when it exists and is
     *      newer than .env — not compared at all when it says APP_ENV=production.
     *   1. .env, when it exists (local development) — as always.
     *   2. Otherwise the encrypted file of APP_ENV (.env.production.encrypted),
     *      then .env.encrypted, decrypted in memory with LUANY_ENV_KEY_{ENV} /
     *      LUANY_ENV_KEY from the real environment. See EnvironmentCipher.
     *
     * Real environment variables always win (immutable). Idempotent.
     *
     * @throws \RuntimeException an encrypted file exists but its key is missing or wrong
     */
    public static function load(string $basePath): void
    {
        if (self::$loaded) {
            return;
        }

        $dir = rtrim($basePath, '/\\');
        if (self::loadCache($dir)) {
            self::$loaded = self::$fromCache = true;
            return;
        }
        if (file_exists($dir . DIRECTORY_SEPARATOR . '.env')) {
            Dotenv::create(self::repository(), $dir)->safeLoad();
        } elseif (($encrypted = self::encryptedFile($dir)) !== null) {
            self::loadEncrypted($dir, ...$encrypted);
        }

        self::$loaded = true;
    }

    /**
     * Whether the last load() used storage/cache/env.php.
     */
    public static function loadedFromCache(): bool
    {
        return self::$fromCache;
    }

    /**
     * The values load() would set, without setting anything: the parsed .env,
     * or the decrypted encrypted file when there is no .env.
     *
     * @return array{values: array<string, string>, encrypted: bool}
     * @throws \RuntimeException an encrypted file exists but its key is missing or wrong
     */
    public static function fileValues(string $basePath): array
    {
        $dir = rtrim($basePath, '/\\');
        $plain = null;
        $encrypted = false;

        if (file_exists($dir . DIRECTORY_SEPARATOR . '.env')) {
            $plain = (string) file_get_contents($dir . DIRECTORY_SEPARATOR . '.env');
        } elseif (($file = self::encryptedFile($dir)) !== null) {
            $plain = self::decryptFile($dir, ...$file);
            $encrypted = true;
        }
        if ($plain === null) {
            return ['values' => [], 'encrypted' => false];
        }

        // Earlier lines first, then the real environment, for ${VAR} references.
        $repository = RepositoryBuilder::createWithNoAdapters()
            ->addAdapter(ArrayAdapter::class)
            ->addReader(ServerConstAdapter::class)
            ->addReader(EnvConstAdapter::class)
            ->addReader(PutenvAdapter::class)
            ->make();
        $loaded = (new Dotenv(new StringStore($plain), new Parser(), new Loader(), $repository))->load();

        return ['values' => array_filter($loaded, 'is_string'), 'encrypted' => $encrypted];
    }

    /**
     * Write storage/cache/env.php (mode 0600) from the current .env.
     *
     * With an encrypted environment and no .env, writing the cache stores the
     * secrets decrypted on disk, so it is refused unless $allowDecrypted.
     *
     * @return int number of variables cached
     * @throws \RuntimeException
     */
    public static function writeCache(string $basePath, bool $allowDecrypted = false): int
    {
        $env = self::fileValues($basePath);
        if ($env['encrypted'] && !$allowDecrypted) {
            throw new \RuntimeException(
                'The environment is encrypted: caching it would write the secrets decrypted to disk. '
                . 'Skip the env cache, or pass --allow-decrypted to accept that.'
            );
        }

        ArrayCache::write(rtrim($basePath, '/\\') . '/' . self::CACHE_FILE, $env['values'], 0600);

        return count($env['values']);
    }

    /**
     * Apply storage/cache/env.php. Real environment variables still win.
     */
    private static function loadCache(string $dir): bool
    {
        $file   = $dir . '/' . self::CACHE_FILE;
        $values = ArrayCache::read($file);
        if ($values === null) {
            return false;
        }

        $environment = strtolower((string) ($values['APP_ENV'] ?? ''));
        if ($environment !== 'production') {
            $sources = [$dir . DIRECTORY_SEPARATOR . '.env'];
            if (($encrypted = self::encryptedFile($dir)) !== null) {
                $sources[] = $dir . DIRECTORY_SEPARATOR . $encrypted[0];
            }
            if (!ArrayCache::isFresh($file, $sources)) {
                return false;
            }
        }

        foreach ($values as $key => $value) {
            if (!is_string($key) || array_key_exists($key, $_SERVER) || array_key_exists($key, $_ENV) || getenv($key) !== false) {
                continue;
            }
            $_ENV[$key]    = $value;
            $_SERVER[$key] = $value;
        }

        return true;
    }

    /**
     * The encrypted environment file to use when there is no .env:
     * [file name, environment] or null.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function encryptedFile(string $basePath): ?array
    {
        $appEnv = $_SERVER['APP_ENV'] ?? $_ENV['APP_ENV'] ?? getenv('APP_ENV');
        $appEnv = is_string($appEnv) ? strtolower(trim($appEnv)) : '';

        $candidates = [];
        if ($appEnv !== '' && preg_match('/^[a-z0-9][a-z0-9_-]*$/', $appEnv) === 1) {
            $candidates[] = $appEnv;
        }
        $candidates[] = '';

        foreach ($candidates as $environment) {
            $file = EnvironmentCipher::fileName($environment);
            if (is_file($basePath . DIRECTORY_SEPARATOR . $file)) {
                return [$file, $environment];
            }
        }

        return null;
    }

    private static function decryptFile(string $basePath, string $file, string $environment): string
    {
        $key = EnvironmentCipher::keyFromEnvironment($environment);
        if ($key === null) {
            throw new \RuntimeException(sprintf(
                '%s was found but %s is not set. Define it in the server environment (or CI secrets) to decrypt it.',
                $file,
                EnvironmentCipher::keyVariable($environment)
            ));
        }

        return EnvironmentCipher::decrypt((string) file_get_contents($basePath . DIRECTORY_SEPARATOR . $file), $key, $environment);
    }

    private static function loadEncrypted(string $basePath, string $file, string $environment): void
    {
        $plain = self::decryptFile($basePath, $file, $environment);

        (new Dotenv(new StringStore($plain), new Parser(), new Loader(), self::repository()))->load();
    }

    /**
     * Immutable: a variable already in the real environment is never replaced
     * by the file. getenv() is read too, because under the web server SAPIs
     * (php -S, php-fpm with clear_env=no) and with variables_order=GPCS the
     * process environment is not in $_SERVER or $_ENV — without it, the .env
     * value won over the real one on the web while the CLI kept the real one.
     */
    private static function repository(): RepositoryInterface
    {
        return RepositoryBuilder::createWithDefaultAdapters()
            ->addReader(PutenvAdapter::class)
            ->immutable()
            ->make();
    }

    /**
     * Get an environment variable value.
     * Checks $_ENV first, then $_SERVER, then getenv().
     */
    public static function get(string $key, mixed $default = null): mixed
    {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);

        if ($value === false) {
            return $default;
        }

        // APP_DEBUG=off must not turn debug on; other keys keep "no" and "off" as text.
        if ($key === 'APP_DEBUG') {
            return filter_var(trim((string) $value, '()'), FILTER_VALIDATE_BOOLEAN);
        }

        return match (strtolower((string) $value)) {
            'true',  '(true)'  => true,
            'false', '(false)' => false,
            'null',  '(null)'  => null,
            'empty', '(empty)' => '',
            default            => $value,
        };
    }

    /**
     * Assert that required environment variables are set.
     *
     * @throws \RuntimeException if any key is missing
     */
    /** @param array<int, string> $keys */
    public static function required(array $keys): void
    {
        $missing = [];

        foreach ($keys as $key) {
            $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
            if ($value === false || $value === '') {
                $missing[] = $key;
            }
        }

        if (!empty($missing)) {
            throw new \RuntimeException(
                'Required environment variables are not set: ' . implode(', ', $missing)
            );
        }
    }

    /**
     * Reset loaded state — for testing only.
     * @internal
     */
    public static function reset(): void
    {
        self::$loaded = self::$fromCache = false;
    }
}