<?php

namespace Luany\Framework\Cache;

use Luany\Core\Http\Request;
use Luany\Core\Http\Response;
use Luany\Framework\Contracts\ResetsAfterRequest;
use Luany\Framework\Security\CsrfToken;

/**
 * Automatic page cache for routes marked with ->cache(ttl: …).
 *
 * It wraps the route's action, inside every middleware: authentication, rate
 * limits, CORS and the rest run for each request, and what they add to a
 * response is never stored.
 *
 * A page is stored when the action rendered it for an anonymous visitor: GET,
 * status 200, no cookie set, a session holding nothing but the CSRF token,
 * nothing written to the database, and no cookie, header or address of the
 * visitor read from the Request (unless ->cache(vary: …) names it), nor an
 * attribute set by middleware that read one. It is
 * stored with the tags of everything it read (QueryRecorder) and the versions
 * those tags had before the reads. It is served while the epoch, every one of
 * those versions and its TTL still hold — that is, until the data it shows
 * changes through the application.
 *
 * In debug mode stored pages are checked but never served: templates change
 * without changing data, so the page is always rendered and X-Luany-Cache
 * says what production would do (hit, miss or bypass with the reason).
 *
 * Variants: scheme, host, path, query string, locale, HTML vs JSON, and what
 * the route names in vary.
 *
 * CSRF: while a page is recorded, csrf_token() returns a random placeholder
 * and touches no session. The stored page keeps it, and every response
 * carries the visitor's own token in its place. The placeholder is new for
 * each recording and never sent to anyone, so text written by users cannot
 * contain it.
 *
 * A store that cannot be read or written turns the cache off for the request
 * and is reported; it never breaks a page or a database write.
 */
final class PageCache implements ResetsAfterRequest
{
    public const HEADER = 'X-Luany-Cache';

    /** Known to every visitor through the address bar, or already in the key. */
    private const SHARED_READS = ['header:host', 'attribute:route'];

    /** The epoch when the request started, before anything was read. */
    private ?string $epoch = null;

    private readonly Recording $recording;

    /** The CSRF service in placeholder mode while a page is recorded. */
    private ?CsrfToken $placeholding = null;

    /**
     * @param \Closure(Request): string       $locale        the locale the app will use for the request
     * @param (\Closure(): ?string)|null      $visitor       why the visitor's session makes the page personal, or null
     * @param (\Closure(): ?CsrfToken)|null   $csrf          the CSRF service, when the app has one
     * @param string                          $sessionCookie its Set-Cookie is the session's, judged by $visitor
     * @param (\Closure(\Throwable): void)|null $report      told when the store cannot be used
     */
    public function __construct(
        private readonly FilePageStore $store,
        private readonly ?QueryRecorder $recorder,
        private readonly \Closure $locale,
        private readonly bool $debug = false,
        private readonly ?\Closure $visitor = null,
        private readonly ?\Closure $csrf = null,
        private readonly string $sessionCookie = 'PHPSESSID',
        private readonly ?\Closure $report = null,
    ) {
        $this->recording = $recorder?->recording() ?? new Recording($store);
    }

    public function store(): FilePageStore
    {
        return $this->store;
    }

    /** What the page being rendered depends on. */
    public function recording(): Recording
    {
        return $this->recording;
    }

    public function recorder(): ?QueryRecorder
    {
        return $this->recorder;
    }

    /**
     * Before the middleware of a request to a cached route: what they read
     * from the database may end up in the page (a menu shared with the views),
     * and so may what they read about the visitor (a request attribute).
     */
    public function prepare(Request $request): void
    {
        $request->trackReads();
        $this->epoch = $this->attempt(fn (): string => $this->store->epoch());
        $this->recording->start();
        $this->recorder?->forgetWrites();
    }

    /**
     * The page of a cached route: stored, or rendered by $action (and stored
     * when nothing makes it personal).
     *
     * @param array{ttl?: int, tags?: array<int, string>, vary?: array<int, string>} $settings of ->cache()
     * @param \Closure(): Response $action
     * @param \Closure(): ?string  $untracked why the database reads could not be recorded, if they could not
     */
    public function around(Request $request, array $settings, \Closure $action, \Closure $untracked): Response
    {
        try {
            // Null: a middleware passed on a request of its own, so nobody knows what it read.
            $before = $request->isTrackingReads() ? $request->reads() : null;
            $bypass = $this->reasonNotToCache($request);
            if ($bypass !== null) {
                return $this->bypassed($action(), $bypass);
            }

            if ($this->epoch === null) {
                $this->prepare($request);
            }
            $epoch = $this->epoch;
            if ($epoch === null) {
                return $this->bypassed($action(), 'the store cannot be used (see the log)');
            }

            $vary = array_map(self::readName(...), $settings['vary'] ?? []);
            $key  = $this->attempt(fn (): string => $this->key($request, $vary));
            if ($key === null) {
                return $this->bypassed($action(), 'an attribute in vary cannot be part of a key (see the log)');
            }
            $page = $this->attempt(fn (): ?array => $this->valid($key));
            if ($page !== null && !$this->debug) {
                return new Response($request->method() === 'HEAD' ? '' : $this->personalise($page['body'], $page['csrf']), $page['status'], $page['headers']);
            }
            if ($request->method() === 'HEAD') {
                return $this->bypassed($action(), 'HEAD: only GET pages are stored'); // its body is not the page's
            }

            return $this->record($request, $settings, $vary, $before, $key, $epoch, $action, $untracked, $page !== null);
        } finally {
            $this->stopPlaceholding();
            $this->recording->stop();
            $this->epoch = null;
        }
    }

    /**
     * @param array{ttl?: int, tags?: array<int, string>, vary?: array<int, string>} $settings
     * @param array<int, string> $vary
     * @param list<string>|null  $before what the middleware read about the visitor; null: unknown
     * @param \Closure(): Response $action
     * @param \Closure(): ?string  $untracked
     */
    private function record(Request $request, array $settings, array $vary, ?array $before, string $key, string $epoch, \Closure $action, \Closure $untracked, bool $stored): Response
    {
        $this->recorder?->forgetWrites(); // those of the middleware do not make the page the result of an action

        $placeholder = null;
        $csrf = $this->csrf !== null ? ($this->csrf)() : null;
        if ($csrf instanceof CsrfToken) {
            $placeholder = '__luany_csrf_' . bin2hex(random_bytes(16)) . '__';
            $csrf->usePlaceholder($placeholder);
            $this->placeholding = $csrf;
        }

        $cookies = $this->cookiesSent();
        $request->trackReads();
        $response = $action();
        $this->stopPlaceholding();

        $reads  = $this->visitorReads($request->reads(), $before, $vary);
        $reason = match (true) {
            $response instanceof \Luany\Core\Http\FileResponse => 'sends a file',
            $response->getStatusCode() !== 200 => 'status ' . $response->getStatusCode(),
            $response->getCookies() !== [] || $this->cookiesSent() !== $cookies => 'sets a cookie',
            $reads !== []                      => 'reads ' . implode(', ', $reads) . ' (one page for each value: ->cache(vary: [...]))',
            default                            => ($this->visitor !== null ? ($this->visitor)() : null) // anything the page put in the session
                ?? ($this->recorder?->wrote() ? 'wrote to the database' : null)
                ?? $untracked(),
        };

        if ($response instanceof \Luany\Core\Http\FileResponse) {
            return $this->bypassed($response, (string) $reason);
        }

        $body = $response->getBody();
        $used = $placeholder !== null && str_contains($body, $placeholder) ? $placeholder : null;

        if ($reason === null) {
            $versions = $this->recording->versions();
            $headers  = [];
            foreach ($response->getHeaders() as $name => $value) {
                $headers[(string) $name] = (string) $value;
            }
            $kept = $this->attempt(function () use ($settings, $key, $epoch, $headers, $body, $used, &$versions): bool {
                $versions += $this->store->versions(array_map(static fn (mixed $tag): string => 'tag:' . $tag, $settings['tags'] ?? []));
                ksort($versions);
                $this->store->put($key, [
                    'status'   => 200,
                    'headers'  => $headers,
                    'body'     => $body,
                    'csrf'     => $used,
                    'expires'  => min(time() + max(1, (int) ($settings['ttl'] ?? 60)), $this->recording->expires() ?? PHP_INT_MAX),
                    'epoch'    => $epoch,
                    'versions' => $versions,
                ]);

                return true;
            });
            if ($kept === null) {
                $reason = 'the store cannot be used (see the log)';
            } elseif ($this->debug) {
                $response->header(self::HEADER, $stored ? 'hit (rendered anyway: debug mode)' : 'miss');
                $response->header(self::HEADER . '-Tags', self::shortList(array_keys($versions)));
            }
        }

        if ($used !== null) {
            $response->body($this->personalise($body, $used));
        }

        return $reason !== null ? $this->bypassed($response, $reason) : $response;
    }

    /**
     * What the page read that another visitor may have otherwise. An attribute
     * counts when middleware read something about the visitor: it may come from
     * that, and even its absence may ("no beta cookie").
     *
     * @param list<string>       $reads
     * @param list<string>|null  $before
     * @param array<int, string> $vary
     * @return list<string>
     */
    private function visitorReads(array $reads, ?array $before, array $vary): array
    {
        $reads      = array_diff($reads, $vary, self::SHARED_READS);
        $attributes = array_filter($reads, static fn (string $read): bool => str_starts_with($read, 'attribute:'));
        $before     = array_filter(
            array_diff($before ?? ['a request of its own'], $vary, self::SHARED_READS),
            static fn (string $read): bool => !str_starts_with($read, 'attribute:')
        );

        return array_values(array_map(
            static fn (string $read): string => str_starts_with($read, 'attribute:') ? $read . ' (middleware used ' . implode(', ', $before) . ')' : $read,
            $before === [] ? array_diff($reads, $attributes) : $reads
        ));
    }

    /**
     * Invalidate tags of your own (route ->cache(tags: [...])), for data the
     * database cannot see.
     */
    public function forget(string ...$tags): void
    {
        $this->store->bump(array_map(static fn (string $tag): string => 'tag:' . $tag, $tags));
    }

    /** Forget every stored page. */
    public function flush(): void
    {
        $this->store->newEpoch();
    }

    public function resetAfterRequest(): void
    {
        $this->stopPlaceholding();
        $this->epoch = null;
        $this->recording->reset();
        $this->recorder?->reset();
    }

    /**
     * The stored page for $key while it still holds.
     *
     * @return array{status: int, headers: array<string, string>, body: string, csrf: ?string, expires: int, epoch: string, versions: array<string, string>}|null
     */
    private function valid(string $key): ?array
    {
        $page = $this->store->get($key);

        return $page === null
            || $page['expires'] <= time()
            || !hash_equals($page['epoch'], $this->store->epoch())
            || $this->store->versions(array_map('strval', array_keys($page['versions']))) !== $page['versions']
            ? null : $page;
    }

    /** The visitor's CSRF token in place of the page's placeholder (starts their session if needed). */
    private function personalise(string $body, ?string $placeholder): string
    {
        if ($placeholder === null) {
            return $body;
        }
        $csrf = $this->csrf !== null ? ($this->csrf)() : null;

        return str_replace($placeholder, $csrf instanceof CsrfToken ? $csrf->token() : '', $body);
    }

    private function stopPlaceholding(): void
    {
        $this->placeholding?->usePlaceholder(null);
        $this->placeholding = null;
    }

    private function bypassed(Response $response, string $reason): Response
    {
        return $this->debug ? $response->header(self::HEADER, 'bypass')->header(self::HEADER . '-Reason', $reason) : $response;
    }

    /**
     * Use the store; when that fails, report it and return null.
     *
     * @template T
     * @param \Closure(): T $use
     * @return T|null
     */
    private function attempt(\Closure $use): mixed
    {
        try {
            return $use();
        } catch (\Throwable $e) {
            if ($this->report !== null) {
                ($this->report)($e);
            }

            return null;
        }
    }

    private function reasonNotToCache(Request $request): ?string
    {
        if (!in_array($request->method(), ['GET', 'HEAD'], true)) {
            return 'method ' . $request->method();
        }
        if ($request->header('Authorization', '') !== '') {
            return 'authorization header';
        }

        return $this->visitor !== null ? ($this->visitor)() : null;
    }

    /** @param array<int, string> $vary */
    private function key(Request $request, array $vary): string
    {
        $query = $request->queryParams();
        ksort($query);

        $values = [];
        foreach ($vary as $read) {
            [$kind, $name] = explode(':', $read, 2);
            $values[$read] = match ($kind) {
                'cookie'    => $request->cookie($name),
                'attribute' => $request->attribute($name),
                default     => $request->header($name),
            };
        }

        return implode('|', [
            $request->isSecure() ? 'https' : 'http',
            strtolower((string) $request->header('Host', '')),
            $request->uri(),
            http_build_query($query),
            ($this->locale)($request),
            $request->expectsJson() ? 'json' : 'html',
            ...($values === [] ? [] : [serialize($values)]),
        ]);
    }

    /** "header:X_Country" → "header:x-country", as Request::reads() names it. */
    private static function readName(string $vary): string
    {
        return str_starts_with($vary, 'header:') ? strtolower(str_replace('_', '-', $vary)) : $vary;
    }

    /**
     * The cookies PHP will send, except the session's (whose content the visitor check judges).
     *
     * @return list<string>
     */
    private function cookiesSent(): array
    {
        $session = 'set-cookie: ' . strtolower($this->sessionCookie) . '=';

        return array_values(array_filter(
            headers_list(),
            static fn (string $header): bool => stripos($header, 'set-cookie:') === 0 && stripos($header, $session) !== 0
        ));
    }

    /** @param array<int, string> $tags */
    private static function shortList(array $tags): string
    {
        $shown = array_slice($tags, 0, 30);
        $more = count($tags) - count($shown);

        return implode(', ', $shown) . ($more > 0 ? ", … (+{$more})" : '');
    }
}
