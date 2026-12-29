<?php

namespace Luany\Framework\Storage;

/**
 * Types of files by extension.
 *
 * What a browser would run as a page of the site (HTML, JavaScript) is not
 * here: it is stored with the extension .bin and sent as a download.
 *
 * @internal
 */
final class FileType
{
    public const UNKNOWN = 'application/octet-stream';

    private const TYPES = [
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp',
        'avif' => 'image/avif', 'bmp' => 'image/bmp', 'ico' => 'image/vnd.microsoft.icon', 'svg' => 'image/svg+xml',
        'mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'ogg' => 'audio/ogg', 'wav' => 'audio/wav',
        'mp4' => 'video/mp4', 'webm' => 'video/webm', 'mov' => 'video/quicktime',
        'pdf' => 'application/pdf', 'txt' => 'text/plain; charset=UTF-8', 'csv' => 'text/csv; charset=UTF-8', 'json' => 'application/json',
        'zip' => 'application/zip', 'gz' => 'application/gzip',
        'doc' => 'application/msword', 'xls' => 'application/vnd.ms-excel', 'ppt' => 'application/vnd.ms-powerpoint',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'odt' => 'application/vnd.oasis.opendocument.text', 'ods' => 'application/vnd.oasis.opendocument.spreadsheet',
        'woff' => 'font/woff', 'woff2' => 'font/woff2', 'ttf' => 'font/ttf', 'otf' => 'font/otf',
    ];

    /** Names finfo gives to the same types. */
    private const ALIASES = [
        'image/x-ms-bmp' => 'bmp', 'image/x-icon' => 'ico', 'audio/x-wav' => 'wav', 'audio/x-m4a' => 'm4a',
        'application/x-gzip' => 'gz', 'application/x-font-ttf' => 'ttf', 'font/sfnt' => 'ttf',
    ];

    public static function ofName(string $path): string
    {
        return self::TYPES[strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? self::UNKNOWN;
    }

    /** The extension that says what a file contains, whatever it was called. */
    public static function extensionOf(string $file): string
    {
        $type = class_exists(\finfo::class) ? strtolower((string) (new \finfo(FILEINFO_MIME_TYPE))->file($file)) : '';
        foreach (self::TYPES as $extension => $known) {
            if ($type === explode(';', $known)[0]) {
                return $extension === 'svg' ? 'bin' : $extension; // it can hold scripts: store it with a name of your own if you trust it
            }
        }

        return self::ALIASES[$type] ?? 'bin';
    }

    /** Whether a browser may show it, instead of saving it. */
    public static function canBeShown(string $type): bool
    {
        return preg_match('~^(image|audio|video)/|^application/pdf$|^text/plain~', $type) === 1;
    }
}
