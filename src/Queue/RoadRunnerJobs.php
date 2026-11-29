<?php

namespace Webong\Propane\Queue;

use Closure;
use RuntimeException;
use Spiral\Goridge\RPC\RPC;
use Spiral\RoadRunner\Jobs\Jobs;
use Webong\Propane\RoadRunner\RoadRunnerProcess;

final class RoadRunnerJobs implements QueueRunner
{
    private readonly RoadRunnerProcess $process;

    public function __construct()
    {
        $this->process = new RoadRunnerProcess('jobs');
    }

    public static function managesDefaultConnection(): bool
    {
        return (self::defaultConnection()['driver'] ?? null) === 'roadrunner';
    }

    public static function rpcAddress(array $connection): string
    {
        return $connection['rpc'] ?? config('octane.roadrunner.jobs.rpc') ?? 'tcp://127.0.0.1:6002';
    }

    public function start(string $environment, Closure $output): int
    {
        $connection = self::defaultConnection();
        $configured = config('octane.roadrunner.jobs');
        $options = is_array($configured) && ! isset($connection['pipelines'])
            ? $configured
            : $this->options($connection, $environment);
        if (empty($options['pipelines']) || ! is_array($options['pipelines'])) {
            throw new RuntimeException('Declare at least one RoadRunner pipeline on the Laravel queue connection.');
        }

        foreach ($options['pipelines'] as $name => $pipeline) {
            if (! is_array($pipeline)) {
                throw new RuntimeException("RoadRunner Jobs pipeline $name must be an array.");
            }

            if (($pipeline['config'] ?? []) === []) {
                $options['pipelines'][$name]['config'] = (object) [];
            }
        }

        $options['consume'] ??= array_keys($options['pipelines']);
        unset($options['rpc'], $options['shutdown_timeout']);

        return $this->process->start($options, self::rpcAddress($connection), $environment, $output);
    }

    public function status(): array
    {
        $pipelines = [];
        $consuming = $this->process->consuming();
        foreach ($this->jobs() as $name => $queue) {
            $status = in_array($name, $consuming, true) ? ($queue->isPaused() ? 'Paused' : 'Running') : 'Publishing only';
            $pipelines[] = [$name, $status];
        }

        return $pipelines;
    }

    public function setPaused(bool $paused): void
    {
        $jobs = $this->jobs();
        $pipelines = iterator_to_array($jobs);
        if ($pipelines === []) {
            throw new RuntimeException('RoadRunner has no Jobs pipelines.');
        }

        $changes = [];
        $consuming = $this->process->consuming();
        foreach ($pipelines as $name => $queue) {
            if (in_array($name, $consuming, true) && $queue->isPaused() !== $paused) {
                $changes[] = $name;
            }
        }

        if ($changes !== []) {
            $paused ? $jobs->pause(...$changes) : $jobs->resume(...$changes);
        }
    }

    public function stop(bool $wait = false): bool
    {
        $timeout = self::defaultConnection()['shutdown_timeout'] ?? config('octane.roadrunner.jobs.shutdown_timeout', 60);

        return $this->process->stop($wait ? max(1, (int) $timeout) : 0);
    }

    public function stopChild(): void
    {
        $this->process->stopChild();
    }

    private static function defaultConnection(): array
    {
        return config('queue.connections', [])[config('queue.default')] ?? [];
    }

    private function options(array $connection, string $environment): array
    {
        $queue = $connection['queue'] ?? 'default';
        $workers = 0;
        $consume = [];
        $hasSupervisor = false;
        $supervisors = HorizonSupervisors::forEnvironment($environment);

        foreach ($supervisors as $supervisor) {
            if (($supervisor['connection'] ?? null) !== config('queue.default')) {
                continue;
            }

            $hasSupervisor = true;
            $processes = (int) ($supervisor['maxProcesses'] ?? $supervisor['processes'] ?? 1);
            if ($processes > 0) {
                $workers += $processes;
                $queues = $supervisor['queue'] ?? [$queue];
                array_push($consume, ...(is_array($queues) ? $queues : explode(',', $queues)));
            }
        }

        $consume = $hasSupervisor ? array_values(array_unique(array_map('trim', $consume))) : [$queue];
        $pipelines = $connection['pipelines'] ?? [];
        foreach (array_unique([$queue, ...$consume]) as $name) {
            if (isset($pipelines[$name])) {
                continue;
            }

            if (! in_array($environment, ['local', 'testing'], true)) {
                throw new RuntimeException("Declare a RoadRunner pipeline for queue [$name] in config/queue.php.");
            }

            $pipelines[$name] = ['driver' => 'memory'];
        }

        return [
            'pool' => ['num_workers' => max(1, $workers)],
            'consume' => $consume,
            'pipelines' => $pipelines,
        ];
    }

    private function jobs(): Jobs
    {
        $rpc = $this->process->rpc();
        if ($rpc === null) {
            throw new RuntimeException('Propane RoadRunner Jobs is not running.');
        }

        return new Jobs(RPC::create($rpc));
    }
}
