<?php

namespace Luany\Framework\Storage;

use Luany\Core\Http\Request;
use Luany\Core\Http\Response;
use Luany\Core\Routing\Route;
use Luany\Framework\Application;
use Luany\Framework\Exceptions\HttpException;
use Luany\Framework\Security\SignedUrl;

/**
 * A file of a public local disk (/storage/…), or of any local disk with a
 * signed address. The web server does not see these directories, so nothing
 * a visitor uploads can ever run as PHP. A route of the application wins.
 */
final class StoredFile
{
    /** Where signed addresses of private files point: /storage/_signed/{disk}. */
    public const PRIVATE_FILES = '/storage/_signed/';

    public function __construct(private readonly Application $app) {}

    /** The file $request asks for, or null when it is not for a file of a disk. */
    public function respond(Request $request): ?Response
    {
        $uri = $request->uri();
        if (!str_starts_with($uri, '/storage/') || !in_array($request->method(), ['GET', 'HEAD'], true) || Route::router()->match($request) !== null) {
            return null;
        }
        $storage = $this->app->make('storage');
        if (!$storage instanceof Storage) {
            return null;
        }

        if (str_starts_with($uri, self::PRIVATE_FILES)) {
            $signer = $this->app->make('url.signer');
            $query  = $request->queryParams();
            if (!$signer instanceof SignedUrl || !$signer->hasValidSignature($request) || !is_string($query['path'] ?? null)) {
                throw new HttpException(403, 'This link is not valid or has expired.');
            }
            $disk = $storage->disk(substr($uri, strlen(self::PRIVATE_FILES)));

            return isset($query['download']) ? $disk->download($query['path'], (string) $query['download']) : $disk->response($query['path']);
        }

        // /storage/{disk}/… for the public disks with a name of their own, else the disk [public].
        $path  = rawurldecode(substr($uri, strlen('/storage/')));
        $parts = explode('/', $path, 2);
        [$name, $path] = isset($parts[1]) && $parts[0] !== 'public' && in_array($parts[0], $storage->served(), true) ? $parts : ['public', $path];
        if (!in_array($name, $storage->served(), true) || preg_match('~(^|/)\.~', $path) === 1) {
            return null;
        }

        return $storage->disk($name)->response($path, ['Cache-Control' => 'public, max-age=3600']);
    }
}
