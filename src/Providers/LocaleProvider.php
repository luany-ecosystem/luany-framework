<?php

namespace Luany\Framework\Providers;

use Luany\Framework\Application;
use Luany\Framework\Support\Config;
use Luany\Framework\Support\Translator;
use Luany\Framework\Validation\Validator;

/**
 * Default translator — lang/{locale}.php files.
 *
 * Settings (config/app.php first, then .env):
 *   locale            app.locale            | APP_LOCALE            (default 'en')
 *   fallback_locale   app.fallback_locale   | APP_FALLBACK_LOCALE   (default 'en')
 *   supported_locales app.supported_locales | APP_SUPPORTED_LOCALES (comma list,
 *                                              default [locale, fallback])
 */
final class LocaleProvider extends Provider
{
    public function register(): void
    {
        $this->default('translator', Translator::class, function (Application $app) {
            [$locale, $fallback, $supported] = self::settings($app);

            return new Translator($app->langPath(), $locale, $fallback, $supported);
        });

        // Validation messages follow the app's locale (validation.* keys).
        $app = $this->app;
        Validator::setTranslator(static function (string $key, array $replace) use ($app): ?string {
            $translator = $app->make('translator');

            return $translator instanceof Translator && $translator->has($key) ? $translator->get($key, $replace) : null;
        });
    }

    /**
     * locale, fallback and supported locales, from config/app.php then .env.
     *
     * @return array{0: string, 1: string, 2: array<int, string>}
     */
    public static function settings(Application $app): array
    {
        $config = $app->make('config');
        $get = fn (string $key, mixed $default) => $config instanceof Config ? $config->get($key, $default) : $default;

        $locale   = (string) $get('app.locale', env('APP_LOCALE', 'en'));
        $fallback = (string) $get('app.fallback_locale', env('APP_FALLBACK_LOCALE', 'en'));

        $supported = $get('app.supported_locales', env('APP_SUPPORTED_LOCALES'));
        if (is_string($supported)) {
            $supported = array_map('trim', explode(',', $supported));
        }
        if (!is_array($supported) || $supported === []) {
            $supported = [$locale, $fallback];
        }
        $supported = array_values(array_unique(array_filter(array_map('strval', $supported), fn ($l) => $l !== '')));

        return [$locale, $fallback, $supported];
    }
}
