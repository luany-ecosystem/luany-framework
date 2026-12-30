<?php

namespace Luany\Framework\Support;

use Luany\Framework\Application;

/**
 * The framework's own error texts in the language of the visitor: 'Not
 * Found' → __('http.404'), when there is such a translation. The framework
 * ships them in Portuguese; lang/{locale}.php may change them, in any
 * language. Any other text, such as abort(404, 'Sold out'), is not touched.
 *
 * Only for what a person reads: JSON keeps the English text, which clients
 * may compare.
 */
final class ErrorText
{
    public const KEYS = [
        'Bad Request'                            => 'http.400',
        'Unauthorized'                           => 'http.401',
        'Forbidden'                              => 'http.403',
        'Not Found'                              => 'http.404',
        'Method Not Allowed'                     => 'http.405',
        'Unprocessable Content'                  => 'http.422',
        'Too Many Requests'                      => 'http.429',
        'Server Error'                           => 'http.500',
        'Internal Server Error'                  => 'http.500',
        'HTTP Error'                             => 'http.error',
        'CSRF token mismatch.'                   => 'http.csrf',
        'Invalid or expired link.'               => 'http.link',
        'This link is not valid or has expired.' => 'http.link',
        'This action is not allowed.'            => 'http.action',
    ];

    public static function translate(string $text): string
    {
        $key = self::KEYS[$text] ?? null;
        if ($key === null) {
            return $text;
        }
        try {
            $app        = Application::getInstance();
            $translator = $app->has('translator') ? $app->make('translator') : null;

            return $translator instanceof Translator && $translator->has($key) ? $translator->get($key) : $text;
        } catch (\Throwable) {
            return $text; // an error page must never fail over its text
        }
    }
}
