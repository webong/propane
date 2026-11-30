<?php

namespace Webong\Propane\Queue;

use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerOptions;
use Throwable;

final class RoadRunnerWorkWorker extends Worker
{
    public function __construct(Worker $worker, bool $resetScope = true)
    {
        // The native queue lifecycle reuses Laravel's scope cleanup. Octane manages its own sandbox.
        parent::__construct(
            $worker->manager,
            $worker->events,
            $worker->exceptions,
            $worker->isDownForMaintenance,
            $resetScope ? $worker->resetScope : null,
        );
    }

    public function processDelivery(RoadRunnerWorkJob $job, WorkerOptions $options): void
    {
        if ($this->resetScope !== null) {
            ($this->resetScope)();
        }

        $connection = $job->getConnectionName();
        $timeout = max($this->timeoutForJob($job, $options), 0);
        pcntl_async_signals(true);
        pcntl_signal(SIGALRM, function () use ($job, $connection, $timeout): never {
            if (method_exists($this, 'notifyJobOfSignal')) {
                try {
                    $this->notifyJobOfSignal(SIGALRM);
                } catch (Throwable $exception) {
                    $this->exceptions->report($exception);
                }
            }

            $exception = $this->timeoutExceededException($job);
            $this->markJobAsFailedIfItShouldFailOnTimeout($connection, $job, $exception);
            $this->events->dispatch(new JobTimedOut($connection, $job, $timeout));

            // Laravel handles retries while RoadRunner waits for the delivery result.
            throw $exception;
        });
        pcntl_alarm($timeout);

        try {
            $this->runJob($job, $connection, $options);
        } finally {
            $this->resetTimeoutHandler();
        }
    }
}
