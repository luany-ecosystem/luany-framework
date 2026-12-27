<?php

namespace Luany\Framework\Cache;

use Luany\Core\Http\Request;
use Luany\Core\Http\Response;
use Luany\Framework\Contracts\ResetsAfterRequest;
use Luany\Framework\Security\CsrfToken;

/**
 * Automatic page cache for routes marked with ->cache(ttl: …).
 *
 * A page is stored when it was rendered for an anonymous visitor: GET, status
 * 200, no cookie set, a session holding nothing but the CSRF token, nothing
 * written to the database. It is stored with the tags of everything it read (QueryRecorder)
 * and the versions those tags had before the reads. It is served while the
 * epoch, every one of those versions and its TTL still hold — that is, until
 * the data it shows changes through the application.
 *
 * In debug mode stored pages are checked but never served: templates change
 * without changing data, so the page is always rendered and X-Luany-Cache
 * says what production would do (hit, miss or bypass with the reason).
 *
 * Variants: scheme, host, path, query string, locale, and HTML vs JSON.
 * Requests with an Authorization header, or whose session holds anything but
 * the CSRF token (signed in, flash messages, old input, a cart…), are never
 * served from or stored in the cache.
 *
 * CSRF: while a page is recorded, csrf_token() returns a placeholder and
 * touches no session; the stored page keeps the placeholder, and every
 * response — the one that stored it, and each one served from it — carries
 * the visitor's own token in its place.
 */
final class PageCache implements ResetsAfterRequest
{
    public const HEADER = 'X-Luany-Cache';

    /** Stands for the visitor's CSRF token in stored pages. Survives HTML, URL and JSON escaping. */
    public const CSRF_PLACEHOLDER = '__luany_csrf_token__';

    private ?string $key = null;

    private ?string $epoch = null;

    private ?string $bypass = null;

    /** Debug mode: the stored page was valid, but the page is rendered anyway. */
    private bool $debugHit = false;

    /** The CSRF service in placeholder mode while a page is recorded. */
    private ?CsrfToken $placeholding = null;

    /**
     * @param \Closure(Request): string       $locale        the locale the app will use for the request
     * @param (\Closure(): ?string)|null      $visitor       why the visitor's session makes the page personal, or null
     * @param (\Closure(): ?CsrfToken)|null   $csrf          the CSRF service, when the app has one
     * @param string                          $sessionCookie its Set-Cookie is the session's, judged by $visitor
     */
    public function __construct(
        private readonly FilePageStore $store,
        private readonly ?QueryRecorder $recorder,
        private readonly \Closure $locale,
        private readonly bool $debug = false,
        private readonly ?\Closure $visitor = null,
        private readonly ?\Closure $csrf = null,
        private readonly string $sessionCookie = 'PHPSESSID',
    ) {}

    public function store(): FilePageStore
    {
        return $this->store;
    }

    public function recorder(): ?QueryRecorder
    {
        return $this->recorder;
    }

    /**
     * The stored page for $request, when there is one that is still valid.
     */
    public function lookup(Request $request): ?Response
    {
        if ($this->reasonNotToCache($request, withSession: false) !== null) {
            return null;
        }

        $page = $this->store->get($this->key($request));
        if ($page === null) {
            return null;
        }

        if ($page['expires'] <= time()
            || !hash_equals($page['epoch'], $this->store->epoch())
            || $this->store->versions(array_map('strval', array_keys($page['versions']))) !== $page['versions']
            || ($this->visitor !== null && ($this->visitor)() !== null)) { // last: it may open the session
            return null;
        }

        if ($this->debug) {
            $this->debugHit = true; // rendered anyway: the template may have changed
            return null;
        }

        return new Response($request->method() === 'HEAD' ? '' : $this->personalise($page['body']), $page['status'], $page['headers']);
    }

    /**
     * Start recording what the request reads, when its page could be stored.
     */
    public function begin(Request $request): void
    {
        $debugHit = $this->debugHit; // set by lookup() for this same request
        $this->clear();
        $this->debugHit = $debugHit;
        $this->bypass = $this->reasonNotToCache($request);

        if ($this->bypass !== null) {
            return;
        }

        $this->key = $this->key($request);
        $this->epoch = $this->store->epoch();
        $this->recorder?->start();

        $csrf = $this->csrf !== null ? ($this->csrf)() : null;
        if ($csrf instanceof CsrfToken) {
            $csrf->usePlaceholder(self::CSRF_PLACEHOLDER);
            $this->placeholding = $csrf;
        }
    }

    /**
     * Store the page when the matched route asked for it and nothing makes it
     * personal. Returns the response, with X-Luany-Cache headers in debug mode.
     *
     * @param string|null $untracked why the database reads could not be recorded, if they could not
     */
    public function finish(Request $request, Response $response, ?string $untracked = null): Response
    {
        $this->placeholding?->usePlaceholder(null);
        $this->placeholding = null;

        $route = $request->attribute('route');
        $settings = is_array($route) ? ($route['cache'] ?? null) : null;
        $recording = $this->key !== null;
        $versions = $this->recorder?->versions() ?? [];
        $wrote = $this->recorder?->wrote() ?? false;
        $debugHit = $this->debugHit;
        $this->recorder?->stop();

        if (!is_array($settings)) {
            $this->clear();
            return $this->personaliseResponse($response);
        }

        $reason = $this->bypass;
        // The session after the page rendered: anything the page put in it makes it personal.
        $personal = $reason === null && $recording && $this->visitor !== null ? ($this->visitor)() : null;
        if ($reason === null) {
            $reason = match (true) {
                !$recording                        => 'not recorded',
                $response->getStatusCode() !== 200 => 'status ' . $response->getStatusCode(),
                $response->getCookies() !== [] || $this->setsCookies() => 'sets a cookie',
                $personal !== null                 => $personal,
                $wrote                             => 'wrote to the database',
                $untracked !== null                => $untracked,
                default                            => null,
            };
        }

        if ($reason !== null) {
            $this->clear();
            $response = $this->personaliseResponse($response);
            return $this->debug ? $response->header(self::HEADER, 'bypass')->header(self::HEADER . '-Reason', $reason) : $response;
        }

        $tags = array_map(static fn (mixed $tag): string => 'tag:' . $tag, (array) ($settings['tags'] ?? []));
        $versions += $this->store->versions($tags);
        ksort($versions);

        $headers = [];
        foreach ($response->getHeaders() as $name => $value) {
            if (stripos((string) $name, self::HEADER) !== 0) {
                $headers[(string) $name] = (string) $value;
            }
        }

        $this->store->put((string) $this->key, [
            'status'   => 200,
            'headers'  => $headers,
            'body'     => $response->getBody(),
            'expires'  => time() + max(1, (int) ($settings['ttl'] ?? 60)),
            'epoch'    => (string) $this->epoch,
            'versions' => $versions,
        ]);
        $this->clear();
        $response = $this->personaliseResponse($response);

        if ($this->debug) {
            $response->header(self::HEADER, $debugHit ? 'hit (rendered anyway: debug mode)' : 'miss');
            $response->header(self::HEADER . '-Tags', self::shortList(array_keys($versions)));
        }

        return $response;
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
        $this->placeholding?->usePlaceholder(null);
        $this->placeholding = null;
        $this->clear();
        $this->recorder?->reset();
    }

    /** The visitor's CSRF token in place of the placeholder (starts their session if needed). */
    private function personalise(string $body): string
    {
        if (!str_contains($body, self::CSRF_PLACEHOLDER)) {
            return $body;
        }
        $csrf = $this->csrf !== null ? ($this->csrf)() : null;

        return str_replace(self::CSRF_PLACEHOLDER, $csrf instanceof CsrfToken ? $csrf->token() : '', $body);
    }

    private function personaliseResponse(Response $response): Response
    {
        $body = $response->getBody();
        $personal = $this->personalise($body);

        return $personal === $body ? $response : $response->body($personal);
    }

    private function clear(): void
    {
        $this->key = null;
        $this->epoch = null;
        $this->bypass = null;
        $this->debugHit = false;
    }

    private function reasonNotToCache(Request $request, bool $withSession = true): ?string
    {
        if (!in_array($request->method(), ['GET', 'HEAD'], true)) {
            return 'method ' . $request->method();
        }
        if ($request->header('Authorization', '') !== '') {
            return 'authorization header';
        }

        return $withSession && $this->visitor !== null ? ($this->visitor)() : null;
    }

    private function key(Request $request): string
    {
        $query = $request->queryParams();
        ksort($query);

        return implode('|', [
            $request->isSecure() ? 'https' : 'http',
            strtolower((string) $request->header('Host', '')),
            $request->uri(),
            http_build_query($query),
            ($this->locale)($request),
            $request->expectsJson() ? 'json' : 'html',
        ]);
    }

    /** A cookie other than the session's (whose content the visitor check judges). */
    private function setsCookies(): bool
    {
        $session = 'set-cookie: ' . strtolower($this->sessionCookie) . '=';
        foreach (headers_list() as $header) {
            if (stripos($header, 'set-cookie:') === 0 && stripos($header, $session) !== 0) {
                return true;
            }
        }

        return false;
    }

    /** @param array<int, string> $tags */
    private static function shortList(array $tags): string
    {
        $shown = array_slice($tags, 0, 30);
        $more = count($tags) - count($shown);

        return implode(', ', $shown) . ($more > 0 ? ", … (+{$more})" : '');
    }
}
