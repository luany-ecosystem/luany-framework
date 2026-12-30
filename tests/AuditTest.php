<?php

namespace Luany\Framework\Tests;

use Luany\Core\Http\Request;
use Luany\Core\Routing\Route;
use Luany\Database\Connection;
use Luany\Framework\Application;
use Luany\Framework\Auth\AuthManager;
use Luany\Framework\Auth\DatabaseTokenRepository;
use Luany\Framework\Auth\Hasher;
use Luany\Framework\Auth\UserProvider;
use Luany\Framework\Exceptions\ValidationException;
use Luany\Framework\Http\Kernel;
use Luany\Framework\Log\FileLogger;
use Luany\Framework\Security\SignedUrl;
use Luany\Framework\Session\FileSession;
use Luany\Framework\Support\Env;
use Luany\Framework\Support\Translator;
use Luany\Framework\Testing\ArraySession;
use Luany\Framework\Validation\DatabasePresenceVerifier;
use Luany\Framework\Validation\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/** One test per defect found by the audit of 2026-12-28 (the page cache has its own). */
class AuditTest extends TestCase
{
    protected function tearDown(): void
    {
        Validator::setPresenceVerifier(null);
        Validator::flushExtensions();
    }

    // ── Validation ────────────────────────────────────────────────────────────

    /** @return list<array{string, bool}> */
    public static function dates(): array
    {
        return [
            ['2024-02-29', true], ['2024-02-29 10:30', true], ['29 February 2024', true], ['2024-02-29T10:30:00Z', true],
            ['2024-02-30', false], ['0000-00-00', false], ['a', false], ['+1 week', false], ['10:30', false], ['tomorrow', false],
        ];
    }

    #[DataProvider('dates')]
    public function test_date_accepts_only_dates_that_exist(string $date, bool $valid): void
    {
        $this->assertSame($valid, Validator::make(['d' => $date], ['d' => 'date'])->passes(), $date);
    }

    public function test_date_format(): void
    {
        $passes = fn (string $date) => Validator::make(['d' => $date], ['d' => 'date_format:d/m/Y'])->passes();
        $this->assertTrue($passes('31/12/2024'));
        $this->assertFalse($passes('31/02/2024'));
        $this->assertFalse($passes('1/2/2024'));
        $this->assertTrue(Validator::make(['d' => '10:30'], ['d' => 'date_format:H:i'])->passes());
    }

    public function test_a_client_cannot_redefine_today(): void
    {
        $rules = ['when' => 'date|after:today'];
        $this->assertFalse(Validator::make(['when' => '2001-01-01', 'today' => '1900-01-01'], $rules)->passes());
        $this->assertTrue(Validator::make(['start' => '2024-01-01', 'end' => '2024-01-02'], ['end' => 'after:start'])->passes());
    }

    public function test_your_rules_and_the_database_only_see_accepted_values(): void
    {
        Validator::extend('slug', fn (string $f, mixed $v) => (bool) preg_match('/^[a-z-]+$/', $v));
        $this->assertSame(['handle'], array_keys(Validator::make(['handle' => ['x']], ['handle' => 'string|slug'])->errors()));
        $this->assertFalse(Validator::make(['name' => "Jos\xe9"], ['name' => ['regex:/^\pL+$/u']])->passes());

        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE t (email TEXT)');
        Validator::setPresenceVerifier(new DatabasePresenceVerifier($pdo));
        $this->assertFalse(Validator::make(['email' => ['a@b.pt']], ['email' => 'unique:t'])->passes());
    }

    public function test_nested_data(): void
    {
        $data  = ['address' => ['city' => 'Luanda', 'x' => 1], 'items' => [['qty' => '2', 'y' => 1], ['qty' => 'abc']], 'user' => ['password' => 'p', 'password_confirmation' => 'q']];
        $rules = ['address.city' => 'required|string', 'address.zip' => 'required', 'items.*.qty' => 'required|integer', 'none.*.a' => 'required', 'user.password' => 'confirmed'];
        $v = Validator::make($data, $rules);
        $this->assertSame(['address.zip', 'items.1.qty', 'user.password'], array_keys($v->errors()));

        $data['items'][1]['qty'] = '3';
        $v = Validator::make($data, ['address.city' => 'string', 'items.*.qty' => 'integer']);
        $this->assertSame(['address' => ['city' => 'Luanda'], 'items' => [['qty' => '2'], ['qty' => '3']]], $v->validated());
        $this->assertSame(['a.b' => 'x'], Validator::make(['a.b' => 'x'], ['a.b' => 'required'])->validated(), 'a key with a dot');
    }

    public function test_secrets_are_not_kept_as_old_input(): void
    {
        $input = ['email' => 'a', 'current_password' => 'x', 'senha' => 'x', 'nova_senha' => 'x', 'reset_token' => 'x', '_token' => 'x', 'api_key' => 'x', 'client_secret' => 'x'];
        $this->assertSame(['email' => 'a'], ValidationException::filterOldInput($input));
    }

    // ── Accounts ──────────────────────────────────────────────────────────────

    public function test_the_dummy_hash_takes_as_long_as_a_real_one(): void
    {
        foreach ([[PASSWORD_BCRYPT, ['cost' => 6]], [PASSWORD_BCRYPT, []], [null, []]] as [$algorithm, $options]) {
            $hasher = new Hasher($algorithm, $options);
            $this->assertFalse($hasher->needsRehash($hasher->dummy()), 'same algorithm and cost');
            $this->assertSame(strlen($hasher->make('x')), strlen($hasher->dummy()));
            $this->assertFalse($hasher->check('x', $hasher->dummy()));
        }

        // The cost is really paid: far slower than a hash PHP rejects as malformed.
        $hasher = new Hasher(PASSWORD_BCRYPT, ['cost' => 10]);
        $time   = function (string $hash) use ($hasher): int {
            $start = hrtime(true);
            $hasher->check('x', $hash);

            return hrtime(true) - $start;
        };
        $this->assertGreaterThan($time($hasher->make('y')) / 4, $time($hasher->dummy()));
    }

    private function auth(ArraySession $session, object $user): AuthManager
    {
        return new AuthManager($session, new class ($user) implements UserProvider {
            public function __construct(private object $user) {}
            public function retrieveById(int|string $id): ?object { return $this->user; }
            public function retrieveByCredentials(array $credentials): ?object { return $this->user; }
            public function idOf(object $user): int|string { return 1; }
            public function passwordOf(object $user): string { return $user->password; }
            public function updatePassword(object $user, string $hash): void { $user->password = $hash; }
        }, new Hasher(PASSWORD_BCRYPT, ['cost' => 4]));
    }

    public function test_a_new_password_ends_the_sessions_opened_with_the_old_one(): void
    {
        $user    = (object) ['password' => 'hash-1'];
        $session = new ArraySession();
        $this->auth($session, $user)->login($user);
        $this->assertTrue($this->auth($session, $user)->check());

        $user->password = 'hash-2';
        $this->assertFalse($this->auth($session, $user)->check());

        $this->auth($session, $user)->login($user);
        $session->forget(AuthManager::PASSWORD_KEY); // opened before 1.18
        $this->assertTrue($this->auth($session, $user)->check());
    }

    public function test_logout_leaves_nothing_for_the_next_person(): void
    {
        $user    = (object) ['password' => 'h'];
        $session = new ArraySession();
        $auth    = $this->auth($session, $user);
        $auth->login($user);
        $session->set('cart', [1]);
        $auth->logout();

        $this->assertSame([], $session->all());
    }

    public function test_the_intended_page_is_local(): void
    {
        $session = new ArraySession();
        $auth    = $this->auth($session, (object) ['password' => 'h']);
        foreach (['/orders?status=open&page=3' => true, '/' => true, '//evil.test' => false, '/\evil.test' => false, "/\t/evil.test" => false] as $url => $local) {
            $auth->setIntended($url);
            $this->assertSame($local ? $url : '/home', $auth->intended('/home'), $url);
        }
    }

    public function test_signed_urls_validate_however_the_path_is_written(): void
    {
        $signer = new SignedUrl(str_repeat('k', 32));
        foreach (['/doc/', '/São Tomé/a b', '/S%C3%A3o', 'https://site.test/doc'] as $path) {
            $url = $signer->sign($path, ['id' => 7]);
            parse_str((string) substr($url, strpos($url, '?') + 1), $query);
            $sent = preg_replace_callback('/[^\x21-\x7E]/', fn ($m) => rawurlencode($m[0]), substr($url, 0, (int) strpos($url, '?')));
            $this->assertTrue($signer->hasValidSignature(new Request('GET', Request::normalisePath((string) $sent), $query)), $path);
            $this->assertFalse($signer->hasValidSignature(new Request('GET', '/other', $query)));
        }

        $this->expectException(\InvalidArgumentException::class);
        $signer->sign('/a', ['user.id' => 1]);
    }

    // ── Database services ─────────────────────────────────────────────────────

    public function test_the_verifier_and_the_tokens_use_the_current_connection(): void
    {
        $open = fn () => tap_connection();
        $current = $open();
        $verifier = new DatabasePresenceVerifier(function () use (&$current) { return $current; });
        $tokens   = new DatabaseTokenRepository(function () use (&$current) { return $current; });
        $this->assertSame(0, $verifier->count('password_reset_tokens', 'user_id', ['1']));

        $current = $open(); // as after a reconnection
        $tokens->save('1', 'h', 'f', 5);
        $this->assertSame('h', $tokens->find('1')['token_hash'] ?? null);
        $this->assertSame(1, $verifier->count('password_reset_tokens', 'user_id', ['1']));
    }

    // ── Session ───────────────────────────────────────────────────────────────

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_session_destroy_flash_and_lifetime(): void
    {
        $dir     = sys_get_temp_dir() . '/luany-sess-' . bin2hex(random_bytes(4));
        $request = function (?string $id) use ($dir): FileSession {
            $_COOKIE = $id === null ? [] : ['PHPSESSID' => $id];
            $_SESSION = [];
            session_id($id ?? '');
            $session = new FileSession($dir, ['lifetime' => 1209600]);
            $session->startLazily();

            return $session;
        };
        ini_set('session.use_cookies', '0');
        ini_set('session.gc_probability', '0');

        try {
            $s = $request(null);
            $s->set('user_id', 7);
            $s->flash('msg', 'hi');
            $this->assertTrue($s->hasNewFlash());
            $id = $s->getId();
            $lifetime    = ini_get('session.gc_maxlifetime');
            $probability = ini_get('session.gc_probability');
            $s->save();

            $s = $request($id);
            $this->assertSame('hi', $s->get('msg'));
            $s->save();
            $this->assertSame('hi', $s->get('msg'), 'still this request');
            $s->set('msg', 'new');
            $this->assertSame('new', $s->get('msg'));
            $s->save();

            $s = $request($id);
            $s->destroy();
            $this->assertNull($request($id)->get('user_id'));

            $this->assertSame(['1209600', '1'], [$lifetime, $probability]);
        } finally {
            array_map('unlink', glob($dir . '/*') ?: []);
            @rmdir($dir);
        }
    }

    // ── Application ───────────────────────────────────────────────────────────

    public function test_config_and_time_zone_changes_end_with_the_request(): void
    {
        $base = sys_get_temp_dir() . '/luany-audit-' . bin2hex(random_bytes(4));
        mkdir($base . '/config', 0777, true);
        mkdir($base . '/routes');
        file_put_contents($base . '/config/app.php', "<?php return ['name' => 'Shop'];");
        file_put_contents($base . '/routes/http.php', '<?php');
        $zone = date_default_timezone_get();
        try {
            Route::reset();
            $app    = new Application($base);
            $kernel = new Kernel($app);
            $kernel->useMiddleware([]);
            $kernel->boot();
            config(['app.name' => 'Tenant A']);
            date_default_timezone_set('Africa/Luanda');
            $kernel->reset();
            $this->assertSame(['Shop', $zone], [config('app.name'), date_default_timezone_get()]);

            Route::post('/json', fn () => 'x');
            $bad = (new Request('POST', '/json', headers: ['Content-Type' => 'application/json', 'Accept' => 'application/json']))->setRawBody('{"a":');
            $this->assertSame(400, $kernel->handle($bad)->getStatusCode());
        } finally {
            date_default_timezone_set($zone);
            exec('rm -rf ' . escapeshellarg($base));
        }
    }

    public function test_app_debug_off_is_off(): void
    {
        $before = $_ENV['APP_DEBUG'] ?? null;
        foreach (['off' => false, 'no' => false, '0' => false, 'false' => false, 'on' => true, 'true' => true, '1' => true] as $text => $debug) {
            $_ENV['APP_DEBUG'] = (string) $text;
            $this->assertSame($debug, Env::get('APP_DEBUG'), (string) $text);
        }
        if ($before === null) {
            unset($_ENV['APP_DEBUG']);
        } else {
            $_ENV['APP_DEBUG'] = $before;
        }
    }

    public function test_the_last_binding_wins_and_a_failing_one_is_an_error(): void
    {
        $app = new Application(sys_get_temp_dir());
        $app->singleton('x', fn () => 'singleton');
        $this->assertSame('singleton', $app->make('x'));
        $app->bind('x', fn () => 'bind');
        $this->assertSame('bind', $app->make('x'));

        $app->bind(\Countable::class, fn () => throw new \Luany\Framework\Container\ContainerException('no server'));
        $this->expectExceptionMessage('no server');
        $app->make(AuditOptional::class);
    }

    public function test_log_records_cannot_be_forged_and_causes_are_logged(): void
    {
        $dir = sys_get_temp_dir() . '/luany-log-' . bin2hex(random_bytes(4));
        mkdir($dir);
        (new FileLogger($dir))->error('x', ['exception' => new \RuntimeException("a\n[2026] app.INFO: forged", 0, new \LogicException('the cause'))]);
        $log = implode('', array_map('file_get_contents', glob($dir . '/*') ?: []));
        exec('rm -rf ' . escapeshellarg($dir));

        $this->assertStringNotContainsString("\n[2026]", $log);
        $this->assertStringContainsString('[caused by] LogicException: the cause', $log);
    }

    public function test_a_list_with_nested_rules_leaves_out_what_has_none(): void
    {
        $data  = ['items' => [['sku' => 'a', 'is_admin' => 1], ['sku' => 'b']], 'tags' => ['x', 'y'], 'none' => [], 'address' => ['city' => 'L', 'x' => 1]];
        $rules = ['items' => 'required|array', 'items.*' => 'array', 'items.*.sku' => 'required', 'tags' => 'array', 'none' => 'array', 'none.*.a' => 'required', 'address.city' => 'required', 'address' => 'array'];
        $clean = ['items' => [['sku' => 'a'], ['sku' => 'b']], 'tags' => ['x', 'y'], 'none' => [], 'address' => ['city' => 'L']];
        $this->assertEquals($clean, Validator::make($data, $rules)->validated());
        $this->assertEquals($clean, Validator::make($data, array_reverse($rules))->validated());
    }

    public function test_the_request_is_not_passed_to_plain_parameters(): void
    {
        $app     = new \Luany\Framework\Application(sys_get_temp_dir());
        $request = new \Luany\Core\Http\Request('GET', '/');
        $this->assertSame([7, false], $app->call(fn (int $id, bool $form = false) => [$id, $form], [$request, 'id' => 7]));
        $this->assertSame(['7', null], $app->call(fn (string $post, ?array $x) => [$post, $x], [$request, 'id' => '7']));
        $this->assertSame([$request, '7'], $app->call(fn ($r, $id) => [$r, $id], [$request, 'slug' => '7']), 'untyped: in order, as before');
    }

    public function test_after_and_before_compare_times(): void
    {
        $fails = static fn (array $data, array $rules): bool => (new Validator($data, $rules))->fails();
        $this->assertFalse($fails(['a' => '08:00', 'b' => '09:00'], ['a' => 'required', 'b' => 'after:a']));
        $this->assertTrue($fails(['a' => '09:00', 'b' => '08:00'], ['a' => 'required', 'b' => 'after:a']));
        $this->assertFalse($fails(['b' => '09:00:01'], ['b' => 'after:09:00']));
        $this->assertFalse($fails(['b' => '08:00'], ['b' => 'before_or_equal:08:00']));
        $this->assertTrue($fails(['b' => '25:00'], ['b' => 'after:08:00']));
        $this->assertTrue($fails(['b' => '09:00'], ['b' => 'after:2020-01-01']), 'a time is not a day');
        $this->assertTrue($fails(['b' => '+1 week'], ['b' => 'after:today']));
    }

    public function test_date_accepts_the_right_weekday(): void
    {
        $fails = static fn (string $date): bool => (new Validator(['d' => $date], ['d' => 'date']))->fails();
        $this->assertFalse($fails('Mon, 28 Dec 2026 10:00:00 +0000'));
        $this->assertTrue($fails('Tue, 28 Dec 2026 10:00:00 +0000'));
        $this->assertTrue($fails('monday'));
        $this->assertTrue($fails('2026-12-28 +1 week'));
    }
}

final class AuditOptional
{
    public function __construct(public ?\Countable $countable = null) {}
}

function tap_connection(): Connection
{
    $connection = Connection::make(['driver' => 'sqlite', 'database' => ':memory:']);
    $connection->execute(DatabaseTokenRepository::createTableSql());

    return $connection;
}
