<?php

namespace Webong\Propane\Horizon;

use Laravel\Horizon\SupervisorFactory;
use Laravel\Horizon\SupervisorOptions;
use Webong\Propane\Queue\RoadRunnerConnection;
use Webong\Propane\Queue\RoadRunnerJobs;
use Webong\Propane\Queue\WorkermanJobs;

final class RunnerSupervisorFactory extends SupervisorFactory
{
    public function __construct(private readonly SupervisorFactory $native) {}

    public function make(SupervisorOptions $options)
    {
        $definition = config('queue.connections', [])[$options->connection] ?? [];

        $runner = match (true) {
            RoadRunnerConnection::manages($definition) => new RoadRunnerJobs($options->connection),
            ($definition['runner'] ?? null) === 'workerman' => new WorkermanJobs(supervisor: $options->name),
            default => null,
        };

        return $runner === null ? $this->native->make($options) : new RunnerSupervisor($options, $runner);
    }
}
