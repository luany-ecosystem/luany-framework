<?php

namespace Luany\Framework\Testing;

use Luany\Core\Http\Response;
use Luany\Framework\Contracts\SessionInterface;
use PHPUnit\Framework\Assert;

/**
 * A response with assertions. Every assertion returns $this:
 *
 *   $this->get('/posts')->assertOk()->assertSee('First post');
 *
 * When a status is not the expected one and the application threw, the failure
 * message says what was thrown and where.
 */
final class TestResponse
{
    public function __construct(
        public readonly Response $response,
        private readonly SessionInterface $session,
        public readonly ?\Throwable $exception = null,
    ) {}

    // ── Reading ───────────────────────────────────────────────────────────────

    public function status(): int
    {
        return $this->response->getStatusCode();
    }

    public function body(): string
    {
        return $this->response->getBody();
    }

    public function header(string $name): ?string
    {
        foreach ($this->response->getHeaders() as $key => $value) {
            if (strcasecmp((string) $key, $name) === 0) {
                return $value;
            }
        }

        return null;
    }

    /** The decoded JSON body, or one value of it: json('data.0.title'). */
    public function json(?string $path = null): mixed
    {
        $data = json_decode($this->body(), true);
        Assert::assertSame(JSON_ERROR_NONE, json_last_error(), 'The response is not JSON: ' . $this->excerpt());

        foreach ($path === null ? [] : explode('.', $path) as $key) {
            Assert::assertTrue(is_array($data) && array_key_exists($key, $data), "The JSON has no [{$path}]: " . $this->excerpt());
            $data = $data[$key];
        }

        return $data;
    }

    // ── Status ────────────────────────────────────────────────────────────────

    public function assertStatus(int $status): self
    {
        Assert::assertSame($status, $this->status(), $this->context());

        return $this;
    }

    public function assertOk(): self
    {
        return $this->assertStatus(200);
    }

    public function assertNotFound(): self
    {
        return $this->assertStatus(404);
    }

    public function assertForbidden(): self
    {
        return $this->assertStatus(403);
    }

    /** A redirect, to $url when given ("/posts" and "http://localhost/posts" are the same). */
    public function assertRedirect(?string $url = null): self
    {
        Assert::assertTrue($this->response->isRedirect(), "Expected a redirect, got {$this->status()}." . $this->context());
        if ($url !== null) {
            Assert::assertSame(self::local($url), self::local((string) $this->header('Location')), 'Redirected somewhere else.' . $this->context());
        }

        return $this;
    }

    // ── Content ───────────────────────────────────────────────────────────────

    /** The page shows $text, escaped as {{ }} writes it. */
    public function assertSee(string $text): self
    {
        return $this->assertSeeHtml(self::escape($text));
    }

    public function assertDontSee(string $text): self
    {
        Assert::assertStringNotContainsString(self::escape($text), $this->body(), "The page shows [{$text}].");

        return $this;
    }

    /** The body contains $html exactly as given. */
    public function assertSeeHtml(string $html): self
    {
        Assert::assertTrue(str_contains($this->body(), $html), "The body does not contain [{$html}]: " . $this->excerpt() . $this->context());

        return $this;
    }

    /**
     * The JSON has these values; other keys are ignored.
     *
     * @param array<int|string, mixed> $expected
     */
    public function assertJson(array $expected): self
    {
        $actual = $this->json();
        Assert::assertIsArray($actual, $this->excerpt());
        Assert::assertSame($expected, self::only($actual, $expected), 'The JSON is different.' . $this->context());

        return $this;
    }

    public function assertJsonPath(string $path, mixed $expected): self
    {
        Assert::assertSame($expected, $this->json($path), "Wrong value in [{$path}].");

        return $this;
    }

    public function assertHeader(string $name, ?string $value = null): self
    {
        Assert::assertNotNull($this->header($name), "The response has no [{$name}] header.");
        if ($value !== null) {
            Assert::assertSame($value, $this->header($name), "Wrong [{$name}] header.");
        }

        return $this;
    }

    // ── Validation and session ────────────────────────────────────────────────

    /**
     * Validation failed on these fields: errors flashed to the session, or in
     * the JSON of a 422 response.
     *
     * @param string|list<string> $fields
     */
    public function assertInvalid(string|array $fields): self
    {
        $errors = $this->errors();
        foreach ((array) $fields as $field) {
            Assert::assertArrayHasKey($field, $errors, "No validation error for [{$field}]; errors: " . json_encode($errors, JSON_UNESCAPED_UNICODE) . $this->context());
        }

        return $this;
    }

    public function assertValid(): self
    {
        Assert::assertSame([], $this->errors(), 'Validation failed.');

        return $this;
    }

    /** The session holds $key now, flash messages of this request included. */
    public function assertSessionHas(string $key, mixed $value = null): self
    {
        Assert::assertTrue($this->session->has($key), "The session has no [{$key}]." . $this->context());
        if ($value !== null) {
            Assert::assertSame($value, $this->session->get($key), "Wrong [{$key}] in the session.");
        }

        return $this;
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function errors(): array
    {
        $json   = $this->status() === 422 ? json_decode($this->body(), true) : null;
        $errors = is_array($json) ? ($json['errors'] ?? []) : $this->session->get('errors', []);

        return is_array($errors) ? $errors : [];
    }

    /**
     * The part of $actual with the keys of $expected, at every level.
     *
     * @param array<int|string, mixed> $actual
     * @param array<int|string, mixed> $expected
     * @return array<int|string, mixed>
     */
    private static function only(array $actual, array $expected): array
    {
        $part = [];
        foreach ($expected as $key => $value) {
            if (array_key_exists($key, $actual)) {
                // An empty list in $expected means empty, not "anything".
                $part[$key] = is_array($value) && $value !== [] && is_array($actual[$key]) ? self::only($actual[$key], $value) : $actual[$key];
            }
        }

        return $part;
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Without scheme and host when they are the test's own. */
    private static function local(string $url): string
    {
        $path = (string) preg_replace('#^https?://localhost(?::\d+)?(?=/|$)#', '', $url);

        return $path === '' ? '/' : $path;
    }

    private function excerpt(): string
    {
        $text = trim((string) preg_replace('/\s+/', ' ', strip_tags((string) preg_replace('#<(style|script|head)\b.*?</\1>#si', '', $this->body()))));

        return mb_strimwidth($text, 0, 300, '…', 'UTF-8');
    }

    private function context(): string
    {
        $context = '';
        if ($this->response->isRedirect()) {
            $context .= "\nLocation: " . $this->header('Location');
        }
        if ($this->errors() !== []) {
            $context .= "\nValidation errors: " . json_encode($this->errors(), JSON_UNESCAPED_UNICODE);
        }
        if ($this->exception !== null) {
            $context .= sprintf("\nThe application threw %s: %s\n  at %s:%d", $this->exception::class, $this->exception->getMessage(), $this->exception->getFile(), $this->exception->getLine());
        }

        return $context;
    }
}
