<?php

namespace Webong\Propane\Queue;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Queue\Job as JobContract;
use Illuminate\Queue\Jobs\Job;
use Spiral\RoadRunner\Jobs\Task\ReceivedTaskInterface;

final class RoadRunnerWorkJob extends Job implements JobContract
{
    private readonly array $payload;

    private int $delay = 0;

    private ?string $failure = null;

    public function __construct(Application $app, private readonly ReceivedTaskInterface $task, string $connection)
    {
        $this->container = $app;
        $this->connectionName = $connection;
        $this->queue = $task->getPipeline();
        $decoded = json_decode($task->getPayload(), true);
        $this->payload = is_array($decoded) ? $decoded : [];
    }

    public function attempts(): int
    {
        // The RoadRunner header counts prior attempts. Laravel counts the current one too.
        return (int) $this->task->getHeaderLine('attempts') + 1;
    }

    public function getJobId(): string
    {
        return $this->task->getId();
    }

    public function getRawBody(): string
    {
        return $this->task->getPayload();
    }

    public function payload(): array
    {
        return $this->payload;
    }

    public function release($delay = 0): void
    {
        $this->delay = max(0, $this->secondsUntil($delay));
        parent::release($delay);
    }

    protected function failed($e): void
    {
        $this->failure = $e?->getMessage() ?? 'Job was marked as failed manually.';
        parent::failed($e);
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
