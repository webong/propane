<?php

namespace Webong\Propane\Horizon;

use Closure;
use Illuminate\Cache\RedisLock;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Queue\Events as QueueEvents;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Events as HorizonEvents;
use Laravel\Horizon\JobPayload;
use Laravel\Horizon\Stopwatch;
use Webong\Propane\Queue\RoadRunnerConnection;
use Webong\Propane\Queue\WorkermanJobs;

use function Illuminate\Support\enum_value;

final class TrackJobs
{
    private int $nextTrim = 0;

    public function __construct(
        private readonly Dispatcher $events,
        private readonly RedisFactory $redis,
        private readonly JobRepository $jobs,
        private readonly Stopwatch $watch,
    ) {}

    public function subscribe(): array
    {
        return [
            QueueEvents\JobQueued::class => 'queued',
            QueueEvents\JobProcessing::class => 'processing',
            QueueEvents\JobAttempted::class => 'attempted',
            QueueEvents\JobFailed::class => 'failed',
        ];
    }

    public function queued(QueueEvents\JobQueued $event): void
    {
        $connection = $event->connectionName;
        $queue = enum_value($event->queue) ?: $this->defaultQueue($connection);
        $this->record($connection, $event->payload, function (JobPayload $payload, ?object $tracked) use ($event, $connection, $queue): void {
            if ($tracked !== null) {
                return;
            }

            $payload->prepare($event->job)->set(['delay' => $event->delay ?? 0]);
            $this->storePending($connection, $queue, $payload);
        });
    }

    public function processing(QueueEvents\JobProcessing $event): void
    {
        $this->recordAttempt($event->connectionName, $event->job, function (string $queue, JobPayload $payload) use ($event): void {
            $this->events->dispatch((new HorizonEvents\JobReserved($payload->value))
                ->connection($event->connectionName)->queue($queue));
        });
    }

    public function attempted(QueueEvents\JobAttempted $event): void
    {
        if (app()->bound(WorkermanJobs::WORKER_CONTEXT) || $this->tracks($event->connectionName)) {
            $this->trimHistory();
        }

        if ($event->job->hasFailed()) {
            return;
        }

        $this->recordAttempt($event->connectionName, $event->job, function (string $queue, JobPayload $payload) use ($event): void {
            if ($event->job->isReleased()) {
                $this->watch->forget($payload->id());
                $transition = new HorizonEvents\JobReleased($payload->value);
            } elseif ($event->successful() && $event->job->isDeleted()) {
                $transition = new HorizonEvents\JobDeleted($event->job, $payload->value);
            } else {
                return;
            }

            $this->events->dispatch($transition->connection($event->connectionName)->queue($queue));
        });
    }

    public function failed(QueueEvents\JobFailed $event): void
    {
        $this->recordAttempt($event->connectionName, $event->job, function (string $queue, JobPayload $payload) use ($event): void {
            if ($payload->isRetry()) {
                $this->jobs->completed($payload, true, $payload->isSilenced());
            }

            $this->events->dispatch((new HorizonEvents\JobFailed($event->exception, $event->job, $payload->value))
                ->connection($event->connectionName)->queue($queue));
        });
    }

    private function recordAttempt(string $connection, Job $job, Closure $transition): void
    {
        $this->record($connection, $job->getRawBody(), function (JobPayload $payload, ?object $tracked) use ($connection, $job, $transition): void {
            $queue = $job->getQueue() ?: $this->defaultQueue($connection);
            $stored = $tracked === null ? [] : (json_decode($tracked->payload ?? '', true) ?: []);
            $payload->set([
                'type' => $stored['type'] ?? 'job',
                'tags' => $stored['tags'] ?? $payload['tags'] ?? [],
                'silenced' => $stored['silenced'] ?? $payload['silenced'] ?? false,
                'pushedAt' => $stored['pushedAt'] ?? $payload['pushedAt'] ?? $payload['createdAt'] ?? microtime(true),
                'attempts' => $job->attempts(),
            ]);
            if ($tracked === null) {
                $this->storePending($connection, $queue, $payload);
            }

            $transition($queue, $payload);
        });
    }

    private function record(string $connection, string $raw, Closure $transition): void
    {
        if (! $this->tracks($connection)) {
            return;
        }

        rescue(function () use ($raw, $transition): void {
            $payload = new JobPayload($raw);
            if (! is_array($payload->decoded) || ! isset($payload->decoded['uuid'], $payload->decoded['displayName'])) {
                return;
            }

            $id = $payload->id();
            $payload->set(['id' => $id]);

            // A worker can reserve the job before the producer receives its publish response.
            $lock = new RedisLock($this->redis->connection('horizon'), 'propane:job:'.$id, 10);
            $lock->block(1, fn () => $transition($payload, $this->jobs->getJobs([$id])->first()));
        });
    }

    private function trimHistory(): void
    {
        if (time() < $this->nextTrim) {
            return;
        }

        $this->nextTrim = time() + 60;
        rescue(function (): void {
            // Propane runners do not execute Horizon's master supervisor loop.
            $throttle = new RedisLock($this->redis->connection('horizon'), 'propane:trim-history', 60);
            if ($throttle->get()) {
                $this->jobs->trimRecentJobs();
                $this->jobs->trimFailedJobs();
                $this->jobs->trimMonitoredJobs();
            }
        });
    }

    private function tracks(string $connection): bool
    {
        $definition = config('queue.connections', [])[$connection] ?? [];

        return ($definition['driver'] ?? null) === 'database' || RoadRunnerConnection::manages($definition);
    }

    private function storePending(string $connection, string $queue, JobPayload $payload): void
    {
        $this->events->dispatch((new HorizonEvents\JobPending($payload->value))->connection($connection)->queue($queue));
        $this->events->dispatch((new HorizonEvents\JobPushed($payload->value))->connection($connection)->queue($queue));
    }

    private function defaultQueue(string $connection): string
    {
        return config('queue.connections', [])[$connection]['queue'] ?? 'default';
    }
}
