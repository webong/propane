<?php

namespace Webong\Propane\Queue;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Queue\Jobs\Job;
use Spiral\RoadRunner\Jobs\Task\ReceivedTaskInterface;
use Spiral\RoadRunnerLaravel\Queue\RoadRunnerJob;

final class RoadRunnerWorkJob extends RoadRunnerJob
{
    private int $delay = 0;

    private ?string $failure = null;

    public function __construct(Application $app, private readonly ReceivedTaskInterface $task, string $connection)
    {
        parent::__construct($app, $task);
        $this->connectionName = $connection;
        $this->queue = $task->getPipeline();
    }

    public function attempts(): int
    {
        // The bridge's wire header counts prior attempts. Laravel counts the current one too.
        return parent::attempts() + 1;
    }

    public function fire(): void
    {
        Job::fire();
    }

    public function release($delay = 0): void
    {
        $this->delay = max(0, $this->secondsUntil($delay));
        Job::release($delay);
    }

    protected function failed($e): void
    {
        $this->failure = $e?->getMessage() ?? 'Job was marked as failed manually.';
        Job::failed($e);
    }

    public function settle(): void
    {
        // A RoadRunner delivery accepts a single response after Laravel finishes the attempt.
        match (true) {
            $this->hasFailed() => $this->task->fail($this->failure ?? 'Job failed.'),
            $this->isReleased() => $this->task->withDelay($this->delay)
                ->withHeader('attempts', (string) $this->attempts())->requeue('Laravel released the job.'),
            default => $this->task->ack(),
        };
    }
}
