<?php

namespace Luany\Framework\Testing;

use Luany\Core\Http\Request;
use Luany\Framework\Application;
use Luany\Framework\Cache\ArrayStore;
use Luany\Framework\Http\Kernel;
use Luany\Framework\Mail\Mailer;
use Luany\Framework\Mail\Message;
use Luany\Framework\Mail\Transport\ArrayTransport;
use Luany\Framework\Queue\FakeQueue;
use Luany\Framework\Security\SignedUrl;
use Luany\Framework\Storage\Disk;
use Luany\Framework\Storage\LocalDisk;
use Luany\Framework\Storage\Storage;
use Luany\Framework\Validation\Validator;
use PHPUnit\Framework\TestCase as PHPUnitTestCase;

/**
 * Tests that send requests to your application, without a web server:
 *
 *   class PostTest extends \Luany\Framework\Testing\TestCase
 *   {
 *       public function test_a_post_is_created(): void
 *       {
 *           $this->migrate();
 *
 *           $this->post('/posts', ['title' => 'Hello', 'body' => 'World'])->assertRedirect('/posts');
 *           $this->get('/posts')->assertOk()->assertSee('Hello');
 *           $this->assertDatabaseHas('posts', ['title' => 'Hello']);
 *       }
 *   }
 *
 * Each test boots the application once (bootstrap/app.php) and is one visitor:
 * session and cookies last from one request to the next. Kernel::reset() runs
 * after each request, as in worker mode. The CSRF token is sent for you.
 */
abstract class TestCase extends PHPUnitTestCase
{
    protected Application $app;
    protected Kernel $kernel;
    protected ArraySession $session;

    /** The visitor's address: a new one in each test, so rate limits do not add up between tests. */
    protected string $ip;

    /** @var array<string, string> */
    private array $cookies = [];
    /** @var array<string, string> */
    private array $headers = [];
    private bool $sendCsrfToken = true;
    /** @var list<string> */
    private array $uploads = [];
    /** @var list<string> */
    private array $fakeDisks = [];
    private bool $rethrow = false;
    private ?\Throwable $thrown = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ip = '10.' . random_int(0, 255) . '.' . random_int(0, 255) . '.' . random_int(1, 254);
        $this->cookies = $this->headers = [];
        $this->sendCsrfToken = true;
        $this->rethrow = false;

        // It keeps the connection of the application of the previous test.
        Validator::setPresenceVerifier(null);

        $this->session = new ArraySession();
        $this->app     = $this->createApplication();
        $this->app->instance('session', $this->session);
        if (!$this->app->bound('cache.store')) {
            $this->app->instance('cache.store', new ArrayStore()); // each test starts with an empty cache
        }

        $kernel = $this->app->make(Kernel::class);
        if (!$kernel instanceof Kernel) {
            throw new \LogicException('Container entry [' . Kernel::class . '] must be a Kernel.');
        }
        $this->kernel = $kernel;
        $kernel->onException(function (\Throwable $e): void {
            $this->thrown = $e;
            if ($this->rethrow) {
                throw $e;
            }
        });
        $kernel->boot();
    }

    protected function tearDown(): void
    {
        // Of this application: a test without one must not use its database.
        Validator::setPresenceVerifier(null);
        Validator::setTranslator(null);
        if ($this->uploads !== []) {
            Validator::setUploadedFileVerifier(null);
            array_map(static fn (string $file): bool => @unlink($file), $this->uploads);
        }
        foreach ($this->fakeDisks as $directory) {
            self::deleteDirectory($directory);
        }
        $this->uploads = $this->fakeDisks = [];
        parent::tearDown();
    }

    private static function deleteDirectory(string $directory): void
    {
        foreach (array_diff(@scandir($directory) ?: [], ['.', '..']) as $name) {
            $path = $directory . '/' . $name;
            is_dir($path) && !is_link($path) ? self::deleteDirectory($path) : @unlink($path);
        }
        @rmdir($directory);
    }

    /** The application under test: bootstrap/app.php of the project the test is in. Override to boot another one. */
    protected function createApplication(): Application
    {
        $directory = dirname((string) (new \ReflectionClass($this))->getFileName());
        while (!is_file($directory . '/bootstrap/app.php')) {
            $parent = dirname($directory);
            if ($parent === $directory) {
                throw new \LogicException('No bootstrap/app.php above ' . static::class . ': override createApplication().');
            }
            $directory = $parent;
        }

        $app = require $directory . '/bootstrap/app.php';
        if (!$app instanceof Application) {
            throw new \LogicException("{$directory}/bootstrap/app.php must return the Application.");
        }

        return $app;
    }

    // ── Requests ──────────────────────────────────────────────────────────────

    /** @param array<string, string> $headers */
    protected function get(string $uri, array $headers = []): TestResponse
    {
        return $this->request('GET', $uri, [], $headers);
    }

    /**
     * @param array<string, mixed>  $data form fields
     * @param array<string, string> $headers
     */
    protected function post(string $uri, array $data = [], array $headers = []): TestResponse
    {
        return $this->request('POST', $uri, $data, $headers);
    }

    /**
     * @param array<string, mixed>  $data
     * @param array<string, string> $headers
     */
    protected function put(string $uri, array $data = [], array $headers = []): TestResponse
    {
        return $this->request('PUT', $uri, $data, $headers);
    }

    /**
     * @param array<string, mixed>  $data
     * @param array<string, string> $headers
     */
    protected function patch(string $uri, array $data = [], array $headers = []): TestResponse
    {
        return $this->request('PATCH', $uri, $data, $headers);
    }

    /**
     * @param array<string, mixed>  $data
     * @param array<string, string> $headers
     */
    protected function delete(string $uri, array $data = [], array $headers = []): TestResponse
    {
        return $this->request('DELETE', $uri, $data, $headers);
    }

    /**
     * A JSON request that asks for a JSON answer.
     *
     * @param array<string, mixed>  $data
     * @param array<string, string> $headers
     */
    protected function json(string $method, string $uri, array $data = [], array $headers = []): TestResponse
    {
        return $this->request($method, $uri, $data, $headers + ['Accept' => 'application/json', 'Content-Type' => 'application/json']);
    }

    /**
     * Any request. $files has the shape of $_FILES.
     *
     * @param array<string, mixed>  $data
     * @param array<string, string> $headers
     * @param array<string, mixed>  $files
     */
    protected function request(string $method, string $uri, array $data = [], array $headers = [], array $files = []): TestResponse
    {
        $method = strtoupper($method);
        $path   = '/' . trim((string) parse_url($uri, PHP_URL_PATH), '/');
        parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);

        $headers += $this->headers;
        if ($this->sendCsrfToken && !in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            $headers += ['X-Csrf-Token' => $this->csrfToken()];
        }

        $server = [
            'REQUEST_METHOD' => $method,
            'REQUEST_URI'    => $path . ($query === [] ? '' : '?' . http_build_query($query)),
            'QUERY_STRING'   => http_build_query($query),
            'REMOTE_ADDR'    => $this->ip,
            'HTTP_HOST'      => 'localhost',
            'SERVER_NAME'    => 'localhost',
            'SERVER_PORT'    => '80',
        ];
        $sent = ['Host' => 'localhost'];
        foreach ($headers as $name => $value) {
            $name = ucwords(strtolower($name), '-'); // as Request::fromGlobals() names them
            $sent[$name] = $value;
            $server[(in_array($name, ['Content-Type', 'Content-Length'], true) ? '' : 'HTTP_') . strtoupper(str_replace('-', '_', $name))] = $value;
        }

        $request = new Request($method, $path, $query, $data, $files, $sent, $server, $this->cookies);

        $this->thrown = null;
        try {
            $response = $this->kernel->handle($request);
            $this->kernel->terminate($request, $response);
        } finally {
            $this->kernel->reset();
        }

        $this->keepCookies($response->getCookies());

        return new TestResponse($response, $this->session, $this->thrown);
    }

    /** The page a redirect leads to. */
    protected function follow(TestResponse $response): TestResponse
    {
        for ($i = 0; $i < 10 && $response->response->isRedirect(); $i++) {
            $response = $this->get((string) $response->header('Location'));
        }
        $this->assertFalse($response->response->isRedirect(), 'More than 10 redirects in a row.');

        return $response;
    }

    /**
     * A file to upload, as the browser sends it:
     *
     *   $this->request('POST', '/avatar', files: ['avatar' => $this->upload('me.png', $png)]);
     *
     * @return array{name: string, type: string, tmp_name: string, error: int, size: int}
     */
    protected function upload(string $name, string $contents): array
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'luany_upload_');
        file_put_contents($file, $contents);
        $this->uploads[] = $file;
        Validator::setUploadedFileVerifier(fn (string $path): bool => in_array($path, $this->uploads, true));

        return ['name' => $name, 'type' => 'application/octet-stream', 'tmp_name' => $file, 'error' => UPLOAD_ERR_OK, 'size' => strlen($contents)];
    }

    /**
     * Replace a disk with an empty directory, deleted after the test.
     *
     * @param string|null $disk null: the one storage() uses, whatever STORAGE_DISK says
     */
    protected function fakeStorage(?string $disk = null): Disk
    {
        $storage = $this->app->make('storage');
        if (!$storage instanceof Storage) {
            throw new \LogicException('Container entry [storage] must be a ' . Storage::class . ' instance.');
        }
        $disk ??= $storage->default();
        // url() fails on the fake too when it fails on the real one: a local disk that is not public.
        try {
            $private = $storage->disk($disk) instanceof LocalDisk && !in_array($disk, $storage->served(), true);
        } catch (\Throwable) {
            $private = false; // S3 without settings
        }
        $url = $private ? null : url($disk === 'public' ? '/storage' : "/storage/{$disk}");
        $directory = sys_get_temp_dir() . '/luany_storage_' . bin2hex(random_bytes(8));
        $this->fakeDisks[] = $directory;
        $fake = new LocalDisk($directory, $url, function (string $path, int $seconds, ?string $name) use ($disk): string {
            $signer = $this->app->make('url.signer');
            \assert($signer instanceof SignedUrl);

            return url($signer->sign("/storage/_signed/{$disk}", ['path' => $path] + ($name === null ? [] : ['download' => $name]), $seconds));
        });
        $storage->set($disk, $fake);

        return $fake;
    }

    /**
     * From now on dispatch() only keeps the jobs:
     *
     *   $queue = $this->fakeQueue();
     *   $this->post('/orders', […]);
     *   $this->assertCount(1, $queue->jobs(SendInvoice::class));
     */
    protected function fakeQueue(): FakeQueue
    {
        $queue = new FakeQueue();
        $this->app->instance('queue', $queue);

        return $queue;
    }

    // ── The visitor ───────────────────────────────────────────────────────────

    /** Sign in as $user, without the login form. */
    protected function actingAs(object $user): static
    {
        auth()->login($user);

        return $this;
    }

    /**
     * Headers for every request that follows.
     *
     * @param array<string, string> $headers
     */
    protected function withHeaders(array $headers): static
    {
        $this->headers = $headers + $this->headers;

        return $this;
    }

    protected function withCookie(string $name, string $value): static
    {
        $this->cookies[$name] = $value;

        return $this;
    }

    /** Stop sending the CSRF token, to test that a request without it is refused. */
    protected function withoutCsrfToken(): static
    {
        $this->sendCsrfToken = false;

        return $this;
    }

    /** Let what the application throws reach the test, instead of an error page. */
    protected function withoutExceptionHandling(): static
    {
        $this->rethrow = true;

        return $this;
    }

    /** Another visitor from now on: new session, no cookies, another address. */
    protected function asNewVisitor(): static
    {
        $this->session->destroy();
        $this->cookies = [];
        $this->ip      = '10.' . random_int(0, 255) . '.' . random_int(0, 255) . '.' . random_int(1, 254);
        $this->kernel->reset(); // forget the signed-in user

        return $this;
    }

    // ── Database and mail ─────────────────────────────────────────────────────

    /**
     * Run the project's migrations. With DB_CONNECTION=sqlite and
     * DB_NAME=:memory: in phpunit.xml, every test gets its own empty database.
     *
     * Refused unless APP_ENV is "testing", so it never touches a real database
     * by accident.
     */
    protected function migrate(): void
    {
        if (env('APP_ENV') !== 'testing') {
            throw new \LogicException('migrate() needs APP_ENV=testing: set it in phpunit.xml. It is [' . (string) env('APP_ENV') . '].');
        }

        $pdo = $this->app->make('db');
        if (!$pdo instanceof \PDO) {
            throw new \LogicException('Container entry [db] must be a PDO connection.');
        }

        (new \Luany\Database\Migration\MigrationRunner($pdo, $this->app->basePath('database/migrations')))->run();
    }

    /** @param array<string, mixed> $values */
    protected function assertDatabaseHas(string $table, array $values): void
    {
        $this->assertGreaterThan(0, $this->countRows($table, $values), "No row in [{$table}] with " . json_encode($values, JSON_UNESCAPED_UNICODE));
    }

    /** @param array<string, mixed> $values */
    protected function assertDatabaseMissing(string $table, array $values): void
    {
        $this->assertSame(0, $this->countRows($table, $values), "[{$table}] has a row with " . json_encode($values, JSON_UNESCAPED_UNICODE));
    }

    protected function assertDatabaseCount(string $table, int $rows): void
    {
        $this->assertSame($rows, $this->countRows($table, []), "Wrong number of rows in [{$table}].");
    }

    /**
     * The emails sent so far (MAIL_MAILER=array in phpunit.xml).
     *
     * @return list<Message>
     */
    protected function emails(): array
    {
        $mailer    = $this->app->make('mailer');
        $transport = $mailer instanceof Mailer ? $mailer->transport() : null;
        if (!$transport instanceof ArrayTransport) {
            throw new \LogicException('emails() needs MAIL_MAILER=array in phpunit.xml.');
        }

        return $transport->messages;
    }

    // ── Internals ─────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $values */
    private function countRows(string $table, array $values): int
    {
        $connection = $this->app->make('connection');
        if (!$connection instanceof \Luany\Database\Connection) {
            throw new \LogicException('Container entry [connection] must be a ' . \Luany\Database\Connection::class . '.');
        }

        $query = (new \Luany\Database\QueryBuilder($connection))->table($table);
        foreach ($values as $column => $value) {
            $value === null ? $query->whereNull($column) : $query->where($column, '=', is_bool($value) ? (int) $value : $value);
        }

        return $query->count();
    }

    private function csrfToken(): string
    {
        $csrf = $this->app->make('csrf');

        return $csrf instanceof \Luany\Framework\Security\CsrfToken ? $csrf->token() : '';
    }

    /** @param array<int, string> $setCookies */
    private function keepCookies(array $setCookies): void
    {
        foreach ($setCookies as $cookie) {
            [$name, $value] = explode('=', explode(';', $cookie)[0], 2) + [1 => ''];
            if (preg_match('/;\s*Max-Age=(-?\d+)/i', $cookie, $age) === 1 && (int) $age[1] <= 0) {
                unset($this->cookies[$name]);
            } else {
                $this->cookies[$name] = rawurldecode($value);
            }
        }
    }
}
