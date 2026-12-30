<?php

namespace Luany\Framework\Providers;

use Luany\Core\Http\Request;
use Luany\Framework\Application;
use Luany\Framework\Support\Config;

/** app('config'), and what the configuration sets for the whole process: timezone and trusted proxies. */
final class ConfigProvider extends Provider
{
    public function register(): void
    {
        $this->default('config', Config::class, function (Application $app) {
            return new Config($app->configPath(), $this->kernel->configCachePath());
        });

        $this->configureTrustedProxies();
        $this->configureTimezone();
    }

    /**
     * Proxies whose X-Forwarded-For is trusted for $request->ip() (rate limits,
     * logs): config('app.trusted_proxies') or TRUSTED_PROXIES — IPs or CIDR
     * ranges, comma-separated. Empty (default): the connecting address is used.
     */
    private function configureTrustedProxies(): void
    {
        $config  = $this->app->make('config');
        $proxies = $config instanceof Config ? $config->get('app.trusted_proxies') : null;
        $proxies ??= env('TRUSTED_PROXIES', '');

        if (is_string($proxies)) {
            $proxies = explode(',', $proxies);
        }
        if (!is_array($proxies)) {
            return;
        }

        $proxies = array_values(array_filter(array_map(fn ($p): string => trim((string) $p), $proxies), fn (string $p): bool => $p !== ''));
        if ($proxies !== []) {
            Request::setTrustedProxies($proxies);
        }
    }

    /**
     * Default timezone from config('app.timezone'), then APP_TIMEZONE
     * (left untouched when neither is set).
     */
    private function configureTimezone(): void
    {
        $timezone = null;
        try {
            $timezone = config('app.timezone');
        } catch (\Throwable) {
        }
        $timezone ??= env('APP_TIMEZONE');

        if (is_string($timezone) && $timezone !== '' && in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
            date_default_timezone_set($timezone);
        }
    }
}
