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

    private readonly string $connectionName;

    public function __construct(?string $connectionName = null)
    {
        $this->connectionName = $connectionName ?? config('queue.default');
        $this->process = new RoadRunnerProcess('jobs', $this->connectionName);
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

    public function start(string $environment, Closure $output, RoadRunnerWorkSession $session): int
    {
        return $this->run($environment, $output, $session->queues, session: $session);
    }

    public function supervise(array $supervisor, Closure $output, Closure $monitor): int
    {
        $queues = array_values(array_unique(array_map('trim', explode(',', $supervisor['queue']))));

        return $this->run(app()->environment(), $output, $queues, $supervisor, monitor: $monitor);
    }

    private function run(
        string $environment,
        Closure $output,
        array $queues,
        ?array $supervisor = null,
        ?RoadRunnerWorkSession $session = null,
        ?Closure $monitor = null,
    ): int {
        $connection = $this->connection();
        $lifecycle = match ($connection['lifecycle'] ?? 'native') {
            'native', 'queue' => 'native',
            'octane' => 'octane',
            default => throw new RuntimeException('The RoadRunner queue lifecycle must be native or octane.'),
        };
        if ($lifecycle === 'octane' && ! class_exists(OctaneWorker::class)) {
            throw new RuntimeException('Install roadrunner-php/laravel-bridge to use the Octane queue lifecycle.');
        }
        self::ensureInstalled();

        $definition = new RoadRunnerConnection($connection, $this->process->directory());
        $driver = $definition->driver();
        $configured = $connection['jobs'] ?? ($driver === null ? config('octane.roadrunner.jobs') : null);
        $options = $driver === null && is_array($configured) && ! isset($connection['pipelines'])
            ? $configured
            : $this->options($connection, $definition, $environment, $queues, $driver === null ? [] : ($configured ?? []));

        if (empty($options['pipelines']) || ! is_array($options['pipelines'])) {
            throw new RuntimeException('Declare at least one RoadRunner pipeline on the Laravel queue connection.');
        }

        $options['consume'] = $queues;
        $options['pool']['num_workers'] = (int) ($supervisor['maxProcesses'] ?? 1);
        $options['pool']['debug'] = false;
        unset($options['pool']['dynamic_allocator']);

        foreach ($queues as $queue) {
            if (! isset($options['pipelines'][$queue])) {
                throw new RuntimeException("Declare a RoadRunner pipeline for queue [$queue].");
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
                'PROPANE_ROADRUNNER_QUEUE_CONNECTION' => $this->connectionName,
                'LARAVEL_OCTANE' => $lifecycle === 'octane' ? '1' : false,
                ...($session?->environment() ?? ['PROPANE_ROADRUNNER_QUEUE_WORK' => false]),
                ...($driver === 'google_pub_sub' && isset($connection['credentials'])
                    ? ['GOOGLE_APPLICATION_CREDENTIALS' => $connection['credentials']] : []),
            ],
            shouldStop: $session?->monitor(RPC::create($rpc, new ProtobufCodec)),
            metadata: ['connection' => $this->connectionName, 'supervisor' => $supervisor['name'] ?? null],
            brokerSections: $definition->brokerSections(),
            monitor: $monitor,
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
            'supervisor' => $state['metadata']['supervisor'] ?? null,
            'supervisors' => [[
                'name' => $state['metadata']['supervisor'] ?? 'jobs',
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

    public function stopChild(): void
    {
        $this->process->stopChild();
    }

    private function connection(): array
    {
        return config('queue.connections', [])[$this->connectionName] ?? [];
    }

    private function options(
        array $connection,
        RoadRunnerConnection $definition,
        string $environment,
        array $consume,
        array $configured,
    ): array
    {
        $queue = $connection['queue'] ?? 'default';
        $pipelines = $connection['pipelines'] ?? [];
        if ($definition->driver() !== null) {
            $declared = array_replace($configured['pipelines'] ?? [], $pipelines);
            $pipelines = [];
            foreach (array_unique([$queue, ...$consume, ...array_keys($declared)]) as $name) {
                $pipelines[$name] = $definition->pipeline($name, $declared[$name] ?? []);
            }

            return array_replace($configured, [
                'pipelines' => $pipelines,
            ]);
        }

        $development = in_array($environment, ['local', 'testing'], true);
        $queues = $development ? [$queue, ...$consume] : $consume;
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
