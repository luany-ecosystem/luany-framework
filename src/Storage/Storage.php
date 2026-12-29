<?php

namespace Luany\Framework\Storage;

/**
 * The application's disks: storage() is the default one, storage('public') another.
 */
final class Storage
{
    /** @var array<string, Disk> */
    private array $disks = [];

    /**
     * @param array<string, \Closure(): Disk> $factories
     * @param list<string> $served the disks the application serves at /storage
     */
    public function __construct(
        private array $factories,
        private readonly string $default = 'local',
        private readonly array $served = [],
    ) {}

    public function disk(?string $name = null): Disk
    {
        $name ??= $this->default;
        if (!isset($this->disks[$name])) {
            $factory = $this->factories[$name] ?? throw new \InvalidArgumentException(
                "There is no disk [{$name}] in config/storage.php. Disks: " . implode(', ', array_keys($this->factories)) . '.'
            );
            $this->disks[$name] = $factory();
        }

        return $this->disks[$name];
    }

    /** The name of the disk of storage(). */
    public function default(): string
    {
        return $this->default;
    }

    /** Add a disk of your own, or replace one (in tests, in a provider). */
    public function set(string $name, Disk $disk): void
    {
        $this->factories[$name] = static fn (): Disk => $disk;
        $this->disks[$name]     = $disk;
    }

    /** @return list<string> */
    public function served(): array
    {
        return $this->served;
    }
}
