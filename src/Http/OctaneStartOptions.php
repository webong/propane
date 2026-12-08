<?php

namespace Webong\Propane\Http;

use InvalidArgumentException;
use Symfony\Component\Process\Process;

final class OctaneStartOptions
{
    public function __construct(
        public readonly string $host,
        public readonly string $port,
        public readonly string $workers,
        public readonly string $maxRequests,
        private readonly array $options,
    ) {}

    public function rejectUnsupported(string ...$additional): void
    {
        $unsupported = ['admin-port', 'rr-config', 'caddyfile', 'https', 'http-redirect', 'watch', 'poll', ...$additional];
        foreach ($unsupported as $option) {
            $value = $this->options[$option] ?? null;
            if ($value !== null && $value !== false) {
                throw new InvalidArgumentException("The --$option option is unavailable for the Propane-managed server.");
            }
        }
    }

    public function option(string $option): ?string
    {
        return $this->options[$option] ?? null;
    }

    public function taskWorkers(): int
    {
        $configured = $this->option('task-workers') ?? config('octane.task_workers') ?? 0;
        if ($configured === 'auto') {
            return self::cpuCount();
        }

        $workers = filter_var($configured, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($workers === false) {
            throw new InvalidArgumentException('Set --task-workers or octane.task_workers to a non-negative integer or auto.');
        }

        return $workers;
    }

    public static function cpuCount(): int
    {
        $process = new Process(PHP_OS_FAMILY === 'Darwin' ? ['sysctl', '-n', 'hw.logicalcpu'] : ['getconf', '_NPROCESSORS_ONLN']);

        return $process->run() === 0 ? max(1, (int) $process->getOutput()) : 1;
    }
}
