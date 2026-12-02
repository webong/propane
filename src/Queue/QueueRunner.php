<?php

namespace Webong\Propane\Queue;

use Closure;

interface QueueRunner
{
    public function supervise(array $supervisor, Closure $output, Closure $monitor): int;

    public function setPaused(bool $paused): void;

    public function stopChild(): void;
}
