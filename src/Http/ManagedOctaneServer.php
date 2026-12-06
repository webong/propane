<?php

namespace Webong\Propane\Http;

use Closure;

interface ManagedOctaneServer
{
    public function start(OctaneStartOptions $options, Closure $output): int;

    public function running(): bool;

    public function reload(): bool;

    public function stop(): bool;

    public function stopChild(): void;
}
