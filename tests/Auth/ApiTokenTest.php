<?php

namespace Luany\Framework\Tests\Auth;

use Luany\Core\Http\Response;
use Luany\Core\Routing\Route;
use Luany\Framework\Application;
use Luany\Framework\Auth\ApiTokens;
use Luany\Framework\Http\Middleware\Authenticate;
use Luany\Framework\Http\Middleware\AuthenticateToken;
use Luany\Framework\Http\Middleware\Can;
use Luany\Framework\Testing\TestCase;

/** Through the fixture app of Fixtures/http-app, which checks CSRF on every route. */
final class ApiTokenTest extends TestCase
{
    private FakeUser $ana;
    private FakeUser $rui;

    protected function createApplication(): Application
    {
        return require dirname(__DIR__) . '/Fixtures/http-app/bootstrap/app.php';
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['auth.model' => FakeUser::class]);
        app('config')->keep(); // also after the first request
        FakeUser::$rows = [1 => ['id' => 1, 'role' => 'manager', 'password' => 'a'], 2 => ['id' => 2, 'role' => '', 'password' => 'b']];
        [$this->ana, $this->rui] = [new FakeUser(FakeUser::$rows[1]), new FakeUser(FakeUser::$rows[2])];

        $pdo = app('db');
        $this->assertInstanceOf(\PDO::class, $pdo);
        $pdo->exec('DROP TABLE IF EXISTS api_tokens');
        foreach (ApiTokens::createTableSql() as $sql) {
            $pdo->exec($sql);
        }

        $who = fn () => Response::json(['id' => auth()->id(), 'token' => auth()->token()?->name]);
        Route::get('/api/me', $who)->middleware(AuthenticateToken::class);
        Route::post('/api/orders', $who)->middleware(new AuthenticateToken('orders.write'));
        Route::post('/web', $who);
        Route::post('/account', $who)->middleware(Authenticate::class);
        gate()->define('see-reports', fn (FakeUser $user) => $user->role === 'manager');
        Route::get('/api/reports', $who)->middleware([AuthenticateToken::class, new Can('see-reports')]);
    }

    protected function tearDown(): void
    {
        FakeUser::$rows = [];
        parent::tearDown();
    }

    /** @return array<string, string> */
    private static function bearer(string $token): array
    {
        return ['Authorization' => "Bearer {$token}"];
    }

    public function test_a_token_identifies_its_user(): void
    {
        $token = apiTokens()->create($this->rui, 'Mobile');
        $this->get('/api/me', self::bearer($token))->assertOk()->assertJson(['id' => 2, 'token' => 'Mobile']);
        $this->get('/api/me', ['Authorization' => "bearer  {$token}"])->assertOk();
    }

    public function test_what_is_not_a_valid_token_gets_401(): void
    {
        $token   = apiTokens()->create($this->rui, 'Mobile');
        $expired = apiTokens()->create($this->rui, 'Old', expiresIn: 5);
        app('db')->exec("UPDATE api_tokens SET expires_at = " . time() . " WHERE name = 'Old'");
        $id = apiTokens()->of($this->rui)[0]->id;
        foreach ([[], self::bearer($expired), self::bearer(substr($token, 0, -1) . 'x'), self::bearer($id), self::bearer(hash('sha256', $token)), self::bearer("' OR 1=1 --"), ['Authorization' => "Basic {$token}"], ['Authorization' => 'Bearer'], self::bearer($token . "\n")] as $headers) {
            $response = $this->get('/api/me', $headers);
            $this->assertSame(401, $response->status(), json_encode($headers) ?: '');
            $this->assertStringStartsWith('Bearer', (string) $response->header('WWW-Authenticate'));
        }
        unset(FakeUser::$rows[2]);
        $this->get('/api/me', self::bearer($token))->assertStatus(401);
    }

    public function test_the_secret_is_not_stored(): void
    {
        $token = apiTokens()->create($this->rui, 'Mobile');
        $row   = json_encode(app('db')->query('SELECT * FROM api_tokens')->fetch(\PDO::FETCH_ASSOC));
        $this->assertStringNotContainsString(substr($token, 6), (string) $row);
        $this->assertStringContainsString(hash('sha256', $token), (string) $row);
        $this->assertStringNotContainsString(hash('sha256', $token), print_r(apiTokens()->of($this->rui), true));
    }

    public function test_abilities_and_rules(): void
    {
        $read  = apiTokens()->create($this->ana, 'r', ['orders.read']);
        $write = apiTokens()->create($this->ana, 'w', ['orders.read', 'orders.write']);
        $none  = apiTokens()->create($this->ana, 'n', []);
        $refused = $this->post('/api/orders', [], self::bearer($read))->assertStatus(403);
        $this->assertNull($refused->header('WWW-Authenticate'), 'PHP would send 401');
        $this->post('/api/orders', [], self::bearer($none))->assertStatus(403);
        $this->post('/api/orders', [], self::bearer($write))->assertOk();
        $this->get('/api/reports', self::bearer($read))->assertOk();
        $this->get('/api/reports', self::bearer(apiTokens()->create($this->rui, 'x')))->assertStatus(403);
    }

    public function test_the_session_does_not_count_on_token_routes(): void
    {
        $this->actingAs($this->ana);
        $this->get('/api/me')->assertStatus(401);
        $this->get('/api/me', self::bearer('wrong'))->assertStatus(401);
        $this->get('/api/me', self::bearer(apiTokens()->create($this->rui, 'x')))->assertJson(['id' => 2]);
    }

    public function test_a_bearer_header_does_not_turn_the_csrf_check_off_for_a_session(): void
    {
        $this->withoutCsrfToken();
        $this->post('/web')->assertStatus(403);
        $this->post('/api/orders', [], self::bearer(apiTokens()->create($this->rui, 'x')))->assertOk();

        $this->actingAs($this->ana);
        $this->post('/web')->assertStatus(403);
        $this->post('/web', [], self::bearer('anything'))->assertOk()->assertJson(['id' => null]);
        $this->post('/account', [], self::bearer('anything') + ['Accept' => 'application/json'])->assertStatus(401);
    }

    public function test_listing_revoking_and_last_use(): void
    {
        $tokens = apiTokens();
        $token  = $tokens->create($this->ana, 'Mobile', ['a', 'b'], 60);
        $tokens->create($this->rui, 'Other');
        [$listed] = $tokens->of($this->ana);
        $this->assertSame(['Mobile', ['a', 'b'], null], [$listed->name, $listed->abilities, $listed->lastUsedAt]);
        $this->assertEqualsWithDelta(time() + 60, $listed->expiresAt, 2);

        $this->assertNotNull($tokens->authenticate($token));
        $this->assertEqualsWithDelta(time(), $tokens->of($this->ana)[0]->lastUsedAt, 2);

        $this->assertFalse($tokens->revoke($this->rui, $listed->id), 'not theirs');
        $this->assertNotNull($tokens->authenticate($token));
        $this->assertTrue($tokens->revoke($this->ana, $listed->id));
        $this->assertNull($tokens->authenticate($token));
        $this->assertSame(1, $tokens->revokeAll($this->rui));

        $tokens->create($this->ana, 'old', expiresIn: 1);
        app('db')->exec('UPDATE api_tokens SET expires_at = 1');
        $tokens->create($this->ana, 'forever');
        $this->assertSame(1, $tokens->prune());
        $this->assertCount(1, $tokens->of($this->ana));
        $this->expectException(\InvalidArgumentException::class);
        $tokens->create($this->ana, 'x', expiresIn: 0);
    }
}
