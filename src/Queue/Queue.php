<?php

namespace Luany\Framework\Queue;

/** Where dispatch() puts the jobs. */
interface Queue
{
    /**
     * @param int $delay seconds to wait before it may run
     * @return string its id
     */
    public function push(Job $job, int $delay = 0, string $queue = 'default'): string;
}
