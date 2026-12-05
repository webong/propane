<?php

namespace Webong\Propane\Queue;

use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\CallQueuedHandler;

final class WorkermanConcurrentHandler extends CallQueuedHandler
{
    protected function dispatchThroughMiddleware(Job $job, $command)
    {
        return $this->container->make('queue.worker')->withDeadline(
            $job,
            fn () => parent::dispatchThroughMiddleware($job, $command),
        );
    }
}
