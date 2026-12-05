<?php

namespace Webong\Propane\Queue;

use Closure;
use Illuminate\Filesystem\Filesystem;
use InvalidArgumentException;
use RuntimeException;
use Swoole\Thread;
use Webong\Propane\Process\ForegroundProcess;
use Webong\Propane\Workerman\EventLoop;
use Workerman\Worker;

final class WorkermanJobs implements QueueRunner
{
    public const WORKER_CONTEXT = 'propane.workerman.queue-worker';

    private readonly ForegroundProcess $process;

    private readonly string $directory;

    public function __construct(
        private readonly bool $standalone = false,
        private readonly ?string $supervisor = null,
    ) {
        $instance = $supervisor === null ? bin2hex(random_bytes(8)) : hash('sha256', $supervisor);
        $this->directory = storage_path('framework/propane/workerman-workers/'.$instance);
        $this->process = new ForegroundProcess($this->directory.'/workerman-jobs.json');
    }

    public function supervise(array $supervisor, Closure $output, Closure $monitor): int
    {
        $this->ensureInstalled();

        $connection = $supervisor['connection'];
        $this->ensureWorkerConnection($connection);
        $options = [
            'connection' => $connection,
            '--queue' => $supervisor['queue'],
            '--name' => $supervisor['workersName'],
            '--timeout' => $supervisor['timeout'],
            '--sleep' => $supervisor['sleep'],
            '--rest' => $supervisor['rest'],
            '--backoff' => $supervisor['backoff'],
            '--tries' => $supervisor['maxTries'],
            '--memory' => $supervisor['memory'],
            '--max-jobs' => $supervisor['maxJobs'],
            '--max-time' => $supervisor['maxTime'],
            '--force' => $supervisor['force'],
            '--json' => $supervisor['json'],
        ];

        return $this->run($options, (int) $supervisor['maxProcesses'], $output, $monitor);
    }

    public function work(array $options, Closure $output): int
    {
        $this->ensureInstalled();

        $this->ensureWorkerConnection($options['connection']);

        return $this->run($options, 1, $output);
    }

    private function run(array $options, int $workers, Closure $output, ?Closure $monitor = null): int
    {
        $connection = $options['connection'];
        $definition = config('queue.connections', [])[$connection];
        $queues = $options['--queue'] ?? ($definition['queue'] ?? 'default');
        $configuredConcurrency = $definition['concurrency'] ?? 1;
        $concurrency = filter_var($configuredConcurrency, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($concurrency === false || is_bool($configuredConcurrency)) {
            throw new InvalidArgumentException("Set queue.connections.$connection.concurrency to a positive integer.");
        }

        $concurrency = empty($options['--once']) ? $concurrency : 1;
        $eventLoopName = $definition['event_loop'] ?? 'select';
        if ($concurrency > 1 && (! class_exists(Thread::class, false) || version_compare(phpversion('swoole'), '6.2.0', '<'))) {
            throw new RuntimeException('Concurrent Workerman queues require PHP with Zend Thread Safety and Swoole 6.2 or newer with thread support.');
        }
        if ($concurrency > 1 && $eventLoopName === 'swow') {
            throw new InvalidArgumentException("The Swow event loop cannot run Swoole threads. Check queue.connections.$connection.event_loop.");
        }

        $eventLoop = EventLoop::resolve($eventLoopName, "queue.connections.$connection.event_loop");
        $pauseFile = $this->directory.'/workerman-jobs-'.bin2hex(random_bytes(8)).'.paused';
        $pool = [
            'name' => $this->supervisor ?? $options['--name'],
            'connection' => $connection,
            'queues' => $queues,
            'workers' => $workers,
        ];
        $supervisor = ['name' => $pool['name'], 'workers' => $workers, 'concurrency' => $concurrency, 'options' => $options];
        $command = [
            PHP_BINARY,
            dirname(__DIR__, 2).'/bin/workerman-queue.php',
            'start',
            base_path(),
            $this->directory.'/workerman-jobs.pid',
            $pauseFile,
            json_encode([$supervisor], JSON_THROW_ON_ERROR),
            $this->standalone ? '1' : '0',
            ...($eventLoop === null ? [] : [$eventLoop]),
        ];

        try {
            return $this->process->run(
                $command,
                ['APP_ENV' => app()->environment()],
                $output,
                ['pause' => $pauseFile, 'pools' => [$pool], 'supervisor' => $this->supervisor],
                monitor: $monitor,
            );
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
                'supervisor' => $state['metadata']['supervisor'] ?? null,
            ];
        }

        return $pools;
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

    private function ensureInstalled(): void
    {
        if (! class_exists(Worker::class)) {
            throw new RuntimeException('Install workerman/workerman to run Laravel queues with Workerman.');
        }
    }

    private function ensureWorkerConnection(string $connection): void
    {
        $definition = config('queue.connections', [])[$connection] ?? [];
        if (! isset($definition['driver'])
            || RoadRunnerConnection::manages($definition)
            || in_array($definition['driver'], ['sync', 'null', 'deferred', 'background'], true)) {
            throw new RuntimeException("Workerman needs a Laravel worker connection. Check queue connection [$connection].");
        }
    }
}
