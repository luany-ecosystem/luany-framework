<?php

namespace Luany\Framework\Queue;

/** @internal A model inside a stored job. */
final class ModelReference
{
    public function __construct(private readonly string $class, private readonly int|string $id) {}

    public function find(): object
    {
        if (!is_subclass_of($this->class, \Luany\Database\Model::class)) {
            throw new QueueException("The model [{$this->class}] of the job does not exist any more.");
        }

        return $this->class::find($this->id) ?? throw new QueueException("The {$this->class} [{$this->id}] of the job was deleted.");
    }
}
