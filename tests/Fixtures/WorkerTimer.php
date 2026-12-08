<?php

namespace Webong\Propane\Tests\Fixtures;

use Illuminate\Filesystem\Filesystem;

final class WorkerTimer
{
    public function __invoke(Filesystem $files): void
    {
        $files->append(storage_path('timer-'.getmypid()), "tick\n");
    }
}
