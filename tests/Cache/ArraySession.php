<?php

namespace Luany\Framework\Tests\Cache;

use Luany\Framework\Contracts\ResetsAfterRequest;
use Luany\Framework\Contracts\SessionInterface;

/**
 * In-memory stand-in for FileSession (native sessions do not work inside
 * PHPUnit): the visitor is the PHPSESSID cookie, started lazily like the real one.
 */
final class ArraySession implements SessionInterface, ResetsAfterRequest
{
    /** @var array<string, array<string, mixed>> every visitor's data, by session id */
    public static array $store = [];

    /** The id last given to a visitor who had none (what Set-Cookie would carry). */
    public static ?string $issued = null;

    private ?string $id = null;

    /** @var array<string, mixed> */
    private array $data = [];

    public function start(): void
    {
        if ($this->id !== null) {
            return;
        }
        $this->id = $_COOKIE['PHPSESSID'] ?? null;
        if ($this->id === null) {
            $this->id = self::$issued = bin2hex(random_bytes(8));
        }
        $this->data = self::$store[$this->id] ?? [];
        $flash = $this->data['_flash'] ?? ['new' => [], 'old' => []];
        $this->data['_flash'] = ['new' => [], 'old' => $flash['new'] ?? []];
    }

    public function isStarted(): bool
    {
        return $this->id !== null;
    }

    private function open(bool $write): bool
    {
        if ($this->id === null && !$write && !isset($_COOKIE['PHPSESSID'])) {
            return false;
        }
        $this->start();

        return true;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        if (!$this->open(false)) {
            return $default;
        }

        return $this->data['_flash']['old'][$key] ?? $this->data[$key] ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        $this->open(true);
        $this->data[$key] = $value;
    }

    public function has(string $key): bool
    {
        return $this->get($key) !== null;
    }

    public function forget(string $key): void
    {
        $this->open(true);
        unset($this->data[$key]);
    }

    public function hasNewFlash(): bool
    {
        return ($this->data['_flash']['new'] ?? []) !== [];
    }

    public function flash(string $key, mixed $value): void
    {
        $this->open(true);
        $this->data['_flash']['new'][$key] = $value;
    }

    public function regenerate(): void
    {
    }

    public function save(): void
    {
        if ($this->id !== null) {
            self::$store[$this->id] = $this->data;
        }
    }

    public function resetAfterRequest(): void
    {
        $this->save();
        $this->id = null;
        $this->data = [];
    }

    public function getId(): string
    {
        return (string) $this->id;
    }

    public function all(): array
    {
        if (!$this->open(false)) {
            return [];
        }
        $data = $this->data;
        unset($data['_flash']);

        return array_merge($data, $this->data['_flash']['old'] ?? []);
    }

    public function destroy(): void
    {
        $this->data = [];
    }
}
