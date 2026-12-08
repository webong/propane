<?php

namespace Webong\Propane\Queue;

use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\CallQueuedHandler;

final class WorkermanConcurrentHandler extends CallQueuedHandler
{
    protected function dispatchThroughMiddleware(Job $job, $command)
    {
        $worker = $this->container->make('queue.worker');
        if (! $worker instanceof WorkermanConcurrentWorker) {
            return parent::dispatchThroughMiddleware($job, $command);
        }

        return $worker->withDeadline(
            $job,
            fn () => parent::dispatchThroughMiddleware($job, $command),
        );
    }
}
