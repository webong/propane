<?php

namespace Webong\Propane\Queue;

use Closure;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerOptions;
use Swoole\Coroutine;
use Swoole\Timer;
use Throwable;

final class WorkermanConcurrentWorker extends WorkermanQueueWorker
{
    private ?Job $deadlineJob = null;

    private int $timeout = 0;

    public function __construct(
        Worker $worker,
        private readonly Closure $stopping,
        Closure $interrupted,
        ?WorkermanRedisNotifications $notifications,
    ) {
        parent::__construct($worker, $interrupted, $notifications);
    }

    protected function supportsAsyncSignals()
    {
        // Signals and pcntl_alarm belong to the whole process, including the other threads.
        return false;
    }

    protected function daemonShouldRun(WorkerOptions $options, $connectionName, $queue)
    {
        if (($this->stopping)()) {
            $this->shouldQuit = true;

            return false;
        }

        return parent::daemonShouldRun($options, $connectionName, $queue);
    }

    protected function runJob($job, $connectionName, WorkerOptions $options)
    {
        $this->deadlineJob = $job;
        $this->timeout = max(0, $this->timeoutForJob($job, $options));

        try {
            return parent::runJob($job, $connectionName, $options);
        } finally {
            $this->deadlineJob = null;
            $this->timeout = 0;
        }
    }

    public function withDeadline(Job $job, Closure $callback): mixed
    {
        if ($job !== $this->deadlineJob || $this->timeout === 0) {
            return $callback();
        }

        $coroutine = Coroutine::getCid();
        $deadline = hrtime(true) / 1e9 + $this->timeout;
        $expired = false;
        $timer = Timer::after($this->timeout * 1000, static function () use ($coroutine, &$expired): void {
            $expired = true;
            Coroutine::cancel($coroutine, true);
        });

        try {
            return $callback();
        } finally {
            if (! $expired) {
                Timer::clear($timer);
            }
            if ($expired || hrtime(true) / 1e9 >= $deadline) {
                throw TimeoutExceededException::forJob($job);
            }
        }
    }

    protected function handleJobException($connectionName, $job, WorkerOptions $options, Throwable $e)
    {
        if ($e instanceof TimeoutExceededException) {
            $this->markJobAsFailedIfItShouldFailOnTimeout($connectionName, $job, $e);
            $this->events->dispatch(new JobTimedOut($connectionName, $job, $this->timeout));
        }

        return parent::handleJobException($connectionName, $job, $options, $e);
    }
}
