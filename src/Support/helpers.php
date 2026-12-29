<?php

use Luany\Framework\Application;
use Luany\Framework\Support\Env;
use Luany\Core\Http\Response;

if (!function_exists('app')) {
    /**
     * Get the Application instance or resolve a binding from the container.
     *
     * Usage:
     *   app()                  → Application instance
     *   app('db')              → resolved 'db' binding
     *   app(MyService::class)  → resolved MyService
     */
    function app(?string $abstract = null): mixed
    {
        $instance = Application::getInstance();

        if ($abstract === null) {
            return $instance;
        }

        return $instance->make($abstract);
    }
}

if (!function_exists('env')) {
    /**
     * Get an environment variable value.
     *
     * Usage:
     *   env('APP_NAME', 'Luany')
     *   env('DB_PORT', 3306)
     */
    function env(string $key, mixed $default = null): mixed
    {
        return Env::get($key, $default);
    }
}

if (!function_exists('base_path')) {
    /**
     * Get the absolute path to the application root.
     *
     * Usage:
     *   base_path()              → /var/www/my-app
     *   base_path('config')      → /var/www/my-app/config
     *   base_path('routes/http.php')
     */
    function base_path(string $path = ''): string
    {
        return Application::getInstance()->basePath($path);
    }
}

if (!function_exists('view')) {
    /**
     * Render a view using the LTE engine.
     * The engine must be registered as 'view' in the container.
     *
     * Usage:
     *   view('pages.home', ['user' => $user])
     *   return Response::make(view('pages.dashboard', $data));
     */
    /** @param array<string, mixed> $data */
    function view(string $name, array $data = []): string
    {
        /** @var \Luany\Lte\Engine $engine */
        $engine = app('view');
        return $engine->render($name, $data);
    }
}

if (!function_exists('redirect')) {
    /**
     * Create a redirect Response.
     *
     * Usage:
     *   return redirect('/dashboard');
     *   return redirect('/login', 301);
     */
    function redirect(string $url, int $status = 302): Response
    {
        return Response::redirect($url, $status);
    }
}

if (!function_exists('response')) {
    /**
     * Create a Response instance.
     *
     * Usage:
     *   return response('<h1>Hello</h1>');
     *   return response('<h1>Created</h1>', 201);
     */
    function response(string $body = '', int $status = 200): Response
    {
        return Response::make($body, $status);
    }
}

if (!function_exists('__')) {
    /**
     * Translate a key using the bound Translator instance.
     *
     * Usage:
     *   __('nav.home')
     *   __('footer.copyright', ['year' => date('Y'), 'name' => 'Luany'])
     */
    /** @param array<string, string> $replace */
    function __(string $key, array $replace = []): string
    {
        /** @var \Luany\Framework\Support\Translator $translator */
        $translator = app('translator');
        return $translator->get($key, $replace);
    }
}

if (!function_exists('locale')) {
    /**
     * Return the currently active locale code.
     *
     * Usage:
     *   locale()           → 'en' | 'pt'
     *   locale() === 'pt'  → true
     */
    function locale(): string
    {
        return app('translator')->getLocale();
    }
}

if (!function_exists('config')) {
    /**
     * Get the configuration repository, get a value, or set values.
     *
     * Usage:
     *   config()                          // Config repository instance
     *   config()->set('app.debug', true)  // runtime override
     *   config('app.name')                // value
     *   config('app.missing', 'default')  // fallback
     *   config(['app.debug' => true])     // set one or more values
     *
     * @param string|array<string, mixed>|null $key
     */
    function config(string|array|null $key = null, mixed $default = null): mixed
    {
        /** @var \Luany\Framework\Support\Config $config */
        $config = app('config');

        if ($key === null) {
            return $config;
        }

        if (is_array($key)) {
            foreach ($key as $name => $value) {
                $config->set((string) $name, $value);
            }
            return null;
        }

        return $config->get($key, $default);
    }
}

if (!function_exists('cache')) {
    /**
     * Values kept between requests.
     *
     *   cache()->remember('rates', 3600, fn () => $api->rates());
     *   cache()->remember('stats', 3600, fn () => Order::query()->count(), watch: true);
     *   cache()->put('key', $value, 60);   cache()->get('key');   cache()->forget('key');
     */
    function cache(): \Luany\Framework\Cache\Cache
    {
        $cache = app('cache');
        if (!$cache instanceof \Luany\Framework\Cache\Cache) {
            throw new \RuntimeException('Container entry [cache] must be a ' . \Luany\Framework\Cache\Cache::class . ' instance.');
        }

        return $cache;
    }
}

if (!function_exists('page_cache')) {
    /**
     * The automatic page cache (routes with ->cache(ttl: …)), or null when it is
     * turned off.
     *
     *   page_cache()?->forget('menu');   // tags given to ->cache(tags: ['menu'])
     *   page_cache()?->flush();          // every stored page
     */
    function page_cache(): ?\Luany\Framework\Cache\PageCache
    {
        $app = \Luany\Framework\Application::getInstance();
        if (!$app->has('page_cache')) {
            return null;
        }
        $pages = $app->make('page_cache');

        return $pages instanceof \Luany\Framework\Cache\PageCache ? $pages : null;
    }
}

if (!function_exists('session')) {
    /**
     * Get the session instance, or get/set a session value.
     *
     * Usage:
     *   session()                    // SessionInterface instance
     *   session('user_id')           // get value
     *   session('user_id', 'default') // get with fallback
     */
    function session(?string $key = null, mixed $default = null): mixed
    {
        /** @var \Luany\Framework\Contracts\SessionInterface $session */
        $session = app('session');

        if ($key === null) {
            return $session;
        }

        return $session->get($key, $default);
    }
}

if (!function_exists('csrf_token')) {
    /**
     * Get the current CSRF token.
     *
     * Usage:
     *   <input type="hidden" name="_token" value="<?= csrf_token() ?>">
     */
    function csrf_token(): string
    {
        /** @var \Luany\Framework\Security\CsrfToken $csrf */
        $csrf = app('csrf');
        return $csrf->token();
    }
}

if (!function_exists('csrf_field')) {
    /**
     * Hidden form input carrying the CSRF token.
     *
     * Usage:
     *   <form method="POST">{!! csrf_field() !!} ...</form>
     */
    function csrf_field(): string
    {
        return '<input type="hidden" name="' . \Luany\Framework\Security\CsrfToken::FIELD . '" value="'
            . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '">';
    }
}

if (!function_exists('old')) {
    /**
     * Get flashed old input from the previous request.
     *
     * Usage:
     *   <input name="email" value="<?= old('email') ?>">
     *   old('name', 'default')
     */
    function old(string $key, mixed $default = null): mixed
    {
        /** @var \Luany\Framework\Contracts\SessionInterface $session */
        $session = app('session');
        $oldInput = $session->get('_old_input', []);

        return $oldInput[$key] ?? $default;
    }
}

if (!function_exists('validate')) {
    /**
     * Validate data against a rule set.
     *
     * On success — returns the validated data array (only validated fields).
     * On failure — flashes errors + old input to session, then throws
     *              ValidationException which the Kernel converts to a redirect
     *              (or a 422 JSON response when the request expects JSON).
     *
     * Old input never contains passwords, tokens or secrets
     * (see ValidationException::$dontFlash).
     *
     * Without $redirectTo the Referer is used only when it points to the
     * current host; otherwise the redirect goes to '/'.
     *
     * Usage:
     *   $data = validate($request->body(), [
     *       'name'  => 'required|string|min:2|max:255',
     *       'email' => 'required|email|unique:users,email',
     *   ], '/users/create');
     *
     *   // $data contains only the validated fields — safe to use directly.
     *   User::create($data);
     *
     * @param  array<string, mixed>  $data       Data to validate (e.g. $request->body())
     * @param  array<string, mixed>  $rules       Validation rules per field
     * @param  string                $redirectTo  URL to redirect back to on failure.
     *                                            Defaults to a same-host HTTP_REFERER or '/'.
     * @return array<string, mixed>  Validated data
     * @throws \Luany\Framework\Exceptions\ValidationException on failure
     */
    function validate(array $data, array $rules, string $redirectTo = ''): array
    {
        $v = \Luany\Framework\Validation\Validator::make($data, $rules);

        if ($v->passes()) {
            return $v->validated();
        }

        // A JSON client gets the errors in the response: no session for it.
        $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
        if (!(is_string($accept) && str_contains($accept, 'application/json')) && ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'XMLHttpRequest') {
            /** @var \Luany\Framework\Contracts\SessionInterface $session */
            $session = app('session');
            $session->flash('errors', $v->errors());
            $session->flash('_old_input', \Luany\Framework\Exceptions\ValidationException::filterOldInput($data));
        }

        $url = $redirectTo !== ''
            ? $redirectTo
            : \Luany\Framework\Support\Url::sameHostOrFallback(
                is_string($_SERVER['HTTP_REFERER'] ?? null) ? $_SERVER['HTTP_REFERER'] : null,
                is_string($_SERVER['HTTP_HOST'] ?? null) ? $_SERVER['HTTP_HOST'] : null,
            );

        throw new \Luany\Framework\Exceptions\ValidationException($v->errors(), $url);
    }
}

if (!function_exists('abort')) {
    /**
     * Abort the request with an HTTP error response.
     *
     * Throws an HttpException which the Kernel catches and converts
     * into the appropriate HTTP Response (404, 403, 500, etc.).
     *
     * Usage:
     *   abort(404);
     *   abort(403, 'Forbidden');
     *   abort(422, 'Unprocessable content');
     *   abort(429, 'Slow down', ['Retry-After' => '60']);
     *
     * The message is HTML-escaped when rendered, so it is safe to include
     * user input.
     *
     * @param array<string, string> $headers
     * @throws \Luany\Framework\Exceptions\HttpException
     */
    function abort(int $code, string $message = '', array $headers = []): never
    {
        throw new \Luany\Framework\Exceptions\HttpException($code, $message, null, $headers);
    }
}

if (!function_exists('logger')) {
    /**
     * Get the PSR-3 logger, or write a log record.
     *
     * (Named logger() because PHP already defines a built-in log() function.)
     *
     * Usage:
     *   logger()                                   // Psr\Log\LoggerInterface
     *   logger()->error('Payment failed', ['id' => 7]);
     *   logger('User {id} logged in', ['id' => 7]);           // level: debug
     *   logger('Disk almost full', [], 'warning');
     *
     * @param array<string, mixed> $context
     */
    function logger(string|\Stringable|null $message = null, array $context = [], string $level = 'debug'): ?\Psr\Log\LoggerInterface
    {
        $logger = app('log');

        if (!$logger instanceof \Psr\Log\LoggerInterface) {
            throw new \RuntimeException('Container entry [log] must implement Psr\Log\LoggerInterface.');
        }

        if ($message === null) {
            return $logger;
        }

        $logger->log($level, $message, $context);

        return null;
    }
}

// ── URLs ──────────────────────────────────────────────────────────────────

if (!function_exists('url')) {
    /**
     * Absolute URL for a path, based on app.url / APP_URL.
     *
     *   url()            → http://localhost:8000
     *   url('/posts/1')  → http://localhost:8000/posts/1
     */
    function url(string $path = ''): string
    {
        $base = '';
        try {
            $base = (string) (config('app.url') ?? '');
        } catch (\Throwable) {
        }
        if ($base === '') {
            $base = (string) env('APP_URL', '');
        }

        $path = '/' . ltrim($path, '/');
        return rtrim($base, '/') . ($path === '/' ? '' : $path);
    }
}

if (!function_exists('route')) {
    /**
     * URL of a named route: route('posts.show', ['id' => 5]).
     *
     * @param array<string, mixed> $params
     */
    function route(string $name, array $params = []): string
    {
        $uri = \Luany\Core\Routing\Route::router()->getNamedRoute($name, $params);

        if ($uri === null) {
            throw new \RuntimeException("Named route [{$name}] is not defined.");
        }

        return url($uri);
    }
}

if (!function_exists('asset')) {
    /**
     * URL of a file in public/assets: asset('css/app.css').
     */
    function asset(string $path): string
    {
        // ASSET_URL / app.asset_url: absolute base for assets (CDN).
        $cdn = '';
        try {
            $cdn = (string) (config('app.asset_url') ?? '');
        } catch (\Throwable) {
        }
        if ($cdn === '') {
            $cdn = (string) env('ASSET_URL', '');
        }

        $path = 'assets/' . ltrim($path, '/');
        if ($cdn !== '') {
            return rtrim($cdn, '/') . '/' . $path;
        }

        // Root-relative, keeping APP_URL's sub-folder: works on any host and
        // port (luany serve on another port, LAN IP, proxies) without config.
        $base = (string) parse_url(url(), PHP_URL_PATH);

        return rtrim($base, '/') . '/' . $path;
    }
}

if (!function_exists('e')) {
    /**
     * HTML-escape a value (what {{ }} does in LTE views).
     */
    function e(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

// ── Flash messages ────────────────────────────────────────────────────────

if (!function_exists('flash')) {
    /**
     * One-request message for the next page: flash('success', 'Saved.').
     */
    function flash(string $type, string $message): void
    {
        session()->flash('flash_message', ['type' => $type, 'message' => $message]);
    }
}

if (!function_exists('get_flash')) {
    /**
     * The flash message set on the previous request, if any.
     *
     * @return array{type: string, message: string}|null
     */
    function get_flash(): ?array
    {
        $flash = session()->get('flash_message');

        if (!is_array($flash) || !isset($flash['type'], $flash['message'])) {
            return null;
        }

        return ['type' => (string) $flash['type'], 'message' => (string) $flash['message']];
    }
}

if (!function_exists('auth')) {
    /**
     * The session guard: auth()->attempt([...]), auth()->user(), auth()->check(),
     * auth()->logout().
     */
    function auth(): \Luany\Framework\Auth\AuthManager
    {
        $auth = app('auth');
        if (!$auth instanceof \Luany\Framework\Auth\AuthManager) {
            throw new \RuntimeException('Container entry [auth] must be a ' . \Luany\Framework\Auth\AuthManager::class . ' instance.');
        }

        return $auth;
    }
}

if (!function_exists('gate')) {
    /** The rules that say who may do what: gate()->define('see-reports', fn (User $user) => …). */
    function gate(): \Luany\Framework\Auth\Gate
    {
        $gate = app('gate');
        if (!$gate instanceof \Luany\Framework\Auth\Gate) {
            throw new \RuntimeException('Container entry [gate] must be a ' . \Luany\Framework\Auth\Gate::class . ' instance.');
        }

        return $gate;
    }
}

if (!function_exists('can')) {
    /** Whether the current user may do it: can('see-reports'), can('update', $post), can('create', Post::class). */
    function can(string $ability, mixed ...$arguments): bool
    {
        return gate()->allows($ability, ...$arguments);
    }
}

if (!function_exists('authorize')) {
    /** Like can(), but answers 403 when it is not allowed. */
    function authorize(string $ability, mixed ...$arguments): void
    {
        gate()->authorize($ability, ...$arguments);
    }
}

if (!function_exists('apiTokens')) {
    /** Tokens for API clients: apiTokens()->create($user, 'Mobile app', ['orders.read']). */
    function apiTokens(): \Luany\Framework\Auth\ApiTokens
    {
        $tokens = app('auth.tokens');
        if (!$tokens instanceof \Luany\Framework\Auth\ApiTokens) {
            throw new \RuntimeException('Container entry [auth.tokens] must be a ' . \Luany\Framework\Auth\ApiTokens::class . ' instance.');
        }

        return $tokens;
    }
}

if (!function_exists('dispatch')) {
    /**
     * Leave work to a worker (luany queue:work): dispatch(new SendInvoice($invoice)).
     *
     * @param int $delay seconds before it may run
     * @return string the id of the job
     */
    function dispatch(\Luany\Framework\Queue\Job $job, int $delay = 0, string $queue = 'default'): string
    {
        $jobs = app('queue');
        if (!$jobs instanceof \Luany\Framework\Queue\Queue) {
            throw new \RuntimeException('Container entry [queue] must implement ' . \Luany\Framework\Queue\Queue::class . '.');
        }

        return $jobs->push($job, $delay, $queue);
    }
}

if (!function_exists('schedule')) {
    /** Tasks that run at set times, in bootstrap/schedule.php: schedule()->call('prune', fn () => …)->daily('03:00'). */
    function schedule(): \Luany\Framework\Schedule\Schedule
    {
        $schedule = app('schedule');
        if (!$schedule instanceof \Luany\Framework\Schedule\Schedule) {
            throw new \RuntimeException('Container entry [schedule] must be a ' . \Luany\Framework\Schedule\Schedule::class . ' instance.');
        }

        return $schedule;
    }
}

if (!function_exists('storage')) {
    /**
     * A disk of config/storage.php: storage() is the default one (private).
     *
     *   storage()->put('reports/2026.csv', $csv);
     *   $path = storage('public')->putUpload('avatars', $data['avatar']);
     *   storage('public')->url($path);   storage()->temporaryUrl($path, 300);
     */
    function storage(?string $disk = null): \Luany\Framework\Storage\Disk
    {
        $storage = app('storage');
        if (!$storage instanceof \Luany\Framework\Storage\Storage) {
            throw new \RuntimeException('Container entry [storage] must be a ' . \Luany\Framework\Storage\Storage::class . ' instance.');
        }

        return $storage->disk($disk);
    }
}

if (!function_exists('mailer')) {
    /**
     * mailer()->to($email)->subject('…')->send('emails.boas-vindas', [...]).
     */
    function mailer(): \Luany\Framework\Mail\Mailer
    {
        $mailer = app('mailer');
        if (!$mailer instanceof \Luany\Framework\Mail\Mailer) {
            throw new \RuntimeException('Container entry [mailer] must be a ' . \Luany\Framework\Mail\Mailer::class . ' instance.');
        }

        return $mailer;
    }
}

if (!function_exists('format_date')) {
    /**
     * A date in the app's locale: format_date($post->created_at, 'long').
     * Styles: short (default), medium, long, full, time, datetime.
     */
    function format_date(\DateTimeInterface|string|int|null $value, string $style = 'short'): string
    {
        $locale = 'en';
        try {
            $translator = app('translator');
            if ($translator instanceof \Luany\Framework\Support\Translator) {
                $locale = $translator->getLocale();
            }
        } catch (\Throwable) {
        }

        return (new \Luany\Framework\Support\DateFormatter($locale))->format($value, $style);
    }
}
