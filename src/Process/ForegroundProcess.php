<?php

namespace Webong\Propane\Process;

use Closure;
use Illuminate\Filesystem\Filesystem;
use RuntimeException;
use Symfony\Component\Process\Process;

final class ForegroundProcess
{
    private ?int $childPid = null;

    public function __construct(private readonly string $statePath) {}

    public function run(
        array | Closure $command,
        array $environment,
        Closure $output,
        array $metadata = [],
        ?Closure $shouldStop = null,
        ?Closure $monitor = null,
    ): int {
        $files = new Filesystem;
        $directory = dirname($this->statePath);
        if (! $files->isDirectory($directory)
            && ! $files->makeDirectory($directory, 0700, recursive: true, force: true)
            && ! $files->isDirectory($directory)) {
            throw new RuntimeException('Unable to create the Propane process directory.');
        }

        $lock = fopen($this->statePath.'.lock', 'c');

        if ($lock === false) {
            throw new RuntimeException('Unable to open the Propane process lock.');
        }

        try {
            if (! flock($lock, LOCK_EX | LOCK_NB) || $this->pid() !== null) {
                throw new RuntimeException('This Propane process is already running.');
            }

            $command = $command instanceof Closure ? $command() : $command;
            $process = new Process([
                PHP_BINARY,
                dirname(__DIR__, 2).'/bin/launch.php',
                ...$command,
            ], base_path(), $environment, timeout: null);
            $process->start($output);

            try {
                $pid = $this->childPid = $process->getPid();
                if ($pid !== null && ($identity = $this->identity($pid)) !== null) {
                    $files->replace($this->statePath, json_encode([
                        'pid' => $pid,
                        'started' => $identity,
                        'metadata' => $metadata,
                    ], JSON_THROW_ON_ERROR), 0600);
                } elseif ($process->isRunning()) {
                    throw new RuntimeException('Unable to identify the Propane runtime process.');
                }

                while ($process->isRunning()) {
                    $monitor?->__invoke();
                    if ($shouldStop !== null && $shouldStop()) {
                        $this->stopChild(SIGTERM);
                        $shouldStop = null;
                    }

                    $process->clearOutput()->clearErrorOutput();
                    usleep(20_000);
                }

                return $process->getExitCode() ?? 1;
            } finally {
                $this->childPid = null;
                if ($process->isRunning()) {
                    $process->stop(5);
                }

                $files->delete($this->statePath);
            }
        } finally {
            fclose($lock);
        }
    }

    public function pid(): ?int
    {
        return $this->state()['pid'] ?? null;
    }

    public function state(): ?array
    {
        clearstatcache(true, $this->statePath);
        $record = json_decode((string) @file_get_contents($this->statePath), true);
        $pid = $record['pid'] ?? null;
        $started = $record['started'] ?? null;

        if (! is_int($pid) || $pid < 2 || ! is_string($started) || $this->identity($pid) !== $started) {
            return null;
        }

        return $record;
    }

    public function stopChild(int $signal): void
    {
        if ($this->childPid !== null && $this->childPid === $this->pid()) {
            $this->stop($signal);
        }
    }

    public function signal(int $signal): bool
    {
        $pid = $this->pid();

        return $pid !== null && posix_kill($pid, $signal);
    }

    public function stop(int $signal, int $wait = 0): bool
    {
        $state = $this->state();
        if ($state === null || ! $this->requestStop($state, $signal)) {
            return false;
        }

        if ($wait === 0) {
            return true;
        }

        $deadline = hrtime(true) + $wait * 1_000_000_000;
        do {
            usleep(100_000);
            if ($this->pid() !== $state['pid']) {
                return true;
            }
        } while (hrtime(true) < $deadline);

        return false;
    }

    private function requestStop(array $state, int $signal): bool
    {
        $request = fopen($this->statePath.'.stop', 'c+');
        if ($request === false) {
            return false;
        }

        try {
            if (! flock($request, LOCK_EX) || $this->pid() !== $state['pid']) {
                return false;
            }

            // A second termination signal can force RoadRunner to exit while draining.
            $token = $state['pid'].':'.$state['started'];
            if (stream_get_contents($request) === $token) {
                return true;
            }

            if (! posix_kill($state['pid'], $signal)) {
                return false;
            }

            ftruncate($request, 0);
            rewind($request);
            fwrite($request, $token);

            return true;
        } finally {
            fclose($request);
        }
    }

    private function identity(int $pid): ?string
    {
        if (PHP_OS_FAMILY === 'Linux') {
            $stat = @file_get_contents("/proc/$pid/stat");
            if ($stat === false || ($endOfCommand = strrpos($stat, ') ')) === false) {
                return null;
            }

            // The command in parentheses can contain spaces. Field 22 is the start time.
            $fields = explode(' ', substr($stat, $endOfCommand + 2));

            return $fields[0] === 'Z' ? null : ($fields[19] ?? null);
        }

        $process = new Process(['ps', '-p', (string) $pid, '-o', 'stat=', '-o', 'lstart='], env: ['LC_ALL' => 'C', 'TZ' => 'UTC']);
        if ($process->run() !== 0) {
            return null;
        }

        [$status, $started] = preg_split('/\s+/', trim($process->getOutput()), 2) + [null, null];

        return $status === null || str_contains($status, 'Z') ? null : $started;
    }
}
