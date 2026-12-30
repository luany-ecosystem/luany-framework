<?php

namespace Luany\Framework\Providers;

use Luany\Framework\Application;
use Luany\Framework\Log\FileLogger;
use Luany\Framework\Support\Config;
use Psr\Log\LoggerInterface;

/**
 * Default PSR-3 logger — daily files in storage/logs.
 *
 * Settings (config/logging.php first, then .env):
 *   path    logging.path    (default storage/logs)
 *   channel logging.channel (default 'luany')
 *   level   logging.level   | LOG_LEVEL (default 'debug')
 *   daily   logging.daily   (default true)
 */
final class LogProvider extends Provider
{
    public function register(): void
    {
        $this->default('log', LoggerInterface::class, function (Application $app) {
            $config = $app->make('config');
            $get = fn (string $key, mixed $default) => $config instanceof Config ? $config->get($key, $default) : $default;

            return new FileLogger(
                (string) $get('logging.path', $app->storagePath('logs')),
                (string) $get('logging.channel', 'luany'),
                strtolower((string) $get('logging.level', env('LOG_LEVEL', 'debug'))),
                (bool) $get('logging.daily', true),
            );
        });
    }
}
