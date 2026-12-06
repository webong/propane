<?php

namespace Webong\Propane\Queue;

use Closure;
use Illuminate\Support\Arr;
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

    public function __construct(private readonly string $connectionName)
    {
        $this->process = new RoadRunnerProcess('jobs', $this->connectionName);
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
        $lifecycle = $connection['lifecycle'] ?? 'native';
        if (! in_array($lifecycle, ['native', 'octane'], true)) {
            throw new RuntimeException('The RoadRunner queue lifecycle must be native or octane.');
        }
        if ($lifecycle === 'octane' && ! class_exists(OctaneWorker::class)) {
            throw new RuntimeException('Install roadrunner-php/laravel-bridge to use the Octane queue lifecycle.');
        }
        self::ensureInstalled();

        $definition = new RoadRunnerConnection($connection, $this->process->directory());
        $driver = $definition->driver();
        $options = $definition->jobsOptions($queues);

        $options['consume'] = $queues;
        $options['pool']['num_workers'] = (int) ($supervisor['maxProcesses'] ?? 1);
        $options['pool']['debug'] = false;

        $rpc = $definition->rpcAddress();
        $runtime = ['command' => dirname(__DIR__, 2).'/bin/roadrunner-queue.php']
            + Arr::only($connection, ['binary', 'endure', 'logs']);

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
