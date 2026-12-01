<?php

namespace Webong\Propane\Queue;

use BadMethodCallException;
use Illuminate\Contracts\Queue\Queue as QueueContract;
use Illuminate\Queue\Queue;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RoadRunner\Jobs\DTO\V1\Stat;
use RoadRunner\Jobs\DTO\V1\Stats;
use Spiral\Goridge\RPC\RPCInterface;
use Spiral\RoadRunner\Jobs\Jobs;
use Spiral\RoadRunner\Jobs\KafkaOptions;
use Spiral\RoadRunner\Jobs\Options;
use Spiral\RoadRunner\Jobs\Queue\Driver;
use Spiral\RoadRunnerLaravel\Queue\Contract\HasQueueOptions as BridgeQueueOptions;

final class RoadRunnerQueue extends Queue implements QueueContract
{
    public function __construct(
        private readonly Jobs $jobs,
        private readonly RPCInterface $rpc,
        private readonly string $defaultQueue,
        private readonly array $defaultOptions,
        bool $afterCommit,
        private readonly ?RoadRunnerConnection $connection = null,
    ) {
        $this->dispatchAfterCommit = $afterCommit;
    }

    public function push($job, $data = '', $queue = null): ?string
    {
        return $this->enqueue($job, $data, $queue, null);
    }

    public function pushRaw($payload, $queue = null, array $options = []): string
    {
        return $this->publish($payload, $queue, $options);
    }

    public function later($delay, $job, $data = '', $queue = null): ?string
    {
        return $this->enqueue($job, $data, $queue, $delay);
    }

    public function pop($queue = null): never
    {
        throw new BadMethodCallException('RoadRunner Jobs delivers jobs directly to its PHP workers.');
    }

    public function size($queue = null): int
    {
        $stats = $this->stats($queue);

        return (int) $stats->getActive() + (int) $stats->getDelayed() + (int) $stats->getReserved();
    }

    public function pendingSize($queue = null): int
    {
        return (int) $this->stats($queue)->getActive();
    }

    public function delayedSize($queue = null): int
    {
        return (int) $this->stats($queue)->getDelayed();
    }

    public function reservedSize($queue = null): int
    {
        return (int) $this->stats($queue)->getReserved();
    }

    public function pipelineCounts(): array
    {
        $counts = [];
        foreach ($this->pipelineStats()->getStats() as $stat) {
            $counts[$stat->getPipeline()] = [
                'pending' => max(0, $stat->getActive()),
                'delayed' => max(0, $stat->getDelayed()),
                'reserved' => max(0, $stat->getReserved()),
            ];
        }

        return $counts;
    }

    public function creationTimeOfOldestPendingJob($queue = null): ?int
    {
        return null;
    }

    private function enqueue($job, $data, ?string $queue, $delay): ?string
    {
        return $this->enqueueUsing(
            $job,
            $this->createPayload($job, $queue, $data, $delay),
            $queue,
            $delay,
            fn (string $payload, ?string $queue) => $this->publish(
                $payload,
                $queue,
                $this->jobOptions($job),
                $delay === null ? null : max(0, $this->secondsUntil($delay)),
            ),
        );
    }

    private function publish(string $payload, ?string $queue, array $options, ?int $delay = null): string
    {
        $queue ??= $this->defaultQueue;
        if ($queue === '') {
            throw new InvalidArgumentException('The queue name must not be empty.');
        }

        $pipeline = $this->jobs->connect($queue, $this->publishOptions($queue, $options));
        $name = json_decode($payload, true)['displayName'] ?? null;
        $task = $pipeline->create(is_string($name) && $name !== '' ? $name : (string) Str::uuid(), $payload);

        // Publishing must leave a paused pipeline paused.
        return $pipeline->dispatch($delay === null ? $task : $task->withDelay($delay))->getId();
    }

    private function publishOptions(string $queue, array $overrides): Options
    {
        $topic = $this->connection?->kafkaTopic($queue);
        $defaults = $topic === null ? [] : ['driver' => Driver::Kafka, 'topic' => $topic];
        $settings = array_replace($defaults, $this->defaultOptions, $overrides);
        $delay = $settings['delay'] ?? Options::DEFAULT_DELAY;
        $priority = $settings['priority'] ?? Options::DEFAULT_PRIORITY;
        $autoAck = $settings['auto_ack'] ?? Options::DEFAULT_AUTO_ACK;
        if (! is_int($delay) || $delay < 0 || ! is_int($priority) || $priority < 0 || ! is_bool($autoAck)) {
            throw new InvalidArgumentException('RoadRunner delay and priority must be non-negative integers, and auto_ack must be a boolean.');
        }

        $options = new Options($delay, $priority, $autoAck);
        if (! in_array($settings['driver'] ?? null, [Driver::Kafka, Driver::Kafka->value], true)) {
            return $options;
        }

        $topic = $settings['topic'] ?? null;
        if (! is_string($topic) || $topic === '') {
            throw new InvalidArgumentException('RoadRunner Kafka options require a non-empty topic.');
        }

        return KafkaOptions::from($options)->withTopic($topic);
    }

    private function jobOptions($job): array
    {
        if (is_string($job) && class_exists($job)) {
            $job = $this->container->make($job);
        }

        if ($job instanceof HasQueueOptions || $job instanceof BridgeQueueOptions) {
            $options = $job->queueOptions();

            return $options instanceof Options ? $options->toArray() : [];
        }

        return [];
    }

    private function stats(?string $queue): Stat
    {
        $queue ??= $this->defaultQueue;
        foreach ($this->pipelineStats()->getStats() as $stat) {
            if ($stat->getPipeline() === $queue) {
                return $stat;
            }
        }

        return new Stat;
    }

    private function pipelineStats(): Stats
    {
        return $this->rpc->call('jobs.Stat', new Stats, Stats::class);
    }
}
