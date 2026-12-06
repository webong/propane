<?php

namespace Webong\Propane\Queue;

use Illuminate\Support\Arr;
use RuntimeException;

final class RoadRunnerConnection
{
    public function __construct(private readonly array $connection, private readonly ?string $dataDirectory = null) {}

    public static function manages(array $connection): bool
    {
        return ($connection['runner'] ?? null) === 'roadrunner';
    }

    public function driver(): string
    {
        $driver = $this->connection['driver'] ?? null;

        return match ($driver) {
            'rabbitmq' => 'amqp',
            'sqs', 'nsq', 'nats', 'kafka', 'boltdb', 'amqp', 'memory', 'beanstalk', 'google_pub_sub' => $driver,
            'redis' => throw new RuntimeException('RoadRunner has no Redis Jobs driver. Use a Laravel Redis queue with Workerman or Horizon.'),
            default => throw new RuntimeException('Set a RoadRunner Jobs driver on the Laravel queue connection.'),
        };
    }

    public function rpcAddress(): string
    {
        return $this->connection['rpc'] ?? 'tcp://127.0.0.1:6002';
    }

    public function brokerSections(): array
    {
        $driver = $this->driver();
        if (in_array($driver, ['memory', 'boltdb'], true)) {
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

    public function jobsOptions(array $consume): array
    {
        $driver = $this->driver();
        $declared = $this->declaredPipelines();
        $defaultQueue = $this->connection['queue'] ?? 'default';
        $pipelines = [];
        foreach (array_unique([$defaultQueue, ...$consume, ...array_keys($declared)]) as $name) {
            $pipeline = $this->resolvePipeline($name, $driver, $declared);
            if ($pipeline['config'] === []) {
                $pipeline['config'] = (object) [];
            }
            $pipelines[$name] = $pipeline;
        }

        return ['pipelines' => $pipelines];
    }

    public function kafkaTopic(string $queue): ?string
    {
        $pipeline = $this->resolvePipeline($queue, $this->driver(), $this->declaredPipelines());
        if ($pipeline['driver'] !== 'kafka') {
            return null;
        }

        return $pipeline['config']['consumer_options']['topics'][0] ?? $queue;
    }

    private function declaredPipelines(): array
    {
        $declared = $this->connection['pipelines'] ?? [];
        if (! is_array($declared)) {
            throw new RuntimeException('Declare RoadRunner pipelines as an array on the Laravel queue connection.');
        }

        return $declared;
    }

    private function resolvePipeline(string $queue, string $driver, array $declared): array
    {
        $definition = $declared[$queue] ?? [];
        if (! is_array($definition)) {
            throw new RuntimeException("RoadRunner Jobs pipeline $queue must be an array.");
        }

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
}
