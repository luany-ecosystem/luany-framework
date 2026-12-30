# Changelog — luany/framework

All notable changes to this package are documented here.
Format follows [Keep a Changelog](https://keepachangelog.com/en/1.0.0/).
Versioning follows [Semantic Versioning](https://semver.org/).

---

## [2.0.0] — Unreleased

### Added
- **`Application::create()`** builds the application of a project from its providers and global middleware. It loads `.env` and connects the database, so `bootstrap/app.php` is one call.
- **`Application::run()`** answers the request, or every request in worker mode, for `public/index.php`.
- **Error pages without code:** `views/errors/{status}.lte`, then `500.lte` for any other 5xx, then `error.lte` for any status. They get `$status` and `$message`. The text of a 5xx is never given to them.
- `new CsrfMiddleware(except: ['/webhooks/*'])` leaves addresses out, without a class of your own.
- `DatabaseServiceProvider`, which each project had a copy of.

### Removed
- **Portuguese in the framework.** Projects in Portuguese stay on 1.x, which `luany/pt` requires.
  - Rule names such as `obrigatorio` and `texto` (`Validator::PORTUGUESE_RULES`): they are now unknown rules and throw, never pass in silence.
  - The Portuguese translations of the validation messages and error pages. Any language is added in `lang/{locale}.php` with the `validation.*` and `http.*` keys.
  - The template syntax setting: `app.syntax`, `LUANY_SYNTAX` and `Kernel::templateSyntax()`.

### Changed
- **An expired form answers 419**, not 403, and it and an invalid signed link (403) go through the error pages: `CsrfMiddleware` and `ValidateSignature` throw an `HttpException` where they used to answer with a line of text. JSON clients get the same body as before.
- The default services are registered by one class per service in `Luany\Framework\Providers`, and `Http\Kernel` only runs the request. Their names, settings and order are the same. A Kernel of your own can no longer call `registerDefault()` or `isDebug()`: bind services in a provider.
- **The Kernel protects forms by default:** its global middleware are live reload and CSRF. A Kernel class with its own `$middleware` keeps its list, and `Kernel::useMiddleware([...])` replaces it. A Kernel without a list had no CSRF protection.
- When a global middleware throws, the ones before it still handle the response, so an expired form keeps the CORS and security headers they add.
- Logging in works with luany/database 2.0. The model in `config/auth.php` needs `query()`, which every luany/database model has.
- `Handler` is no longer abstract: without a handler of its own, an application uses it. An error is logged as `DomainException: …`, without "Unhandled".
- `format_date()` in Portuguese uses the intl extension, like every language other than English. Without it, dates are in English.

## [1.23.0] — 2026-12-30

### Added
- The error texts of the framework (404, 403, 405, 500, expired form, invalid link…) follow the language of the visitor. Portuguese comes with the framework; any language can be added or changed with the `http.*` keys in `lang/{locale}.php`. English pages, the texts given to `abort()` and JSON responses do not change.

## [1.22.0] — 2026-12-29

### Added
- **Queue:** `dispatch(new SendInvoice($invoice))` leaves work to a worker (`luany queue:work`).
  - `QUEUE_DRIVER=database` keeps the jobs in the `jobs` table of SQLite, MySQL or PostgreSQL; `sync`, the default, runs them at once.
  - Several tries with growing waits, a time limit, delays, named queues, and `failed_jobs` for those that gave up. A job whose worker died is taken again.
  - Models in a job are stored as their id and read again. What is stored is signed with `APP_KEY`.
  - `app('mailer')->to(…)->queue('emails.welcome', […])` sends an email from a worker.
- **Scheduler:** tasks at set times in `bootstrap/schedule.php`: `schedule()->call('prune', fn () => …)->daily('03:00')`. One line of cron runs them all.
- **Tests:** `$this->fakeQueue()` keeps the jobs without running them.

### Changed
- New helper functions: `dispatch()` and `schedule()`. If the application declares a function with one of these names without `function_exists()`, rename it.

## [1.21.0] — 2026-12-29

### Added
- **Authorization:** rules that say who may do what.
  - `gate()->define('see-reports', fn (User $user) => …)` for a rule; `App\Policies\PostPolicy` for the rules of a model, found by its name.
  - `can('update', $post)` in code and templates, `authorize('update', $post)` to answer 403, and the `Can` middleware for routes.
  - Only `true` allows, guests are refused unless the rule accepts them, and a rule that does not exist is an error.
- **API tokens:** `apiTokens()->create($user, 'Mobile app', ['orders.read'])`, with abilities, expiry, revocation and the last use. Only the SHA-256 of a token is stored. The `AuthenticateToken` middleware accepts them on routes; needs the `api_tokens` table (`ApiTokens::createTableSql()`).
- `CsrfMiddleware`: a request with an `Authorization: Bearer` header needs no CSRF token, and then its session does not sign anyone in.

### Changed
- New helper functions: `can()`, `gate()`, `authorize()` and `apiTokens()`. If the application declares a function with one of these names without `function_exists()`, PHP stops with "Cannot redeclare": rename it.

## [1.20.0] — 2026-12-29

### Added
- **File storage:** `storage()` saves, reads, lists, copies and deletes files on a disk: a directory of the server, or a bucket of Amazon S3 or a compatible service (no SDK needed).
  - Files are private by default. `storage('public')` keeps those anyone can open, at `/storage/…`. The application serves them, so an uploaded PHP file can never run; there is no link to create in `public/`.
  - `putUpload('avatars', $file)` stores an upload with a random name and the extension of what it really contains.
  - `temporaryUrl($path, 300)` gives a signed address to a private file that expires.
  - `response()` and `download()` send a file from a controller, in pieces.
- **Tests:** `$this->fakeStorage('public')` and `$this->upload('me.png', $contents)`.

### Changed
- Needs luany/core 1.7.
- `/storage/…` addresses without a route of the application now look for a file of the `public` disk.

## [1.19.0] — 2026-12-29

### Added
- **Data cache:** `cache()` keeps values between requests: `remember`, `get`, `put`, `add`, `pull`, `forget`, `increment`, `decrement`, `flush`. It is a PSR-16 cache (`Psr\SimpleCache\CacheInterface` in the container). Values live in `storage/cache/data`; `CACHE_STORE=array` keeps them in memory, and a provider can bind `cache.store` to a store of its own.
- **`remember(..., watch: true)`** also forgets the value when the rows and tables it was calculated from change, as the page cache does.
- **`cache()->lock('import', seconds: 300)`** lets one process at a time do something.
- A stored page that used a cached value is forgotten when that value changes or expires.
- `Testing\TestCase` gives each test an empty cache.

### Fixed
- The page cache deleted files it had not written when `PAGE_CACHE_PATH` was a directory with other things in `pages/`. It now touches only its own.
- The page cache's directory now has its own `.gitignore`. Projects created from the skeleton or the starter did not ignore `storage/cache/pages`, so stored pages could be committed. A directory that already exists needs the line `/storage/cache/pages/` in the project's `.gitignore`.

### Changed
- New dependency: `psr/simple-cache`.

## [1.18.2] — 2026-12-29

### Fixed
- **PostgreSQL: password reset did not work in 1.18.** With the page cache on (the default), an `INSERT` inside a transaction into a table without a generated key failed with `current transaction is aborted` (since 1.17). An `INSERT` could also leave a cached page out of date. On PostgreSQL an `INSERT` now forgets the cached pages that looked up any row of that table by its key.
- `BadRequestException` of luany/core 1.6.1 (an invalid `Host` header in an application with PSR-7 or PSR-15) is answered with 400 and is not logged. It was a 500.

## [1.18.1] — 2026-12-28

### Fixed
- Boolean values now fail `min` and `max` validation rules, including `boolean|max:1`, instead of passing without a supported size.
- `StateLeakDetector` could report the last template compiled as a leak, rarely, when a template had been written in the same second. It is the template's text, the same for every visitor.

## [1.18.0] — 2026-12-28

**Security release.** The page cache of 1.17 has serious defects (first four points under "Page cache"). If you cannot update now, set `PAGE_CACHE=false` in `.env`. Needs luany/core 1.6.

### Security
- **Page cache**
  - **Middleware was skipped for a cached page**: API keys, rate limits, CORS and any check of your own did not run. The cache now wraps only the route's action, so every middleware runs on every request, cached or not.
  - **A visitor's CSRF token could be stolen** through text written by users: the placeholder in cached pages was a public constant. Each stored page now has its own random one, and only pages that printed a token get one.
  - **One `HEAD` request emptied the page for everyone** until it expired. `HEAD` is never stored.
  - **A page that read a cookie, a header or the visitor's address was served to everybody.** It is not stored now, unless the route names what it depends on: `->cache(ttl: 600, vary: ['cookie:currency', 'header:X-Country'])`. The same goes for a request attribute set by middleware that read one; there, `vary` also takes `attribute:currency`. What middleware passes on in another way (`config()`, a singleton, a value shared with the views) cannot be noticed: name its cookie or header in `vary`.
- Login took a different time for emails that do not exist: the dummy hash now uses the configured algorithm and cost.
- Changing or resetting a password ends the sessions opened with the old one. After users change their own password, call `auth()->login($user)` to keep them signed in. Sessions opened before this version stay valid.
- `auth()->logout()` clears the whole session: a cart or a draft no longer waits for the next person.
- `session()->destroy()` did nothing when the session had not been used earlier in the request.
- Outside debug mode, PHP warnings and exceptions thrown while booting reached the visitor with file paths. They go to the logs.
- `after:today` could be bypassed by sending a field named `today`.
- `validate()` never keeps passwords, tokens or secrets as old input, whatever the prefix (`current_password`, `senha`, `reset_token`, `api_key`), and keeps nothing for JSON clients.
- `APP_DEBUG=off` and `no` turned debug on.
- The page opened after login must be a path of this site (`/\host` was accepted), and keeps its query string.
- Line breaks in exception messages could forge log records. The causes of an exception are logged too.

### Fixed
- **A page cache directory that cannot be written broke every database write**: a 500 after the row was saved. The failure is reported once and the app goes on without the cache. New directories take the permissions of the one above.
- **Worker mode:** after the database closed an idle connection, `unique`, `exists` and password resets failed until the worker restarted. Changes made with `config([...])` or to the time zone lasted beyond the request. The first email after a quiet period was lost.
- A page that calls `flash()` while rendering is not cached.
- **Validation**
  - `date` accepted days that do not exist (`2024-02-30`), `+1 week` and `a`. A weekday must be the right one (`Mon, 28 Dec 2026`). A week without a day (`2026-W10`, from `<input type="week">`) is no longer a date: check it with `regex:/^\d{4}-W\d{2}$/`.
  - `items.*.qty` and `address.city` work (`*` was ignored and nested fields were always missing).
  - Arrays or invalid UTF-8 where text was expected gave a 500 with your own rules, `regex`, `unique` and `exists`; they fail validation now. Your rules and the database only see values that passed the rules before them.
- A malformed JSON body gets a 400.
- An action with an optional parameter (`show(int $id, bool $draft = false)`) received the request object in it, and failed.
- Sessions: the `lifetime` option also applies on the server (it only changed the cookie), and old files are removed where PHP's own cleanup is off (Debian, Ubuntu). A flash message read before `save()` was lost; `set()` and `forget()` apply to flashed keys.
- Signed URLs work with accents, spaces, a trailing slash and full URLs. Parameter names PHP rewrites (`user.id`) throw when signing.
- Container: the last binding wins also for `bind()` after `singleton()`. A nullable dependency whose binding fails throws instead of becoming `null`.
- Translations: `:names` is no longer replaced by `:name` plus "s".

### Added
- **HTTP tests.** Extend `Luany\Framework\Testing\TestCase`:
  ```php
  $this->actingAs($user)->post('/posts', ['title' => 'Hello'])->assertRedirect('/posts');
  $this->get('/posts')->assertOk()->assertSee('Hello');
  $this->assertDatabaseHas('posts', ['title' => 'Hello']);
  ```
  Requests go through the whole application (middleware, session, CSRF, errors) without a server.
- `date_format:d/m/Y` (also `formato_data:`).
- `Kernel::onException()`, `Application::forgetInstance()`, `Hasher::dummy()`.

### Changed
- Pages stored by 1.17 are ignored and stored again.
- `ValidationException::$dontFlash` accepts `*text*` (contains).
- `PageCache::lookup()`, `begin()`, `finish()` and `CSRF_PLACEHOLDER` are gone (the Kernel was their only caller).

## [1.17.1] — 2026-12-28

### Fixed
- `StateLeakDetector` could report the page cache's memory as a leak when it was reached through `Model::$connection`: rarely (the store empties its memory about once in 200 writes), in apps with a database and cached routes. The page store is now recognised wherever it is reached from.
- The page cache figures in the 1.17.0 notes left out the cost of opening the session; they are corrected below.

## [1.17.0] — 2026-12-27

**Automatic page cache** (Luany_Performance_v1 P4). Mark a route with `->cache(ttl: 600)`. Its page is stored the first time and served from the cache until the data it shows changes. There are no cache keys to manage: the framework knows what each page read from the database and forgets exactly the pages a write affects. *(Corrected on 2026-12-28: the gains published here, up to 57×, came from a benchmark whose query had no index. With one, a typical listing is 4–5× faster inside the application and serves 2.4–3.2× more requests per second in classic mode.)*

### Added
- **Page cache** for routes marked `->cache(ttl: …, tags: […])` (luany/core 1.5).
  - **What is stored:** GET/HEAD responses with status 200 that set no cookie and wrote nothing to the database.
  - **Who gets cached pages:** visitors without an `Authorization` header whose session holds nothing but the CSRF token. Signed-in visitors, flash messages, old input, a cart or anything else in the session always get a freshly rendered page.
  - **Variants:** scheme, host, path, query string, locale (the `LocaleMiddleware` rules) and HTML vs JSON.
  - **Invalidation** (needs luany/database 1.12; the app's `connection` is observed automatically):
    - every write through the app's connection — ORM, query builder or raw SQL — forgets the pages that read what it changed;
    - editing product 1 forgets `/products/1` and `/products`, but not `/products/2`;
    - writes inside a transaction count only once it commits; a rollback changes nothing;
    - another process (a queue worker, a cron job, a second server on shared storage) invalidates the same pages;
    - a page whose data changes while it renders is never served.
  - **CSRF:** while a page is recorded, `csrf_token()` returns a placeholder and touches no session. Every response, stored or served from the cache, carries the visitor's own token in its place.
  - **Storage:** files under `storage/cache/pages`, written atomically. In worker mode, page bodies are also kept in memory (256 per process), while tag versions are always read from the files. Total size is capped by `PAGE_CACHE_MAX_MB` (default 256); expired pages, then the oldest, are pruned.
  - **Manual invalidation:**
    - `page_cache()->forget('menu')` invalidates routes that declared `tags: ['menu']`, for data the database cannot see (files, APIs);
    - `page_cache()->flush()` forgets everything;
    - changing the `epoch` file forgets everything, from any process.
  - **Debug mode** (`APP_DEBUG=true`): pages are checked but always rendered.
    - `X-Luany-Cache: hit (rendered anyway: debug mode)`, `miss` or `bypass`;
    - `X-Luany-Cache-Reason` says why a page was not stored;
    - `X-Luany-Cache-Tags` lists what the page depends on.
  - **Settings:** `PAGE_CACHE=false` (or `cache.pages.enabled`) turns it off; `PAGE_CACHE_PATH`; `PAGE_CACHE_MAX_MB`.
  - **No cost for apps that do not use it:** only requests for routes marked `->cache()` touch the cache.
- **`Application::afterResolving($abstract, $callback)`**: runs when a service is first built, or at once if it already was.
- **`LocaleMiddleware::resolve($request, $supported, $default)`**: the locale a request will get, without running the middleware.
- **`CsrfToken::usePlaceholder(?string)`**, used by the page cache.

### Changed
- Requires luany/core ^1.5.
- `StateLeakDetector` knows the page cache's process-wide state (its store, the SQL shape memo).

## [1.16.0] — 2026-12-27

**Worker mode** (Luany_Performance_v1 P3): the application boots once per process and serves many requests, with a test that proves nothing from one visitor reaches the next. On the public benchmark, worker mode serves about 5 250 / 3 870 / 2 760 req/s (json / db / view) against 961 / 729 / 596 for 1.14, with sessions, login and flash messages correct.

### Added
- **`Worker`** runs the FrankenPHP loop (`Worker::active()`, `Worker::run($app)`): handle → send → terminate → reset for every request.
  - The worker exits after `LUANY_WORKER_MAX_REQUESTS` (default 1000) or above `LUANY_WORKER_MAX_MEMORY` MB (default 128), and FrankenPHP starts a fresh one.
  - The skeleton's `public/index.php` uses it when it runs as a FrankenPHP worker and keeps the classic path otherwise.
- **`Kernel::reset()`** forgets what the request left behind:
  - `scoped()` services are forgotten;
  - every resolved service implementing `ResetsAfterRequest` is reset;
  - the app's `resetting()` callbacks run;
  - the template stacks are emptied;
  - unsent `AfterResponse` jobs are dropped;
  - an open database transaction is rolled back and logged (with luany/database 1.11, every savepoint level).
- **Container:**
  - `$app->scoped()`: shared within a request, rebuilt for the next;
  - `$app->resetting(callable)`, `$app->resetScope()`, `$app->isScoped()`, `$app->resolvedInstances()`.
- **`ResetsAfterRequest`** contract (`resetAfterRequest()`). `FileSession` implements it: it closes the session, empties `$_SESSION` and clears the id. `Translator` implements it too, going back to the configured locale.
- **`StateLeakDetector`**, with the PHPUnit trait `AssertsNoStateLeaks` and `Visit`.
  - It plays a scenario three times on one booted app (warm-up, round 2, round 1 again). After each round it fingerprints the static properties and static variables of `Luany\` and `App\` classes, every resolved container instance (property by property), and PHP's session state.
  - It reports every value that still depended on the previous visitor, e.g. `container[auth] ->user ->attributes[email]: 'bob@…' ≠ 'alice@…'`.
  - Values under secret-looking keys are compared but never printed.
  - Process state by design is listed in `StateLeakDetector::PROCESS_STATE`; apps pass their own in `$ignore`.

### Changed
- **`auth` is now `scoped()`**: it remembers the logged-in user, so it is rebuilt for each request. Classic PHP sees no difference.
- **`Kernel::terminate()` now does work.** It closes the session as soon as the response is sent, instead of at process exit, and runs the `AfterResponse` jobs. Kernels that override it should call `parent::terminate()`.
- **`AfterResponse` under FrankenPHP:** jobs run after `frankenphp_finish_request()`, so the client is not kept waiting. `AfterResponse::discard()` and `pending()` are new.

## [1.15.0] — 2026-12-27

Performance release, from the first public benchmark (luany-ecosystem/luany-benchmarks): about 2.3× more requests per second on a JSON route with the default skeleton, before any cache.

### Changed
- **Sessions start on first use.** The Kernel no longer opens the session on every request: `FileSession::startLazily()` defers it until something is read or written. A read from a visitor without a session cookie returns the default without creating a file or sending a cookie; the first write (login, flash message, `csrf_token()` in a form) starts it. Requests that never touch the session (APIs, health checks, bots, most page views) now cost no session file and no `Set-Cookie`. CSRF still rejects a POST without a valid token. `FileSession::isStarted()` is new. Calling `start()` yourself works as before, and a session that was never started still throws on use, as before.

### Added
- **Env and config caches for `luany optimize`** (luany/cli 1.17): `storage/cache/env.php` and `storage/cache/config.php`, plain PHP arrays kept in opcache, so the `.env` parsing and the reading of every `config/*.php` drop out of each request.
  - `Env::load()` uses the env cache when it is newer than `.env` (and the encrypted file). The date is not checked when the cache says `APP_ENV=production`. Real environment variables still win.
  - `Config` uses the config cache under the same rule, comparing against every `config/*.php` and `.env`. `Kernel::$configCacheFile` (set `''` to never read it), `Kernel::configCachePath()`, `Config::isCached()`.
  - `Env::writeCache()` writes mode 0600. With an encrypted environment and no `.env` it refuses unless explicitly allowed, because the cache would store the secrets decrypted. `Env::fileValues()` returns what `load()` would set, without setting it.
  - `Config::writeCache()` refuses closures and objects, naming the key (`[hooks.on.boot] holds a Closure`).
  - `ArrayCache` writes atomically (temporary file plus rename) and invalidates opcache.

## [1.14.1] — 2026-12-12

### Fixed
- **Real environment variables lost to `.env` on the web server.** With a `.env` present, a variable set in the process environment (Docker, `php -S`, php-fpm with `clear_env=no`) was replaced by the file's value in web requests, while the CLI kept the real one — `variables_order=GPCS` keeps the process environment out of `$_SERVER`/`$_ENV`, and only those were checked. `Env::load()` now also reads `getenv()`, so the real environment wins everywhere, as documented. Applies to `.env` and to the encrypted files.

## [1.14.0] — 2026-11-23

### Added
- **Dates in the app's locale**: `format_date($value, $style)` (`DateFormatter`). Styles `short`, `medium`, `long`, `full`, `time`, `datetime` — in Portuguese `23/11/2026`, `23 nov 2026`, `23 de novembro de 2026`, `segunda-feira, 23 de novembro de 2026`, `14:05`, `23/11/2026 14:05`. Portuguese and English use built-in tables (same result on every server); other locales use ext-intl when installed. Accepts `DateTimeInterface`, date strings and timestamps; uses the app timezone; `null`/`''` give `''`.

## [1.13.0] — 2026-11-23

### Added
- **Translated validation messages**: every message is a `validation.*` key (`validation.required`, `validation.min.string`, `validation.between.numeric`…) looked up in the app's locale, with the English text as default. The framework ships Portuguese tables (`resources/lang/pt.php`, `pt_BR.php`); the app's `lang/{locale}.php` overrides any line. `Validator::setTranslator()` for other setups.
- **Locale chain**: a regional locale falls back to its language, then to the fallback locale — `pt_AO` → `pt` → `en` — so `lang/pt_AO.php` only holds what differs. `Translator::has()`, `Translator::chain()`; packages can ship default tables (`$defaultPaths`).

### Security
- `Translator` only loads files for well-formed locale names (`pt`, `pt_AO`, `pt-BR`…).

## [1.12.1] — 2026-11-23

### Fixed
- `AfterResponse`: the session is saved and closed before deferred work runs, so its lock no longer holds the user's other requests during an SMTP send.
- `AfterResponse`: a failed job is logged as class and message only — never the exception object, whose stack trace can carry the job's arguments (such as a password reset token).

## [1.12.0] — 2026-11-23

### Added
- `AfterResponse::run($job)`: work that runs after the response is sent (under PHP-FPM the connection is closed first with `fastcgi_finish_request()`; failures are logged).
- `TRUSTED_PROXIES` (or `config('app.trusted_proxies')`): IPs / CIDR ranges whose `X-Forwarded-For` is honoured by `$request->ip()` — so rate limits count the real client behind a load balancer. Empty by default: the connecting address is used and the header is ignored.

### Changed
- Password reset: when the account exists, the token and the email are made after the response (`AfterResponse`), so the response time no longer depends on whether the email exists. Without PHP-FPM the work still runs after the script, but the client may wait for it.

## [1.11.0] — 2026-11-23

### Added
- **Password reset** — `app('auth.passwords')` (`PasswordBroker`): `sendResetLink(['email' => …], $ip, fn ($user, $token) => …)` and `reset(['email' => …, 'token' => …, 'password' => …])`. Tokens are 64 random hex characters stored only as SHA-256 (`password_reset_tokens` table, `DatabaseTokenRepository::createTableSql()`), compared with `hash_equals()`, single use, valid 60 minutes, one per user, and void once the password changes by any other route. The request answer never reveals whether the email exists; requests are limited per email (3 / 15 min) and per IP (10 / 15 min).
- **Signed URLs** — `app('url.signer')` (`SignedUrl`): HMAC-SHA256 with a sub-key of the `APP_KEY`, covering the path, every parameter and the expiry. Rotating the `APP_KEY` invalidates links already sent.
- **Email verification** — `app('auth.verification')` (`EmailVerification`): `url($userId, $email)` / `verify($request, $userId, $currentEmail)`; links expire in 1 hour and are bound to the user id and a hash of the current email.
- Middleware `ValidateSignature` (403 on a bad or expired signature; always sends `Referrer-Policy: no-referrer`) and `EnsureEmailIsVerified` (`email_verified_at`; 403 JSON or redirect to `config('auth.verify_notice')`).

## [1.10.0] — 2026-11-23

### Added
- **Email** (`Luany\Framework\Mail`): `app('mailer')` / `mailer()`:
  `mailer()->to($email, $name)->subject('Bem-vindo')->send('emails.bem-vindo', [...])`.
  - Emails are LTE views (`views/emails/x.lte`; `x_text.lte` for the plain-text part, otherwise derived from the HTML). Variables are escaped as in any view; English or Portuguese directives both work.
  - Transports: `log` (default — writes to the log, nothing to configure), `smtp` and `array` (tests). Settings in `config/mail.php`, falling back to `MAIL_MAILER`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_ENCRYPTION` (`tls` STARTTLS required, `ssl`, `none`).
  - SMTP runs on symfony/mailer (new dependency), kept out of Luany's API: `Mailer`, `Message`, `Address`, `Transport`, `MailException`.
  - Addresses validated; line breaks rejected in every header value; passwords never appear in exceptions or logs. Failures are `MailException` with stable codes `LUANY-MAIL-001`…`006`.

## [1.9.0] — 2026-11-23

### Added
- **Session authentication** (`Luany\Framework\Auth`):
  - `auth()` → `AuthManager`: `attempt(['email' => …, 'password' => …])`, `validate()`, `login($user)`, `logout()`, `user()`, `id()`, `check()`, `guest()`, `intended($default)`.
  - The session id is regenerated and the CSRF token rotated on login and logout; unknown users are checked against a dummy hash (no user enumeration by timing); array input never matches; old hashes are upgraded on login.
  - `Hasher` (`app('hash')`): Argon2id when available, bcrypt otherwise; `make()`, `check()`, `needsRehash()`.
  - `ModelUserProvider`: users from a luany/database model (`config('auth.model')`, default `App\Models\User`) with a `password` column; `UserProvider` interface for other stores.
  - Middleware `Authenticate` (guests → 401 JSON or redirect to `config('auth.login')`, default `/login`, remembering the page) and `RedirectIfAuthenticated` (→ `config('auth.home')`, default `/`).
  - LTE `@auth` / `@guest` (and `@autenticado` / `@visitante`) now follow `auth()->check()`.

## [1.8.0] — 2026-11-22

### Added
- **Portuguese validation rule names**, always accepted (no package needed): `obrigatorio`, `opcional`, `quando_presente`, `texto`, `inteiro`, `numerico`, `booleano`, `lista`, `data`, `depois`, `antes`, `depois_ou_igual`, `antes_ou_igual`, `entre`, `digitos`, `em`, `nao_em`, `nao_regex`, `confirmado`, `igual`, `diferente`, `unico`, `existe`, `ficheiro` / `arquivo`, `imagem`, `tipos`. Same behaviour as the English names (`Validator::PORTUGUESE_RULES`); `email`, `url`, `min`, `max`, `regex` are the same in both. A rule registered with `extend()` under one of these names keeps its meaning.

## [1.7.0] — 2026-11-22

### Added
- **Template syntax**: the view engine reads `config('app.syntax')` (fallback `LUANY_SYNTAX`, default `en`). With `pt`, LTE accepts the Portuguese directive names (`@se`, `@paracada`, `@secao`, …) alongside the English ones. Requires luany/lte 1.4.

## [1.6.0] — 2026-11-20

### Added
- **Encrypted environment files** — `Support\EnvironmentCipher` (libsodium XChaCha20-Poly1305, environment name as associated data, random nonce, `LUANY-ENV v1` text format). When there is no `.env`, `Env::load()` decrypts `.env.{APP_ENV}.encrypted` (then `.env.encrypted`) in memory with `LUANY_ENV_KEY_{ENV}` / `LUANY_ENV_KEY`; real environment variables still win; a missing or wrong key fails the boot with a clear message. Managed with the `luany env:*` commands (luany/cli).

## [1.5.0] — 2026-11-19

### Changed
- **`asset()` returns a root-relative path** (`/assets/css/app.css`, keeping `APP_URL`'s sub-folder: `/app/assets/…`) instead of an absolute URL on `APP_URL`. Pages no longer lose their CSS/JS when served on another host or port than `APP_URL` (a second `luany serve` port, a LAN IP, a proxy). For a CDN or absolute asset URLs (e.g. in e-mails) set `ASSET_URL` or `app.asset_url`. `url()` and `route()` stay absolute.

### Fixed
- `LiveReloadMiddleware` injects the reload client only while `luany dev` is running (`LDE_WS_PORT` set). Under `luany serve`, `php -S` or a local web server it injected a script that answered 404 and retried a WebSocket.

## [1.4.0] — 2026-11-16

### Added
- Validation rules **`file`**, **`image`** (jpeg, png, gif, bmp, webp — no SVG) and **`mimes:jpg,png`** for `$_FILES`-style arrays; the type is detected from the contents with finfo (client file name without fileinfo). `min` / `max` / `between` measure uploads in kilobytes; an empty file input (`UPLOAD_ERR_NO_FILE`) counts as no value. `tmp_name` must pass `is_uploaded_file()` — `Validator::setUploadedFileVerifier()` replaces the check (PSR-7 servers, tests).
- `Handler::renderJson()` — JSON rendering of any exception (`{"message"}`; class, file, line and trace only in debug mode).
- The Kernel loads routes from the route cache `storage/cache/routes.php` when that file exists (`$routeCacheFile`, `routeCachePath()`); generate it with `Route::cache($kernel->routeCachePath())`.
- Global (Kernel) middleware accepts PSR-15 middleware, like route middleware (requires luany/core ≥ 1.3).

### Changed
- `min` / `max` / `between` compare a numeric string by value only when the field also has the `numeric` or `integer` rule; otherwise they measure its length (`"300"` passes `string|max:255`). Ints and floats are still compared by value, arrays by count.

### Fixed
- Requests that expect JSON received the HTML error page for non-HTTP exceptions when an exception Handler was bound; they now get JSON via `Handler::renderJson()`.
- luany/database's `ModelNotFoundException` (`findOrFail()` / `firstOrFail()`) now maps to 404 (HTML and JSON) and is not reported. Detected by class name — luany/database stays optional.
- `Translator` no longer fails with an uninitialised locale when the default locale is not in `supported_locales`: it starts with the fallback locale when supported, otherwise the first supported locale.
- `Exceptions/Handler.php` embedded the traced Luany logo (~320 KB) as a string, so PHP compiled it on every request; it now lives in `Exceptions/resources/luany-icon.svg` and is read only when a debug page is rendered.
- `LocaleMiddleware` uses `config('app.locale')` (then `APP_LOCALE`) as the default locale, like the Kernel's translator.

---

## [1.3.0] — 2026-11-11

### Added
- Helpers `url()`, `route()`, `asset()`, `e()`, `flash()`, `get_flash()` (previously defined by the skeleton; existing app definitions guarded by `function_exists` keep working).
- `Http\Middleware\LiveReloadMiddleware` — `luany dev` live reload (previously the skeleton's `DevMiddleware`): development + loopback only, injects before the last `</body>`, skips non-HTML and non-2xx responses.
- Kernel applies `config('app.timezone')` / `APP_TIMEZONE`.

---

## [1.2.0] — 2026-11-11

### Added
- **Method injection** — `Application::call()` resolves parameters by name (route parameters), by type (request / container services) and by position. With luany/core ≥ 1.2 the Kernel uses it for every route action: controller methods and closures can type-hint services, route parameters arrive by name in any order, and existing `($request, $id)` signatures keep working. (#11)
- A route-model binding that returns `null` for a non-nullable parameter now yields **404** instead of a `TypeError`. (#11)
- **`exists:table,column`** rule (arrays: every element must exist) and **`unique:table,column,ignore,ignoreColumn`** with update support. (#12)
- `PresenceVerifierInterface`, `DatabasePresenceVerifier` and `Validator::setPresenceVerifier()`. The Kernel registers a verifier from the `db` PDO binding automatically (lazy). (#12)

### Changed
- **`unique` no longer passes silently without a database.** Without a presence verifier (or the legacy `setUniqueChecker()`), `unique` and `exists` throw a `LogicException`. (#12)
- Requires luany/core ^1.2.

### Deprecated
- `Validator::setUniqueChecker()` — use `setPresenceVerifier()`.

---

## [1.1.1] — 2026-11-10

### Fixed
- `abort()` / `HttpException` and 405 responses now go through the application `Handler`, so custom error pages apply to them as they already did to unmatched routes. JSON clients keep the Kernel's `{message}` response; without a bound Handler the built-in responses are unchanged. HTTP exceptions are still not reported (`Handler::$dontReport`). (#13)

---

## [1.1.0] — 2026-11-10

### Added
- Container autowiring: constructor injection via reflection (class/interface types, defaults, nullable, named overrides via `make($id, $params)`); `bind()`/`singleton()` accept a class name (interface → implementation) or no concrete (self-binding); circular dependency detection (`Container\CircularDependencyException`) (#7).
- PSR-11: `Application` implements `Psr\Container\ContainerInterface` (`get()`/`has()`), plus `bound()` and `build()`. New `Container\NotFoundException` / `ContainerException` (PSR exception interfaces, still `RuntimeException`). New dependency `psr/container ^2.0` (#7).
- Kernel registers the container as luany/core's class resolver (`Pipeline::setDefaultResolver()` / `Router::setResolver()`, luany/core >= 1.1, guarded for 1.0) and resolves global middleware through the container (#7).
- Kernel forwards debug mode to `Luany\Lte\Runtime::setDebug()` (luany/lte >= 1.1, guarded for 1.0) so `@dump`/`@dd` are no-ops outside debug.
- Default `translator` (`Translator::class`) from `config/app.php` or `APP_LOCALE` / `APP_FALLBACK_LOCALE` / `APP_SUPPORTED_LOCALES`; `Application::langPath()` (#6).
- PSR-3 `Log\FileLogger` (daily files in `storage/logs`) bound as `log` / `LoggerInterface`, configurable via `config/logging.php` / `LOG_LEVEL`; `logger()` helper; unhandled exceptions are logged (#8).
- Validator rules: `integer`, `boolean`, `array`, `date`, `after`, `before`, `after_or_equal`, `before_or_equal`, `not_in`, `regex`, `not_regex`, `url`, `same`, `different`, `digits`, `between`, `nullable`, `sometimes`; `Validation\Rule` objects, closures and `Validator::extend()` (#5).
- `FileSession` security options (`$options` / `config/session.php`): httponly, SameSite=Lax, secure auto on HTTPS, `use_strict_mode`, `use_only_cookies` (#4).
- `CsrfToken::SESSION_KEY`, `FIELD`, `LEGACY_FIELD`, `HEADER` constants; `csrf_field()` helper; `CsrfMiddleware::$failureStatus`.
- `Support\Url::sameHostOrFallback()`; `ValidationException::$dontFlash` / `filterOldInput()`.
- `HttpException` and `abort()` accept extra response headers; `Handler::statusCodeFor()`, `headersFor()`, `shouldReport()`, `$dontReport`.

### Changed
- `Kernel::boot()` only registers `config`, `session`, `csrf`, `view`, `translator` and `log` when no provider bound them (key or class alias); provider bindings are no longer overwritten (#2).
- `Handler::render()` keeps HTTP statuses (HttpException status, 404, 405 + `Allow`, 422) instead of always 500; `report()` skips expected HTTP exceptions and logs via the PSR-3 logger (#3).
- `ValidationException` → `422` JSON `{message, errors}` when the request expects JSON (#3).
- `abort()` messages are HTML-escaped (JSON for API requests) (#3).
- `validate()` no longer flashes `password*`, `_token`, `csrf_token`, `_method` as old input, and only redirects to a same-host Referer (fallback `/`) (#4).
- `CsrfMiddleware` accepts the legacy `csrf_token` field, rejects non-string tokens with 403 (no 500), answers JSON requests with JSON, and can be constructed without arguments (falls back to `app('csrf')`).
- `LocaleMiddleware` ignores `Accept-Language` entries with `q=0` (#6).
- `config()` without a key returns the repository; an array argument sets values (#9).

### Breaking Changes
- Unknown validation rules throw `InvalidArgumentException` instead of being ignored (#5).
- A field with the `boolean` rule that is absent from the input now appears in `validated()` as `false`; boolean values are cast to `bool` (#5).
- Kernel defaults no longer override provider bindings registered before `boot()` (#2).

---

## [1.0.0] — 2026-03-23

### Added
- `HttpException` — thrown by `abort()`, carries HTTP status code and a default message per code (400–500). Caught by `Kernel::handleException()`.
- `ValidationException` — thrown by `validate()` on failure. Carries validation errors and a redirect URL. Errors are pre-flashed to session before the exception is thrown.
- `helpers.php: abort(int $code, string $message = ''): never` — abort the current request with an HTTP error. Throws `HttpException`.
- `helpers.php: validate(array $data, array $rules, string $back = ''): array` — validate data against rules. On success returns validated fields. On failure flashes `errors` and `_old_input` to session and throws `ValidationException`. Falls back to `HTTP_REFERER` if `$back` is omitted.
- `Kernel::loadRoutes()` — **route auto-discovery**: loads `routes/http.php` first (primary file, backward compatible), then all other `*.php` files in `routes/` alphabetically. Enables `make:feature` to generate per-feature route files without manual registration.

### Changed
- `Kernel::handleException()` now handles three additional exception types before delegating to the custom `Handler`:
  - `ValidationException` → redirect to `$e->getRedirectTo()` (session already has errors)
  - `HttpException` → `Response::make($message, $statusCode)`
  - `MethodNotAllowedException` → 405 response with `Allow` header set to `$e->getAllowHeaderValue()`

### Breaking Changes
- None. All changes are additive.

---

## [0.4.0] — Phase 2

### Added
- `Application` IoC container — `bind()`, `singleton()`, `instance()`, `make()`, `has()`. Auto-resolves concrete classes with no constructor dependencies. Global singleton via `Application::getInstance()` / `app()`.
- `Kernel` — HTTP lifecycle controller. `boot()` registers Config, Session, CSRF, LTE engine, routes. `handle()` runs global middleware pipeline then `Route::handle()`. `terminate()` hook for post-send tasks.
- `FileSession` — file-backed session driver implementing `SessionInterface`. Flash data lifecycle (new → old → purged). `start()`, `get()`, `set()`, `has()`, `forget()`, `flash()`, `regenerate()`, `save()`, `destroy()`.
- `SessionInterface` — contract for session drivers (`FileSession`, Redis, DB).
- `Config` — loads `config/*.php` files, dot-notation access (`get()`, `set()`, `has()`, `all()`).
- `Env` — loads `.env` file, type-casts `true/false/null/empty`, `required()` validation.
- `CsrfToken` — generates and validates CSRF tokens stored in session.
- `CsrfMiddleware` — validates `_token` field or `X-CSRF-Token` header on state-changing requests. Configurable `$except` list.
- `Validator` — zero-dependency validation engine. Rules: `required`, `string`, `email`, `numeric`, `min:{n}`, `max:{n}`, `in:{a},{b}`, `confirmed`, `unique:{table},{col}` (callback-based). `make()`, `fails()`, `passes()`, `errors()`, `validated()`.
- `Translator` — loads `lang/{locale}.php` files, dot-notation keys, `:placeholder` replacement, `setLocale()`, `isSupported()`, `getFallback()`.
- `LocaleMiddleware` — detects locale from cookie `app_locale` then `Accept-Language` header. Falls back to configured default.
- `ServiceProvider` — base class with `register()` and `boot()` lifecycle. `bootProviders()` deferred until `Kernel::boot()`.
- `helpers.php` — `app()`, `env()`, `base_path()`, `view()`, `redirect()`, `response()`, `config()`, `session()`, `csrf_token()`, `old()`, `__()`, `locale()`.

---

## [0.3.1]

### Fixed
- Restored inner `try/catch` in `Kernel::handle()` pipeline. Exceptions thrown inside the route action (after global middleware) were not being caught, causing unhandled errors instead of delegating to `Handler::render()`.

---

## [0.3.0]

### Added
- `Translator` — i18n as a native framework feature. Dot-notation keys, placeholder replacement, locale fallback.
- `LocaleMiddleware` — automatic locale detection from cookie and `Accept-Language` header.
- `helpers.php: __()` — translate a key using the bound `Translator` instance.
- `helpers.php: locale()` — get the currently active locale code.

---

## [0.2.2]

### Changed
- `Handler::debugPage()` — redesigned to use full-screen Luany design system (dark theme, gradient, monospace font). Replaces plain HTML dump.

---

## [0.2.1]

### Added
- `Exceptions/Handler` — base exception handler. `report()` writes to `error_log`. `render()` returns debug page (with stack trace) in development, or `serverError()` in production. Override `render()` in `app/Exceptions/Handler.php` for custom error views.
- `Kernel` now delegates unhandled exceptions to `Handler::render()` via the container, instead of always returning a plain 500.

---

## [0.2.0]

### Added
- `Application` IoC container with `bind()`, `singleton()`, `instance()`, `make()`, path helpers.
- `Kernel` HTTP lifecycle with global middleware pipeline and `boot()` sequence.
- `Env` loader with type casting.
- `ServiceProvider` base class with register/boot lifecycle.
- Contracts: `ApplicationInterface`, `KernelInterface`, `ServiceProviderInterface`, `SessionInterface`.

---

## [0.1.0] — Initial release

### Added
- Package scaffolding and initial integration layer.