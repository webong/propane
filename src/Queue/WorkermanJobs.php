<?php

namespace Webong\Propane\Queue;

use Closure;
use RuntimeException;
use Webong\Propane\Process\ForegroundProcess;
use Workerman\Worker;

final class WorkermanJobs implements QueueRunner
{
    private readonly ForegroundProcess $process;

    private readonly string $directory;

    public function __construct()
    {
        $this->directory = storage_path('framework/propane');
        $this->process = new ForegroundProcess($this->directory.'/workerman-jobs.json');
    }

    public function start(string $environment, Closure $output): int
    {
        if (! class_exists(Worker::class)) {
            throw new RuntimeException('Install workerman/workerman to run Laravel queues with Workerman.');
        }

        $supervisors = $this->supervisors($environment);
        $options = array_column($supervisors, 'options');
        $pauseFile = $this->directory.'/workerman-jobs-'.bin2hex(random_bytes(8)).'.paused';
        $command = [
            PHP_BINARY,
            dirname(__DIR__, 2).'/bin/workerman-queue.php',
            'start',
            base_path(),
            $this->directory.'/workerman-jobs.pid',
            $pauseFile,
            json_encode($supervisors, JSON_THROW_ON_ERROR),
        ];

        try {
            return $this->process->run($command, [], $output, [
                'pause' => $pauseFile,
                'queues' => array_map(fn ($option) => $option['connection'].':'.$option['--queue'], $options),
                'wait' => max(60, 5 + max(array_column($options, '--timeout'))),
            ]);
        } finally {
            if (is_file($pauseFile)) {
                unlink($pauseFile);
            }
        }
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
            if (! isset($definition['driver']) || in_array($definition['driver'], ['sync', 'null', 'deferred', 'background', 'roadrunner'], true)) {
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
}
