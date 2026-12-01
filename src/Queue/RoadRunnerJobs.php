<?php

namespace Webong\Propane\Queue;

use Closure;
use RuntimeException;
use Spiral\Goridge\RPC\Codec\ProtobufCodec;
use Spiral\Goridge\RPC\RPC;
use Spiral\RoadRunner\Jobs\Jobs;
use Spiral\RoadRunner\WorkerPool;
use Spiral\RoadRunnerLaravel\OctaneWorker;
use Webong\Propane\RoadRunner\RoadRunnerProcess;

final class RoadRunnerJobs implements QueueRunner
{
    private readonly RoadRunnerProcess $process;

    public function __construct(private readonly ?string $connectionName = null)
    {
        $this->process = new RoadRunnerProcess('jobs');
    }

    public static function managesDefaultConnection(): bool
    {
        return RoadRunnerConnection::manages(self::connection());
    }

    public static function rpcAddress(array $connection): string
    {
        return $connection['rpc'] ?? config('octane.roadrunner.jobs.rpc') ?? 'tcp://127.0.0.1:6002';
    }

    public static function ensureInstalled(): void
    {
        if (! class_exists(Jobs::class)) {
            throw new RuntimeException('Install roadrunner/jobs to use a RoadRunner queue connection.');
        }
    }

    public function start(string $environment, Closure $output, ?RoadRunnerWorkSession $session = null): int
    {
        $connection = self::connection($this->connectionName);
        $lifecycle = $connection['lifecycle'] ?? 'queue';
        if (! in_array($lifecycle, ['queue', 'octane'], true)) {
            throw new RuntimeException('The RoadRunner queue lifecycle must be queue or octane.');
        }
        if ($lifecycle === 'octane' && ! class_exists(OctaneWorker::class)) {
            throw new RuntimeException('Install roadrunner-php/laravel-bridge to use the Octane queue lifecycle.');
        }
        self::ensureInstalled();

        $definition = new RoadRunnerConnection($connection);
        $driver = $definition->driver();
        $configured = $connection['jobs'] ?? ($driver === null ? config('octane.roadrunner.jobs') : null);
        $options = $driver === null && is_array($configured) && ! isset($connection['pipelines'])
            ? $configured
            : $this->options($connection, $definition, $environment, $session?->queues, $driver === null ? [] : ($configured ?? []));

        if (empty($options['pipelines']) || ! is_array($options['pipelines'])) {
            throw new RuntimeException('Declare at least one RoadRunner pipeline on the Laravel queue connection.');
        }

        if ($session !== null) {
            $options['consume'] = $session->queues;
            $options['pool']['num_workers'] = 1;
            $options['pool']['debug'] = false;
            unset($options['pool']['dynamic_allocator']);

            foreach ($session->queues as $queue) {
                if (! isset($options['pipelines'][$queue])) {
                    throw new RuntimeException("Declare a RoadRunner pipeline for queue [$queue].");
                }
            }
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

        $rpc = self::rpcAddress($connection);
        $runtime = ['command' => dirname(__DIR__, 2).'/bin/roadrunner-queue.php'];
        foreach (['binary', 'endure', 'logs'] as $setting) {
            $runtime[$setting] = $connection[$setting] ?? config('octane.roadrunner.'.$setting);
        }

        return $this->process->start(
            $options,
            $rpc,
            $environment,
            $output,
            $runtime,
            workerEnvironment: [
                'PROPANE_ROADRUNNER_QUEUE_LIFECYCLE' => $lifecycle,
                'LARAVEL_OCTANE' => $lifecycle === 'octane' ? '1' : false,
                ...($session?->environment() ?? ['PROPANE_ROADRUNNER_QUEUE_WORK' => false]),
                ...($driver === 'google_pub_sub' && isset($connection['credentials'])
                    ? ['GOOGLE_APPLICATION_CREDENTIALS' => $connection['credentials']] : []),
            ],
            shouldStop: $session?->monitor(RPC::create($rpc, new ProtobufCodec)),
            metadata: ['connection' => $this->connectionName ?? config('queue.default')],
            brokerSections: $definition->brokerSections(),
        );
    }

    public function runningPool(): ?array
    {
        $state = $this->process->state();
        if ($state === null || ! isset($state['metadata']['connection'])) {
            return null;
        }

        $queues = $state['metadata']['consume'];
        $paused = $queues !== [];
        $pipelineStatus = array_column($this->status(), 1, 0);
        foreach ($queues as $queue) {
            if (($pipelineStatus[$queue] ?? null) !== 'Paused') {
                $paused = false;
                break;
            }
        }
        $workers = (new WorkerPool(RPC::create($state['metadata']['rpc'])))->countWorkers('jobs');

        return [
            'pid' => $state['pid'],
            'status' => $paused ? 'paused' : 'running',
            'supervisors' => [[
                'name' => 'jobs',
                'connection' => $state['metadata']['connection'],
                'queues' => implode(',', $queues),
                'workers' => $workers,
            ]],
        ];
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
        $timeout = self::connection($this->connectionName)['shutdown_timeout'] ?? config('octane.roadrunner.jobs.shutdown_timeout', 60);

        return $this->process->stop($wait ? max(1, (int) $timeout) : 0);
    }

    public function stopChild(): void
    {
        $this->process->stopChild();
    }

    private static function connection(?string $name = null): array
    {
        return config('queue.connections', [])[$name ?? config('queue.default')] ?? [];
    }

    private function options(
        array $connection,
        RoadRunnerConnection $definition,
        string $environment,
        ?array $requestedQueues,
        array $configured,
    ): array
    {
        $queue = $connection['queue'] ?? 'default';
        $workers = 0;
        $consume = [];
        $hasSupervisor = false;
        $supervisors = $requestedQueues === null ? HorizonSupervisors::forEnvironment($environment) : [];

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

        $consume = $requestedQueues ?? ($hasSupervisor ? array_values(array_unique(array_map('trim', $consume))) : [$queue]);
        $pipelines = $connection['pipelines'] ?? [];
        if ($definition->driver() !== null) {
            $consume = $requestedQueues ?? $configured['consume'] ?? $consume;
            $declared = array_replace($configured['pipelines'] ?? [], $pipelines);
            $pipelines = [];
            foreach (array_unique([$queue, ...$consume, ...array_keys($declared)]) as $name) {
                $pipelines[$name] = $definition->pipeline($name, $declared[$name] ?? []);
            }

            return array_replace($configured, [
                'pool' => array_replace(['num_workers' => max(1, $workers)], $configured['pool'] ?? []),
                'consume' => $consume,
                'pipelines' => $pipelines,
            ]);
        }

        $development = in_array($environment, ['local', 'testing'], true);
        $queues = $requestedQueues === null || $development ? [$queue, ...$consume] : $consume;
        foreach (array_unique($queues) as $name) {
            if (isset($pipelines[$name])) {
                continue;
            }

            if (! $development) {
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
        self::ensureInstalled();

        $rpc = $this->process->rpc();
        if ($rpc === null) {
            throw new RuntimeException('Propane RoadRunner Jobs is not running.');
        }

        return new Jobs(RPC::create($rpc));
    }
}
