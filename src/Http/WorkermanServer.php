<?php

namespace Webong\Propane\Http;

use Closure;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Process\Process;
use Webong\Propane\Process\ForegroundProcess;
use Webong\Propane\Workerman\EventLoop;
use Workerman\Worker;

final class WorkermanServer implements ManagedOctaneServer
{
    private readonly ForegroundProcess $process;

    public function __construct()
    {
        $this->process = new ForegroundProcess(storage_path('framework/propane/workerman.json'));
    }

    public function start(OctaneStartOptions $options, Closure $output): int
    {
        $options->rejectUnsupported('rpc-host', 'rpc-port', 'log-level');
        if (! class_exists(Worker::class)) {
            throw new RuntimeException('Install workerman/workerman to serve HTTP with Workerman and Octane.');
        }

        $host = $options->host;
        $port = filter_var($options->port, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        $workers = $options->workers === 'auto' ? $this->cpuCount() : filter_var($options->workers, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $maxRequests = filter_var($options->maxRequests, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($port === false || $workers === false || $maxRequests === false || ! filter_var(trim($host, '[]'), FILTER_VALIDATE_IP)) {
            throw new InvalidArgumentException('Workerman requires an IP address, a valid port, and positive worker and max-request counts.');
        }

        $eventLoop = EventLoop::resolve(config('octane.workerman.event_loop') ?? 'auto', 'octane.workerman.event_loop');
        $host = str_contains($host, ':') ? '['.trim($host, '[]').']' : $host;
        $command = [
            PHP_BINARY,
            dirname(__DIR__, 2).'/bin/workerman.php',
            'start',
            base_path(),
            storage_path('framework/propane/workerman.pid'),
            "$host:$port",
            (string) $workers,
            (string) $maxRequests,
            ...($eventLoop === null ? [] : [$eventLoop]),
        ];
        $environment = [
            'APP_ENV' => app()->environment(),
            'LARAVEL_OCTANE' => '1',
        ];

        return $this->process->run($command, $environment, $output);
    }

    public function running(): bool
    {
        $pid = $this->process->pid();

        return $pid !== null && $pid === (int) @file_get_contents(storage_path('framework/propane/workerman.pid'));
    }

    public function reload(): bool
    {
        return $this->running() && $this->process->signal(SIGUSR2);
    }

    public function stop(int $wait = 30): bool
    {
        return $this->process->stop(SIGQUIT, $wait);
    }

    public function stopChild(): void
    {
        $this->process->stopChild(SIGQUIT);
    }

    private function cpuCount(): int
    {
        $process = new Process(PHP_OS_FAMILY === 'Darwin' ? ['sysctl', '-n', 'hw.logicalcpu'] : ['getconf', '_NPROCESSORS_ONLN']);

        return $process->run() === 0 ? max(1, (int) $process->getOutput()) : 1;
    }
}
