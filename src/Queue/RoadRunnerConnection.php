<?php

namespace Webong\Propane\Queue;

use Illuminate\Support\Arr;
use RuntimeException;

final class RoadRunnerConnection
{
    public function __construct(private readonly array $connection, private readonly ?string $dataDirectory = null) {}

    public static function manages(array $connection): bool
    {
        return ($connection['runner'] ?? null) === 'roadrunner' || ($connection['driver'] ?? null) === 'roadrunner';
    }

    public function driver(): ?string
    {
        $driver = $this->connection['driver'] ?? null;

        return match ($driver) {
            'roadrunner' => null,
            'rabbitmq' => 'amqp',
            'sqs', 'nsq', 'nats', 'kafka', 'boltdb', 'amqp', 'memory', 'beanstalk', 'google_pub_sub' => $driver,
            'redis' => throw new RuntimeException('RoadRunner has no Redis Jobs driver. Use a Laravel Redis queue with Workerman or Horizon.'),
            default => throw new RuntimeException('Set a RoadRunner Jobs driver on the Laravel queue connection.'),
        };
    }

    public function brokerSections(): array
    {
        $driver = $this->driver();
        if ($driver === null || in_array($driver, ['memory', 'boltdb'], true)) {
            return [];
        }

        $defaults = match ($driver) {
            'sqs' => Arr::only($this->connection, ['key', 'secret', 'region', 'endpoint', 'session_token'])
                + ['session_token' => $this->connection['token'] ?? null],
            'beanstalk' => isset($this->connection['host']) ? [
                'addr' => 'tcp://'.$this->connection['host'].':'.($this->connection['port'] ?? 11300),
            ] : [],
            default => [],
        };

        return [$driver => (object) array_filter(
            array_replace($defaults, $this->connection['broker'] ?? []),
            static fn ($value) => $value !== null,
        )];
    }

    public function pipeline(string $queue, array $definition = []): array
    {
        $driver = $this->driver();
        $pipelineDriver = $definition['driver'] ?? $driver;
        $pipelineDriver = $pipelineDriver === 'rabbitmq' ? 'amqp' : $pipelineDriver;
        $defaults = match ($pipelineDriver) {
            'sqs' => ['queue' => $queue.($this->connection['suffix'] ?? '')],
            'nsq', 'google_pub_sub' => ['topic' => $queue],
            'nats' => ['subject' => $queue, 'stream' => $queue],
            'kafka' => ['consumer_options' => ['topics' => [$queue]]],
            'beanstalk' => ['tube' => $queue],
            'boltdb' => ['file' => ($this->dataDirectory ?? storage_path('framework/propane/roadrunner-jobs'))
                .'/queue-'.rawurlencode($queue).'.db'],
            default => [],
        };

        return [
            'driver' => $pipelineDriver,
            'config' => array_replace(
                $defaults,
                $pipelineDriver === $driver ? ($this->connection['config'] ?? []) : [],
                $definition['config'] ?? [],
            ),
        ] + $definition;
    }

    public function kafkaTopic(string $queue): ?string
    {
        if ($this->driver() === null) {
            return null;
        }

        $definition = $this->connection['pipelines'][$queue] ?? $this->connection['jobs']['pipelines'][$queue] ?? [];
        $pipeline = $this->pipeline($queue, $definition);
        if ($pipeline['driver'] !== 'kafka') {
            return null;
        }

        return $pipeline['config']['consumer_options']['topics'][0] ?? $queue;
    }
}
