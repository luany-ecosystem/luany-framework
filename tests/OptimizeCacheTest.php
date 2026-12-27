<?php

namespace Luany\Framework\Tests;

use Luany\Framework\Support\ArrayCache;
use Luany\Framework\Support\Config;
use Luany\Framework\Support\Env;
use Luany\Framework\Support\EnvironmentCipher;
use PHPUnit\Framework\TestCase;

/**
 * `luany optimize` caches: storage/cache/env.php and storage/cache/config.php.
 */
class OptimizeCacheTest extends TestCase
{
    private string $base;

    /** @var list<string> */
    private array $vars = ['OPT_NAME', 'OPT_REF', 'OPT_REAL', 'APP_ENV', 'LUANY_ENV_KEY'];

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/luany-opt-' . uniqid();
        mkdir($this->base . '/config', 0777, true);
        $this->clearVars();
        Env::reset();
    }

    protected function tearDown(): void
    {
        $this->clearVars();
        Env::reset();
        exec('rm -rf ' . escapeshellarg($this->base));
    }

    private function clearVars(): void
    {
        foreach ($this->vars as $var) {
            unset($_ENV[$var], $_SERVER[$var]);
            putenv($var);
        }
    }

    private function cacheFile(): string
    {
        return $this->base . '/' . Env::CACHE_FILE;
    }

    /** Make $file look $seconds older than now. */
    private function age(string $file, int $seconds): void
    {
        touch($file, time() - $seconds);
        clearstatcache();
    }

    public function test_write_cache_stores_the_parsed_env_privately(): void
    {
        file_put_contents($this->base . '/.env', "OPT_NAME=\"Luany app\"\nOPT_REF=\${OPT_NAME}!\n# comment\n");

        $this->assertSame(2, Env::writeCache($this->base));
        $this->assertSame(['OPT_NAME' => 'Luany app', 'OPT_REF' => 'Luany app!'], ArrayCache::read($this->cacheFile()));
        $this->assertSame(0600, fileperms($this->cacheFile()) & 0777);
        $this->assertFalse(getenv('OPT_NAME'), 'writing the cache does not load it');
        $this->assertArrayNotHasKey('OPT_NAME', $_ENV);
    }

    public function test_load_uses_a_fresh_cache(): void
    {
        file_put_contents($this->base . '/.env', "OPT_NAME=from-env-file\n");
        $this->age($this->base . '/.env', 60);
        ArrayCache::write($this->cacheFile(), ['OPT_NAME' => 'from-cache']);

        Env::load($this->base);

        $this->assertTrue(Env::loadedFromCache());
        $this->assertSame('from-cache', Env::get('OPT_NAME'));
    }

    public function test_a_stale_cache_is_ignored_outside_production(): void
    {
        ArrayCache::write($this->cacheFile(), ['OPT_NAME' => 'old']);
        $this->age($this->cacheFile(), 60);
        file_put_contents($this->base . '/.env', "OPT_NAME=new\n");

        Env::load($this->base);

        $this->assertFalse(Env::loadedFromCache());
        $this->assertSame('new', Env::get('OPT_NAME'));
    }

    public function test_production_cache_skips_the_date_check(): void
    {
        ArrayCache::write($this->cacheFile(), ['APP_ENV' => 'production', 'OPT_NAME' => 'cached']);
        $this->age($this->cacheFile(), 60);
        file_put_contents($this->base . '/.env', "OPT_NAME=edited-later\n");

        Env::load($this->base);

        $this->assertTrue(Env::loadedFromCache());
        $this->assertSame('cached', Env::get('OPT_NAME'));
    }

    public function test_real_environment_wins_over_the_cache(): void
    {
        putenv('OPT_REAL=from-process');
        ArrayCache::write($this->cacheFile(), ['APP_ENV' => 'production', 'OPT_REAL' => 'from-cache']);

        Env::load($this->base);

        $this->assertSame('from-process', Env::get('OPT_REAL'));
    }

    public function test_encrypted_env_is_not_cached_without_permission(): void
    {
        $key = EnvironmentCipher::generateKey();
        file_put_contents($this->base . '/' . EnvironmentCipher::fileName(), EnvironmentCipher::encrypt("OPT_NAME=secret\n", $key));
        putenv('LUANY_ENV_KEY=' . $key);

        try {
            Env::writeCache($this->base);
            $this->fail('expected a refusal');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('--allow-decrypted', $e->getMessage());
        }
        $this->assertFileDoesNotExist($this->cacheFile());

        $this->assertSame(1, Env::writeCache($this->base, allowDecrypted: true));
        $this->assertSame(['OPT_NAME' => 'secret'], ArrayCache::read($this->cacheFile()));
    }

    public function test_config_cache_round_trip(): void
    {
        file_put_contents($this->base . '/config/app.php', "<?php return ['name' => 'Luany', 'env' => 'local', 'list' => [1, 2]];");
        file_put_contents($this->base . '/config/mail.php', "<?php return ['from' => null];");
        $this->age($this->base . '/config/app.php', 60);
        $this->age($this->base . '/config/mail.php', 60);
        $cache = $this->base . '/storage/cache/config.php';

        $this->assertSame(2, Config::writeCache($this->base . '/config', $cache));

        $config = new Config($this->base . '/config', $cache);
        $this->assertTrue($config->isCached());
        $this->assertSame('Luany', $config->get('app.name'));
        $this->assertSame([1, 2], $config->get('app.list'));
        $this->assertTrue($config->has('mail.from'));
    }

    public function test_config_cache_goes_stale_when_a_file_changes(): void
    {
        $cache = $this->base . '/storage/cache/config.php';
        ArrayCache::write($cache, ['app' => ['name' => 'old', 'env' => 'local']]);
        $this->age($cache, 60);
        file_put_contents($this->base . '/config/app.php', "<?php return ['name' => 'new'];");

        $config = new Config($this->base . '/config', $cache);

        $this->assertFalse($config->isCached());
        $this->assertSame('new', $config->get('app.name'));
    }

    public function test_closures_in_config_cannot_be_cached(): void
    {
        file_put_contents($this->base . '/config/hooks.php', "<?php return ['on' => ['boot' => fn () => 1]];");

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('[hooks.on.boot] holds a Closure');
        Config::writeCache($this->base . '/config', $this->base . '/storage/cache/config.php');
    }
}
