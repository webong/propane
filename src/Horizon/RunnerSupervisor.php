<?php

namespace Webong\Propane\Horizon;

use Laravel\Horizon\Contracts\SupervisorRepository;
use Laravel\Horizon\Supervisor;
use Laravel\Horizon\SupervisorOptions;
use RuntimeException;
use Spiral\Goridge\Exception\GoridgeException;
use Spiral\RoadRunner\Jobs\Exception\JobsException;
use Throwable;
use Webong\Propane\Queue\QueueRunner;

final class RunnerSupervisor extends Supervisor
{
    private ?int $exitStatus = null;

    public function __construct(SupervisorOptions $options, private readonly QueueRunner $runner)
    {
        parent::__construct($options);
    }

    public function createProcessPools()
    {
        return collect();
    }

    public function scale($processes)
    {
        // The runner owns its PHP worker pool.
    }

    public function totalSystemProcessCount()
    {
        return 0;
    }

    public function monitor()
    {
        $this->ensureNoDuplicateSupervisors();
        $this->listenForSignals();
        $appliedWorking = true;
        $nextPoll = 0;

        try {
            $exit = $this->runner->supervise(
                $this->options->toArray(),
                $this->output(...),
                function () use (&$nextPoll, &$appliedWorking): void {
                    if ($this->exitStatus !== null || hrtime(true) < $nextPoll) {
                        return;
                    }

                    $nextPoll = hrtime(true) + 250_000_000;
                    $this->ensureParentIsRunning();
                    $this->processPendingSignals();

                    try {
                        if ($this->exitStatus === null) {
                            $this->processPendingCommands();
                        }
                        if ($this->exitStatus !== null) {
                            return;
                        }

                        if ($this->working !== $appliedWorking) {
                            try {
                                $this->runner->setPaused(! $this->working);
                            } catch (GoridgeException | JobsException | RuntimeException) {
                                // The child may still be opening its control endpoint.
                                return;
                            }
                            $appliedWorking = $this->working;
                        }

                        $this->persist();
                    } catch (Throwable $exception) {
                        report($exception);
                    }
                },
            );
        } finally {
            app(SupervisorRepository::class)->forget($this->name);
        }

        $this->exit($this->exitStatus ?? ($exit === 0 ? 1 : $exit));
    }

    public function terminate($status = 0)
    {
        if ($this->exitStatus === null) {
            $this->exitStatus = (int) $status;
            $this->working = false;
            $this->runner->stopChild();
        }
    }

    public function restart()
    {
        $this->terminate(1);
    }
}
