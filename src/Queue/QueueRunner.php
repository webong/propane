<?php

namespace Webong\Propane\Queue;

use Closure;

interface QueueRunner
{
    public function start(string $environment, Closure $output): int;

    public function status(): array;

    public function setPaused(bool $paused): void;

    public function stop(bool $wait = false): bool;

    public function stopChild(): void;
}
