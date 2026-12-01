<?php

namespace Webong\Propane\Queue;

use Closure;
use Illuminate\Filesystem\Filesystem;
use RuntimeException;
use Webong\Propane\Process\ForegroundProcess;
use Workerman\Worker;

final class WorkermanJobs implements QueueRunner
{
    public const WORKER_CONTEXT = 'propane.workerman.queue-worker';

    private readonly ForegroundProcess $process;

    private readonly string $directory;

    public function __construct(private readonly bool $standalone = false)
    {
        $this->directory = $standalone
            ? storage_path('framework/propane/workerman-workers/'.bin2hex(random_bytes(8)))
            : storage_path('framework/propane');
        $this->process = new ForegroundProcess($this->directory.'/workerman-jobs.json');
    }

    public function start(string $environment, Closure $output): int
    {
        $this->ensureInstalled();

        return $this->run($this->supervisors($environment), $output);
    }

    public function work(array $options, Closure $output): int
    {
        $this->ensureInstalled();

        $connection = $options['connection'];
        $definition = config('queue.connections', [])[$connection] ?? [];
        if (! $this->canWorkConnection($definition)) {
            throw new RuntimeException("Workerman needs a Laravel worker connection. Check queue connection [$connection].");
        }

        return $this->run([['name' => $options['--name'], 'workers' => 1, 'options' => $options]], $output);
    }

    private function run(array $supervisors, Closure $output): int
    {
        $options = array_column($supervisors, 'options');
        $metadata = $this->standalone ? [] : [
            'queues' => array_map(fn ($option) => $option['connection'].':'.$option['--queue'], $options),
            'wait' => max(60, 5 + max(array_column($options, '--timeout'))),
        ];
        $pauseFile = $this->directory.'/workerman-jobs-'.bin2hex(random_bytes(8)).'.paused';
        $pools = array_map(static function (array $supervisor): array {
            $options = $supervisor['options'];
            $connection = $options['connection'];

            return [
                'name' => $supervisor['name'],
                'connection' => $connection,
                'queues' => $options['--queue'] ?? (config('queue.connections', [])[$connection]['queue'] ?? 'default'),
                'workers' => $supervisor['workers'],
            ];
        }, $supervisors);
        $command = [
            PHP_BINARY,
            dirname(__DIR__, 2).'/bin/workerman-queue.php',
            'start',
            base_path(),
            $this->directory.'/workerman-jobs.pid',
            $pauseFile,
            json_encode($supervisors, JSON_THROW_ON_ERROR),
            $this->standalone ? '1' : '0',
        ];

        try {
            $environment = $this->standalone ? ['APP_ENV' => app()->environment()] : [];

            return $this->process->run($command, $environment, $output, ['pause' => $pauseFile, 'pools' => $pools] + $metadata);
        } finally {
            if ($this->standalone) {
                (new Filesystem)->deleteDirectory($this->directory);
            } elseif (is_file($pauseFile)) {
                unlink($pauseFile);
            }
        }
    }

    public static function runningPools(): array
    {
        $directory = storage_path('framework/propane');
        $paths = [$directory.'/workerman-jobs.json', ...(glob($directory.'/workerman-workers/*/workerman-jobs.json') ?: [])];
        $pools = [];
        foreach ($paths as $path) {
            $state = (new ForegroundProcess($path))->state();
            if ($state === null || $state['pid'] !== (int) @file_get_contents(dirname($path).'/workerman-jobs.pid')) {
                continue;
            }

            $pause = $state['metadata']['pause'];
            clearstatcache(true, $pause);
            $pools[] = [
                'pid' => $state['pid'],
                'status' => is_file($pause) ? 'paused' : 'running',
                'supervisors' => $state['metadata']['pools'] ?? [],
            ];
        }

        return $pools;
    }

    public function status(): array
    {
        $state = $this->active();
        $status = is_file($state['pause']) ? 'Paused' : 'Running';

        return array_map(fn ($queue) => [$queue, $status], $state['queues']);
    }

    public function setPaused(bool $paused): void
    {
        $file = $this->active()['pause'];
        if ($paused) {
            $updated = @touch($file);
        } else {
            @unlink($file);
            clearstatcache(true, $file);
            $updated = ! is_file($file);
        }

        if (! $updated) {
            throw new RuntimeException('Unable to update the Workerman queue runner pause state.');
        }
    }

    public function stop(bool $wait = false): bool
    {
        $state = $this->active();

        return $this->process->stop(SIGQUIT, $wait ? $state['wait'] : 0);
    }

    public function stopChild(): void
    {
        $this->process->stopChild(SIGQUIT);
    }

    private function active(): array
    {
        $state = $this->process->state();
        if ($state === null || $state['pid'] !== (int) @file_get_contents($this->directory.'/workerman-jobs.pid')) {
            throw new RuntimeException('The Workerman queue runner is not running.');
        }

        return $state['metadata'];
    }

    private function supervisors(string $environment): array
    {
        $plan = HorizonSupervisors::forEnvironment($environment) ?: ['default' => []];
        $connections = config('queue.connections', []);
        $supervisors = [];

        foreach ($plan as $name => $supervisor) {
            $workers = (int) ($supervisor['maxProcesses'] ?? $supervisor['processes'] ?? 1);
            if ($workers < 1) {
                continue;
            }

            $connection = $supervisor['connection'] ?? config('queue.default');
            $definition = $connections[$connection] ?? [];
            if (! $this->canWorkConnection($definition)) {
                throw new RuntimeException("Workerman needs a Laravel worker connection for supervisor [$name]. Check queue connection [$connection].");
            }

            $queues = $supervisor['queue'] ?? $definition['queue'] ?? 'default';
            $backoff = $supervisor['backoff'] ?? 0;
            $supervisors[] = [
                'name' => $name,
                'workers' => $workers,
                'options' => [
                    'connection' => $connection,
                    '--queue' => is_array($queues) ? implode(',', $queues) : $queues,
                    '--name' => $name,
                    '--timeout' => (int) ($supervisor['timeout'] ?? 60),
                    '--sleep' => $supervisor['sleep'] ?? 1,
                    '--rest' => $supervisor['rest'] ?? 0,
                    '--backoff' => is_array($backoff) ? implode(',', $backoff) : $backoff,
                    '--tries' => $supervisor['tries'] ?? 1,
                    '--memory' => $supervisor['memory'] ?? 128,
                    '--max-jobs' => $supervisor['maxJobs'] ?? 0,
                    '--max-time' => $supervisor['maxTime'] ?? 0,
                    '--force' => $supervisor['force'] ?? false,
                ],
            ];
        }

        if ($supervisors === []) {
            throw new RuntimeException('Define an enabled queue supervisor in config/horizon.php.');
        }

        return $supervisors;
    }

    private function ensureInstalled(): void
    {
        if (! class_exists(Worker::class)) {
            throw new RuntimeException('Install workerman/workerman to run Laravel queues with Workerman.');
        }
    }

    private function canWorkConnection(array $definition): bool
    {
        return isset($definition['driver'])
            && ! RoadRunnerConnection::manages($definition)
            && ! in_array($definition['driver'], ['sync', 'null', 'deferred', 'background'], true);
    }
}
