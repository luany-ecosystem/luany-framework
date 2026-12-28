<?php

namespace Luany\Framework\Testing;

use Luany\Framework\Contracts\ResetsAfterRequest;
use Luany\Framework\Contracts\SessionInterface;

/**
 * Session in memory, for tests: PHP's native sessions need a real HTTP request.
 *
 * It belongs to one visitor and survives between requests. Kernel::reset()
 * ends the request: what it flashed is readable in the next one, then gone.
 */
final class ArraySession implements SessionInterface, ResetsAfterRequest
{
    /** @var array<string, mixed> */
    private array $data = [];
    /** @var array<string, mixed> Flashed by this request */
    private array $flashNew = [];
    /** @var array<string, mixed> Flashed by the previous request */
    private array $flashOld = [];
    private string $id;

    public function __construct()
    {
        $this->id = bin2hex(random_bytes(16));
    }

    public function start(): void {}

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->all()[$key] ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        $this->data[$key] = $value;
    }

    public function has(string $key): bool
    {
        return isset($this->all()[$key]);
    }

    public function forget(string $key): void
    {
        unset($this->data[$key], $this->flashNew[$key], $this->flashOld[$key]);
    }

    public function flash(string $key, mixed $value): void
    {
        $this->flashNew[$key] = $value;
    }

    public function regenerate(): void
    {
        $this->id = bin2hex(random_bytes(16));
    }

    public function save(): void {}

    public function getId(): string
    {
        return $this->id;
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        return $this->data + $this->flashNew + $this->flashOld;
    }

    public function destroy(): void
    {
        $this->data = $this->flashNew = $this->flashOld = [];
        $this->regenerate();
    }

    public function resetAfterRequest(): void
    {
        $this->flashOld = $this->flashNew;
        $this->flashNew = [];
    }
}
