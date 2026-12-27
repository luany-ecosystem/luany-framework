<?php

namespace Luany\Framework\Tests\Cache;

use Luany\Core\Http\Request;
use Luany\Core\Http\Response;
use Luany\Core\Routing\Route;
use Luany\Database\Cache\SqlDependencies;
use Luany\Database\Connection;
use Luany\Database\Model;
use Luany\Database\Relations\BelongsTo;
use Luany\Database\Relations\HasMany;
use Luany\Framework\Application;
use Luany\Framework\Http\Kernel;
use Luany\Framework\Support\Env;
use PHPUnit\Framework\TestCase;

class CacheProduct extends Model
{
    protected string $table = 'products';
    protected array $fillable = ['name', 'price', 'category_id'];
    protected bool $timestamps = false;

    public function category(): BelongsTo
    {
        return $this->belongsTo(CacheCategory::class, 'category_id');
    }
}

class CacheCategory extends Model
{
    protected string $table = 'categories';
    protected array $fillable = ['name'];
    protected bool $timestamps = false;

    public function products(): HasMany
    {
        return $this->hasMany(CacheProduct::class, 'category_id');
    }
}

/**
 * A small shop on SQLite (a file, so a second connection can play another
 * process), with cached pages whose output is easy to predict from the data.
 */
abstract class PageCacheTestCase extends TestCase
{
    /** Incremented each time a route action runs: unchanged means a cache hit. */
    public static int $renders = 0;

    /** Runs in GET /products/{id} after the product is read, before its category. */
    public static ?\Closure $afterProductRead = null;

    protected string $base;

    protected Application $app;

    protected Kernel $kernel;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/luany-page-cache-' . uniqid();
        foreach (['config', 'routes', 'views', 'lang', 'storage/cache/views', 'storage/sessions', 'storage/logs'] as $dir) {
            mkdir($this->base . '/' . $dir, 0777, true);
        }
        file_put_contents($this->base . '/config/app.php', "<?php return ['locale' => 'en', 'fallback_locale' => 'en', 'supported_locales' => ['en', 'pt'], 'debug' => " . ($this->debug() ? 'true' : 'false') . '];');
        file_put_contents($this->base . '/routes/http.php', '<?php ' . self::class . '::routes();');
        file_put_contents($this->base . '/external.txt', 'v1');

        $pdo = new \PDO('sqlite:' . $this->base . '/shop.sqlite');
        $pdo->exec('PRAGMA journal_mode = WAL'); // readers never block a writer, as on MySQL / PostgreSQL
        $pdo->exec('CREATE TABLE categories (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE products (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, price INTEGER NOT NULL, category_id INTEGER)');
        $pdo->exec("INSERT INTO categories (name) VALUES ('Books'), ('Music')");
        $pdo->exec("INSERT INTO products (name, price, category_id) VALUES ('Atlas', 10, 1), ('Bolero', 20, 2), ('Cosmos', 30, 1)");

        self::$renders = 0;
        self::$afterProductRead = null;
        $_COOKIE = [];
        SqlDependencies::flush();
        $this->boot();
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->base));
    }

    protected function debug(): bool
    {
        return false;
    }

    protected function boot(): void
    {
        Env::reset();
        Route::reset();
        $this->app = new Application($this->base);
        $base = $this->base;
        $this->app->singleton('connection', fn () => Connection::make(['driver' => 'sqlite', 'database' => $base . '/shop.sqlite']));
        Model::setConnection(fn () => $this->app->make('connection'));
        $this->bindings($this->app);
        $this->app->singleton(Kernel::class, fn (Application $app) => new Kernel($app));
        $kernel = $this->app->make(Kernel::class);
        \assert($kernel instanceof Kernel);
        $this->kernel = $kernel;
        $this->kernel->boot();
    }

    /** Bindings to make before the Kernel boots (e.g. a session). */
    protected function bindings(Application $app): void
    {
    }

    public static function routes(): void
    {
        Route::get('/form', function () {
            self::$renders++;
            return Response::make('<form><input name="_token" value="' . htmlspecialchars(csrf_token()) . '"></form>');
        })->cache(ttl: 600);

        Route::get('/greet', function () {
            self::$renders++;
            return Response::make('greet:' . (get_flash()['message'] ?? 'none'));
        })->cache(ttl: 600);

        Route::get('/flash', function () {
            session()->flash('flash_message', ['type' => 'success', 'message' => 'Saved!']);
            return Response::make('flashed');
        });

        Route::get('/products', function () {
            self::$renders++;
            $lines = array_map(static fn (CacheProduct $p): string => "{$p->id}:{$p->name}:{$p->price}", CacheProduct::query()->orderBy('id')->get());
            return Response::make(implode("\n", $lines));
        })->cache(ttl: 600);

        Route::get('/products/{id}', function (Request $request, int $id) {
            self::$renders++;
            $product = CacheProduct::find($id);
            if ($product === null) {
                return Response::make('not found', 404);
            }
            if (self::$afterProductRead !== null) {
                (self::$afterProductRead)();
            }
            return Response::make("{$product->name}|{$product->price}|" . ($product->category?->name ?? '-'));
        })->cache(ttl: 600);

        Route::get('/categories/{id}', function (Request $request, int $id) {
            self::$renders++;
            $category = CacheCategory::find($id);
            if ($category === null) {
                return Response::make('not found', 404);
            }
            $names = array_map(static fn (CacheProduct $p): string => $p->name, CacheProduct::query()->where('category_id', $id)->orderBy('id')->get());
            return Response::make($category->name . '|' . implode(',', $names));
        })->cache(ttl: 600);

        Route::get('/hello', function () {
            self::$renders++;
            return Response::make(app('translator')->getLocale() . ' ' . self::$renders);
        })->cache(ttl: 600);

        Route::get('/counter', function () {
            self::$renders++;
            CacheProduct::query()->where('id', 1)->update(['price' => 11]);
            return Response::make('counted');
        })->cache(ttl: 600);

        Route::get('/session', function () {
            self::$renders++;
            session()->set('seen', true);
            return Response::make('session');
        })->cache(ttl: 600);

        Route::get('/cookie', function () {
            self::$renders++;
            return Response::make('cookie')->cookie('theme', 'dark');
        })->cache(ttl: 600);

        Route::get('/external', function () {
            self::$renders++;
            return Response::make((string) file_get_contents(base_path('external.txt')));
        })->cache(ttl: 600, tags: ['external']);

        Route::get('/short', function () {
            self::$renders++;
            return Response::make('short ' . self::$renders);
        })->cache(ttl: 1);

        Route::get('/plain', function () {
            self::$renders++;
            return Response::make('plain ' . self::$renders);
        });
    }

    /** @param array<string, string> $headers @param array<string, string> $cookies */
    protected function get(string $uri, array $headers = [], array $cookies = [], string $method = 'GET'): Response
    {
        $parts = parse_url($uri);
        parse_str($parts['query'] ?? '', $query);
        $_COOKIE = $cookies;
        $request = new Request($method, $parts['path'] ?? '/', query: $query, headers: $headers + ['Host' => 'shop.test'], cookies: $cookies);
        $response = $this->kernel->handle($request);
        $this->kernel->terminate($request, $response);
        $this->kernel->reset();

        return $response;
    }

    /** GET $uri and tell whether the page came from the cache. */
    protected function served(string $uri): bool
    {
        $before = self::$renders;
        $this->get($uri);

        return self::$renders === $before;
    }
}
