<?php

namespace Webong\Propane\Queue;

use Closure;
use Illuminate\Queue\WorkerOptions;
use RoadRunner\Jobs\DTO\V1\Stats;
use RuntimeException;
use Spiral\Goridge\Exception\GoridgeException;
use Spiral\Goridge\RPC\Exception\ServiceException;
use Spiral\Goridge\RPC\RPCInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class RoadRunnerWorkSession
{
    private function __construct(
        private readonly string $path,
        public readonly string $connection,
        public readonly array $queues,
        public readonly WorkerOptions $options,
        public readonly bool $once,
        public readonly bool $json,
        public readonly int $started,
        public readonly int $verbosity,
        private readonly ?OutputInterface $output = null,
    ) {}

    public static function create(string $connection, array $queues, WorkerOptions $options, bool $once, bool $json, OutputInterface $output): self
    {
        $path = tempnam(sys_get_temp_dir(), 'propane-queue-');
        if ($path === false) {
            throw new RuntimeException('Unable to create the RoadRunner queue worker state file.');
        }

        return new self($path, $connection, $queues, $options, $once, $json, hrtime(true), $output->getVerbosity(), $output);
    }

    public static function fromEnvironment(): self
    {
        $settings = json_decode(getenv('PROPANE_ROADRUNNER_QUEUE_WORK'), true, flags: JSON_THROW_ON_ERROR);
        $settings['options'] = new WorkerOptions(...$settings['options']);

        return new self(...$settings);
    }

    public function environment(): array
    {
        return ['PROPANE_ROADRUNNER_QUEUE_WORK' => json_encode([
            'path' => $this->path,
            'connection' => $this->connection,
            'queues' => $this->queues,
            'options' => $this->options,
            'once' => $this->once,
            'json' => $this->json,
            'started' => $this->started,
            'verbosity' => $this->verbosity,
        ], JSON_THROW_ON_ERROR)];
    }

    public function beginAttempt(): bool
    {
        $started = false;
        $this->state(function (array $state) use (&$started): array {
            if (! isset($state['exit']) && ! $this->timeLimitReached()) {
                $state['worker'] = getmypid();
                $started = true;
            }

            return $state;
        });

        return $started;
    }

    public function finishAttempt(string $output, ?int $exitCode = null, bool $processed = true): void
    {
        $this->state(function (array $state) use ($output, $exitCode, $processed): array {
            unset($state['worker']);
            $state['output'] = ($state['output'] ?? '').$output;
            if (! $processed) {
                return $state;
            }

            $state['jobs'] = ($state['jobs'] ?? 0) + 1;
            $state['lastJob'] = hrtime(true);
            $state['exit'] = $exitCode ?? match (true) {
                $this->once => 0,
                $this->options->maxJobs > 0 && $state['jobs'] >= $this->options->maxJobs => 0,
                default => null,
            };

            return $state;
        });
    }

    public function exitCode(): ?int
    {
        return $this->state()['exit'] ?? null;
    }

    public function monitor(RPCInterface $rpc): Closure
    {
        $nextPoll = 0;
        $emptySince = null;

        return function () use ($rpc, &$nextPoll, &$emptySince): bool {
            $state = $this->flushOutput();
            if (isset($state['exit'])) {
                return true;
            }

            if ($this->timeLimitReached()) {
                return $this->stopIfIdle();
            }

            $now = hrtime(true);
            if ((! $this->once && ! $this->options->stopWhenEmpty && ! $this->options->stopWhenEmptyFor) || $now < $nextPoll) {
                return false;
            }

            $nextPoll = $now + max(0.1, min(1, (int) $this->options->sleep)) * 1_000_000_000;
            if ($this->workerIsBusy($state) || ! $this->queuesAreEmpty($rpc)) {
                $emptySince = null;

                return false;
            }

            $emptySince ??= $now;
            $idleFor = $this->once || $this->options->stopWhenEmpty
                ? max(0.1, (int) $this->options->sleep)
                : $this->options->stopWhenEmptyFor;

            return $now - max($emptySince, $state['lastJob'] ?? $this->started) >= $idleFor * 1_000_000_000
                && $this->stopIfIdle();
        };
    }

    public function close(): void
    {
        try {
            $this->flushOutput();
        } finally {
            unlink($this->path);
        }
    }

    private function timeLimitReached(): bool
    {
        return $this->options->maxTime > 0 && hrtime(true) - $this->started >= $this->options->maxTime * 1_000_000_000;
    }

    private function stopIfIdle(): bool
    {
        $stop = false;
        $this->state(function (array $state) use (&$stop): array {
            if (! $this->workerIsBusy($state)) {
                $state['exit'] ??= 0;
                $stop = true;
            }

            return $state;
        });

        return $stop;
    }

    private function workerIsBusy(array $state): bool
    {
        return isset($state['worker']) && posix_kill($state['worker'], 0);
    }

    private function queuesAreEmpty(RPCInterface $rpc): bool
    {
        try {
            $stats = $rpc->call('jobs.Stat', new Stats, Stats::class);
        } catch (ServiceException $exception) {
            throw new RuntimeException('Unable to read RoadRunner queue counts for the idle limit.', previous: $exception);
        } catch (GoridgeException) {
            // The RPC listener may still be starting, or already closing.
            return false;
        }

        $empty = [];
        foreach ($stats->getStats() as $stat) {
            // Older BoltDB drivers can report a negative count after recovering a persisted job.
            if ($stat->getReady() && $stat->getActive() <= 0 && $stat->getReserved() <= 0) {
                $empty[] = $stat->getPipeline();
            }
        }

        return array_diff($this->queues, $empty) === [];
    }

    private function flushOutput(): array
    {
        $state = $this->state(static function (array $state): array {
            unset($state['output']);

            return $state;
        });

        $this->output?->write($state['output'] ?? '', false, OutputInterface::OUTPUT_RAW);

        return $state;
    }

    private function state(?Closure $update = null): array
    {
        $file = fopen($this->path, 'r+');
        if ($file === false) {
            throw new RuntimeException('Unable to open the RoadRunner queue worker state.');
        }

        try {
            if (! flock($file, $update === null ? LOCK_SH : LOCK_EX)) {
                throw new RuntimeException('Unable to lock the RoadRunner queue worker state.');
            }

            $contents = stream_get_contents($file);
            $state = $contents === '' ? [] : json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
            if ($update !== null && ($next = $update($state)) !== $state) {
                $contents = json_encode($next, JSON_THROW_ON_ERROR);
                rewind($file);
                if (fwrite($file, $contents) !== strlen($contents) || ! ftruncate($file, strlen($contents))) {
                    throw new RuntimeException('Unable to update the RoadRunner queue worker state.');
                }
            }

            return $state;
        } finally {
            fclose($file);
        }
    }
}
