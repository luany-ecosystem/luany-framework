<?php

namespace Luany\Framework\Tests\Storage;

use Luany\Core\Http\Response;
use Luany\Core\Routing\Route;
use Luany\Framework\Application;
use Luany\Framework\Storage\LocalDisk;
use Luany\Framework\Testing\TestCase;

/** Files served by the application: the fixture app in Fixtures/http-app. */
final class StorageHttpTest extends TestCase
{
    private const KEY = 'base64:MDEyMzQ1Njc4OTAxMjM0NTY3ODkwMTIzNDU2Nzg5MDE=';

    protected function createApplication(): Application
    {
        $app = require dirname(__DIR__) . '/Fixtures/http-app/bootstrap/app.php';
        $app->singleton('url.signer', fn () => new \Luany\Framework\Security\SignedUrl(self::KEY));

        return $app;
    }

    private static function local(string $url): string
    {
        return (string) preg_replace('~^https?://[^/]+~', '', $url);
    }

    public function test_public_files_are_served(): void
    {
        $disk = $this->fakeStorage('public');
        $disk->put('dir/São.txt', '0123456789');
        $response = $this->get('/storage/dir/S%C3%A3o.txt');
        $response->assertOk();
        $this->assertSame('0123456789', $response->body());
        $this->assertSame('text/plain; charset=UTF-8', $response->header('Content-Type'));
        $this->assertSame('public, max-age=3600', $response->header('Cache-Control'));
        $part = $this->get('/storage/dir/S%C3%A3o.txt', ['Range' => 'bytes=2-4']);
        $this->assertSame([206, '234'], [$part->status(), $part->body()]);
        $this->get('/storage/missing.txt')->assertStatus(404);
    }

    public function test_what_a_visitor_uploaded_never_runs(): void
    {
        $disk = $this->fakeStorage('public');
        foreach (['x.php' => '<?php echo 1+1;', 'x.html' => '<script>1</script>', 'x.js' => 'alert(1)', 'x' => 'a'] as $name => $contents) {
            $disk->put($name, $contents);
            $response = $this->get("/storage/{$name}");
            $this->assertSame($contents, $response->body());
            $this->assertSame('application/octet-stream', $response->header('Content-Type'));
            $this->assertStringStartsWith('attachment', (string) $response->header('Content-Disposition'));
            $this->assertSame('nosniff', $response->header('X-Content-Type-Options'));
        }
        $disk->put('x.svg', '<svg/>');
        $this->assertStringContainsString('sandbox', (string) $this->get('/storage/x.svg')->header('Content-Security-Policy'));
    }

    public function test_nothing_else_is_reachable(): void
    {
        $this->fakeStorage('public')->put('ok.txt', 'x');
        $this->fakeStorage('local')->put('secret.txt', 'x');
        foreach (['/storage/.gitignore', '/storage/a/.env', '/storage/../local/secret.txt', '/storage/%2e%2e/x', '/storage/..%2f..%2f..%2fcomposer.json', '/storage/local/secret.txt', '/storage/private/secret.txt', '/storage/s3/x', '/storage/a%00b', '/storage/'] as $uri) {
            $this->assertSame(404, $this->get($uri)->status(), $uri);
        }
        foreach (['/storage/_signed/local?path=secret.txt', '/storage/_signed/nope', '/storage/_signed/local?path=secret.txt&signature=x'] as $uri) {
            $this->assertSame(403, $this->get($uri)->status(), $uri);
        }
    }

    public function test_a_temporary_address(): void
    {
        $disk = $this->fakeStorage();
        $disk->put('reports/a b.txt', 'secret');
        $disk->put('other.txt', 'x');
        $url = self::local($disk->temporaryUrl('reports/a b.txt', 60));
        $response = $this->get($url)->assertOk();
        $this->assertSame('secret', $response->body());
        $this->assertStringContainsString('private', (string) $response->header('Cache-Control'));
        $this->get(str_replace('reports%2Fa%20b.txt', 'other.txt', $url))->assertStatus(403);
        $this->get(self::local($disk->temporaryUrl('other.txt', -1)))->assertStatus(403);
        $this->assertStringStartsWith('attachment', (string) $this->get(self::local($disk->temporaryUrl('other.txt', 60, 'ção.txt')))->header('Content-Disposition'));
        $disk->delete('other.txt');
        $this->get(self::local($disk->temporaryUrl('other.txt', 60)))->assertStatus(404);
    }

    public function test_an_upload_from_the_form_to_the_page(): void
    {
        $this->fakeStorage('public');
        Route::post('/avatar', function (\Luany\Core\Http\Request $request) {
            $data = validate($request->files(), ['avatar' => 'required|image|max:10']);
            return Response::make(storage('public')->url(storage('public')->putUpload('avatars', $data['avatar'])));
        });
        $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
        $url = $this->request('POST', '/avatar', files: ['avatar' => $this->upload('me.PNG', $png)])->assertOk()->body();
        $this->assertStringEndsWith('.png', $url);
        $this->assertSame($png, $this->get(self::local($url))->body());
        $this->assertSame('image/png', $this->get(self::local($url))->header('Content-Type'));
    }

    public function test_responses_of_a_controller_and_routes_of_the_application(): void
    {
        $this->fakeStorage()->put('f.pdf', '%PDF');
        Route::get('/invoice', fn () => storage()->download('f.pdf', 'fatura nº 1.pdf'));
        Route::get('/view', fn () => storage()->response('f.pdf'));
        Route::get('/gone', fn () => storage()->response('../../x'));
        Route::get('/storage/mine', fn () => Response::make('mine'));
        $this->assertStringContainsString('attachment', (string) $this->get('/invoice')->header('Content-Disposition'));
        $this->assertNull($this->get('/view')->header('Content-Disposition'));
        $this->get('/gone')->assertStatus(404);
        $this->assertSame('mine', $this->get('/storage/mine')->body());
    }

    public function test_the_fake_replaces_the_disk_in_use_and_is_as_strict(): void
    {
        config(['storage.default' => 's3']);
        $this->app->forgetInstance('storage');
        $fake = $this->fakeStorage();
        $this->assertSame($fake, storage());
        $this->assertSame($fake, storage('s3'));
        $this->assertStringContainsString('x.png', storage()->url('x.png'));
        $this->assertStringContainsString('/storage/x.png', $this->fakeStorage('public')->url('x.png'));

        $this->expectException(\LogicException::class);
        $this->fakeStorage('local')->url('x.png');
    }

    public function test_the_default_disks_and_mistakes_in_the_settings(): void
    {
        $this->assertInstanceOf(LocalDisk::class, storage());
        $this->assertStringEndsWith('/storage/a%20b.png', storage('public')->url('a b.png'));
        foreach (['nope' => 'no disk [nope]', 's3' => 'needs a bucket'] as $disk => $message) {
            try {
                storage($disk);
                $this->fail($disk);
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('This disk is private');
        storage()->url('x');
    }
}
