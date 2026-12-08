<?php

namespace Webong\Propane\Queue;

use Closure;
use Illuminate\Queue\Worker;

/** @internal */
class WorkermanQueueWorker extends Worker
{
    private ?string $idleQueue = null;

    public function __construct(
        Worker $worker,
        private readonly Closure $interrupted,
        private readonly ?WorkermanRedisNotifications $notifications = null,
    ) {
        parent::__construct($worker->manager, $worker->events, $worker->exceptions, $worker->isDownForMaintenance, $worker->resetScope);
    }

    protected function getNextJob($connection, $queue)
    {
        $job = parent::getNextJob($connection, $queue);
        $this->idleQueue = $job === null && $this->notifications !== null ? $queue : null;

        return $job;
    }

    public function sleep($seconds)
    {
        $queue = $this->idleQueue;
        $this->idleQueue = null;
        if ($queue !== null && $seconds > 0 && $this->notifications->wait(
            $queue,
            (float) $seconds,
            fn () => $this->shouldQuit || ($this->interrupted)(),
        )) {
            return;
        }

        parent::sleep($seconds);
    }
}
