<?php

namespace Luany\Framework\Tests\Auth;

/** Minimal model with the luany/database methods the provider uses. */
class FakeUser
{
    /** @var array<int, array<string, mixed>> */
    public static array $rows = [];

    /** @param array<string, mixed> $attributes */
    public function __construct(public array $attributes)
    {
    }

    public function __get(string $key): mixed
    {
        return $this->attributes[$key] ?? null;
    }

    public static function find(int|string $id): ?self
    {
        return isset(self::$rows[(int) $id]) ? new self(self::$rows[(int) $id]) : null;
    }

    public static function query(): object
    {
        return new class {
            /** @var array<string, mixed> */
            private array $conditions = [];

            public function where(string $column, string $operator, mixed $value): static
            {
                $this->conditions[$column] = $value;
                return $this;
            }

            public function first(): ?FakeUser
            {
                foreach (FakeUser::$rows as $row) {
                    if (array_intersect_key($row, $this->conditions) === $this->conditions) {
                        return new FakeUser($row);
                    }
                }
                return null;
            }
        };
    }

    public function getAttribute(string $key): mixed
    {
        return $this->attributes[$key] ?? null;
    }

    public function getKey(): mixed
    {
        return $this->attributes['id'];
    }

    /** @param array<string, mixed> $values */
    public function forceFill(array $values): static
    {
        $this->attributes = array_merge($this->attributes, $values);
        return $this;
    }

    public function save(): bool
    {
        self::$rows[$this->attributes['id']] = $this->attributes;
        return true;
    }
}
