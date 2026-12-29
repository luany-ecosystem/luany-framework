<?php

namespace Luany\Framework\Queue;

/**
 * Work to do outside the request.
 *
 *   final class SendInvoice extends Job
 *   {
 *       public function __construct(private Invoice $invoice) {}
 *
 *       public function handle(Mailer $mailer): void { … }   // services are injected
 *   }
 *
 *   dispatch(new SendInvoice($invoice));
 *
 * A job may run more than once (a worker can stop between doing the work and
 * saying so): write handle() so that repeating it does no harm.
 *
 * Models among its properties are kept as their class and id, and read again
 * when it runs. Only there and in arrays: a model inside another object is
 * stored whole, hidden columns included, and is not read again.
 */
abstract class Job
{
    /** How many times to try before giving up. */
    public int $tries = 3;

    /** Seconds one try may take. Stopping it needs the pcntl extension. */
    public int $timeout = 60;

    /** Seconds to wait before trying again, after $attempt tries: 10 s, 1 min, 6 min… at most 1 hour. */
    public function backoff(int $attempt): int
    {
        return (int) min(3600, 10 * 6 ** min($attempt - 1, 5));
    }

    /** Called once, when it will not be tried again. */
    public function failed(\Throwable $error): void {}

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        $values = [];
        foreach (self::properties($this) as $key => $property) {
            if ($property->isInitialized($this)) {
                $values[$key] = self::pack($property->getValue($this));
            }
        }

        return $values;
    }

    /** @param array<string, mixed> $values */
    public function __unserialize(array $values): void
    {
        foreach (self::properties($this) as $key => $property) {
            if (array_key_exists($key, $values)) {
                $property->setValue($this, self::unpack($values[$key]));
            }
        }
    }

    /** @return array<string, \ReflectionProperty> "Class::name", as a parent's private one may have the same name */
    private static function properties(object $job): array
    {
        $properties = [];
        for ($class = new \ReflectionClass($job); $class !== false; $class = $class->getParentClass()) {
            foreach ($class->getProperties() as $property) {
                if (!$property->isStatic() && $property->getDeclaringClass()->getName() === $class->getName()) {
                    $properties[$class->getName() . '::' . $property->getName()] = $property;
                }
            }
        }

        return $properties;
    }

    private static function pack(mixed $value): mixed
    {
        if ($value instanceof \Closure || is_resource($value)) {
            throw new \InvalidArgumentException('A job cannot keep a ' . get_debug_type($value) . ' in its properties: ask for services in handle() instead.');
        }
        if (is_array($value)) {
            return array_map(self::pack(...), $value);
        }
        if ($value instanceof \Luany\Database\Model) {
            $id = $value->getKey();
            if (!is_int($id) && !is_string($id)) {
                throw new \InvalidArgumentException('Save the ' . $value::class . ' before giving it to a job.');
            }

            return new ModelReference($value::class, $id);
        }

        return $value;
    }

    private static function unpack(mixed $value): mixed
    {
        return match (true) {
            is_array($value)                 => array_map(self::unpack(...), $value),
            $value instanceof ModelReference => $value->find(),
            default                          => $value,
        };
    }
}
