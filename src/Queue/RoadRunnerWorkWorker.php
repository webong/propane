<?php

namespace Webong\Propane\Queue;

use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerOptions;

final class RoadRunnerWorkWorker extends Worker
{
    // The RoadRunner relay needs a reply even when the Laravel attempt times out.
    public static $killOnTimeout = false;

    public function processDelivery(RoadRunnerWorkJob $job, WorkerOptions $options): void
    {
        $connection = $job->getConnectionName();
        pcntl_async_signals(true);
        $this->registerTimeoutHandler($connection, $job->getQueue(), $job, $options);

        try {
            $this->runJob($job, $connection, $options);
        } finally {
            $this->resetTimeoutHandler();
        }
    }
}
