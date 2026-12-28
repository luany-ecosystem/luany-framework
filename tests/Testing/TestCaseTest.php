<?php

namespace Luany\Framework\Tests\Testing;

use Luany\Framework\Application;
use Luany\Framework\Testing\TestCase;
use PHPUnit\Framework\AssertionFailedError;

/** Testing\TestCase used as an application uses it, on tests/Fixtures/http-app. */
class TestCaseTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $environment = [];

    protected function setUp(): void
    {
        foreach (['APP_ENV' => 'testing', 'MAIL_MAILER' => 'array', 'MAIL_FROM_ADDRESS' => 'app@example.com', 'APP_URL' => 'http://localhost'] as $key => $value) {
            $this->environment[$key] = getenv($key);
            putenv("{$key}={$value}");
            $_ENV[$key] = $_SERVER[$key] = $value;
        }
        parent::setUp();
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $key => $value) {
            putenv($value === false ? $key : "{$key}={$value}");
            unset($_ENV[$key], $_SERVER[$key]);
        }
        parent::tearDown();
    }

    protected function createApplication(): Application
    {
        return require dirname(__DIR__) . '/Fixtures/http-app/bootstrap/app.php';
    }

    private function assertFails(string $message, callable $assertion): void
    {
        try {
            $assertion();
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString($message, $e->getMessage());

            return;
        }
        $this->fail("Should have failed with [{$message}].");
    }

    public function test_a_form_from_the_post_to_the_page_with_the_message(): void
    {
        $this->migrate();

        $response = $this->post('/notes', ['title' => '<b>Olá</b>'])->assertRedirect('/notes')->assertValid();
        $this->follow($response)->assertOk()->assertSee('<b>Olá</b>')->assertSeeHtml('<p>flash</p>');
        $this->get('/notes')->assertDontSee('flash'); // one request only

        $this->assertDatabaseHas('notes', ['title' => '<b>Olá</b>']);
        $this->assertDatabaseMissing('notes', ['title' => 'other']);
        $this->assertDatabaseCount('notes', 1);
        $this->assertFails('Wrong number of rows', fn () => $this->assertDatabaseCount('notes', 2));
        $this->assertFails('No row in [notes]', fn () => $this->assertDatabaseHas('notes', ['title' => 'other']));
    }

    public function test_every_test_has_an_empty_database(): void
    {
        $this->migrate();
        $this->assertDatabaseCount('notes', 0);
    }

    public function test_validation_errors(): void
    {
        $this->migrate();

        $this->post('/notes', ['title' => ''])->assertRedirect('/notes')->assertInvalid('title')->assertSessionHas('errors');
        $this->json('POST', '/notes', ['title' => str_repeat('x', 30)])->assertStatus(422)->assertInvalid(['title']);
        $response = $this->post('/notes', ['title' => '']);
        $this->assertFails('Validation errors:', fn () => $response->assertOk());
        $this->assertFails('No validation error for [body]', fn () => $response->assertInvalid('body'));
        $this->assertFails('Validation failed', fn () => $response->assertValid());
    }

    public function test_csrf_is_sent_unless_asked_not_to(): void
    {
        $this->migrate();
        $this->post('/notes', ['title' => 'a'])->assertRedirect('/notes');
        $this->withoutCsrfToken()->post('/notes', ['title' => 'b'])->assertForbidden();
        $this->assertDatabaseCount('notes', 1);
    }

    public function test_json_headers_query_and_cookies(): void
    {
        $this->migrate();
        $this->post('/notes', ['title' => 'a']);

        $this->json('GET', '/api/notes/1?q=x+y')
            ->assertOk()->assertHeader('content-type')
            ->assertJson(['data' => ['title' => 'a']])->assertJsonPath('q', 'x y');
        $this->assertFails('The JSON is different', fn () => $this->get('/api/notes/1')->assertJson(['data' => ['title' => 'b']]));
        $this->assertFails('The JSON is different', fn () => $this->get('/api/notes/1')->assertJson(['data' => []]));
        $this->assertFails('is not JSON', fn () => $this->get('/notes')->json());

        $this->get('/cookie');
        $echo = $this->withHeaders(['X-Team' => 'blue'])->put('/echo', ['n' => 1]);
        $echo->assertJson(['method' => 'PUT', 'body' => ['n' => 1], 'ip' => $this->ip, 'x' => 'blue', 'secret' => 'yes é']);

        $this->get('/forget');
        $this->assertNull($this->put('/echo')->json('secret'));
    }

    public function test_a_failure_says_what_the_application_threw(): void
    {
        $response = $this->get('/broken')->assertStatus(500);
        $this->assertInstanceOf(\DomainException::class, $response->exception);
        $this->assertFails('The application threw DomainException: stock is negative', fn () => $response->assertOk());
        $this->assertNull($this->get('/cookie')->exception);

        $this->withoutExceptionHandling();
        $this->expectException(\DomainException::class);
        $this->get('/broken');
    }

    public function test_status_redirect_and_loop_assertions(): void
    {
        $this->get('/nope')->assertNotFound();
        $this->assertFails('Expected a redirect', fn () => $this->get('/cookie')->assertRedirect());
        $this->assertFails('Redirected somewhere else', fn () => $this->get('/loop')->assertRedirect('/x'));
        $this->get('/loop')->assertRedirect('http://localhost/loop');
        $this->assertFails('More than 10 redirects', fn () => $this->follow($this->get('/loop')));
    }

    public function test_emails(): void
    {
        $this->get('/mail')->assertOk();
        $this->assertCount(1, $this->emails());
        $this->assertSame('Hi', $this->emails()[0]->subject);
    }

    public function test_a_new_visitor_has_another_session_and_address(): void
    {
        [$id, $ip] = [$this->session->getId(), $this->ip];
        $this->session->set('cart', [1]);
        $this->asNewVisitor();

        $this->assertFalse($this->session->has('cart'));
        $this->assertNotSame([$id, $ip], [$this->session->getId(), $this->ip]);
    }

    public function test_migrate_is_refused_outside_testing(): void
    {
        $_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = 'production';
        putenv('APP_ENV=production');
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('APP_ENV=testing');
        $this->migrate();
    }
}
